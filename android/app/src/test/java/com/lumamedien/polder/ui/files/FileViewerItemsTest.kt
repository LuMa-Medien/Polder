package com.lumamedien.polder.ui.files

import com.lumamedien.polder.data.files.FileItem
import com.lumamedien.polder.data.files.FilePreview
import com.lumamedien.polder.data.files.FileViewKind
import com.lumamedien.polder.data.model.MediaKind
import com.lumamedien.polder.data.pano.PanoSource
import com.lumamedien.polder.data.pano.Projections
import com.lumamedien.polder.data.remote.ApiUrls
import com.lumamedien.polder.data.remote.dto.PlaybackDto
import com.lumamedien.polder.data.remote.dto.ProjectionParamsDto
import com.lumamedien.polder.ui.viewer.VideoPlaybackState
import com.lumamedien.polder.ui.viewer.isPlainVideo
import com.lumamedien.polder.ui.viewer.viewerRemoteUrls
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** Dateien als Seiten der Einzelansicht: Auswahl, Abbildung auf die Viewer-Seiten und Quellen. */
class FileViewerItemsTest {

    private fun file(id: String, name: String, mime: String?, preview: FilePreview?, isFolder: Boolean = false) = FileItem(
        id = id, parentId = "p", name = name, isFolder = isFolder, size = 2_000_000, mimeType = mime, versionId = "v-$id",
        modifiedAt = 1_700_000_000_000, updatedAt = null, role = "viewer", shared = true, trashedAt = null, purgeAt = null,
        childCount = null, path = null, sharedBy = null, preview = preview,
    )

    private fun preview(thumb: Boolean = true, large: Boolean = true, durationMs: Long? = null, projection: String? = null) =
        FilePreview(thumb, large, 1920, 960, durationMs, projection, ProjectionParamsDto(layout = "side_by_side", fovDeg = 190.0), "h264")

    @Test
    fun onlyFilesWithPreviewInListOrder() {
        val entries = FileViewerEntry.fromFiles(
            listOf(
                file("a", "Bericht.pdf", "application/pdf", null),
                file("b", "b.jpg", "image/jpeg", preview()),
                file("c", "c.mp4", "video/mp4", preview(durationMs = 5_000)),
                file("d", "d.cr3", "image/x-canon-cr3", preview(thumb = false, large = false)),
                file("e", "e.insv", "video/mp4", preview(durationMs = 9_000, projection = Projections.DUAL_FISHEYE)),
            ),
        )
        assertEquals(listOf("f:b", "f:c", "f:e"), entries.map { it.key })
        assertEquals(listOf(FileViewKind.IMAGE, FileViewKind.VIDEO, FileViewKind.PANO_VIDEO), entries.map { it.kind })
    }

    @Test
    fun galleryItemOfAFile() {
        val image = FileViewerEntry(file("b", "b.jpg", "image/jpeg", preview()), FileViewKind.IMAGE).toGalleryItem()
        assertEquals("f:b", image.key)
        assertEquals("b", image.cloudId)
        assertNull(image.contentUri)
        assertEquals(MediaKind.IMAGE, image.mediaType)
        assertFalse(image.isPano)
        assertFalse(image.isFavorite)

        val video = FileViewerEntry(file("c", "c.mp4", "video/mp4", preview(durationMs = 5_000)), FileViewKind.VIDEO).toGalleryItem()
        assertTrue(video.isPlainVideo)
        assertEquals(5_000L, video.durationMs)

        // 360°-Video: nicht als normales Video (eigene Seite mit Rundumsicht)
        val pano = FileViewerEntry(
            file("e", "e.insv", "video/mp4", preview(durationMs = 9_000, projection = Projections.DUAL_FISHEYE)),
            FileViewKind.PANO_VIDEO,
        ).toGalleryItem()
        assertTrue(pano.isPano)
        assertTrue(pano.isVideo)
        assertFalse(pano.isPlainVideo)

        // Projektion nur bei 360°-Ansicht: ein Pano ohne Rundumsicht bleibt ein normales Bild
        val flat = FileViewerEntry(file("g", "g.tif", "image/tiff", preview(large = false, projection = Projections.EQUIRECTANGULAR)), FileViewKind.IMAGE)
        assertNull(flat.toGalleryItem().projection)
    }

    @Test
    fun streamAndPanoSpecUseTheFileContent() {
        val entry = FileViewerEntry(file("e", "e.insv", "video/mp4", preview(durationMs = 9_000, projection = Projections.DUAL_FISHEYE)), FileViewKind.PANO_VIDEO)
        assertEquals("${ApiUrls.base}files/nodes/e/content?version=v-e", entry.streamUrl)
        val spec = entry.panoSpec()!!
        assertEquals("e", spec.cloudId)
        assertEquals(Projections.DUAL_FISHEYE, spec.projection)
        assertEquals("h264", spec.videoCodec)
        val sources = spec.candidates()
        assertEquals(1, sources.size)
        assertEquals(PanoSource.Kind.ORIGINAL, sources[0].kind)
        assertEquals("e", sources[0].mediaId)

        // Bild: keine Stream-URL
        assertNull(FileViewerEntry(file("b", "b.jpg", "image/jpeg", preview()), FileViewKind.IMAGE).streamUrl)
    }

    @Test
    fun panoVideoUsesThePlaybackVersions() {
        val params = ProjectionParamsDto(layout = Projections.LAYOUT_SIDE_BY_SIDE, fovDeg = 190.0)
        val lrv = PlaybackDto(source = "lrv", id = "lrv1", size = 700, videoCodec = "h264", width = 2880, height = 1440, projection = Projections.DUAL_FISHEYE, projectionParams = params)
        val gen = lrv.copy(source = "generated", id = "gen1", size = 900)
        val p = FilePreview(true, true, 5760, 2880, 9_000, Projections.DUAL_FISHEYE, ProjectionParamsDto(layout = Projections.LAYOUT_TWO_TRACKS), "hevc", listOf(gen, lrv))
        val entry = FileViewerEntry(file("e", "VID_1.insv", "video/mp4", p), FileViewKind.PANO_VIDEO)
        val sources = entry.panoSpec()!!.candidates()
        // getrennte Spuren: kein Original, LRV vor der erzeugten Version
        assertEquals(listOf(PanoSource.Kind.PROXY, PanoSource.Kind.GENERATED), sources.map { it.kind })
        assertEquals("${ApiUrls.base}files/nodes/e/playback/lrv1", entry.streamUrlFor(sources[0]))
        assertEquals("${ApiUrls.base}files/nodes/e/playback/gen1", entry.streamUrlFor(sources[1]))
        // Cache-Schlüssel mit Größe (neue LRV-Version unter derselben ID); Original über die URL mit Version
        assertEquals("fp:e:lrv1:700", FileViewerEntry.playbackCacheKey(sources[0]))
        val original = sources[0].copy(kind = PanoSource.Kind.ORIGINAL, playbackId = null)
        assertNull(FileViewerEntry.playbackCacheKey(original))
        assertEquals("${ApiUrls.base}files/nodes/e/content?version=v-e", entry.streamUrlFor(original))
        // Quelle einer anderen Datei → keine URL
        assertNull(entry.streamUrlFor(sources[0].copy(mediaId = "x")))
    }

    @Test
    fun panoImageSpecMatchesItsImageSource() {
        // .insp über die große Vorschau (Original zu groß wäre CONTENT; hier TIFF ohne direkte Dekodierung)
        val entry = FileViewerEntry(file("h", "h.tif", "image/tiff", preview(projection = Projections.DUAL_FISHEYE)), FileViewKind.PANO_IMAGE)
        val spec = entry.panoSpec()!!
        assertEquals(Projections.EQUIRECTANGULAR, spec.projection)
        assertNull(spec.params)
        val item = entry.toGalleryItem()
        val sources = FileViewerSources(listOf(entry))
        assertEquals("${ApiUrls.base}files/nodes/h/preview/large?version=v-h", sources.panoImage(item))
        assertEquals("${ApiUrls.base}files/nodes/h/preview/thumb?version=v-h", sources.thumb(item))
    }

    @Test
    fun sourcesForImagesAndMissingPreviews() {
        val ready = FileViewerEntry(file("b", "b.heic", "image/heic", preview()), FileViewKind.IMAGE)
        val noThumb = FileViewerEntry(file("j", "j.jpg", "image/jpeg", preview(thumb = false, large = false)), FileViewKind.IMAGE)
        val sources = FileViewerSources(listOf(ready, noThumb))
        assertEquals("${ApiUrls.base}files/nodes/b/preview/large?version=v-b", sources.full(ready.toGalleryItem()))
        assertNull(sources.thumb(noThumb.toGalleryItem()))
        // ohne große Vorschau: JPEG direkt aus dem Inhalt
        assertEquals("${ApiUrls.base}files/nodes/j/content?version=v-j", sources.full(noThumb.toGalleryItem()))
        // Ladeanzeige verfolgt genau diese URL
        assertEquals(listOf("${ApiUrls.base}files/nodes/j/content?version=v-j"), viewerRemoteUrls(sources.full(noThumb.toGalleryItem())))
        assertEquals(emptyList<String>(), viewerRemoteUrls(null))
    }

    @Test
    fun videoPlaybackStateFollowsThePage() {
        val video = VideoPlaybackState()
        video.start("f:c", positionMs = null, play = true)
        assertEquals("f:c", video.startedVideoKey)
        assertEquals(0L, video.playbackOf("f:c")?.positionMs)
        video.savePlayback("f:c", 4_000, false)
        video.onPageChanged("f:c")
        assertEquals("f:c", video.startedVideoKey)
        video.onPageChanged("f:b")
        assertNull(video.startedVideoKey)
        // Neustart am gemerkten Stand
        video.start("f:c", positionMs = null, play = true)
        assertEquals(4_000L, video.playbackOf("f:c")?.positionMs)
        assertTrue(video.playbackOf("f:c")!!.playing)
        assertFalse(video.muted)
        video.toggleMuted()
        assertTrue(video.muted)
    }
}
