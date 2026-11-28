package com.lumamedien.polder.data.sync

import android.util.Log
import com.lumamedien.polder.data.db.KvKeys
import com.lumamedien.polder.data.db.KvStore
import com.lumamedien.polder.data.media.MediaWriter
import com.lumamedien.polder.data.remote.ApiClient
import com.lumamedien.polder.data.remote.ApiException
import com.lumamedien.polder.data.remote.TokenProvider
import com.lumamedien.polder.data.rules.RulesRepository
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.withContext
import java.io.IOException
import javax.inject.Inject
import javax.inject.Singleton

/**
 * Ergebnis eines Sync-Laufs. [complete] = false: nichts abgeglichen (nicht angemeldet) – der lokale Stand ist dann
 * nicht frisch (wichtig für [ServerStateRefresher]).
 */
data class SyncResult(val initial: Boolean, val changedMedia: Int, val deletedMedia: Int, val complete: Boolean = true)

/**
 * Synchronisierung nach API.md:
 * Erstsync: GET /sync/state (Cursor merken) → GET /media seitenweise → /albums, /people, /source-rules → Cursor setzen.
 * Danach: GET /sync/changes ab Cursor, bis hasMore = false. Fortsetzbar (Zwischenstände in kv).
 * Verknüpfung lokal ↔ Cloud per sha256 übernimmt [MediaWriter].
 */
@Singleton
class SyncRepository @Inject constructor(
    private val apiClient: ApiClient,
    private val kv: KvStore,
    private val writer: MediaWriter,
    private val rules: RulesRepository,
    private val tokens: TokenProvider,
) {
    private val mutex = Mutex()
    private val _syncing = MutableStateFlow(false)

    /** Läuft gerade ein Sync (für Pull-to-Refresh-Anzeige)? */
    val syncing: StateFlow<Boolean> = _syncing.asStateFlow()

    val lastSyncAt: Flow<Long?> = kv.observe(KvKeys.SYNC_LAST_AT).map { it?.toLongOrNull() }

    /** Erstsync abgeschlossen? */
    suspend fun isInitialDone(): Boolean = kv.get(KvKeys.SYNC_INITIAL_DONE) == "1"

    suspend fun sync(): SyncResult = mutex.withLock {
        withContext(Dispatchers.IO) {
            if (tokens.currentToken() == null) return@withContext SyncResult(false, 0, 0, complete = false)
            _syncing.value = true
            try {
                var initial = false
                var changed = 0
                var deleted = 0
                if (!isInitialDone()) {
                    changed += initialSync()
                    initial = true
                }
                var cursor = kv.get(KvKeys.SYNC_CURSOR) ?: ""
                var resynced = false
                while (true) {
                    val ch = try {
                        apiClient.call { syncChanges(cursor, CHANGES_LIMIT) }
                    } catch (e: ApiException) {
                        // Cursor ungültig (z. B. Server aus Backup wiederhergestellt) → verwerfen, Erstsync (einmal je Lauf)
                        if (e.code != ApiException.CURSOR_INVALID || resynced) throw e
                        resynced = true
                        Log.w(TAG, "Sync-Cursor ungültig – vollständige Neusynchronisierung")
                        resetCursorState()
                        changed += initialSync()
                        initial = true
                        cursor = kv.get(KvKeys.SYNC_CURSOR) ?: ""
                        continue
                    }
                    writer.saveMedia(ch.media)
                    writer.deleteMedia(ch.deletedMedia)
                    if (ch.albums.isNotEmpty()) writer.saveAlbums(ch.albums, replaceAll = false)
                    if (ch.deletedAlbums.isNotEmpty()) writer.deleteAlbums(ch.deletedAlbums)
                    if (ch.people.isNotEmpty()) writer.savePeople(ch.people, replaceAll = false)
                    if (ch.deletedPeople.isNotEmpty()) writer.deletePeople(ch.deletedPeople)
                    if (ch.sourceRulesVersion != null) refreshRules(ch.sourceRulesVersion)
                    changed += ch.media.size
                    deleted += ch.deletedMedia.size
                    cursor = ch.cursor
                    kv.put(KvKeys.SYNC_CURSOR, cursor)
                    if (!ch.hasMore) break
                }
                if (kv.get(KvKeys.MEDIA_REFETCH_PENDING) != null) changed += refetchMedia()
                rules.recomputeIfNeeded()
                kv.putLong(KvKeys.SYNC_LAST_AT, System.currentTimeMillis())
                SyncResult(initial, changed, deleted)
            } finally {
                _syncing.value = false
            }
        }
    }

    private suspend fun initialSync(): Int {
        val stateCursor = kv.get(KvKeys.SYNC_INITIAL_STATE_CURSOR) ?: run {
            val state = apiClient.call { syncState() }
            kv.put(KvKeys.SYNC_INITIAL_STATE_CURSOR, state.cursor)
            state.cursor
        }
        var count = 0
        var pageCursor: String? = kv.get(KvKeys.SYNC_INITIAL_MEDIA_CURSOR)
        // Nur bei einem Durchlauf ab der ersten Seite kennen wir den vollständigen Server-Bestand
        val seen: HashSet<String>? = if (pageCursor == null) HashSet() else null
        while (true) {
            val c = pageCursor
            val page = apiClient.call { media(c, MEDIA_PAGE) }
            writer.saveMedia(page.items)
            seen?.addAll(page.items.map { it.id })
            count += page.items.size
            pageCursor = page.nextCursor
            if (pageCursor == null) break
            kv.put(KvKeys.SYNC_INITIAL_MEDIA_CURSOR, pageCursor)
        }
        if (seen != null) {
            // Lokal gespiegelte Medien, die der Server nicht mehr kennt (z. B. nach cursor_invalid / Server-
            // Wiederherstellung): vergessen; lokale Kopien werden dabei wieder zur Sicherung vorgesehen
            // (NICHT als „in der Cloud gelöscht“ übersprungen).
            val stale = writer.cloudIds().filter { it !in seen }
            if (stale.isNotEmpty()) writer.forgetMedia(stale)
        }
        writer.saveAlbums(apiClient.call { albums() }.albums, replaceAll = true)
        writer.savePeople(apiClient.call { people() }.people, replaceAll = true)
        refreshRules(null)
        kv.put(KvKeys.SYNC_CURSOR, stateCursor)
        kv.put(KvKeys.SYNC_INITIAL_DONE, "1")
        kv.delete(KvKeys.SYNC_INITIAL_MEDIA_CURSOR)
        kv.delete(KvKeys.SYNC_INITIAL_STATE_CURSOR)
        return count
    }

    /**
     * Einmaliger Neuabruf aller Medien (nach einer Schemaänderung, deren neue Felder der Feed für schon gespiegelte
     * Medien nicht liefert): GET /media seitenweise, nur speichern – Sync-Cursor und lokaler Stand bleiben (Löschungen
     * kommen weiter über den Feed, nichts wird vergessen). Läuft nach dem Feed: was sich währenddessen ändert, liefert
     * der nächste Feed-Abruf ab dem unveränderten Cursor. Fortsetzbar über [KvKeys.MEDIA_REFETCH_CURSOR].
     */
    private suspend fun refetchMedia(): Int {
        var count = 0
        var pageCursor: String? = kv.get(KvKeys.MEDIA_REFETCH_CURSOR)
        while (true) {
            val c = pageCursor
            val page = apiClient.call { media(c, MEDIA_PAGE) }
            writer.saveMedia(page.items)
            count += page.items.size
            pageCursor = page.nextCursor
            if (pageCursor == null) break
            kv.put(KvKeys.MEDIA_REFETCH_CURSOR, pageCursor)
        }
        kv.delete(KvKeys.MEDIA_REFETCH_PENDING)
        kv.delete(KvKeys.MEDIA_REFETCH_CURSOR)
        Log.i(TAG, "Neuabruf aller Medien abgeschlossen ($count)")
        return count
    }

    /** Sync-Stand verwerfen → nächster Schritt ist ein vollständiger Erstsync (nur Server-Abfragen, keine Daten weg). */
    private suspend fun resetCursorState() {
        kv.delete(KvKeys.SYNC_CURSOR)
        kv.delete(KvKeys.SYNC_INITIAL_DONE)
        kv.delete(KvKeys.SYNC_INITIAL_MEDIA_CURSOR)
        kv.delete(KvKeys.SYNC_INITIAL_STATE_CURSOR)
    }

    /** Regeln laden; Fehler sind nicht kritisch (eingebaute Startregeln greifen weiter). */
    private suspend fun refreshRules(version: String?) {
        try {
            rules.refreshIfChanged(version)
        } catch (e: ApiException) {
            Log.w(TAG, "Herkunftsregeln nicht ladbar: ${e.message}")
        } catch (e: IOException) {
            Log.w(TAG, "Herkunftsregeln nicht ladbar: ${e.message}")
        }
    }

    companion object {
        private const val TAG = "SyncRepository"
        private const val CHANGES_LIMIT = 500
        private const val MEDIA_PAGE = 200
    }
}
