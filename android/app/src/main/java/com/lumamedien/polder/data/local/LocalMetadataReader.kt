package com.lumamedien.polder.data.local

import android.media.MediaMetadataRetriever
import android.net.Uri
import androidx.exifinterface.media.ExifInterface
import com.lumamedien.polder.data.db.LocalMediaEntity
import com.lumamedien.polder.data.remote.dto.UploadMetaDto
import com.lumamedien.polder.util.MediaTime
import com.lumamedien.polder.util.TakenAt
import javax.inject.Inject
import javax.inject.Singleton

/**
 * Metadaten für das meta-Objekt von POST /uploads:
 * Bilder per ExifInterface (DateTimeOriginal + OffsetTimeOriginal, GPS, Maße mit Orientierung),
 * Videos per MediaMetadataRetriever. Fallback DATE_TAKEN (mediastore) bzw. DATE_MODIFIED (file).
 */
@Singleton
class LocalMetadataReader @Inject constructor(private val opener: MediaOpener) {

    /** Vollständige Metadaten, auf gültige Bereiche begrenzt ([UploadMetaSanitizer]). */
    fun read(e: LocalMediaEntity): UploadMetaDto =
        UploadMetaSanitizer.sanitize(if (e.mediaType == "video") readVideo(e) else readImage(e))

    /** Schlanke Variante ohne Dateizugriff (Datei existiert schon in der Cloud). */
    fun minimal(e: LocalMediaEntity): UploadMetaDto {
        val (taken, source) = fallbackTaken(e)
        val (w, h) = orientedMediaStoreSize(e)
        return UploadMetaSanitizer.sanitize(UploadMetaDto(
            mediaType = e.mediaType,
            mimeType = mimeOf(e),
            width = w,
            height = h,
            durationMs = e.durationMs,
            takenAt = MediaTime.formatIso(taken.utcMillis),
            takenAtOffsetMin = taken.offsetMin,
            takenAtSource = source,
            isFavorite = e.isFavorite,
        ))
    }

    private fun readImage(e: LocalMediaEntity): UploadMetaDto {
        var taken: TakenAt? = null
        var lat: Double? = null
        var lon: Double? = null
        var alt: Double? = null
        var width: Int? = null
        var height: Int? = null
        val mime = mimeOf(e)
        if (ExifInterface.isSupportedMimeType(mime)) {
            try {
                opener.openStream(Uri.parse(e.contentUri)).use { input ->
                    val exif = ExifInterface(input)
                    val dt = exif.getAttribute(ExifInterface.TAG_DATETIME_ORIGINAL)
                        ?: exif.getAttribute(ExifInterface.TAG_DATETIME_DIGITIZED)
                    val off = exif.getAttribute(ExifInterface.TAG_OFFSET_TIME_ORIGINAL)
                        ?: exif.getAttribute(ExifInterface.TAG_OFFSET_TIME_DIGITIZED)
                        ?: exif.getAttribute(ExifInterface.TAG_OFFSET_TIME)
                    taken = MediaTime.parseExifDateTime(dt, off)
                    exif.latLong?.let { ll ->
                        if (ll.size >= 2 && !(ll[0] == 0.0 && ll[1] == 0.0)) {
                            lat = ll[0]
                            lon = ll[1]
                            if (exif.getAttribute(ExifInterface.TAG_GPS_ALTITUDE) != null) {
                                val a = exif.getAltitude(Double.NaN)
                                if (!a.isNaN()) alt = a
                            }
                        }
                    }
                    var w = exif.getAttributeInt(ExifInterface.TAG_IMAGE_WIDTH, 0)
                    var h = exif.getAttributeInt(ExifInterface.TAG_IMAGE_LENGTH, 0)
                    if (w <= 0 || h <= 0) {
                        w = exif.getAttributeInt(ExifInterface.TAG_PIXEL_X_DIMENSION, 0)
                        h = exif.getAttributeInt(ExifInterface.TAG_PIXEL_Y_DIMENSION, 0)
                    }
                    if (w > 0 && h > 0) {
                        val rot = exif.rotationDegrees
                        if (rot == 90 || rot == 270) {
                            width = h
                            height = w
                        } else {
                            width = w
                            height = h
                        }
                    }
                }
            } catch (_: Exception) {
                // Defekte/nicht unterstützte EXIF-Daten → Fallbacks
            }
        }
        val source: String
        val finalTaken: TakenAt
        val t = taken
        if (t != null) {
            finalTaken = t
            source = "exif"
        } else {
            val fb = fallbackTaken(e)
            finalTaken = fb.first
            source = fb.second
        }
        if (width == null || height == null) {
            val (w, h) = orientedMediaStoreSize(e)
            width = w
            height = h
        }
        return UploadMetaDto(
            mediaType = "image",
            mimeType = mime,
            width = width,
            height = height,
            durationMs = null,
            takenAt = MediaTime.formatIso(finalTaken.utcMillis),
            takenAtOffsetMin = finalTaken.offsetMin,
            takenAtSource = source,
            latitude = lat,
            longitude = lon,
            altitude = alt,
            isFavorite = e.isFavorite,
        )
    }

    private fun readVideo(e: LocalMediaEntity): UploadMetaDto {
        var duration: Long? = e.durationMs
        var width: Int? = null
        var height: Int? = null
        var takenUtc: Long? = null
        var lat: Double? = null
        var lon: Double? = null
        var alt: Double? = null
        val retriever = MediaMetadataRetriever()
        try {
            opener.openFileDescriptor(Uri.parse(e.contentUri)).use { pfd ->
                retriever.setDataSource(pfd.fileDescriptor)
                retriever.extractMetadata(MediaMetadataRetriever.METADATA_KEY_DURATION)?.toLongOrNull()?.let { duration = it }
                val w = retriever.extractMetadata(MediaMetadataRetriever.METADATA_KEY_VIDEO_WIDTH)?.toIntOrNull()
                val h = retriever.extractMetadata(MediaMetadataRetriever.METADATA_KEY_VIDEO_HEIGHT)?.toIntOrNull()
                val rot = retriever.extractMetadata(MediaMetadataRetriever.METADATA_KEY_VIDEO_ROTATION)?.toIntOrNull() ?: 0
                if (w != null && h != null && w > 0 && h > 0) {
                    if (rot == 90 || rot == 270) {
                        width = h
                        height = w
                    } else {
                        width = w
                        height = h
                    }
                }
                takenUtc = MediaTime.parseVideoDate(retriever.extractMetadata(MediaMetadataRetriever.METADATA_KEY_DATE))
                MediaTime.parseIso6709(retriever.extractMetadata(MediaMetadataRetriever.METADATA_KEY_LOCATION))?.let { loc ->
                    if (!(loc.first == 0.0 && loc.second == 0.0)) {
                        lat = loc.first
                        lon = loc.second
                        alt = loc.third
                    }
                }
            }
        } catch (_: Exception) {
            // Metadaten nicht lesbar → Fallbacks
        } finally {
            try {
                retriever.release()
            } catch (_: Exception) {
                // ignorieren
            }
        }
        val source: String
        val taken: TakenAt
        val tu = takenUtc
        if (tu != null) {
            // Videos speichern UTC ohne Zeitzone → Offset unbekannt
            taken = TakenAt(tu, null)
            source = "exif"
        } else {
            val fb = fallbackTaken(e)
            taken = fb.first
            source = fb.second
        }
        if (width == null || height == null) {
            val (w, h) = orientedMediaStoreSize(e)
            width = w
            height = h
        }
        return UploadMetaDto(
            mediaType = "video",
            mimeType = mimeOf(e),
            width = width,
            height = height,
            durationMs = duration,
            takenAt = MediaTime.formatIso(taken.utcMillis),
            takenAtOffsetMin = taken.offsetMin,
            takenAtSource = source,
            latitude = lat,
            longitude = lon,
            altitude = alt,
            isFavorite = e.isFavorite,
        )
    }

    private fun fallbackTaken(e: LocalMediaEntity): Pair<TakenAt, String> {
        val dt = e.dateTaken
        return if (dt != null && dt > 0) {
            TakenAt(dt, null) to "mediastore"
        } else {
            val modified = if (e.dateModified > 0) e.dateModified * 1000 else e.dateAdded * 1000
            TakenAt(modified, null) to "file"
        }
    }

    private fun orientedMediaStoreSize(e: LocalMediaEntity): Pair<Int?, Int?> {
        val w = e.width
        val h = e.height
        val o = e.orientation ?: 0
        return if (o == 90 || o == 270) h to w else w to h
    }

    private fun mimeOf(e: LocalMediaEntity): String =
        e.mimeType?.takeIf { it.isNotBlank() } ?: if (e.mediaType == "video") "video/mp4" else "image/jpeg"
}
