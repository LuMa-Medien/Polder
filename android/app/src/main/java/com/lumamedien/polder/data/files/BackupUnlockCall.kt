package com.lumamedien.polder.data.files

import com.lumamedien.polder.data.backups.BackupLockedException
import com.lumamedien.polder.data.backups.BackupUnlockStore
import com.lumamedien.polder.data.remote.ApiException

/**
 * Aufruf, der nur bei festgelegtem Backup-Passwort die Freischaltung verlangt (Header `X-Backup-Unlock`, sonst
 * `403 backup_locked`, z. B. `POST /devices/pair/approve`): Ein noch gültiges Token aus dieser Sitzung wird gleich
 * mitgesendet, sonst `null` (Header fehlt – ohne Passwort ändert sich nichts). Lehnt der Server ab, wird das Token
 * verworfen und [BackupLockedException] geworfen; die Oberfläche fragt dann das Passwort ab (`POST /backup/unlock`)
 * und ruft erneut auf.
 */
suspend fun <T> callWithOptionalBackupUnlock(store: BackupUnlockStore, block: suspend (unlock: String?) -> T): T {
    val token = store.current()
    try {
        return block(token)
    } catch (e: ApiException) {
        if (e.code == ApiException.BACKUP_LOCKED) {
            store.clear()
            throw BackupLockedException()
        }
        throw e
    }
}
