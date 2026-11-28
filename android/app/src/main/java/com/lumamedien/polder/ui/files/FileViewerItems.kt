package com.lumamedien.polder.ui.files

import androidx.media3.common.MediaItem
import com.lumamedien.polder.data.files.FileItem
import com.lumamedien.polder.data.files.FileMimes
import com.lumamedien.polder.data.files.FilePreviewRules
import com.lumamedien.polder.data.files.FileViewKind
import com.lumamedien.polder.data.model.GalleryItem
import com.lumamedien.polder.data.model.ItemState
import com.lumamedien.polder.data.model.MediaKind
import com.lumamedien.polder.data.pano.PanoSource
import com.lumamedien.polder.data.pano.PanoSpec
import com.lumamedien.polder.data.remote.ApiUrls
import com.lumamedien.polder.ui.viewer.ViewerImageSources

/**
 * Eine Datei als Seite der Einzelansicht. Die Seiten (Zoom, Player, 360°) arbeiten mit [GalleryItem]: Schlüssel
 * „f:<id>“, `cloudId` = ID der Datei (gilt als Cloud-Element ohne lokale Kopie). Alle Quellen (Vorschauen, Inhalt)
 * kommen aus [FileViewerSources] bzw. dem ViewModel – nie aus den Medien-Endpunkten.
 */
data class FileViewerEntry(val file: FileItem, val kind: FileViewKind) {
    val key: String get() = keyOf(file.id)

    fun toGalleryItem(): GalleryItem {
        val p = file.preview
        val time = file.modifiedAt ?: file.updatedAt ?: 0L
        val pano = kind == FileViewKind.PANO_IMAGE || kind == FileViewKind.PANO_VIDEO
        val video = kind == FileViewKind.VIDEO || kind == FileViewKind.PANO_VIDEO
        return GalleryItem(
            key = key,
            cloudId = file.id,
            localId = null,
            contentUri = null,
            takenAtMillis = time,
            localSortMillis = time,
            localDateEpochDay = Math.floorDiv(time, DAY_MILLIS),
            mediaType = if (video) MediaKind.VIDEO else MediaKind.IMAGE,
            mimeType = FileMimes.resolve(file.mimeType, file.name),
            isRaw = FilePreviewRules.isRaw(file),
            isFavorite = false,
            durationMs = p?.durationMs,
            width = p?.width,
            height = p?.height,
            state = ItemState.CLOUD_ONLY,
            hasRawPair = false,
            purgeAtMillis = null,
            projection = if (pano) p?.projection else null,
        )
    }

    /** Video-Stream über den Inhalt der Datei (Range, Authorization setzt der gemeinsame OkHttp-Client). */
    val streamUrl: String? get() = if (kind == FileViewKind.VIDEO || kind == FileViewKind.PANO_VIDEO) ApiUrls.fileContent(file.id, file.versionId) else null

    fun mediaItem(): MediaItem? = streamUrl?.let { MediaItem.Builder().setUri(it).setMediaId(key).build() }

    /**
     * 360°-Angaben: Video wie angegeben (Quellen = Inhalt, dann die Abspielversionen aus `preview.playback`: LRV vor
     * vom PC erzeugt), Foto passend zur gewählten Bildquelle.
     */
    fun panoSpec(): PanoSpec? {
        val p = file.preview ?: return null
        return when (kind) {
            FileViewKind.PANO_VIDEO -> PanoSpec(
                cloudId = file.id,
                projection = p.projection ?: return null,
                params = p.projectionParams,
                videoCodec = p.videoCodec,
                width = p.width,
                height = p.height,
                localUri = null,
                playback = p.playback,
            )
            FileViewKind.PANO_IMAGE -> {
                val image = FilePreviewRules.panoImage(file) ?: return null
                PanoSpec(file.id, image.projection, image.params, null, p.width, p.height, null, emptyList())
            }
            else -> null
        }
    }

    /**
     * Stream einer 360°-Quelle dieser Datei: das Original über den Inhalt (mit Version), Abspielversionen über
     * `/files/nodes/{id}/playback/{playbackId}` (Range, Rechte wie der Inhalt). null = Quelle gehört nicht zu dieser Datei.
     */
    fun streamUrlFor(source: PanoSource): String? {
        if (source.mediaId != file.id) return null
        val playbackId = source.playbackId ?: return ApiUrls.fileContent(file.id, file.versionId)
        return ApiUrls.filePlayback(file.id, playbackId)
    }

    fun mediaItemFor(source: PanoSource): MediaItem? {
        val url = streamUrlFor(source) ?: return null
        val builder = MediaItem.Builder().setUri(url).setMediaId(key)
        playbackCacheKey(source)?.let { builder.setCustomCacheKey(it) }
        return builder.build()
    }

    companion object {
        private const val PREFIX = "f:"

        /**
         * Cache-Schlüssel des Video-Caches für Abspielversionen: Die URL einer LRV (= ihre Knoten-ID) bleibt bei einer
         * neuen Version der LRV gleich – die Größe unterscheidet sie. Original (URL mit Version) → null (URL genügt).
         */
        fun playbackCacheKey(source: PanoSource): String? {
            val playbackId = source.playbackId ?: return null
            return "fp:${source.mediaId}:$playbackId:${source.size}"
        }
        private const val DAY_MILLIS = 86_400_000L

        fun keyOf(fileId: String): String = PREFIX + fileId

        /** Dateien mit Vorschau in der Reihenfolge der Liste (die übrigen öffnet weiter eine andere App). */
        fun fromFiles(files: List<FileItem>): List<FileViewerEntry> =
            files.mapNotNull { f -> FilePreviewRules.viewKind(f)?.let { FileViewerEntry(f, it) } }
    }
}

/** Bildquellen der Einzelansicht für Dateien: kleine/große Vorschau bzw. Inhalt (Coil, Plattencache je URL). */
class FileViewerSources(entries: List<FileViewerEntry>) : ViewerImageSources {
    private val byKey = entries.associateBy { it.key }

    override fun thumb(item: GalleryItem): Any? = byKey[item.key]?.let { FilePreviewRules.thumbUrl(it.file) }

    override fun full(item: GalleryItem): Any? {
        val file = byKey[item.key]?.file ?: return null
        return FilePreviewRules.imageUrl(file, FilePreviewRules.imageSource(file))
    }

    override fun panoImage(item: GalleryItem): Any? {
        val file = byKey[item.key]?.file ?: return null
        return FilePreviewRules.imageUrl(file, FilePreviewRules.panoImage(file)?.source)
    }
}
