package com.lumamedien.polder.data.files

import com.lumamedien.polder.data.pano.Projections
import com.lumamedien.polder.data.remote.ApiUrls
import com.lumamedien.polder.data.remote.dto.FileNodeDto
import com.lumamedien.polder.data.remote.dto.ProjectionParamsDto
import kotlinx.serialization.json.Json
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** `FileNode.preview` (docs/API.md „Vorschauen für Dateien“): Abbildung, Kennzeichen, Ansichtsart und Bildquelle. */
class FilePreviewsTest {

    private val json = Json {
        ignoreUnknownKeys = true
        explicitNulls = false
        coerceInputValues = true
        isLenient = true
    }

    private fun parse(body: String): FileItem = json.decodeFromString(FileNodeDto.serializer(), body).toItem()

    private fun file(
        name: String,
        mime: String?,
        preview: FilePreview?,
        size: Long = 1_000_000,
        id: String = "n1",
        versionId: String? = "v1",
    ) = FileItem(
        id = id, parentId = "p", name = name, isFolder = false, size = size, mimeType = mime, versionId = versionId,
        modifiedAt = null, updatedAt = null, role = "owner", shared = false, trashedAt = null, purgeAt = null,
        childCount = null, path = null, sharedBy = null, preview = preview,
    )

    private fun preview(
        thumb: Boolean = true,
        large: Boolean = true,
        durationMs: Long? = null,
        projection: String? = null,
        params: ProjectionParamsDto? = null,
    ) = FilePreview(thumb, large, 4000, 3000, durationMs, projection, params, null)

    // ---- DTO ----

    @Test
    fun previewIsParsedLikeTheContract() {
        val item = parse(
            """
            {"id":"n1","kind":"file","name":"VID_1.insv","size":5,"mimeType":"video/mp4","versionId":"v9",
             "preview":{"thumb":true,"large":false,"width":5760,"height":2880,"durationMs":61000,
                        "projection":"dual_fisheye","projectionParams":{"layout":"side_by_side","fovDeg":190.0,"yawDeg":1.5},
                        "videoCodec":"hevc","neu":1}}
            """.trimIndent(),
        )
        val p = item.preview!!
        assertTrue(p.thumb)
        assertFalse(p.large)
        assertEquals(5760, p.width)
        assertEquals(2880, p.height)
        assertEquals(61_000L, p.durationMs)
        assertEquals(Projections.DUAL_FISHEYE, p.projection)
        assertEquals("side_by_side", p.projectionParams?.layout)
        assertEquals(1.5, p.projectionParams!!.yawDeg, 0.0)
        assertEquals("hevc", p.videoCodec)
    }

    @Test
    fun playbackVersionsAreParsedLikeTheContract() {
        val item = parse(
            """
            {"id":"n1","kind":"file","name":"VID_20260101_101010_00_001.insv","size":5,"mimeType":"video/mp4","versionId":"v9",
             "preview":{"thumb":true,"large":true,"width":5760,"height":2880,"durationMs":61000,"projection":"dual_fisheye",
                        "projectionParams":{"layout":"two_tracks","fovDeg":190.0},"videoCodec":"hevc",
                        "playback":[
                          {"source":"lrv","id":"lrv1","mimeType":"video/mp4","size":52428800,"width":2880,"height":1440,
                           "videoCodec":"h264","projection":"dual_fisheye","projectionParams":{"layout":"side_by_side","fovDeg":190.0}},
                          {"source":"generated","id":"gen1","mimeType":"video/mp4","size":99,"width":2880,"height":1440,
                           "projection":"dual_fisheye","projectionParams":{"layout":"side_by_side"}},
                          {"source":"generated","mimeType":"video/mp4","projection":"dual_fisheye"},
                          {"source":"künftig","id":"x","projection":"dual_fisheye"}
                        ]}}
            """.trimIndent(),
        )
        val playback = item.preview!!.playback
        assertEquals(listOf("lrv1", "gen1"), playback.map { it.id })
        assertEquals(52_428_800L, playback[0].size)
        assertEquals("h264", playback[0].videoCodec)
        // Workspaces liefern kein videoCodec
        assertNull(playback[1].videoCodec)
        assertEquals("side_by_side", playback[1].projectionParams?.layout)
        // ältere Server ohne playback bzw. Datei ohne Projektion → leer
        assertTrue(parse("""{"id":"n1","kind":"file","name":"a.insv","preview":{"projection":"dual_fisheye"}}""").preview!!.playback.isEmpty())
        assertTrue(
            parse("""{"id":"n1","kind":"file","name":"a.mp4","preview":{"playback":[{"source":"lrv","id":"l","projection":"dual_fisheye"}]}}""")
                .preview!!.playback.isEmpty(),
        )
    }

    @Test
    fun missingOrNullPreviewMeansNone() {
        assertNull(parse("""{"id":"n1","kind":"file","name":"a.pdf"}""").preview)
        assertNull(parse("""{"id":"n1","kind":"file","name":"a.pdf","preview":null}""").preview)
        // Ordner haben nie eine Vorschau
        assertNull(parse("""{"id":"f1","kind":"folder","name":"A","preview":{"thumb":true}}""").preview)
    }

    @Test
    fun unknownProjectionFallsBackToNormalDisplay() {
        val p = parse(
            """{"id":"n1","kind":"file","name":"a.jpg","preview":{"thumb":true,"large":true,"projection":"cubemap","projectionParams":{"fovDeg":90}}}""",
        ).preview!!
        assertNull(p.projection)
        assertNull(p.projectionParams)
    }

    @Test
    fun pendingPreviewHasDefaults() {
        val p = parse("""{"id":"n1","kind":"file","name":"a.cr3","preview":{}}""").preview!!
        assertFalse(p.thumb)
        assertFalse(p.large)
        assertNull(p.width)
        assertNull(p.durationMs)
    }

    // ---- Kennzeichen ----

    @Test
    fun badgesForVideoPanoAndRaw() {
        val video = FilePreviewRules.badges(file("clip.mp4", "video/mp4", preview(durationMs = 83_000)))
        assertTrue(video.thumb)
        assertTrue(video.video)
        assertEquals(83_000L, video.durationMs)
        assertFalse(video.pano)

        val pano = FilePreviewRules.badges(file("IMG.insp", "image/jpeg", preview(projection = Projections.DUAL_FISHEYE)))
        assertTrue(pano.pano)
        assertFalse(pano.video)
        assertNull(pano.durationMs)

        val raw = FilePreviewRules.badges(file("DSC1.ARW", "application/octet-stream", preview(thumb = false, large = false)))
        assertTrue(raw.raw)
        assertFalse(raw.thumb)

        assertEquals(FileBadges.NONE, FilePreviewRules.badges(file("a.pdf", "application/pdf", null)))
    }

    @Test
    fun insvWithoutDurationIsStillVideo() {
        assertTrue(FilePreviewRules.isVideo(file("VID.insv", "application/octet-stream", preview())))
        assertTrue(FilePreviewRules.isVideo(file("a.mov", "video/quicktime", preview())))
        assertFalse(FilePreviewRules.isVideo(file("a.jpg", "image/jpeg", preview())))
    }

    // ---- Ansichtsart ----

    @Test
    fun viewKindDecision() {
        assertEquals(FileViewKind.IMAGE, FilePreviewRules.viewKind(file("a.jpg", "image/jpeg", preview())))
        assertEquals(FileViewKind.VIDEO, FilePreviewRules.viewKind(file("a.mp4", "video/mp4", preview(durationMs = 1))))
        assertEquals(
            FileViewKind.PANO_VIDEO,
            FilePreviewRules.viewKind(file("a.insv", "video/mp4", preview(durationMs = 1, projection = Projections.DUAL_FISHEYE))),
        )
        assertEquals(
            FileViewKind.PANO_IMAGE,
            FilePreviewRules.viewKind(file("pano.jpg", "image/jpeg", preview(projection = Projections.EQUIRECTANGULAR))),
        )
        // ohne Vorschau: weiter mit einer anderen App
        assertNull(FilePreviewRules.viewKind(file("a.pdf", "application/pdf", null)))
        assertNull(FilePreviewRules.viewKind(file("a.jpg", "image/jpeg", null)))
    }

    @Test
    fun pendingPreviewDependsOnDirectDecoding() {
        val pending = preview(thumb = false, large = false)
        // JPEG lässt sich direkt laden, RAW/HEIC nicht → solange nichts da ist, eine andere App
        assertEquals(FileViewKind.IMAGE, FilePreviewRules.viewKind(file("a.jpg", "image/jpeg", pending)))
        assertNull(FilePreviewRules.viewKind(file("a.cr3", "image/x-canon-cr3", pending)))
        assertNull(FilePreviewRules.viewKind(file("a.heic", "image/heic", pending)))
        // Videos spielen immer über den Inhalt
        assertEquals(FileViewKind.VIDEO, FilePreviewRules.viewKind(file("a.mp4", "video/mp4", pending)))
        // Zu große Bilder werden nicht direkt geladen
        assertNull(FilePreviewRules.viewKind(file("a.png", "image/png", pending, size = FilePreviewRules.MAX_DIRECT_IMAGE_BYTES + 1)))
    }

    @Test
    fun imageSourcePrefersLargePreview() {
        assertEquals(FileImageSource.LARGE, FilePreviewRules.imageSource(file("a.heic", "image/heic", preview())))
        assertEquals(FileImageSource.LARGE, FilePreviewRules.imageSource(file("a.jpg", "image/jpeg", preview())))
        assertEquals(FileImageSource.CONTENT, FilePreviewRules.imageSource(file("a.jpg", "image/jpeg", preview(large = false))))
        assertEquals(FileImageSource.THUMB, FilePreviewRules.imageSource(file("a.nef", "image/x-nikon-nef", preview(large = false))))
        assertNull(FilePreviewRules.imageSource(file("a.nef", "image/x-nikon-nef", preview(thumb = false, large = false))))
    }

    @Test
    fun panoImageUsesOriginalOrConvertedLargePreview() {
        val params = ProjectionParamsDto(layout = "side_by_side", fovDeg = 190.0)
        // .insp (JPEG): Original in voller Auflösung mit Dual-Fisheye-Parametern
        val original = FilePreviewRules.panoImage(file("IMG.insp", "image/jpeg", preview(projection = Projections.DUAL_FISHEYE, params = params)))!!
        assertEquals(FileImageSource.CONTENT, original.source)
        assertEquals(Projections.DUAL_FISHEYE, original.projection)
        assertEquals(params, original.params)
        // zu groß für das Original → große Vorschau, bereits equirektangular umgerechnet
        val big = FilePreviewRules.panoImage(
            file("IMG.insp", "image/jpeg", preview(projection = Projections.DUAL_FISHEYE, params = params), size = FilePreviewRules.MAX_DIRECT_PANO_BYTES + 1),
        )!!
        assertEquals(FileImageSource.LARGE, big.source)
        assertEquals(Projections.EQUIRECTANGULAR, big.projection)
        assertNull(big.params)
        // equirektangular (z. B. TIFF) über die große Vorschau behält die Parameter
        val stereo = ProjectionParamsDto(stereo = "top_bottom")
        val tiff = FilePreviewRules.panoImage(file("pano.tif", "image/tiff", preview(projection = Projections.EQUIRECTANGULAR, params = stereo)))!!
        assertEquals(FileImageSource.LARGE, tiff.source)
        assertEquals(stereo, tiff.params)
        // weder Original noch große Vorschau: keine Rundumsicht, normale Ansicht über die kleine Vorschau
        val none = file("pano.tif", "image/tiff", preview(large = false, projection = Projections.EQUIRECTANGULAR))
        assertNull(FilePreviewRules.panoImage(none))
        assertEquals(FileViewKind.IMAGE, FilePreviewRules.viewKind(none))
    }

    // ---- URLs ----

    @Test
    fun urlsCarryTheVersion() {
        val item = file("a.jpg", "image/jpeg", preview(), id = "abc", versionId = "v 1")
        assertEquals("${ApiUrls.base}files/nodes/abc/preview/thumb?version=v+1", FilePreviewRules.thumbUrl(item))
        assertEquals("${ApiUrls.base}files/nodes/abc/preview/large?version=v+1", FilePreviewRules.imageUrl(item, FileImageSource.LARGE))
        assertEquals("${ApiUrls.base}files/nodes/abc/content?version=v+1", FilePreviewRules.imageUrl(item, FileImageSource.CONTENT))
        assertNull(FilePreviewRules.imageUrl(item, FileImageSource.THUMB))
        assertEquals("${ApiUrls.base}files/nodes/abc/content", ApiUrls.fileContent("abc", null))
        // ohne fertige kleine Vorschau keine Anfrage (404)
        assertNull(FilePreviewRules.thumbUrl(file("a.jpg", "image/jpeg", preview(thumb = false))))
    }
}
