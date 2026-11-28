package com.lumamedien.polder.data.files

import com.lumamedien.polder.data.backups.BackupLockedException
import com.lumamedien.polder.data.backups.BackupUnlockStore
import com.lumamedien.polder.data.remote.ApiException
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Test

/** Kopplung bestätigen mit optionaler Backup-Freischaltung (`X-Backup-Unlock`, `403 backup_locked`). */
class BackupUnlockCallTest {

    private val locked = ApiException(ApiException.BACKUP_LOCKED, 403, "Backup-Passwort erforderlich")

    @Test
    fun withoutTokenNoHeaderIsSent() = runBlocking {
        val store = BackupUnlockStore()
        var sent: String? = "unberührt"
        val result = callWithOptionalBackupUnlock(store) { unlock -> sent = unlock; "ok" }
        assertEquals("ok", result)
        assertNull(sent)
    }

    @Test
    fun validTokenIsSentDirectly() = runBlocking {
        val store = BackupUnlockStore().apply { set("lbu_abc", System.currentTimeMillis() + 60_000L) }
        var sent: String? = null
        callWithOptionalBackupUnlock(store) { unlock -> sent = unlock }
        assertEquals("lbu_abc", sent)
        assertEquals("lbu_abc", store.current())
    }

    @Test
    fun expiredTokenIsNotSent() = runBlocking {
        val store = BackupUnlockStore().apply { set("lbu_alt", System.currentTimeMillis() - 1L) }
        var sent: String? = "unberührt"
        callWithOptionalBackupUnlock(store) { unlock -> sent = unlock }
        assertNull(sent)
    }

    @Test
    fun backupLockedClearsTokenAndAsksForPassword() = runBlocking {
        val store = BackupUnlockStore().apply { set("lbu_abgelehnt", System.currentTimeMillis() + 60_000L) }
        try {
            callWithOptionalBackupUnlock<Unit>(store) { throw locked }
            fail("BackupLockedException erwartet")
        } catch (e: BackupLockedException) {
            // erwartet: Oberfläche fragt das Passwort ab
        }
        assertNull(store.current())
    }

    @Test
    fun otherErrorsPassThroughAndKeepToken() = runBlocking {
        val store = BackupUnlockStore().apply { set("lbu_abc", System.currentTimeMillis() + 60_000L) }
        try {
            callWithOptionalBackupUnlock<Unit>(store) { throw ApiException(ApiException.NOT_FOUND, 404, "Code unbekannt") }
            fail("ApiException erwartet")
        } catch (e: ApiException) {
            assertEquals(404, e.httpStatus)
        }
        assertEquals("lbu_abc", store.current())
    }

    @Test
    fun retryAfterUnlockSendsNewToken() = runBlocking {
        // Ablauf wie in der App: erster Versuch ohne Token → backup_locked → Passwort → Token → zweiter Versuch mit Header
        val store = BackupUnlockStore()
        val server: suspend (String?) -> String = { unlock -> if (unlock == "lbu_neu") "gekoppelt" else throw locked }
        var asked = false
        try {
            callWithOptionalBackupUnlock(store, server)
        } catch (e: BackupLockedException) {
            asked = true
        }
        assertTrue(asked)
        store.set("lbu_neu", null)
        assertEquals("gekoppelt", callWithOptionalBackupUnlock(store, server))
    }
}
