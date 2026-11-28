package com.lumamedien.polder.data.transfer

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class TransferStatsTest {

    @Test
    fun speedNeedsTwoPoints() {
        val meter = SpeedMeter()
        assertEquals(0L, meter.bytesPerSecond(0))
        meter.add(0, 0)
        assertEquals(0L, meter.bytesPerSecond(0))
    }

    @Test
    fun speedIsGainOverTime() {
        val meter = SpeedMeter()
        meter.add(0, 0)
        meter.add(1_000, 1_000_000)
        assertEquals(1_000_000L, meter.bytesPerSecond(1_000))
        meter.add(2_000, 3_000_000)
        // 3 MB in 2 s
        assertEquals(1_500_000L, meter.bytesPerSecond(2_000))
    }

    @Test
    fun oldSamplesLeaveTheWindow() {
        val meter = SpeedMeter(windowMs = 3_000)
        meter.add(0, 0)
        meter.add(1_000, 10_000_000) // schnell
        meter.add(10_000, 10_100_000) // danach langsam
        meter.add(11_000, 10_200_000)
        // Fenster 3 s: nur noch die letzten Punkte zählen (100 KB/s), nicht der schnelle Anfang
        val rate = meter.bytesPerSecond(11_000)
        assertTrue("Rate=$rate", rate in 90_000L..110_000L)
    }

    @Test
    fun stalledTransferShowsZero() {
        val meter = SpeedMeter(windowMs = 3_000)
        meter.add(0, 0)
        meter.add(1_000, 1_000_000)
        assertEquals(0L, meter.bytesPerSecond(10_000))
    }

    @Test
    fun counterResetStartsANewMeasurement() {
        val meter = SpeedMeter()
        meter.add(0, 0)
        meter.add(1_000, 5_000_000)
        meter.add(1_500, 0) // neuer Download
        meter.add(2_500, 1_000_000)
        assertEquals(1_000_000L, meter.bytesPerSecond(2_500))
    }

    @Test
    fun snapshotFractionAndPercent() {
        assertNull(TransferSnapshot(done = 10, total = 0).fraction)
        assertNull(TransferSnapshot(done = 10, total = 0).percent)
        assertEquals(0.25f, TransferSnapshot(done = 25, total = 100).fraction!!, 0.0001f)
        assertEquals(25, TransferSnapshot(done = 25, total = 100).percent)
        assertEquals(99, TransferSnapshot(done = 999, total = 1000).percent)
        // Mehr geladen als erwartet (Neuversuch): bei 100 % gedeckelt
        assertEquals(100, TransferSnapshot(done = 150, total = 100).percent)
    }

    @Test
    fun contentRangeTotal() {
        assertEquals(12345L, ContentRange.total("bytes 0-99/12345"))
        assertEquals(12345L, ContentRange.total("bytes 100-199/12345"))
        assertNull(ContentRange.total("bytes 0-99/*"))
        assertNull(ContentRange.total("bytes */0"))
        assertNull(ContentRange.total(null))
        assertNull(ContentRange.total("kaputt"))
    }

    @Test
    fun onlyOriginalAndLargePreviewOfTheApiHostAreTracked() {
        val api = "polder.example"
        assertTrue(TrackedUrls.isTracked(api, api, "/api/v1/media/abc/original"))
        assertTrue(TrackedUrls.isTracked(api, api, "/media/abc/previews/large"))
        assertFalse(TrackedUrls.isTracked(api, api, "/media/abc/previews/thumb"))
        assertFalse(TrackedUrls.isTracked(api, api, "/media"))
        assertFalse(TrackedUrls.isTracked("fremd.example", api, "/media/abc/original"))
        assertFalse(TrackedUrls.isTracked(api, null, "/media/abc/original"))
    }

    @Test
    fun fileContentAndLargePreviewAreTracked() {
        val api = "polder.example"
        assertTrue(TrackedUrls.isTracked(api, api, "/api/v1/files/nodes/abc/content"))
        assertTrue(TrackedUrls.isTracked(api, api, "/api/v1/files/nodes/abc/preview/large"))
        assertFalse(TrackedUrls.isTracked(api, api, "/api/v1/files/nodes/abc/preview/thumb"))
        assertFalse(TrackedUrls.isTracked(api, api, "/api/v1/files/nodes/abc/zip"))
        assertFalse(TrackedUrls.isTracked("fremd.example", api, "/api/v1/files/nodes/abc/content"))
    }

    @Test
    fun initialBufferFraction() {
        assertEquals(0f, InitialBuffer.fraction(0, 2_500), 0.0001f)
        assertEquals(0.5f, InitialBuffer.fraction(1_250, 2_500), 0.0001f)
        assertEquals(1f, InitialBuffer.fraction(5_000, 2_500), 0.0001f)
        assertEquals(0f, InitialBuffer.fraction(-100, 2_500), 0.0001f)
    }

    @Test
    fun initialBufferOfAVeryShortClipCountsTheRemainder() {
        // Nur 1 s Video übrig: 1 s Puffer genügen
        assertEquals(1f, InitialBuffer.fraction(1_000, 2_500, remainingMs = 1_000), 0.0001f)
        assertEquals(0.5f, InitialBuffer.fraction(500, 2_500, remainingMs = 1_000), 0.0001f)
        // Genug Video übrig: Zielwert gilt
        assertEquals(0.4f, InitialBuffer.fraction(1_000, 2_500, remainingMs = 60_000), 0.0001f)
    }
}
