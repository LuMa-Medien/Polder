package com.lumamedien.polder.provider

import android.content.Context
import android.content.res.AssetFileDescriptor
import android.graphics.Bitmap
import android.graphics.BitmapFactory
import android.graphics.Point
import android.os.CancellationSignal
import android.os.OperationCanceledException
import android.os.ParcelFileDescriptor
import android.util.Log
import com.lumamedien.polder.data.db.ProviderMediaRow
import com.lumamedien.polder.util.FileNames
import java.io.File
import java.io.FileNotFoundException
import java.util.concurrent.atomic.AtomicLong

/**
 * Vorschauen für onOpenPreview des CloudMediaProviders (blockierend, nie auf dem Main-Thread).
 *
 * - [PreviewKind.THUMB] (Raster): Thumb aus dem dauerhaften Speicher, bei deutlich kleinerer Anfrage verkleinert.
 * - [PreviewKind.FULL] („Vorschau anzeigen“): Bilder über den App-ImageLoader (große Server-Vorschau bei RAW/HEIC,
 *   sonst lokale Kopie bzw. Original; EXIF-Drehung beachtet), auf die angefragte Größe dekodiert; Videos als
 *   Standbild (lokale Kopie, große Server-Vorschau, sonst Thumb). Scheitert das (offline, Zeitüberschreitung),
 *   kommt das Thumb – lieber unscharf als gar nichts.
 *
 * Erzeugte Dateien liegen als JPEG in cacheDir/cloudpicker/, werden ATOMAR geschrieben (Temp-Datei + Umbenennen,
 * kein Leser sieht halbe Dateien), bei Nutzung „angefasst“ (lastModified) und nach [PreviewCachePolicy] aufgeräumt
 * (älteste zuerst). Beim Abmelden ohne lokale Daten löscht die Anmeldung das Verzeichnis (AuthRepository).
 */
internal class PickerPreviews(context: Context, private val backend: ProviderBackend) {

    private val dir = File(context.cacheDir, CACHE_DIR)
    private val tmpCounter = AtomicLong()
    private val flights = SingleFlight<String>()
    private val trimLock = Any()

    @Volatile
    private var lastTrim = 0L

    @Throws(FileNotFoundException::class)
    fun open(row: ProviderMediaRow, kind: PreviewKind, size: Point, signal: CancellationSignal?): AssetFileDescriptor {
        if (kind == PreviewKind.FULL) {
            try {
                full(row, PreviewMath.fullEdge(size.x, size.y), signal)?.let { return it }
            } catch (e: OperationCanceledException) {
                throw e
            } catch (e: Exception) {
                Log.w(TAG, "Große Vorschau nicht verfügbar: ${e.javaClass.simpleName}")
            }
        }
        return thumb(row, size, signal)
    }

    /** Raster-Thumb, bei deutlich kleinerer Anfrage in Zweierpotenz-Stufen verkleinert. */
    @Throws(FileNotFoundException::class)
    private fun thumb(row: ProviderMediaRow, size: Point, signal: CancellationSignal?): AssetFileDescriptor {
        val thumb = backend.thumbFile(row, signal) ?: throw FileNotFoundException("No preview")
        return scaledThumb(thumb, row.id, size) ?: descriptor(thumb)
    }

    private fun scaledThumb(thumb: File, mediaId: String, size: Point): AssetFileDescriptor? = try {
        val bounds = BitmapFactory.Options().apply { inJustDecodeBounds = true }
        BitmapFactory.decodeFile(thumb.path, bounds)
        val sample = ThumbMath.inSampleSize(bounds.outWidth, bounds.outHeight, size.x, size.y)
        if (sample <= 1) {
            null
        } else {
            val out = File(dir, FileNames.safeId(mediaId) + "-$sample.jpg")
            cached(out) {
                val options = BitmapFactory.Options().apply { inSampleSize = sample }
                BitmapFactory.decodeFile(thumb.path, options)
            }
        }
    } catch (e: OperationCanceledException) {
        throw e
    } catch (_: Exception) {
        null
    }

    /** Große Vorschau in höchstens [edge] px (längste Kante); null = nicht verfügbar. */
    private fun full(row: ProviderMediaRow, edge: Int, signal: CancellationSignal?): AssetFileDescriptor? {
        val out = File(dir, PreviewMath.fullCacheName(FileNames.safeId(row.id), row.generationMillis, edge))
        return cached(out, signal) {
            val bitmap = if (row.mediaType == "video") {
                backend.loadLocalVideoFrame(row, edge, signal) ?: backend.loadFullBitmap(row, edge, signal)
            } else {
                backend.loadFullBitmap(row, edge, signal)
            }
            bitmap?.let { fit(it, edge) }
        }
    }

    /** Auf höchstens [edge] px verkleinern (MediaStore-Thumbnails können bis zu doppelt so groß sein wie angefragt). */
    private fun fit(bitmap: Bitmap, edge: Int): Bitmap {
        val (w, h) = PreviewMath.fitWithin(bitmap.width, bitmap.height, edge) ?: return bitmap
        if (w == bitmap.width && h == bitmap.height) return bitmap
        val scaled = Bitmap.createScaledBitmap(bitmap, w, h, true)
        if (scaled !== bitmap) bitmap.recycle()
        return scaled
    }

    /**
     * Liefert [out] aus dem Cache oder erzeugt es mit [produce] (höchstens einmal gleichzeitig je Datei; die Bitmap
     * gehört danach dieser Methode und wird freigegeben). null, wenn [produce] nichts liefert oder das Schreiben scheitert.
     */
    private fun cached(out: File, signal: CancellationSignal? = null, produce: () -> Bitmap?): AssetFileDescriptor? {
        if (out.isFile && out.length() > 0L) return hit(out)
        return flights.run(out.name) {
            if (out.isFile && out.length() > 0L) return@run hit(out) // ein anderer Aufrufer war schneller
            signal?.throwIfCanceled()
            val bitmap = produce() ?: return@run null
            signal?.throwIfCanceled()
            val written = try {
                write(bitmap, out)
            } finally {
                bitmap.recycle()
            }
            if (!written) return@run null
            trimIfNeeded(out.name)
            descriptor(out)
        }
    }

    private fun hit(file: File): AssetFileDescriptor {
        file.setLastModified(System.currentTimeMillis()) // „zuletzt genutzt“ für das Aufräumen
        return descriptor(file)
    }

    /** JPEG atomar schreiben (eindeutige Temp-Datei + Umbenennen). */
    private fun write(bitmap: Bitmap, out: File): Boolean {
        dir.mkdirs()
        val tmp = File(dir, "${out.name}.${tmpCounter.incrementAndGet()}.tmp")
        return try {
            val ok = tmp.outputStream().use { bitmap.compress(Bitmap.CompressFormat.JPEG, JPEG_QUALITY, it) }
            ok && tmp.length() > 0L && tmp.renameTo(out)
        } catch (_: Exception) {
            false
        } finally {
            if (tmp.exists()) tmp.delete()
        }
    }

    /** Cache verkleinern, wenn er zu groß ist (höchstens alle [TRIM_INTERVAL_MS] eine Prüfung). */
    private fun trimIfNeeded(justWritten: String) {
        val now = System.currentTimeMillis()
        if (now - lastTrim < TRIM_INTERVAL_MS) return
        synchronized(trimLock) {
            if (now - lastTrim < TRIM_INTERVAL_MS) return
            lastTrim = now
            try {
                val files = dir.listFiles() ?: return
                val entries = files.filter { it.isFile }.map { CacheEntry(it.name, it.length(), it.lastModified()) }
                for (name in PreviewCachePolicy.evictions(entries, now, keep = setOf(justWritten))) {
                    File(dir, name).delete()
                }
            } catch (_: Exception) {
                // Aufräumen ist best effort
            }
        }
    }

    private fun descriptor(file: File): AssetFileDescriptor =
        AssetFileDescriptor(ParcelFileDescriptor.open(file, ParcelFileDescriptor.MODE_READ_ONLY), 0L, file.length())

    companion object {
        /** Vorschau-Cache; wird beim Abmelden/Kontowechsel mit gelöscht (AuthRepository). */
        const val CACHE_DIR = "cloudpicker"

        private const val TAG = "CloudMediaProvider"
        private const val JPEG_QUALITY = 88
        private const val TRIM_INTERVAL_MS = 30_000L
    }
}
