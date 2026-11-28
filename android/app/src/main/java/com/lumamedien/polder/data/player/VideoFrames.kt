package com.lumamedien.polder.data.player

import android.content.ContentValues
import android.content.Context
import android.graphics.Bitmap
import android.media.MediaMetadataRetriever
import android.net.Uri
import android.os.Environment
import android.provider.MediaStore
import android.util.LruCache
import androidx.compose.ui.graphics.ImageBitmap
import androidx.compose.ui.graphics.asImageBitmap
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.ensureActive
import kotlinx.coroutines.withContext

/**
 * Einzelbilder eines Videos für den Filmstreifen der Einzelansicht. Nur für lokal vorhandene Videos (content-URI):
 * MediaMetadataRetriever liest dort ohne Netz. Reine Cloud-Videos bekommen keinen Streifen aus echten Bildern
 * (der Aufrufer wiederholt dann das Vorschaubild) – sonst müsste für jedes Bild ein Stück des Originals geladen werden.
 * Läuft auf Dispatchers.IO; die letzten Ergebnisse bleiben im Speicher (kleine Bilder, wenige Videos).
 */
object VideoFrames {
    private val cache = LruCache<String, List<ImageBitmap>>(6)

    /** [timesUs] Zeitpunkte, [maxEdgePx] größte Kantenlänge je Bild. Null = nicht lesbar. */
    suspend fun load(context: Context, contentUri: String, timesUs: List<Long>, maxEdgePx: Int): List<ImageBitmap>? {
        if (timesUs.isEmpty()) return null
        val key = "$contentUri|${timesUs.size}|${timesUs.last()}|$maxEdgePx"
        cache.get(key)?.let { return it }
        return withContext(Dispatchers.IO) {
            val retriever = MediaMetadataRetriever()
            try {
                retriever.setDataSource(context, Uri.parse(contentUri))
                val frames = ArrayList<ImageBitmap>(timesUs.size)
                for (us in timesUs) {
                    ensureActive()
                    val frame = retriever.getScaledFrameAtTime(us, MediaMetadataRetriever.OPTION_CLOSEST_SYNC, maxEdgePx, maxEdgePx)
                    if (frame != null) frames += frame.asImageBitmap()
                }
                frames.takeIf { it.isNotEmpty() }?.also { cache.put(key, it) }
            } catch (e: kotlinx.coroutines.CancellationException) {
                throw e
            } catch (_: Exception) {
                null
            } finally {
                try {
                    retriever.release()
                } catch (_: Exception) {
                    // bereits freigegeben
                }
            }
        }
    }
}

/** Standbild aus dem Video als JPEG unter „Bilder/Polder“ (MediaStore, ab Android 10 ohne Berechtigung). */
object StillFrames {
    const val FOLDER = "Polder"

    /** Speichert [bitmap]; liefert die neue content-URI oder null. */
    suspend fun save(context: Context, bitmap: Bitmap, displayName: String): Uri? = withContext(Dispatchers.IO) {
        val resolver = context.contentResolver
        val values = ContentValues().apply {
            put(MediaStore.MediaColumns.DISPLAY_NAME, displayName)
            put(MediaStore.MediaColumns.MIME_TYPE, "image/jpeg")
            put(MediaStore.MediaColumns.RELATIVE_PATH, Environment.DIRECTORY_PICTURES + "/" + FOLDER)
            put(MediaStore.MediaColumns.IS_PENDING, 1)
        }
        val collection = MediaStore.Images.Media.getContentUri(MediaStore.VOLUME_EXTERNAL_PRIMARY)
        val inserted: Uri? = try {
            resolver.insert(collection, values)
        } catch (_: Exception) {
            null
        }
        val uri = inserted ?: return@withContext null
        try {
            val written = resolver.openOutputStream(uri)?.use { bitmap.compress(Bitmap.CompressFormat.JPEG, 95, it) } ?: false
            if (!written) {
                resolver.delete(uri, null, null)
                return@withContext null
            }
            val done = ContentValues().apply { put(MediaStore.MediaColumns.IS_PENDING, 0) }
            resolver.update(uri, done, null, null)
            uri
        } catch (_: Exception) {
            try {
                resolver.delete(uri, null, null)
            } catch (_: Exception) {
                // nichts mehr zu tun
            }
            null
        }
    }
}
