package com.lumamedien.polder.data.backup

import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

class BackupProgressTest {

    @Test
    fun bytesWerdenGedrosseltVeroeffentlicht() {
        var now = 1_000L
        val tracker = BackupProgressTracker { now }
        tracker.start(total = 3, videosDeferred = false)
        tracker.current("a.jpg", 1_000_000)
        // viele kleine Blöcke innerhalb von 250 ms → noch nichts veröffentlicht
        repeat(10) { tracker.bytes(8_192) }
        assertEquals(0L, tracker.state.value.currentBytes)
        now += BackupProgressTracker.PUBLISH_MS
        tracker.bytes(8_192)
        assertEquals(11 * 8_192L, tracker.state.value.currentBytes)
        assertTrue(tracker.state.value.bytesPerSecond > 0)
    }

    @Test
    fun dateiwechselSetztZaehlerZurueck() {
        var now = 0L
        val tracker = BackupProgressTracker { now }
        tracker.start(total = 2, videosDeferred = false)
        tracker.current("a.jpg", 100)
        now += 1_000
        tracker.bytes(100)
        tracker.fileDone()
        tracker.current("b.jpg", 200)
        assertEquals("b.jpg", tracker.state.value.currentName)
        assertEquals(0L, tracker.state.value.currentBytes)
        assertEquals(0L, tracker.state.value.bytesPerSecond)
        assertEquals(1, tracker.state.value.remaining)
    }

    @Test
    fun ausstehendeBytesKommenBeimAbschlussAn() {
        var now = 0L
        val tracker = BackupProgressTracker { now }
        tracker.start(total = 1, videosDeferred = false)
        tracker.current("a.jpg", 100)
        tracker.bytes(40)
        tracker.fileDone()
        assertEquals(40L, tracker.state.value.currentBytes)
    }

    @Test
    fun rateWirdGeglaettet() {
        val rate = TransferRate(alpha = 0.5)
        rate.reset(0)
        assertEquals(1_000L, rate.add(1_000, 1_000)) // 1000 B/s
        assertEquals(2_000L, rate.add(3_000, 2_000)) // halbwegs Richtung 3000 B/s
        assertEquals(2_000L, rate.add(0, 2_000)) // kein Zeitfortschritt → unverändert
    }
}
