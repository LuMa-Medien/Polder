package com.lumamedien.polder.util

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class IndexRangesTest {

    @Test
    fun differenzOhneUeberlappung() {
        assertEquals(listOf(5..9), rangeMinus(5..9, 0..4))
        assertEquals(listOf(5..9), rangeMinus(5..9, null))
        assertTrue(rangeMinus(null, 0..4).isEmpty())
    }

    @Test
    fun differenzMitUeberlappung() {
        assertEquals(listOf(5..6), rangeMinus(5..9, 7..20))
        assertEquals(listOf(8..9), rangeMinus(5..9, 0..7))
        assertEquals(listOf(5..6, 9..9), rangeMinus(5..9, 7..8))
        assertTrue(rangeMinus(5..9, 0..20).isEmpty())
    }

    @Test
    fun dragErweitertUndVerkleinert() {
        // Bereich 10..20 wächst auf 10..25: nur 21..25 kommen dazu, nichts fällt weg
        assertEquals(listOf(21..25), rangeMinus(10..25, 10..20))
        assertTrue(rangeMinus(10..20, 10..25).isEmpty())
        // Zurückziehen auf 10..15: 16..20 fallen weg
        assertEquals(listOf(16..20), rangeMinus(10..20, 10..15))
        // Seitenwechsel über den Startindex: alter Bereich 10..20, neuer 4..10 → 11..20 fallen weg, 4..9 kommen dazu
        assertEquals(listOf(11..20), rangeMinus(10..20, 4..10))
        assertEquals(listOf(4..9), rangeMinus(4..10, 10..20))
    }

    @Test
    fun monatsverzeichnis() {
        val directory = MonthDirectory.of(listOf(100, 50, 10), listOf(300L, 250L, 100L))
        assertEquals(300L, directory.epochDayAt(0))
        assertEquals(300L, directory.epochDayAt(99))
        assertEquals(250L, directory.epochDayAt(100))
        assertEquals(250L, directory.epochDayAt(149))
        assertEquals(100L, directory.epochDayAt(150))
        assertEquals(100L, directory.epochDayAt(5_000))
        assertNull(MonthDirectory.EMPTY.epochDayAt(3))
        assertTrue(MonthDirectory.EMPTY.isEmpty)
    }
}
