package com.lumamedien.polder.data.media

import android.content.Context
import android.content.IntentSender
import android.net.Uri
import android.provider.MediaStore
import com.lumamedien.polder.data.db.CloudMediaEntity
import com.lumamedien.polder.data.db.PolderDatabase
import com.lumamedien.polder.data.local.MediaStoreScanner
import com.lumamedien.polder.data.model.GalleryItem
import com.lumamedien.polder.data.remote.ApiClient
import com.lumamedien.polder.data.remote.dto.BatchRequest
import com.lumamedien.polder.data.remote.dto.MediaDto
import com.lumamedien.polder.data.sync.ServerStateRefresher
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.put
import javax.inject.Inject
import javax.inject.Singleton

/** Batch-Aktionen laut API.md. */
enum class BatchAction(val apiValue: String) {
    TRASH("trash"), RESTORE("restore"), PURGE("purge"),
    FAVORITE("favorite"), UNFAVORITE("unfavorite"),
    ARCHIVE("archive"), UNARCHIVE("unarchive"),
}

/**
 * Aktionen auf Medien mit optimistischer lokaler Aktualisierung und Rücknahme bei Fehlern.
 * Lokale Kopien: System-Papierkorb über MediaStore.createTrashRequest bzw. – mit Einstellung „Lokale Kopien beim
 * Löschen endgültig entfernen“ und nur bei geprüfter Cloud-Kopie – endgültig über MediaStore.createDeleteRequest
 * (IntentSender → UI; Entscheidung in [LocalRemovalPolicy]), unmittelbar davor auf frischem Serverstand geprüft
 * ([refreshServerState] + [verifiedLocalUris]).
 */
@Singleton
class MediaActionsRepository @Inject constructor(
    @ApplicationContext private val context: Context,
    private val db: PolderDatabase,
    private val apiClient: ApiClient,
    private val writer: MediaWriter,
    private val scanner: MediaStoreScanner,
    private val serverState: ServerStateRefresher,
) {
    private val cloudDao get() = db.cloudMediaDao()

    /** Optimistisch ändern, Server aufrufen, bei Fehler alten Stand zurückschreiben. */
    private suspend fun optimistic(
        ids: List<String>,
        change: (CloudMediaEntity) -> CloudMediaEntity,
        call: suspend () -> List<MediaDto>,
    ) {
        val before = cloudDao.getMany(ids)
        if (before.isNotEmpty()) cloudDao.upsertMedia(before.map(change))
        try {
            writer.saveMedia(call())
        } catch (e: Exception) {
            if (before.isNotEmpty()) cloudDao.upsertMedia(before)
            throw e
        }
    }

    suspend fun setFavorite(cloudIds: List<String>, favorite: Boolean) {
        if (cloudIds.isEmpty()) return
        optimistic(cloudIds, { MediaMapper.withFlags(it, isFavorite = favorite) }) {
            if (cloudIds.size == 1) {
                listOf(apiClient.call { patchMedia(cloudIds[0], buildJsonObject { put("isFavorite", favorite) }) })
            } else {
                batchCall(cloudIds, if (favorite) BatchAction.FAVORITE else BatchAction.UNFAVORITE)
            }
        }
    }

    suspend fun setArchived(cloudIds: List<String>, archived: Boolean) {
        if (cloudIds.isEmpty()) return
        val now = System.currentTimeMillis()
        optimistic(cloudIds, { MediaMapper.withFlags(it, archivedAt = if (archived) now else null) }) {
            if (cloudIds.size == 1) {
                listOf(apiClient.call { patchMedia(cloudIds[0], buildJsonObject { put("archived", archived) }) })
            } else {
                batchCall(cloudIds, if (archived) BatchAction.ARCHIVE else BatchAction.UNARCHIVE)
            }
        }
    }

    /** Beschreibung setzen; null oder leer = entfernen. */
    suspend fun setDescription(cloudId: String, description: String?) {
        val value = description?.trim()?.takeIf { it.isNotEmpty() }
        optimistic(listOf(cloudId), { MediaMapper.withFlags(it, description = value) }) {
            val body = buildJsonObject {
                if (value == null) put("description", JsonNull) else put("description", JsonPrimitive(value))
            }
            listOf(apiClient.call { patchMedia(cloudId, body) })
        }
    }

    /** In den Papierkorb (Server). Lokale Kopien vorher über [localTrashRequest] behandeln. */
    suspend fun trash(cloudIds: List<String>) {
        if (cloudIds.isEmpty()) return
        val now = System.currentTimeMillis()
        optimistic(cloudIds, { MediaMapper.withFlags(it, trashedAt = now, purgeAt = now + TRASH_DAYS_MS) }) {
            if (cloudIds.size == 1) listOf(apiClient.call { trashMedia(cloudIds[0]) }) else batchCall(cloudIds, BatchAction.TRASH)
        }
    }

    /** Aus dem Papierkorb wiederherstellen (Server). Liefert lokal mitgelöschte URIs (für createTrashRequest(false)). */
    suspend fun restore(cloudIds: List<String>): List<Uri> {
        if (cloudIds.isEmpty()) return emptyList()
        val localUris = cloudDao.getMany(cloudIds).flatMap { e ->
            e.localTrashedUris?.split('\n')?.filter { it.isNotBlank() }?.map { Uri.parse(it) }.orEmpty()
        }
        optimistic(cloudIds, { MediaMapper.withFlags(it, trashedAt = null, purgeAt = null) }) {
            if (cloudIds.size == 1) listOf(apiClient.call { restoreMedia(cloudIds[0]) }) else batchCall(cloudIds, BatchAction.RESTORE)
        }
        return localUris
    }

    /**
     * „Wieder sichern“ (H1): lokale Dateien, deren Cloud-Kopie im Papierkorb liegt ([mediastoreIds]; leer = alle).
     * POST /media/{id}/restore (bzw. Batch) → MediaWriter verknüpft die lokalen Kopien per Hash wieder.
     * Liefert die Zahl wiederhergestellter Cloud-Medien.
     */
    suspend fun resecureTrashedInCloud(mediastoreIds: List<Long>): Int {
        val localDao = db.localMediaDao()
        val cloudIds = if (mediastoreIds.isEmpty()) {
            localDao.allTrashedCloudIds()
        } else {
            mediastoreIds.chunked(CHUNK).flatMap { localDao.trashedCloudIdsOf(it) }.distinct()
        }
        if (cloudIds.isEmpty()) return 0
        // Medium evtl. lokal noch unbekannt (nur per Upload-Antwort gesehen) → restore() arbeitet trotzdem
        // (optimistische Änderung nur für bekannte Zeilen); die Server-Antwort wird gespeichert und verknüpft.
        restore(cloudIds)
        return cloudIds.size
    }

    /** Nach bestätigtem System-Wiederherstellen: Merker löschen und neu scannen. */
    suspend fun onLocalRestored(cloudIds: List<String>) {
        cloudIds.forEach { cloudDao.setLocalTrashedUris(it, null) }
        scanner.scan(full = false)
    }

    /** Endgültig löschen (nur aus dem Papierkorb). */
    suspend fun purge(cloudIds: List<String>) {
        if (cloudIds.isEmpty()) return
        if (cloudIds.size == 1) {
            apiClient.callUnit { purgeMedia(cloudIds[0]) }
            writer.deleteMedia(cloudIds)
        } else {
            batchCall(cloudIds, BatchAction.PURGE)
        }
    }

    suspend fun emptyTrash() {
        apiClient.callUnit { emptyTrash() }
        writer.deleteMedia(cloudDao.trashedIds())
    }

    /** POST /media/batch in Stücken à 500; speichert Ergebnis und entfernt gelöschte. */
    private suspend fun batchCall(ids: List<String>, action: BatchAction): List<MediaDto> {
        val all = ArrayList<MediaDto>()
        for (chunk in ids.chunked(BATCH_MAX)) {
            val r = apiClient.call { batch(BatchRequest(chunk, action.apiValue)) }
            all.addAll(r.media)
            if (r.deleted.isNotEmpty()) writer.deleteMedia(r.deleted)
        }
        return all
    }

    // ---- Lokale Kopien ----

    /** Alle lokalen URIs der Auswahl (Cloud-Medien mit lokalen Kopien + nur-lokale). */
    suspend fun localUrisOf(items: List<GalleryItem>): List<Pair<GalleryItem, List<Uri>>> = items.map { item ->
        val cloudId = item.cloudId
        val uris = if (cloudId != null) {
            db.localMediaDao().byCloudId(cloudId).map { Uri.parse(it.contentUri) }
        } else {
            listOfNotNull(item.contentUri?.let { Uri.parse(it) })
        }
        item to uris
    }

    /** System-Dialog „in den Papierkorb“ (trash = true) bzw. „wiederherstellen“ (false). */
    fun localTrashRequest(uris: List<Uri>, trash: Boolean): IntentSender =
        MediaStore.createTrashRequest(context.contentResolver, uris, trash).intentSender

    /**
     * System-Dialog „endgültig löschen“ (createDeleteRequest): Datei und MediaStore-Zeile verschwinden sofort, auch auf
     * Samsung nicht im Galerie-Papierkorb ([LocalRemoval.DELETE]). Nur für URIs aus [verifiedLocalUris], geprüft
     * unmittelbar nach erfolgreichem [refreshServerState].
     */
    fun localDeleteRequest(uris: List<Uri>): IntentSender =
        MediaStore.createDeleteRequest(context.contentResolver, uris).intentSender

    /**
     * Sicherheitsregel, frisch aus der Datenbank: welche der lokalen URIs haben eine geprüfte Cloud-Kopie (verified,
     * nicht im Cloud-Papierkorb, gleiche Prüfsumme, seit dem Hashen unverändert)? Nur diese dürfen endgültig weg.
     */
    suspend fun verifiedLocalUris(uris: List<Uri>): Set<Uri> {
        if (uris.isEmpty()) return emptySet()
        val byId = uris.mapNotNull { uri -> uri.lastPathSegment?.toLongOrNull()?.let { it to uri } }
        val safe = db.localMediaDao().verifiedLocalIds(byId.map { it.first })
        return byId.filter { it.first in safe }.mapTo(HashSet()) { it.second }
    }

    /**
     * Vor einer endgültigen Anfrage: Serverstand frisch abgleichen ([ServerStateRefresher]). true = danach prüft
     * [verifiedLocalUris] den Serverstand dieses Moments; false (ohne Netz, Fehler) = nichts endgültig löschen.
     */
    suspend fun refreshServerState(): Boolean = serverState.refresh()

    /** System-Dialog „Favorit“ für nur-lokale Medien. */
    fun localFavoriteRequest(uris: List<Uri>, favorite: Boolean): IntentSender =
        MediaStore.createFavoriteRequest(context.contentResolver, uris, favorite).intentSender

    /** Nach bestätigtem System-Papierkorb: URIs merken (für Wiederherstellen) und lokale Zeilen entfernen. */
    suspend fun onLocalTrashed(trashed: List<Pair<GalleryItem, List<Uri>>>) {
        val localDao = db.localMediaDao()
        val ids = ArrayList<Long>()
        for ((item, uris) in trashed) {
            item.cloudId?.let { id -> cloudDao.setLocalTrashedUris(id, uris.joinToString("\n") { it.toString() }) }
            uris.forEach { uri -> uri.lastPathSegment?.toLongOrNull()?.let { ids.add(it) } }
        }
        localDao.deleteIds(ids)
    }

    /**
     * Nach bestätigtem endgültigem Löschen: lokale Zeilen entfernen; KEINE URIs fürs Wiederherstellen merken (die
     * Dateien gibt es nicht mehr – „Wiederherstellen“ holt nur die Cloud-Kopie aus dem Papierkorb).
     */
    suspend fun onLocalDeleted(deleted: List<Pair<GalleryItem, List<Uri>>>) {
        val ids = ArrayList<Long>()
        for ((item, uris) in deleted) {
            item.cloudId?.let { id -> cloudDao.setLocalTrashedUris(id, null) }
            uris.forEach { uri -> uri.lastPathSegment?.toLongOrNull()?.let { ids.add(it) } }
        }
        db.localMediaDao().deleteIds(ids)
    }

    companion object {
        private const val BATCH_MAX = 500
        private const val CHUNK = 400
        private const val TRASH_DAYS_MS = 30L * 24 * 60 * 60 * 1000
    }
}
