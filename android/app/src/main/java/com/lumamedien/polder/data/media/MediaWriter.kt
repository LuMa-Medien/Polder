package com.lumamedien.polder.data.media

import androidx.room.withTransaction
import com.lumamedien.polder.data.db.AlbumEntity
import com.lumamedien.polder.data.db.PolderDatabase
import com.lumamedien.polder.data.db.PolderSchemaSql
import com.lumamedien.polder.data.db.PersonEntity
import com.lumamedien.polder.data.preview.PreviewStore
import com.lumamedien.polder.data.remote.dto.AlbumDto
import com.lumamedien.polder.data.remote.dto.MediaDto
import com.lumamedien.polder.data.remote.dto.PersonDto
import com.lumamedien.polder.data.rules.RulesRepository
import com.lumamedien.polder.util.MediaTime
import javax.inject.Inject
import javax.inject.Singleton

/**
 * Schreibt Server-Daten in Room (gemeinsam genutzt von Sync, Sicherung und Aktionen)
 * und verknüpft lokale Dateien per SHA-256.
 */
@Singleton
class MediaWriter @Inject constructor(
    private val db: PolderDatabase,
    private val rules: RulesRepository,
    private val previewStore: PreviewStore,
) {
    suspend fun saveMedia(items: List<MediaDto>) {
        if (items.isEmpty()) return
        val engine = rules.engine()
        val cloudDao = db.cloudMediaDao()
        val localDao = db.localMediaDao()
        db.withTransaction {
            for (chunk in items.chunked(200)) {
                val previous = cloudDao.getMany(chunk.map { it.id }).associateBy { it.id }
                val bundles = chunk.map { dto ->
                    MediaMapper.toBundle(dto, engine, { id -> previewStore.existingThumbPath(id) }, previous[dto.id])
                }
                cloudDao.saveBundles(bundles)
                for (dto in chunk) {
                    val sha = dto.sha256.lowercase()
                    if (dto.trashedAt == null && dto.backupState == BACKUP_FAILED) {
                        // Server-Kopie defekt: lokale Kopie nicht verknüpfen, sondern erneut hochladen –
                        // der Server nimmt sie an und ersetzt die defekte Kopie (API.md, backupState „failed“)
                        localDao.requeueForCloud(listOf(dto.id))
                    } else if (dto.trashedAt == null) {
                        localDao.linkBySha(sha, dto.id)
                    } else {
                        // Im Papierkorb: lokale Kopien NICHT verknüpfen/ausblenden, sondern sichtbar als
                        // „In der Cloud im Papierkorb“ (H1) – „Wieder sichern“ stellt wieder her und verknüpft
                        localDao.markTrashedInCloud(sha, dto.id, PolderSchemaSql.REASON_TRASHED_IN_CLOUD)
                    }
                }
            }
        }
    }

    suspend fun saveMedia(item: MediaDto) = saveMedia(listOf(item))

    /** Alle lokal gespiegelten Cloud-IDs. */
    suspend fun cloudIds(): List<String> = db.cloudMediaDao().allIds()

    /**
     * Medien, die der Server nicht (mehr) kennt, ohne Löschsemantik vergessen (Neusynchronisierung):
     * lokale Kopien werden wieder zur Sicherung vorgesehen statt übersprungen.
     */
    suspend fun forgetMedia(ids: List<String>) {
        if (ids.isEmpty()) return
        db.withTransaction {
            db.localMediaDao().requeueForCloud(ids)
            db.cloudMediaDao().deleteMedia(ids)
        }
        ids.forEach { previewStore.deleteThumb(it) }
    }

    /** Endgültig gelöschte Medien entfernen; lokale Kopien werden NICHT erneut hochgeladen (Liste beliebig lang). */
    suspend fun deleteMedia(ids: List<String>) {
        if (ids.isEmpty()) return
        db.withTransaction {
            db.localMediaDao().unlinkCloud(ids, REASON_DELETED_IN_CLOUD)
            db.cloudMediaDao().deleteMedia(ids)
        }
        ids.forEach { previewStore.deleteThumb(it) }
    }

    suspend fun saveAlbums(albums: List<AlbumDto>, replaceAll: Boolean) {
        val entities = albums.map {
            AlbumEntity(
                id = it.id, origin = it.origin, title = it.title, description = it.description,
                mediaCount = it.mediaCount, coverMediaId = it.coverMediaId,
                createdAt = MediaTime.parseIso(it.createdAt), updatedAt = MediaTime.parseIso(it.updatedAt),
            )
        }
        if (replaceAll) db.albumDao().replaceAlbums(entities) else db.albumDao().upsertAlbums(entities)
    }

    suspend fun deleteAlbums(ids: List<String>) = db.albumDao().deleteAlbums(ids)

    suspend fun savePeople(people: List<PersonDto>, replaceAll: Boolean) {
        val entities = people.map { PersonEntity(it.id, it.name, it.mediaCount, it.coverMediaId) }
        if (replaceAll) db.albumDao().replacePeople(entities) else db.albumDao().upsertPeople(entities)
    }

    suspend fun deletePeople(ids: List<String>) = db.albumDao().deletePeople(ids)

    companion object {
        const val REASON_DELETED_IN_CLOUD = "Deleted in the cloud"

        /** backupState des Servers für eine defekte Kopie auf der Storage Box. */
        const val BACKUP_FAILED = "failed"
    }
}
