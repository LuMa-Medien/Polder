package com.lumamedien.polder.ui.viewer

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.time.LocalDateTime
import java.util.Locale

class VideoLogicTest {

    @Test
    fun doubleTapLeftHalfSeeksBackRightHalfForward() {
        assertEquals(DoubleTapAction.SEEK_BACK, VideoLogic.doubleTapAction(100f, 1000f, zoomed = false))
        assertEquals(DoubleTapAction.SEEK_BACK, VideoLogic.doubleTapAction(499f, 1000f, zoomed = false))
        assertEquals(DoubleTapAction.SEEK_FORWARD, VideoLogic.doubleTapAction(500f, 1000f, zoomed = false))
        assertEquals(DoubleTapAction.SEEK_FORWARD, VideoLogic.doubleTapAction(990f, 1000f, zoomed = false))
    }

    @Test
    fun doubleTapIsMirroredForRtl() {
        assertEquals(DoubleTapAction.SEEK_FORWARD, VideoLogic.doubleTapAction(100f, 1000f, zoomed = false, rtl = true))
        assertEquals(DoubleTapAction.SEEK_BACK, VideoLogic.doubleTapAction(900f, 1000f, zoomed = false, rtl = true))
    }

    @Test
    fun doubleTapWhileZoomedOnlyResetsZoom() {
        assertEquals(DoubleTapAction.RESET_ZOOM, VideoLogic.doubleTapAction(100f, 1000f, zoomed = true))
        assertEquals(DoubleTapAction.RESET_ZOOM, VideoLogic.doubleTapAction(900f, 1000f, zoomed = true))
    }

    @Test
    fun seekTargetStaysWithinDuration() {
        assertEquals(15_000L, VideoLogic.seekTarget(5_000L, 10_000L, 60_000L))
        assertEquals(0L, VideoLogic.seekTarget(4_000L, -10_000L, 60_000L))
        assertEquals(60_000L, VideoLogic.seekTarget(55_000L, 10_000L, 60_000L))
        // Dauer unbekannt: nur nicht negativ
        assertEquals(25_000L, VideoLogic.seekTarget(15_000L, 10_000L, 0L))
    }

    @Test
    fun formatTimeLikeSamsung() {
        assertEquals("00:00", VideoLogic.formatTime(0L, 107_000L))
        assertEquals("00:15", VideoLogic.formatTime(15_400L, 107_000L))
        assertEquals("01:47", VideoLogic.formatTime(107_000L, 107_000L))
        assertEquals("12:05", VideoLogic.formatTime(725_000L, 900_000L))
        assertEquals("00:00", VideoLogic.formatTime(-500L, 1_000L))
    }

    @Test
    fun formatTimeWithHoursFollowsTotal() {
        assertEquals("0:00:15", VideoLogic.formatTime(15_000L, 3_700_000L))
        assertEquals("1:01:40", VideoLogic.formatTime(3_700_000L, 3_700_000L))
    }

    @Test
    fun zoomLabelUsesLocaleDecimalSeparator() {
        assertEquals("2,0x", VideoLogic.zoomLabel(1.98f, Locale.GERMANY))
        assertEquals("4,5x", VideoLogic.zoomLabel(4.5f, Locale.GERMANY))
        assertEquals("1.0x", VideoLogic.zoomLabel(1f, Locale.US))
    }

    @Test
    fun scrubTargetMapsWidthToDuration() {
        // halbe Breite nach rechts = halbe Dauer vor
        assertEquals(40_000L, VideoLogic.scrubTarget(10_000L, 500f, 1000f, 60_000L))
        assertEquals(0L, VideoLogic.scrubTarget(10_000L, -800f, 1000f, 60_000L))
        assertEquals(60_000L, VideoLogic.scrubTarget(50_000L, 900f, 1000f, 60_000L))
        // ohne Dauer bleibt die Position
        assertEquals(10_000L, VideoLogic.scrubTarget(10_000L, 300f, 1000f, 0L))
    }

    @Test
    fun positionAndFractionAreInverse() {
        assertEquals(30_000L, VideoLogic.positionAt(0.5f, 60_000L))
        assertEquals(60_000L, VideoLogic.positionAt(1.5f, 60_000L))
        assertEquals(0.25f, VideoLogic.fractionOf(15_000L, 60_000L), 0.0001f)
        assertEquals(0f, VideoLogic.fractionOf(15_000L, 0L), 0f)
    }

    @Test
    fun stripWidthGrowsWithDurationWithinBounds() {
        assertEquals(VideoLogic.STRIP_MIN_DP, VideoLogic.stripWidthDp(null), 0f)
        assertEquals(VideoLogic.STRIP_MIN_DP, VideoLogic.stripWidthDp(5_000L), 0f)
        assertEquals(360f, VideoLogic.stripWidthDp(60_000L), 0.01f)
        assertEquals(VideoLogic.STRIP_MAX_DP, VideoLogic.stripWidthDp(3_600_000L), 0f)
    }

    @Test
    fun frameCountIsBounded() {
        assertEquals(6, VideoLogic.frameCount(200f, 36f))
        assertEquals(VideoLogic.MAX_FRAMES, VideoLogic.frameCount(480f, 10f))
        assertEquals(4, VideoLogic.frameCount(50f, 48f))
    }

    @Test
    fun frameTimesAreSectionCenters() {
        assertEquals(listOf(1_250_000L, 3_750_000L, 6_250_000L, 8_750_000L), VideoLogic.frameTimesUs(10_000L, 4))
        assertTrue(VideoLogic.frameTimesUs(0L, 4).isEmpty())
    }

    @Test
    fun stillFileName() {
        assertEquals("Polder_Still_20261024_053807.jpg", VideoLogic.stillFileName(LocalDateTime.of(2026, 10, 24, 5, 38, 7)))
    }

    @Test
    fun stripHitFindsItemUnderCenter() {
        // Mitte bei 0 (Innenabstand = halbe Breite): Elemente links negativ, rechts positiv
        val slots = listOf(StripSlot(3, -64, 30), StripSlot(4, -32, 30), StripSlot(5, 0, 30), StripSlot(6, 32, 30))
        assertEquals(StripHit(5, 0f), StripMath.hit(0f, slots))
        assertEquals(4, StripMath.hit(-10f, slots)?.index)
        // Lücke (spacing) zwischen 4 und 5 → nächstes Element
        assertEquals(4, StripMath.hit(-1.5f, slots)?.index)
        assertNull(StripMath.hit(0f, emptyList()))
    }

    @Test
    fun stripHitFractionInsideExpandedVideo() {
        // aufgeklapptes Video 5: 312 px breit, je 6 px Rand → Bildfläche 300 px
        val slots = listOf(StripSlot(4, -200, 30), StripSlot(5, -168, 312), StripSlot(6, 146, 30))
        val hit = StripMath.hit(0f, slots) { if (it == 5) 6f else 0f }!!
        assertEquals(5, hit.index)
        assertEquals((168f - 6f) / 300f, hit.fraction, 0.0001f)
        // Rand vor dem ersten Bild = Anfang
        assertEquals(0f, StripMath.hit(-165f, slots) { if (it == 5) 6f else 0f }!!.fraction, 0f)
    }

    @Test
    fun stripOffsetIsInverseOfHit() {
        val offset = StripMath.offsetFor(0.54f, 312f, 6f)
        assertEquals(6 + 162, offset)
        // Element so gescrollt, dass es bei -offset beginnt → Mitte (0) trifft wieder den Anteil
        val hit = StripMath.hit(0f, listOf(StripSlot(5, -offset, 312))) { 6f }!!
        assertEquals(0.54f, hit.fraction, 0.005f)
    }
}
