package com.lumamedien.polder.data.settings

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** „Speicher freigeben: endgültig löschen statt Papierkorb“ bei Neu- und Bestandsinstallationen. */
class FreeUpPermanentConsentTest {

    @Test
    fun neuinstallationStandardAnBestandFragt() {
        assertEquals(FreeUpPermanentConsent.Initial.DEFAULT_ON, FreeUpPermanentConsent.initial(hasExistingSettings = false))
        assertEquals(FreeUpPermanentConsent.Initial.ASK, FreeUpPermanentConsent.initial(hasExistingSettings = true))
    }

    @Test
    fun bisZurAntwortPapierkorb() {
        // Bestandsinstallation, noch keine Entscheidung → nicht endgültig
        assertFalse(FreeUpPermanentConsent.effective(stored = null, askFlag = true))
        assertTrue(FreeUpPermanentConsent.askOpen(stored = null, askFlag = true))
        // Neuinstallation (Standard gespeichert bzw. nichts offen) → endgültig
        assertTrue(FreeUpPermanentConsent.effective(stored = true, askFlag = false))
        assertTrue(FreeUpPermanentConsent.effective(stored = null, askFlag = false))
        assertFalse(FreeUpPermanentConsent.askOpen(stored = true, askFlag = false))
    }

    @Test
    fun entscheidungGewinntUndBeendetDieRueckfrage() {
        assertTrue(FreeUpPermanentConsent.effective(stored = true, askFlag = true))
        assertFalse(FreeUpPermanentConsent.effective(stored = false, askFlag = true))
        assertFalse(FreeUpPermanentConsent.askOpen(stored = true, askFlag = true))
        assertFalse(FreeUpPermanentConsent.askOpen(stored = false, askFlag = true))
    }

    @Test
    fun rueckfrageNurBeiAktivemSpeicherFreigeben() {
        assertTrue(FreeUpPermanentConsent.needsQuestion(askOpen = true, freeUpAfterDays = 0))
        assertTrue(FreeUpPermanentConsent.needsQuestion(askOpen = true, freeUpAfterDays = 90))
        // -1 = AppSettings.FREE_UP_NEVER (aus)
        assertFalse(FreeUpPermanentConsent.needsQuestion(askOpen = true, freeUpAfterDays = -1))
        assertFalse(FreeUpPermanentConsent.needsQuestion(askOpen = false, freeUpAfterDays = 30))
    }
}
