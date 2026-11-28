package com.lumamedien.polder.data.preview

import android.content.Context
import android.graphics.Bitmap
import android.graphics.ImageDecoder
import android.graphics.Matrix
import android.media.MediaMetadataRetriever
import android.net.Uri
import android.util.Size
import androidx.exifinterface.media.ExifInterface
import com.lumamedien.polder.data.local.MediaOpener
import com.lumamedien.polder.util.MediaTypes
import dagger.hilt.android.qualifiers.ApplicationContext
import java.io.ByteArrayOutputStream
import javax.inject.Inject
import javax.inject.Singleton
import kotlin.math.max
import kotlin.math.roundToInt

/** Fertig kodierte Vorschau. */
class EncodedPreview(val bytes: ByteArray, val width: Int, val height: Int)

/**
 * Erzeugt Vorschauen auf dem Gerät:
 * thumb = längste Seite 320 px, WebP lossy 75; large = 2048 px, WebP 82 (nur RAW und HEIC/HEIF).
 * RAW: ImageDecoder (meist DNG) → sonst eingebettete EXIF-Vorschau (nur thumb) → sonst MediaStore-Thumbnail.
 * Videos: MediaStore-Thumbnail, sonst Standbild per MediaMetadataRetriever.
 */
@Singleton
class ThumbnailGenerator @Inject constructor(
    @ApplicationContext private val context: Context,
    private val opener: MediaOpener,
) {

    fun thumb(uri: Uri, mimeType: String?, displayName: String?, isVideo: Boolean): EncodedPreview? {
        val bitmap = thumbBitmap(uri, mimeType, displayName, isVideo) ?: return null
        return encode(bitmap, THUMB_SIZE, THUMB_QUALITY)
    }

    /** Nur sinnvoll für RAW/HEIC; null, wenn nicht decodierbar (Server erzeugt sie dann selbst). */
    fun large(uri: Uri, mimeType: String?, displayName: String?): EncodedPreview? {
        val ext = MediaTypes.ext(displayName)
        if (!MediaTypes.needsLargePreview(ext, mimeType)) return null
        val bitmap = decodeScaled(uri, LARGE_SIZE) ?: return null
        return encode(bitmap, LARGE_SIZE, LARGE_QUALITY)
    }

    /** Bitmap für ein lokales Thumb (≤ 320 px). */
    fun thumbBitmap(uri: Uri, mimeType: String?, displayName: String?, isVideo: Boolean): Bitmap? {
        if (isVideo) {
            return systemThumbnail(uri) ?: videoFrame(uri)
        }
        val ext = MediaTypes.ext(displayName)
        val raw = MediaTypes.isRaw(ext) || MediaTypes.isRawMime(mimeType)
        decodeScaled(uri, THUMB_SIZE)?.let { return it }
        if (raw) embeddedPreview(uri)?.let { return it }
        return systemThumbnail(uri)
    }

    private fun decodeScaled(uri: Uri, maxSide: Int): Bitmap? = try {
        val source = ImageDecoder.createSource(context.contentResolver, uri)
        ImageDecoder.decodeBitmap(source) { decoder, info, _ ->
            val w = info.size.width
            val h = info.size.height
            val longest = max(w, h)
            if (longest > maxSide && w > 0 && h > 0) {
                val scale = maxSide.toDouble() / longest
                decoder.setTargetSize(max(1, (w * scale).roundToInt()), max(1, (h * scale).roundToInt()))
            }
            decoder.allocator = ImageDecoder.ALLOCATOR_SOFTWARE
        }
    } catch (_: Exception) {
        null
    } catch (_: OutOfMemoryError) {
        null
    }

    /** Eingebettete JPEG-Vorschau aus RAW (CR2/NEF/ARW …), gedreht nach EXIF-Orientierung. */
    private fun embeddedPreview(uri: Uri): Bitmap? = try {
        opener.openStream(uri).use { input ->
            val exif = ExifInterface(input)
            val bmp = exif.thumbnailBitmap
            if (bmp == null) {
                null
            } else {
                val rot = exif.rotationDegrees
                if (rot != 0) {
                    val m = Matrix().apply { postRotate(rot.toFloat()) }
                    Bitmap.createBitmap(bmp, 0, 0, bmp.width, bmp.height, m, true)
                } else {
                    bmp
                }
            }
        }
    } catch (_: Exception) {
        null
    }

    private fun systemThumbnail(uri: Uri): Bitmap? = try {
        context.contentResolver.loadThumbnail(uri, Size(THUMB_SIZE, THUMB_SIZE), null)
    } catch (_: Exception) {
        null
    }

    private fun videoFrame(uri: Uri): Bitmap? {
        val retriever = MediaMetadataRetriever()
        return try {
            opener.openFileDescriptor(uri).use { pfd ->
                retriever.setDataSource(pfd.fileDescriptor)
                retriever.getScaledFrameAtTime(1_000_000L, MediaMetadataRetriever.OPTION_CLOSEST_SYNC, THUMB_SIZE, THUMB_SIZE)
                    ?: retriever.frameAtTime
            }
        } catch (_: Exception) {
            null
        } finally {
            try {
                retriever.release()
            } catch (_: Exception) {
                // ignorieren
            }
        }
    }

    companion object {
        const val THUMB_SIZE = 320
        const val THUMB_QUALITY = 75
        const val LARGE_SIZE = 2048
        const val LARGE_QUALITY = 82
        private const val MAX_UPLOAD_BYTES = 2 * 1024 * 1024

        /** Auf längste Seite [maxSide] verkleinern und als WebP kodieren (≤ 2 MiB). */
        fun encode(source: Bitmap, maxSide: Int, quality: Int): EncodedPreview? {
            val scaled = scaleDown(source, maxSide)
            var q = quality
            while (true) {
                val out = ByteArrayOutputStream()
                if (!scaled.compress(Bitmap.CompressFormat.WEBP_LOSSY, q, out)) return null
                val bytes = out.toByteArray()
                if (bytes.size <= MAX_UPLOAD_BYTES || q <= 40) {
                    return if (bytes.size <= MAX_UPLOAD_BYTES) EncodedPreview(bytes, scaled.width, scaled.height) else null
                }
                q -= 15
            }
        }

        fun scaleDown(bitmap: Bitmap, maxSide: Int): Bitmap {
            val longest = max(bitmap.width, bitmap.height)
            if (longest <= maxSide) return bitmap
            val scale = maxSide.toDouble() / longest
            val w = max(1, (bitmap.width * scale).roundToInt())
            val h = max(1, (bitmap.height * scale).roundToInt())
            return Bitmap.createScaledBitmap(bitmap, w, h, true)
        }
    }
}
