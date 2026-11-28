package com.lumamedien.polder.data.freeup

import com.lumamedien.polder.data.freeup.FreeUpAutoPolicy.Action
import com.lumamedien.polder.data.freeup.FreeUpAutoPolicy.Status
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class FreeUpAutoPolicyTest {
    private val week = FreeUpAutoPolicy.PROMPT_INTERVAL_MS

    @Test
    fun intervalIsSevenDays() {
        assertEquals(7L * 24 * 60 * 60 * 1000, week)
    }

    @Test
    fun directOnlyWithPermanentAnsweredAndAllFilesAccess() {
        assertTrue(FreeUpAutoPolicy.canDeleteDirectly(permanent = true, permanentAsk = false, allFilesAccess = true))
        assertFalse(FreeUpAutoPolicy.canDeleteDirectly(permanent = true, permanentAsk = false, allFilesAccess = false))
        assertFalse(FreeUpAutoPolicy.canDeleteDirectly(permanent = false, permanentAsk = false, allFilesAccess = true))
        // Offene Rückfrage (Bestandsinstallation): nie automatisch, auch wenn der Wert true wäre
        assertFalse(FreeUpAutoPolicy.canDeleteDirectly(permanent = true, permanentAsk = true, allFilesAccess = true))
        assertFalse(FreeUpAutoPolicy.canDeleteDirectly(permanent = false, permanentAsk = true, allFilesAccess = true))
    }

    @Test
    fun statusNamesWhatIsMissing() {
        assertEquals(Status.ACTIVE, FreeUpAutoPolicy.status(true, false, true))
        assertEquals(Status.NEEDS_ALL_FILES, FreeUpAutoPolicy.status(true, false, false))
        assertEquals(Status.NEEDS_PERMANENT, FreeUpAutoPolicy.status(false, false, true))
        assertEquals(Status.NEEDS_PERMANENT, FreeUpAutoPolicy.status(false, true, true))
        assertEquals(Status.NEEDS_BOTH, FreeUpAutoPolicy.status(false, false, false))
        assertEquals(Status.NEEDS_BOTH, FreeUpAutoPolicy.status(true, true, false))
    }

    @Test
    fun decide() {
        assertEquals(Action.NOTHING, FreeUpAutoPolicy.decide(candidates = 0, appVisible = true, direct = true))
        assertEquals(Action.NOTHING, FreeUpAutoPolicy.decide(candidates = 0, appVisible = false, direct = false))
        // Sichtbare App: die Oberfläche gibt frei (direkt oder per Anfrage)
        assertEquals(Action.RUN_IN_APP, FreeUpAutoPolicy.decide(candidates = 3, appVisible = true, direct = true))
        assertEquals(Action.RUN_IN_APP, FreeUpAutoPolicy.decide(candidates = 3, appVisible = true, direct = false))
        // Hintergrund: automatisch statt Benachrichtigung, sonst Aufforderung
        assertEquals(Action.DELETE_IN_BACKGROUND, FreeUpAutoPolicy.decide(candidates = 3, appVisible = false, direct = true))
        assertEquals(Action.PROMPT, FreeUpAutoPolicy.decide(candidates = 3, appVisible = false, direct = false))
    }

    @Test
    fun promptAfterBackgroundOnlyForLeftoversThatFailed() {
        assertFalse(FreeUpAutoPolicy.promptAfterBackground(failed = 0, remaining = 0))
        // Rest ohne Fehler (z. B. Serverstand fehlte, Obergrenze der Stapel): nächster Lauf, keine Aufforderung
        assertFalse(FreeUpAutoPolicy.promptAfterBackground(failed = 0, remaining = 12))
        // Fehlgeschlagenes, das der Löschabgleich schon entfernt hat
        assertFalse(FreeUpAutoPolicy.promptAfterBackground(failed = 2, remaining = 0))
        assertTrue(FreeUpAutoPolicy.promptAfterBackground(failed = 2, remaining = 2))
    }

    @Test
    fun promptAtMostOncePerWeek() {
        assertTrue(FreeUpAutoPolicy.promptDue(lastAt = 0L, now = 1_000L))
        val last = 100_000_000L
        assertFalse(FreeUpAutoPolicy.promptDue(last, last + 1))
        // Täglicher Prüflauf: an den Tagen 1–6 nicht
        for (day in 1..6) assertFalse(FreeUpAutoPolicy.promptDue(last, last + day * 86_400_000L))
        assertFalse(FreeUpAutoPolicy.promptDue(last, last + week - 1))
        assertTrue(FreeUpAutoPolicy.promptDue(last, last + week))
        assertTrue(FreeUpAutoPolicy.promptDue(last, last + 3 * week))
    }

    @Test
    fun clockSetBackCountsAsDue() {
        assertTrue(FreeUpAutoPolicy.promptDue(lastAt = 5_000_000L, now = 1_000L))
    }
}
