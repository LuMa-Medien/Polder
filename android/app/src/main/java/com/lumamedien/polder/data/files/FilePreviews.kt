package com.lumamedien.polder.data.files

import com.lumamedien.polder.data.pano.PanoSources
import com.lumamedien.polder.data.pano.Projections
import com.lumamedien.polder.data.remote.ApiUrls
import com.lumamedien.polder.data.remote.dto.FilePreviewDto
import com.lumamedien.polder.data.remote.dto.PlaybackDto
import com.lumamedien.polder.data.remote.dto.ProjectionParamsDto
import com.lumamedien.polder.util.MediaTypes

/**
 * Vorschau einer Datei (docs/API.md „Vorschauen für Dateien“). [thumb]/[large] = false, solange der Server sie noch
 * erzeugt. [projection] ist nur bei bekannten Werten gesetzt (unbekannte → normale Darstellung).
 */
data class FilePreview(
    val thumb: Boolean,
    val large: Boolean,
    val width: Int?,
    val height: Int?,
    val durationMs: Long?,
    /** equirectangular | dual_fisheye | null */
    val projection: String?,
    val projectionParams: ProjectionParamsDto?,
    val videoCodec: String?,
    /** Abspielversionen eines 360°-Videos (LRV der Kamera, vom PC erzeugt); nur gültige Einträge, sonst leer. */
    val playback: List<PlaybackDto> = emptyList(),
)

fun FilePreviewDto.toPreview(): FilePreview {
    val known = projection?.takeIf { Projections.isKnown(it) }
    return FilePreview(
        thumb = thumb,
        large = large,
        width = width?.takeIf { it > 0 },
        height = height?.takeIf { it > 0 },
        durationMs = durationMs?.takeIf { it >= 0 },
        projection = known,
        projectionParams = if (known != null) projectionParams else null,
        videoCodec = videoCodec,
        playback = if (known != null) PanoSources.validFilePlayback(playback) else emptyList(),
    )
}

/** Wie die Einzelansicht im Bereich „Dateien“ eine Datei zeigt. */
enum class FileViewKind { IMAGE, VIDEO, PANO_IMAGE, PANO_VIDEO }

/** Quelle des Bildes einer Datei in der Einzelansicht. */
enum class FileImageSource {
    /** Große Vorschau (≈ 2048 px, WebP) – Standard für Bilder, RAW und HEIC. */
    LARGE,

    /** Inhalt der Datei selbst (nur direkt dekodierbare, nicht zu große Bilder, solange `large` aussteht). */
    CONTENT,

    /** Nur die kleine Vorschau. */
    THUMB,
}

/** 360°-Foto: Bildquelle und die dazu passende Projektion (Vorschauen von Dual-Fisheye sind equirektangular). */
data class FilePanoImage(val source: FileImageSource, val projection: String, val params: ProjectionParamsDto?)

/** Kennzeichen einer Datei in Liste und Raster. */
data class FileBadges(
    /** Vorschaubild statt Symbol zeigen. */
    val thumb: Boolean,
    val video: Boolean,
    /** Dauer eines Videos (null = unbekannt). */
    val durationMs: Long?,
    val pano: Boolean,
    val raw: Boolean,
) {
    companion object {
        val NONE = FileBadges(thumb = false, video = false, durationMs = null, pano = false, raw = false)
    }
}

/**
 * Entscheidungen rund um die Vorschauen von Dateien (rein, unit-getestet): Kennzeichen, Ansichtsart und Bildquelle.
 * Ohne `preview` (Server sieht keine vor) öffnet die App eine Datei wie bisher mit einer anderen App.
 */
object FilePreviewRules {
    /** Bilder, die Android selbst dekodiert und die ohne große Vorschau direkt geladen werden dürfen. */
    private val DIRECT_IMAGE_MIME = setOf("image/jpeg", "image/png", "image/webp", "image/gif", "image/bmp")

    /** Größte Datei, die als Bild direkt geladen wird, solange die große Vorschau aussteht. */
    const val MAX_DIRECT_IMAGE_BYTES = 40L * 1024 * 1024

    /** 360°-Fotos (z. B. Insta360 `.insp`, 72 MP) werden für die Rundumsicht im Original geladen – bis zu dieser Größe. */
    const val MAX_DIRECT_PANO_BYTES = 120L * 1024 * 1024

    private val VIDEO_EXT = setOf("insv", "lrv")

    fun isVideo(item: FileItem): Boolean {
        if (item.isFolder) return false
        if (item.preview?.durationMs != null) return true
        return item.kind == FileKind.VIDEO || MediaTypes.ext(item.name) in VIDEO_EXT
    }

    fun isRaw(item: FileItem): Boolean = !item.isFolder && (MediaTypes.isRaw(MediaTypes.ext(item.name)) || MediaTypes.isRawMime(item.mimeType))

    private fun isDirectImage(item: FileItem, maxBytes: Long): Boolean =
        FileMimes.resolve(item.mimeType, item.name) in DIRECT_IMAGE_MIME && item.size in 1..maxBytes

    fun badges(item: FileItem): FileBadges {
        val p = item.preview ?: return FileBadges.NONE
        val video = isVideo(item)
        return FileBadges(
            thumb = p.thumb,
            video = video,
            durationMs = if (video) p.durationMs else null,
            pano = p.projection != null,
            raw = isRaw(item),
        )
    }

    /** Bildquelle der normalen Ansicht; null = nichts anzeigbar (noch keine Vorschau, nicht direkt ladbar). */
    fun imageSource(item: FileItem): FileImageSource? {
        val p = item.preview ?: return null
        return when {
            p.large -> FileImageSource.LARGE
            isDirectImage(item, MAX_DIRECT_IMAGE_BYTES) -> FileImageSource.CONTENT
            p.thumb -> FileImageSource.THUMB
            else -> null
        }
    }

    /**
     * Quelle der Rundumsicht eines 360°-Fotos: das Original (volle Auflösung, Projektion wie angegeben), sonst die
     * große Vorschau – diese ist bei Dual-Fisheye bereits equirektangular umgerechnet (Parameter entfallen).
     */
    fun panoImage(item: FileItem): FilePanoImage? {
        val p = item.preview ?: return null
        val projection = p.projection ?: return null
        if (isVideo(item)) return null
        return when {
            isDirectImage(item, MAX_DIRECT_PANO_BYTES) -> FilePanoImage(FileImageSource.CONTENT, projection, p.projectionParams)
            p.large -> if (projection == Projections.DUAL_FISHEYE) {
                FilePanoImage(FileImageSource.LARGE, Projections.EQUIRECTANGULAR, null)
            } else {
                FilePanoImage(FileImageSource.LARGE, projection, p.projectionParams)
            }
            else -> null
        }
    }

    /** Ansichtsart in der Einzelansicht; null = mit einer anderen App öffnen. */
    fun viewKind(item: FileItem): FileViewKind? {
        val p = item.preview ?: return null
        if (item.isFolder) return null
        if (isVideo(item)) return if (p.projection != null) FileViewKind.PANO_VIDEO else FileViewKind.VIDEO
        if (p.projection != null && panoImage(item) != null) return FileViewKind.PANO_IMAGE
        return if (imageSource(item) != null) FileViewKind.IMAGE else null
    }

    fun thumbUrl(item: FileItem): String? =
        if (item.preview?.thumb == true) ApiUrls.filePreview(item.id, "thumb", item.versionId) else null

    /** URL zu einer Bildquelle; [FileImageSource.THUMB] → null (die Seite zeigt ohnehin die kleine Vorschau). */
    fun imageUrl(item: FileItem, source: FileImageSource?): String? = when (source) {
        FileImageSource.LARGE -> ApiUrls.filePreview(item.id, "large", item.versionId)
        FileImageSource.CONTENT -> ApiUrls.fileContent(item.id, item.versionId)
        FileImageSource.THUMB, null -> null
    }
}
