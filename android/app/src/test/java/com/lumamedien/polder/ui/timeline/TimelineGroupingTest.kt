package com.lumamedien.polder.ui.timeline

import org.junit.Assert.assertEquals
import org.junit.Test
import java.time.LocalDate

class TimelineGroupingTest {

    @Test
    fun spaltenzahlBestimmtGruppierung() {
        assertEquals(TimelineGrouping.DAY, TimelineViewModel.groupingFor(2))
        assertEquals(TimelineGrouping.DAY, TimelineViewModel.groupingFor(3))
        assertEquals(TimelineGrouping.DAY, TimelineViewModel.groupingFor(4))
        assertEquals(TimelineGrouping.MONTH, TimelineViewModel.groupingFor(7))
        assertEquals(TimelineGrouping.MONTH, TimelineViewModel.groupingFor(12))
        assertEquals(TimelineGrouping.YEAR, TimelineViewModel.groupingFor(20))
    }

    @Test
    fun zoomstufenNormalisieren() {
        assertEquals(2, TimelineViewModel.normalizeColumns(1))
        assertEquals(4, TimelineViewModel.normalizeColumns(4))
        assertEquals(12, TimelineViewModel.normalizeColumns(7))
        assertEquals(12, TimelineViewModel.normalizeColumns(12))
        assertEquals(20, TimelineViewModel.normalizeColumns(20))
        TimelineViewModel.COLUMN_LEVELS.forEach { assertEquals(it, TimelineViewModel.normalizeColumns(it)) }
    }

    @Test
    fun gruppenschluessel() {
        val day = LocalDate.of(2026, 10, 15).toEpochDay()
        assertEquals(day, TimelineViewModel.groupKey(day, TimelineGrouping.DAY))
        assertEquals(LocalDate.of(2026, 10, 1).toEpochDay(), TimelineViewModel.groupKey(day, TimelineGrouping.MONTH))
        assertEquals(LocalDate.of(2026, 1, 1).toEpochDay(), TimelineViewModel.groupKey(day, TimelineGrouping.YEAR))
    }

    @Test
    fun tageEinerGruppe() {
        val day = LocalDate.of(2026, 10, 1).toEpochDay()
        assertEquals(day..day, TimelineViewModel.groupDayRange(TimelineGrouping.DAY, day))
        assertEquals(day..LocalDate.of(2026, 10, 31).toEpochDay(), TimelineViewModel.groupDayRange(TimelineGrouping.MONTH, day))
        val year = LocalDate.of(2024, 1, 1).toEpochDay()
        assertEquals(year..LocalDate.of(2024, 12, 31).toEpochDay(), TimelineViewModel.groupDayRange(TimelineGrouping.YEAR, year))
    }
}
