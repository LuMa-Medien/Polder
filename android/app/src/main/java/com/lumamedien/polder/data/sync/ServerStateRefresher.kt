package com.lumamedien.polder.data.sync

import android.util.Log
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.withTimeoutOrNull
import javax.inject.Inject
import javax.inject.Singleton

/**
 * Frischer Serverstand unmittelbar vor einer endgültigen Löschung lokaler Originale („Speicher freigeben“ und „Lokale
 * Kopien beim Löschen endgültig entfernen“). Ohne diesen Abgleich würde die Sicherheitsregel nur den lokalen
 * Datenbankstand prüfen: Wurde die Cloud-Kopie inzwischen im Web gelöscht oder der Papierkorb geleert und das Handy
 * hat noch nicht synchronisiert, wäre das letzte Original weg.
 *
 * Mittel der Wahl ist ein Sync-Lauf (`GET /sync/changes` bis `hasMore = false`, eine Anfrage je 500 Änderungen –
 * unabhängig davon, wie viele Medien gelöscht werden sollen). Die API hat keinen Lese-Batch: `POST /media/batch` kennt
 * nur ändernde Aktionen, `POST /media/check` liefert weder Papierkorb noch Prüfstatus, `GET /media/{id}` wäre eine
 * Anfrage je Medium. Nach einem vollständigen Lauf spiegelt die Datenbank den Server (Papierkorb → `trashed_at`,
 * endgültig gelöscht → Verknüpfung gelöst, `backupState`/`sha256` aktuell), die Sicherheitsregel
 * (`PolderSchemaSql.VERIFIED_LOCAL_IDS`) prüft danach also den Serverstand dieses Moments.
 */
@Singleton
class ServerStateRefresher @Inject constructor(private val sync: SyncRepository) {
    /**
     * true = Serverstand soeben vollständig abgeglichen. false bei fehlendem Netz, Serverfehler, Zeitüberschreitung
     * oder ohne Anmeldung – dann darf nichts endgültig gelöscht werden.
     */
    suspend fun refresh(): Boolean = try {
        withTimeoutOrNull(TIMEOUT_MS) { sync.sync().complete } ?: false
    } catch (e: CancellationException) {
        throw e
    } catch (e: Exception) {
        Log.w(TAG, "Serverstand vor endgültigem Löschen nicht abrufbar: ${e.message}")
        false
    }

    private companion object {
        const val TAG = "ServerStateRefresher"

        /** Länger warten lohnt nicht: dann lieber Papierkorb bzw. beim nächsten Freigabe-Lauf. */
        const val TIMEOUT_MS = 60_000L
    }
}
