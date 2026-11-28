package com.lumamedien.polder.ui.oneui

import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

class GridHoldGesturesTest {

    /** Raster: Überschrift (null) an 0 und 5, Medien „m1“ … dazwischen. */
    private val grid: List<String?> = listOf(null, "m1", "m2", "m3", "m4", null, "m6", "m7", "m8", "m9")
    private val itemAt: (Int) -> String? = { grid.getOrNull(it) }

    private fun range(start: Int, select: Boolean, pre: Set<String> = emptySet()) =
        DragSelectRange<String>(start, select, pre) { it }

    @Test
    fun langerDruckOeffnetVorschauNurAusserhalbDerAuswahl() {
        assertEquals(HoldAction.PREVIEW, holdActionFor(selectionMode = false))
        assertEquals(HoldAction.DRAG_SELECT, holdActionFor(selectionMode = true))
    }

    @Test
    fun startWaehltNurDieStartkachel() {
        val r = range(2, true)
        val d = r.moveTo(2, grid.size, itemAt)
        assertEquals(listOf("m2"), d.select)
        assertTrue(d.deselect.isEmpty())
        assertEquals(2..2, r.applied)
    }

    @Test
    fun ziehenUeberUeberschriftWaehltNurMedien() {
        val r = range(2, true)
        r.moveTo(2, grid.size, itemAt)
        val d = r.moveTo(7, grid.size, itemAt)
        assertEquals(listOf("m3", "m4", "m6", "m7"), d.select)
        assertTrue(d.deselect.isEmpty())
    }

    @Test
    fun gleicherBereichAendertNichts() {
        val r = range(2, true)
        r.moveTo(4, grid.size, itemAt)
        assertTrue(r.moveTo(4, grid.size, itemAt).isEmpty)
    }

    @Test
    fun zurueckziehenWaehltNurVorherNichtAusgewaehlteAb() {
        // m3 war vor dem Ziehen schon ausgewählt und bleibt es
        val r = range(1, true, pre = setOf("m3"))
        r.moveTo(1, grid.size, itemAt)
        r.moveTo(4, grid.size, itemAt)
        val d = r.moveTo(2, grid.size, itemAt)
        assertEquals(listOf("m4"), d.deselect)
        assertTrue(d.select.isEmpty())
    }

    @Test
    fun ziehenUeberDieStartkachelHinwegNachOben() {
        val r = range(7, true)
        r.moveTo(9, grid.size, itemAt)
        // Richtungswechsel: 8..9 fallen weg, 3..6 kommen dazu
        val d = r.moveTo(3, grid.size, itemAt)
        assertEquals(listOf("m3", "m4", "m6"), d.select)
        assertEquals(listOf("m8", "m9"), d.deselect)
        assertEquals(3..7, r.applied)
    }

    @Test
    fun abwaehlModusStelltBeimZurueckziehenWiederHer() {
        val pre = setOf("m1", "m2", "m3", "m4")
        val r = range(1, false, pre)
        assertEquals(listOf("m1"), r.moveTo(1, grid.size, itemAt).deselect)
        val wider = r.moveTo(4, grid.size, itemAt)
        assertEquals(listOf("m2", "m3", "m4"), wider.deselect)
        val back = r.moveTo(2, grid.size, itemAt)
        assertEquals(listOf("m3", "m4"), back.select)
        assertTrue(back.deselect.isEmpty())
    }

    @Test
    fun abwaehlModusSetztNichtAusgewaehlteNichtZurueck() {
        // m6 war nicht ausgewählt: beim Zurückziehen bleibt es abgewählt
        val r = range(4, false, pre = setOf("m4"))
        r.moveTo(6, grid.size, itemAt)
        val back = r.moveTo(4, grid.size, itemAt)
        assertTrue(back.select.isEmpty())
    }

    @Test
    fun indexAusserhalbWirdBegrenzt() {
        val r = range(8, true)
        val d = r.moveTo(50, grid.size, itemAt)
        assertEquals(listOf("m8", "m9"), d.select)
        assertEquals(8..9, r.applied)
        assertTrue(range(1, true).moveTo(3, 0, itemAt).isEmpty)
    }

    @Test
    fun nichtGeladeneElementeWerdenUebersprungen() {
        val r = range(1, true)
        val d = r.moveTo(4, grid.size) { if (it == 3) null else itemAt(it) }
        assertEquals(listOf("m1", "m2", "m4"), d.select)
    }

    @Test
    fun autoScrollNurAmRand() {
        assertEquals(0f, dragAutoScrollStep(500f, 1000f, 100f, 36f), 0.001f)
        assertEquals(-18f, dragAutoScrollStep(50f, 1000f, 100f, 36f), 0.001f)
        assertEquals(18f, dragAutoScrollStep(950f, 1000f, 100f, 36f), 0.001f)
        // über bzw. unter dem Raster: volle Geschwindigkeit
        assertEquals(-36f, dragAutoScrollStep(-40f, 1000f, 100f, 36f), 0.001f)
        assertEquals(36f, dragAutoScrollStep(1200f, 1000f, 100f, 36f), 0.001f)
        // noch nicht gemessen: kein Scrollen
        assertEquals(0f, dragAutoScrollStep(10f, 0f, 100f, 36f), 0.001f)
    }

    @Test
    fun seitenverhaeltnisAusMetadaten() {
        assertEquals(1f, previewAspect(null, 100), 0.001f)
        assertEquals(1f, previewAspect(0, 0), 0.001f)
        assertEquals(1.5f, previewAspect(3000, 2000), 0.001f)
        assertEquals(PREVIEW_MAX_ASPECT, previewAspect(8000, 1000), 0.001f)
        assertEquals(PREVIEW_MIN_ASPECT, previewAspect(1000, 8000), 0.001f)
    }

    @Test
    fun karteFuelltBreiteOderHoehe() {
        // Querformat in hohem Bereich: volle Breite
        assertEquals(PreviewCardSize(300f, 200f), previewCardSize(1.5f, 300f, 600f))
        // Hochformat in breitem Bereich: volle Höhe
        assertEquals(PreviewCardSize(200f, 400f), previewCardSize(0.5f, 600f, 400f))
        assertEquals(PreviewCardSize(0f, 0f), previewCardSize(1f, 0f, 400f))
        assertEquals(PreviewCardSize(300f, 300f), previewCardSize(Float.NaN, 300f, 600f))
    }
}
