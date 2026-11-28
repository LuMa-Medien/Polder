package com.lumamedien.polder.data.media

import com.lumamedien.polder.data.model.GalleryFilter
import com.lumamedien.polder.data.model.ItemState
import com.lumamedien.polder.data.remote.dto.MediaDto
import com.lumamedien.polder.data.remote.dto.MediaLinkDto
import com.lumamedien.polder.data.remote.dto.MediaSourceDto
import com.lumamedien.polder.data.remote.dto.PlaybackDto
import com.lumamedien.polder.data.remote.dto.ProjectionParamsDto
import com.lumamedien.polder.data.pano.PanoJson
import com.lumamedien.polder.data.rules.DefaultSourceRules
import com.lumamedien.polder.data.rules.SourceRuleEngine
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.time.LocalDate
import java.time.ZoneId

class MediaMapperTest {

    private val engine = SourceRuleEngine(DefaultSourceRules.RULES)
    private val zone = ZoneId.of("Europe/Berlin")

    private fun dto(
        links: List<MediaLinkDto> = emptyList(),
        archivedAt: String? = null,
        trashedAt: String? = null,
        takenAt: String? = "2024-05-31T23:30:00Z",
        offset: Int? = 120,
        sources: List<MediaSourceDto> = listOf(MediaSourceDto(origin = "device", relativePath = "DCIM/Camera/", bucketDisplayName = "Camera", isPrimary = true)),
    ) = MediaDto(
        id = "m1", sha256 = "ABC", takenAt = takenAt, takenAtOffsetMin = offset, archivedAt = archivedAt, trashedAt = trashedAt,
        links = links, sources = sources, albumIds = listOf("a1", "a1"), personIds = listOf("p1"), createdAt = "2024-06-01T00:00:00Z",
    )

    private fun map(d: MediaDto) = MediaMapper.toBundle(d, engine, { null }, null, zone)

    @Test
    fun derivedColumns() {
        val b = map(dto())
        val m = b.media
        assertEquals("abc", m.sha256)
        assertEquals("camera", m.categoryKey)
        assertEquals("Kamera", m.categoryLabel)
        // Ortszeit 01:30 am 1. Juni (Offset +120)
        assertEquals(LocalDate.of(2024, 6, 1).toEpochDay(), m.localDateEpochDay)
        assertEquals("2024-06", m.packPeriod)
        assertFalse(m.hiddenInTimeline)
        assertEquals(listOf("a1"), b.albumIds)
        assertEquals("m1#0", b.sources[0].id)
    }

    @Test
    fun takenAtFallsBackToCreatedAt() {
        val m = map(dto(takenAt = null, offset = null)).media
        assertEquals(java.time.Instant.parse("2024-06-01T00:00:00Z").toEpochMilli(), m.takenAt)
    }

    @Test
    fun editedOriginalHidden() {
        val original = map(dto(links = listOf(MediaLinkDto("edited_from", "e1", "in")))).media
        assertTrue(original.hiddenInTimeline)
        assertTrue(original.linkHidden)
        val edited = map(dto(links = listOf(MediaLinkDto("edited_from", "o1", "out")))).media
        assertFalse(edited.hiddenInTimeline)
        assertEquals("o1", edited.editedOriginalId)
    }

    @Test
    fun motionPartHidden() {
        assertTrue(map(dto(links = listOf(MediaLinkDto("motion_part", "photo", "out")))).media.hiddenInTimeline)
        assertFalse(map(dto(links = listOf(MediaLinkDto("motion_part", "video", "in")))).media.hiddenInTimeline)
    }

    @Test
    fun rawPairShowsJpeg() {
        val raw = map(dto(links = listOf(MediaLinkDto("raw_pair", "jpeg", "out")))).media
        assertTrue(raw.hiddenInTimeline)
        assertEquals("jpeg", raw.rawPairJpegId)
        val jpeg = map(dto(links = listOf(MediaLinkDto("raw_pair", "raw", "in")))).media
        assertFalse(jpeg.hiddenInTimeline)
        assertEquals("raw", jpeg.rawPairId)
    }

    @Test
    fun proxyVideoHiddenAndPanoColumns() {
        // LRV (proxy_of → Original) erscheint nicht in der Zeitleiste
        val lrv = map(dto(links = listOf(MediaLinkDto("proxy_of", "insv", "out")))).media
        assertTrue(lrv.hiddenInTimeline)
        val insv = map(
            dto(links = listOf(MediaLinkDto("proxy_of", "lrv", "in"))).copy(
                projection = "dual_fisheye",
                projectionParams = ProjectionParamsDto(layout = "two_tracks", fovDeg = 190.0),
                videoCodec = "hevc",
                playback = listOf(PlaybackDto(source = "proxy", mediaId = "lrv", projection = "dual_fisheye")),
            ),
        ).media
        assertFalse(insv.hiddenInTimeline)
        assertEquals("dual_fisheye", insv.projection)
        assertEquals("hevc", insv.videoCodec)
        assertEquals("two_tracks", PanoJson.decode(insv.panoJson)?.params?.layout)
        // unbekannte Projektion (neuere Server) → normale Darstellung
        val unknown = map(dto().copy(projection = "cubemap")).media
        assertNull(unknown.projection)
        assertNull(unknown.panoJson)
    }

    @Test
    fun archivedAndTrashedHidden() {
        assertTrue(map(dto(archivedAt = "2024-06-02T00:00:00Z")).media.hiddenInTimeline)
        val t = map(dto(trashedAt = "2024-06-02T00:00:00Z")).media
        assertTrue(t.hiddenInTimeline)
        assertFalse(t.linkHidden)
    }

    @Test
    fun withFlagsRecomputesVisibility() {
        val m = map(dto()).media
        val trashed = MediaMapper.withFlags(m, trashedAt = 1L)
        assertTrue(trashed.hiddenInTimeline)
        assertFalse(MediaMapper.withFlags(trashed, trashedAt = null).hiddenInTimeline)
        assertNull(MediaMapper.withFlags(m, description = null).description)
    }

    @Test
    fun itemStateDerivation() {
        assertEquals(ItemState.BACKED_UP, ItemState.derive("c", "verified", null, true))
        assertEquals(ItemState.CLOUD_ONLY, ItemState.derive("c", "verified", null, false))
        assertEquals(ItemState.PENDING_SERVER, ItemState.derive("c", "stored", null, true))
        assertEquals(ItemState.UPLOADING, ItemState.derive(null, null, "UPLOADING", true))
        assertEquals(ItemState.LOCAL_ONLY, ItemState.derive(null, null, "FAILED", true))
    }

    @Test
    fun filterEncoding() {
        val filters = listOf(
            GalleryFilter.Timeline, GalleryFilter.Favorites, GalleryFilter.Videos, GalleryFilter.Archive, GalleryFilter.Trash,
            GalleryFilter.Category("other", "Mein: Ordner"), GalleryFilter.Album("a-1"), GalleryFilter.Person("p-1"),
            GalleryFilter.Single("c:abc"),
        )
        for (f in filters) assertEquals(f, GalleryFilter.decode(f.encode()))
        assertEquals(GalleryFilter.Timeline, GalleryFilter.decode("unbekannt"))
    }
}
