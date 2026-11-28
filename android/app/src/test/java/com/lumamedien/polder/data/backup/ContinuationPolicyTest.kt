package com.lumamedien.polder.data.backup

import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

class ContinuationPolicyTest {

    private fun after(
        outcome: BackupOutcome? = BackupOutcome.DONE,
        stopped: Boolean = false,
        cancelledByApp: Boolean = false,
        pending: Int = 0,
        ready: Boolean = false,
        progressed: Boolean = true,
    ) = ContinuationPolicy.after(outcome, stopped, cancelledByApp, pending, ready, progressed)

    @Test
    fun gestoppterLaufMitOffenenDateienWirdFortgesetzt() {
        assertEquals(FollowUp.RESUME, after(outcome = null, stopped = true, pending = 12))
    }

    @Test
    fun gestoppterLaufOhneOffeneDateienBrauchtNichts() {
        assertEquals(FollowUp.NONE, after(outcome = null, stopped = true, pending = 0))
    }

    @Test
    fun vonDerAppAbgebrochenWirdNichtFortgesetzt() {
        assertEquals(FollowUp.NONE, after(outcome = null, stopped = true, cancelledByApp = true, pending = 50))
    }

    @Test
    fun fertigAberNeueDateienFaelligGibtFolgelauf() {
        assertEquals(FollowUp.SOON, after(ready = true, pending = 3, progressed = true))
    }

    @Test
    fun ohneFortschrittKeinFolgelauf() {
        // verhindert Endlosschleifen bei Dateien, die fällig bleiben
        assertEquals(FollowUp.NONE, after(ready = true, pending = 3, progressed = false))
    }

    @Test
    fun nurBackoffWartendeDateienGebenKeinenFolgelauf() {
        assertEquals(FollowUp.NONE, after(ready = false, pending = 5))
    }

    @Test
    fun retryUndStoppRegelnAndereWege() {
        assertEquals(FollowUp.NONE, after(outcome = BackupOutcome.RETRY, ready = true, pending = 5))
        assertEquals(FollowUp.NONE, after(outcome = BackupOutcome.STOP, ready = true, pending = 5))
    }

    @Test
    fun wartezeiten() {
        assertEquals(0L, ContinuationPolicy.delaySeconds(FollowUp.NONE))
        assertTrue(ContinuationPolicy.delaySeconds(FollowUp.SOON) in 1..60)
        assertTrue(ContinuationPolicy.delaySeconds(FollowUp.RESUME) >= ContinuationPolicy.delaySeconds(FollowUp.SOON))
    }
}
