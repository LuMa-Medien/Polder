package com.lumamedien.polder.util

import org.junit.Assert.assertEquals
import org.junit.Test
import java.time.LocalDate

class DateLabelsTest {
    private val today = LocalDate.of(2026, 10, 15)

    @Test
    fun heuteUndGestern() {
        assertEquals("Heute", DateLabels.dayHeader(today, today, "Heute", "Gestern"))
        assertEquals("Gestern", DateLabels.dayHeader(today.minusDays(1), today, "Heute", "Gestern"))
    }

    @Test
    fun tagMitUndOhneJahr() {
        assertEquals("7. Okt.", DateLabels.dayHeader(LocalDate.of(2026, 10, 7), today, "Heute", "Gestern"))
        assertEquals("1. Jan. 2024", DateLabels.dayHeader(LocalDate.of(2024, 1, 1), today, "Heute", "Gestern"))
    }

    @Test
    fun monatUndJahr() {
        assertEquals("Oktober 2026", DateLabels.monthYear(today))
        assertEquals("2026", DateLabels.year(today))
        assertEquals("Donnerstag, 15. Oktober 2026", DateLabels.fullDate(today))
        assertEquals("15. Oktober 2026", DateLabels.dayMonthYear(today))
        assertEquals("Okt. 2026", DateLabels.shortMonthYear(today))
        assertEquals("Sept. 2025", DateLabels.shortMonthYear(LocalDate.of(2025, 9, 3)))
        assertEquals("1. März 2024", DateLabels.dayMonthYear(LocalDate.of(2024, 3, 1)))
    }

    @Test
    fun englishLabels() {
        val en = java.util.Locale.ENGLISH
        assertEquals("Oct 7", DateLabels.dayHeader(LocalDate.of(2026, 10, 7), today, "Today", "Yesterday", en))
        assertEquals("Jan 1, 2024", DateLabels.dayHeader(LocalDate.of(2024, 1, 1), today, "Today", "Yesterday", en))
        assertEquals("October 2026", DateLabels.monthYear(today, en))
        assertEquals("Oct 2026", DateLabels.shortMonthYear(today, en))
        assertEquals("Thursday, October 15, 2026", DateLabels.fullDate(today, en))
        assertEquals("October 15, 2026", DateLabels.dayMonthYear(today, en))
        assertEquals("Thu, Oct 15, 2026", DateLabels.shortDateWithYear(today, en))
    }

    @Test
    fun otherLanguagesFallBackToEnglish() {
        assertEquals("October 15, 2026", DateLabels.dayMonthYear(today, java.util.Locale.FRENCH))
    }
}
