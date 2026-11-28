package com.lumamedien.polder.data.pano

import com.lumamedien.polder.data.remote.dto.MediaDto
import com.lumamedien.polder.data.remote.dto.PlaybackDto
import com.lumamedien.polder.data.remote.dto.ProjectionParamsDto
import kotlinx.serialization.json.Json
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class PanoSourcesTest {

    private val proxy = PlaybackDto(
        source = "proxy", mediaId = "lrv", videoCodec = "h264", width = 1920, height = 960,
        projection = Projections.DUAL_FISHEYE, projectionParams = ProjectionParamsDto(layout = Projections.LAYOUT_SIDE_BY_SIDE, fovDeg = 190.0),
    )

    private fun spec(layout: String, playback: List<PlaybackDto> = listOf(proxy), local: String? = null) = PanoSpec(
        cloudId = "o", projection = Projections.DUAL_FISHEYE, params = ProjectionParamsDto(layout = layout, fovDeg = 190.0),
        videoCodec = "hevc", width = 7680, height = 3840, localUri = local, playback = playback,
        proxyLocalUris = mapOf("lrv" to "content://lrv"),
    )

    @Test
    fun originalFirstUnlessTwoTracks() {
        val side = spec(Projections.LAYOUT_SIDE_BY_SIDE).candidates()
        assertEquals(listOf(PanoSource.Kind.ORIGINAL, PanoSource.Kind.PROXY), side.map { it.kind })
        assertEquals("content://lrv", side[1].localUri)
        assertEquals("video/hevc", side[0].decoderMime)
        assertEquals("video/avc", side[1].decoderMime)
        val two = spec(Projections.LAYOUT_TWO_TRACKS).candidates()
        assertEquals(listOf(PanoSource.Kind.PROXY), two.map { it.kind })
        assertTrue(spec(Projections.LAYOUT_TWO_TRACKS, playback = emptyList()).candidates().isEmpty())
        // ungültige Proxy-Einträge werden übergangen
        val bad = spec(Projections.LAYOUT_SIDE_BY_SIDE, playback = listOf(proxy.copy(mediaId = null), proxy.copy(projection = "cubemap"))).candidates()
        assertEquals(1, bad.size)
        // lokale Kopie des Originals
        assertEquals("content://o", spec(Projections.LAYOUT_SIDE_BY_SIDE, local = "content://o").candidates()[0].localUri)
    }

    @Test
    fun pickPrefersSmoothThenSupported() {
        val c = spec(Projections.LAYOUT_SIDE_BY_SIDE).candidates()
        val hevcSlow = PanoSources.pick(c, 8192) { if (it.codec == "hevc") DecodeSupport.SUPPORTED else DecodeSupport.SMOOTH }
        assertEquals(PanoSource.Kind.PROXY, hevcSlow?.source?.kind)
        val onlyHevc = PanoSources.pick(c, 8192) { if (it.codec == "hevc") DecodeSupport.SUPPORTED else DecodeSupport.NONE }
        assertEquals(PanoSource.Kind.ORIGINAL, onlyHevc?.source?.kind)
        assertEquals(false, onlyHevc?.smooth)
        assertNull(PanoSources.pick(c, 8192) { DecodeSupport.NONE })
        // größer als die Grenze bzw. schon gescheitert → übersprungen
        assertEquals(PanoSource.Kind.PROXY, PanoSources.pick(c, 4096) { DecodeSupport.SMOOTH }?.source?.kind)
        assertEquals(PanoSource.Kind.PROXY, PanoSources.pick(c, 8192, exclude = setOf(c[0])) { DecodeSupport.SMOOTH }?.source?.kind)
        assertEquals("8K", PanoSources.kLabel(7680, 3840))
        assertEquals("6K", PanoSources.kLabel(5760, 2880))
        assertNull(PanoSources.kLabel(null, null))
        assertNull(PanoSources.decoderMime("prores"))
    }

    @Test
    fun panoJsonRoundTripAndApiParsing() {
        val json = Json { ignoreUnknownKeys = true; explicitNulls = false; coerceInputValues = true }
        val dto = json.decodeFromString(
            MediaDto.serializer(),
            """{"id":"o","sha256":"ab","mediaType":"video","projection":"dual_fisheye","projectionSource":"camera",
               "projectionParams":{"layout":"two_tracks","fovDeg":190,"yawDeg":0,"pitchDeg":0,"rollDeg":180,"camera":"Insta360 X5"},
               "videoCodec":"hevc","playback":[{"source":"proxy","mediaId":"lrv","mimeType":"video/mp4","size":123,
               "width":1920,"height":960,"videoCodec":"h264","projection":"dual_fisheye","projectionParams":{"layout":"side_by_side","fovDeg":190}},
               {"source":"künftig","mediaId":"x","projection":"dual_fisheye"}],"neuesFeld":1}""",
        )
        assertEquals(180.0, dto.projectionParams?.rollDeg ?: 0.0, 0.0)
        val stored = PanoJson.encode(dto)
        val info = PanoJson.decode(stored)!!
        assertEquals(Projections.LAYOUT_TWO_TRACKS, info.params?.layout)
        assertEquals(listOf("lrv"), info.playback.map { it.mediaId })
        assertNull(PanoJson.encode(dto.copy(projection = null)))
        assertNull(PanoJson.encode(dto.copy(projection = "cubemap")))
        assertNull(PanoJson.decode("{kaputt"))
        assertNull(PanoJson.decode(null))
        // ältere Server ohne 360°-Felder
        val old = json.decodeFromString(MediaDto.serializer(), """{"id":"a","sha256":"b"}""")
        assertNull(old.projection)
        assertTrue(old.playback.isEmpty())
    }

    private val generated = PlaybackDto(
        source = "generated", mediaId = "o", id = "gen1", size = 900, videoCodec = "h264", width = 2880, height = 1440,
        projection = Projections.DUAL_FISHEYE, projectionParams = ProjectionParamsDto(layout = Projections.LAYOUT_SIDE_BY_SIDE, fovDeg = 190.0),
    )

    @Test
    fun mediaGeneratedComesAfterTheCameraProxy() {
        // Server-Reihenfolge egal: Proxy (LRV) vor der vom PC erzeugten Version
        val two = spec(Projections.LAYOUT_TWO_TRACKS, playback = listOf(generated, proxy)).candidates()
        assertEquals(listOf(PanoSource.Kind.PROXY, PanoSource.Kind.GENERATED), two.map { it.kind })
        val gen = two[1]
        assertEquals("o", gen.mediaId)
        assertEquals("gen1", gen.playbackId)
        assertEquals(900L, gen.size)
        assertNull(gen.localUri)
        assertNull(two[0].playbackId)
        // nur die erzeugte Version: two_tracks wird abspielbar
        val onlyGen = spec(Projections.LAYOUT_TWO_TRACKS, playback = listOf(generated)).candidates()
        assertEquals(listOf(PanoSource.Kind.GENERATED), onlyGen.map { it.kind })
        assertEquals(PanoSource.Kind.GENERATED, PanoSources.pick(onlyGen, 8192) { DecodeSupport.SMOOTH }?.source?.kind)
        // ohne mediaId gilt das Original; ohne id bzw. mit getrennten Spuren unbrauchbar
        assertEquals("o", spec(Projections.LAYOUT_TWO_TRACKS, playback = listOf(generated.copy(mediaId = null))).candidates()[0].mediaId)
        assertTrue(spec(Projections.LAYOUT_TWO_TRACKS, playback = listOf(generated.copy(id = null))).candidates().isEmpty())
        val split = generated.copy(projectionParams = ProjectionParamsDto(layout = Projections.LAYOUT_TWO_TRACKS))
        assertTrue(spec(Projections.LAYOUT_TWO_TRACKS, playback = listOf(split)).candidates().isEmpty())
        // „lrv“ gibt es nur bei Dateien; in der Mediathek ohne id übergangen
        assertTrue(spec(Projections.LAYOUT_TWO_TRACKS, playback = listOf(generated.copy(source = "lrv", id = null))).candidates().isEmpty())
    }

    @Test
    fun filePlaybackLrvBeforeGenerated() {
        val lrv = generated.copy(source = "lrv", id = "lrvNode", mediaId = null, size = 400)
        val candidates = PanoSources.candidates(
            cloudId = "file1", localUri = null, projection = Projections.DUAL_FISHEYE,
            params = ProjectionParamsDto(layout = Projections.LAYOUT_SIDE_BY_SIDE), codec = "hevc", width = 5760, height = 2880,
            playback = listOf(generated.copy(mediaId = null), lrv),
        )
        assertEquals(listOf(PanoSource.Kind.ORIGINAL, PanoSource.Kind.PROXY, PanoSource.Kind.GENERATED), candidates.map { it.kind })
        // LRV und erzeugte Version laufen über die Original-Datei (…/playback/{playbackId})
        assertEquals(listOf("file1", "file1", "file1"), candidates.map { it.mediaId })
        assertEquals(listOf(null, "lrvNode", "gen1"), candidates.map { it.playbackId })
        // HEVC-Original nicht flüssig → LRV
        val pick = PanoSources.pick(candidates, 8192) { if (it.codec == "hevc") DecodeSupport.SUPPORTED else DecodeSupport.SMOOTH }
        assertEquals("lrvNode", pick?.source?.playbackId)
        // LRV scheitert → erzeugte Version
        val next = PanoSources.pick(candidates, 8192, exclude = setOf(candidates[0], candidates[1])) { DecodeSupport.SMOOTH }
        assertEquals("gen1", next?.source?.playbackId)
    }

    @Test
    fun validPlaybackEntries() {
        val lrv = generated.copy(source = "lrv", id = "l", mediaId = null)
        val file = PanoSources.validFilePlayback(
            listOf(lrv, generated, proxy, lrv.copy(id = null), lrv.copy(projection = "cubemap"), generated.copy(source = "künftig")),
        )
        assertEquals(listOf("lrv", "generated"), file.map { it.source })
        val media = PanoSources.validMediaPlayback(listOf(proxy, generated, lrv, proxy.copy(mediaId = null), generated.copy(id = "")))
        assertEquals(listOf("proxy", "generated"), media.map { it.source })
    }

    @Test
    fun panoJsonKeepsTheGeneratedVersion() {
        val json = Json { ignoreUnknownKeys = true; explicitNulls = false; coerceInputValues = true }
        val dto = json.decodeFromString(
            MediaDto.serializer(),
            """{"id":"o","sha256":"ab","mediaType":"video","projection":"dual_fisheye",
               "projectionParams":{"layout":"two_tracks","fovDeg":190},"videoCodec":"hevc",
               "playback":[{"source":"generated","mediaId":"o","id":"gen1","mimeType":"video/mp4","size":900,
               "width":2880,"height":1440,"videoCodec":"h264","projection":"dual_fisheye",
               "projectionParams":{"layout":"side_by_side","fovDeg":190}}]}""",
        )
        val info = PanoJson.decode(PanoJson.encode(dto))!!
        assertEquals(listOf("gen1"), info.playback.map { it.id })
        assertEquals(listOf("generated"), info.playback.map { it.source })
    }
}
