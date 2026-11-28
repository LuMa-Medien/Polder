package com.lumamedien.polder.data.db

import androidx.room.Dao
import androidx.room.Query
import androidx.room.Transaction
import androidx.room.Upsert
import kotlinx.coroutines.flow.Flow

@Dao
abstract class LocalMediaDao {

    @Upsert
    abstract suspend fun upsert(items: List<LocalMediaEntity>)

    @Query("SELECT * FROM local_media WHERE mediastore_id = :id")
    abstract suspend fun get(id: Long): LocalMediaEntity?

    @Query("SELECT * FROM local_media WHERE mediastore_id IN (:ids)")
    abstract suspend fun getManyChunk(ids: List<Long>): List<LocalMediaEntity>

    /** Beliebig viele IDs (in Stücken, SQLite-Variablenlimit 999 unter Android 11). */
    open suspend fun getMany(ids: List<Long>): List<LocalMediaEntity> =
        if (ids.size <= CloudMediaDao.CHUNK) getManyChunk(ids) else ids.chunked(CloudMediaDao.CHUNK).flatMap { getManyChunk(it) }

    @Query("SELECT * FROM local_media WHERE mediastore_id = :id")
    abstract fun observe(id: Long): Flow<LocalMediaEntity?>

    @Query("SELECT mediastore_id FROM local_media")
    abstract suspend fun allIds(): List<Long>

    /** IDs nur der angegebenen Volumes (Vollabgleich darf ausgehängte Volumes nicht anfassen). */
    @Query("SELECT mediastore_id FROM local_media WHERE volume_name IN (:volumes)")
    abstract suspend fun idsOnVolumes(volumes: List<String>): List<Long>

    @Query("DELETE FROM local_media WHERE mediastore_id IN (:ids)")
    abstract suspend fun deleteIdsChunk(ids: List<Long>)

    @Transaction
    open suspend fun deleteIds(ids: List<Long>) {
        for (chunk in ids.chunked(CloudMediaDao.CHUNK)) deleteIdsChunk(chunk)
    }

    @Query("SELECT * FROM local_media WHERE cloud_media_id = :cloudId ORDER BY mediastore_id")
    abstract suspend fun byCloudId(cloudId: String): List<LocalMediaEntity>

    @Query("SELECT * FROM local_media WHERE cloud_media_id = :cloudId ORDER BY mediastore_id")
    abstract fun observeByCloudId(cloudId: String): Flow<List<LocalMediaEntity>>

    @Query("SELECT COUNT(*) FROM local_media WHERE sha256 = :sha")
    abstract suspend fun countBySha(sha: String): Int

    @Query("SELECT * FROM local_media WHERE sha256 = :sha ORDER BY mediastore_id")
    abstract suspend fun bySha(sha: String): List<LocalMediaEntity>

    @Query("SELECT * FROM local_media WHERE relative_path = :relativePath AND display_name = :displayName LIMIT 1")
    abstract suspend fun findByPathAndName(relativePath: String, displayName: String): LocalMediaEntity?

    // ---- Speicher freigeben ----

    @Query(PolderSchemaSql.FREE_UP_CANDIDATES)
    abstract suspend fun freeUpCandidates(cutoff: Long, includeFavorites: Boolean, limit: Int): List<FreeUpCandidate>

    @Query(PolderSchemaSql.FREE_UP_STATS)
    abstract suspend fun freeUpStats(cutoff: Long, includeFavorites: Boolean): FreeUpStats

    @Query(PolderSchemaSql.VERIFIED_LOCAL_IDS)
    abstract suspend fun verifiedLocalIdsChunk(ids: List<Long>): List<Long>

    /** Welche der IDs haben (noch) eine geprüfte Cloud-Kopie? Beliebig viele IDs (in Stücken). */
    open suspend fun verifiedLocalIds(ids: List<Long>): Set<Long> {
        val out = HashSet<Long>()
        for (chunk in ids.distinct().chunked(CloudMediaDao.CHUNK)) out.addAll(verifiedLocalIdsChunk(chunk))
        return out
    }

    // ---- Sicherung ----

    /**
     * Kandidaten für die Sicherung, neueste zuerst, nur ohne Cloud-Verknüpfung.
     * [includeVideos] = false überspringt Videos (Einstellung „Videos nur beim Laden“).
     */
    @Query(PolderSchemaSql.BACKUP_CANDIDATES)
    abstract suspend fun backupCandidates(now: Long, includeVideos: Boolean, limit: Int): List<LocalMediaEntity>

    @Query("SELECT COUNT(*) FROM local_media WHERE backup_state IN ${PolderSchemaSql.PENDING_STATES} AND cloud_media_id IS NULL")
    abstract fun observePendingCount(): Flow<Int>

    @Query("SELECT COUNT(*) FROM local_media WHERE backup_state IN ${PolderSchemaSql.PENDING_STATES} AND cloud_media_id IS NULL")
    abstract suspend fun pendingCount(): Int

    /** Offene Dateien, die in diesem Lauf tatsächlich anstehen (ohne zurückgestellte Videos). */
    @Query(PolderSchemaSql.PENDING_COUNT)
    abstract suspend fun pendingCountFor(includeVideos: Boolean): Int

    /** Zurückgestellte Videos vorhanden? (→ Lauf beim Laden einplanen) */
    @Query(
        "SELECT COUNT(*) FROM local_media WHERE backup_state IN ${PolderSchemaSql.PENDING_STATES} " +
            "AND cloud_media_id IS NULL AND media_type = 'video'",
    )
    abstract suspend fun pendingVideoCount(): Int

    @Query("SELECT backup_state, COUNT(*) AS item_count FROM local_media GROUP BY backup_state")
    abstract fun observeStateCounts(): Flow<List<StateCountRow>>

    /** Zähler „gesichert“ (= verified), „auf dem Server“, offen, fehlgeschlagen, im Cloud-Papierkorb (H2). */
    @Query(PolderSchemaSql.BACKUP_COUNTS)
    abstract fun observeBackupCounts(): Flow<BackupCountsRow>

    @Query("SELECT * FROM local_media WHERE backup_state = 'FAILED' AND cloud_media_id IS NULL ORDER BY local_sort_millis DESC LIMIT :limit")
    abstract fun observeFailed(limit: Int): Flow<List<LocalMediaEntity>>

    /** Lokale Dateien, deren Cloud-Kopie im Papierkorb liegt (Liste „Wieder sichern“). */
    @Query(
        "SELECT * FROM local_media WHERE backup_state = 'SKIPPED' AND trashed_cloud_id IS NOT NULL " +
            "ORDER BY local_sort_millis DESC LIMIT :limit",
    )
    abstract fun observeTrashedInCloud(limit: Int): Flow<List<LocalMediaEntity>>

    @Query("SELECT DISTINCT trashed_cloud_id FROM local_media WHERE trashed_cloud_id IS NOT NULL AND mediastore_id IN (:ids)")
    abstract suspend fun trashedCloudIdsOf(ids: List<Long>): List<String>

    @Query("SELECT DISTINCT trashed_cloud_id FROM local_media WHERE trashed_cloud_id IS NOT NULL")
    abstract suspend fun allTrashedCloudIds(): List<String>

    @Query("UPDATE local_media SET backup_state = :state WHERE mediastore_id IN (:ids)")
    abstract suspend fun setState(ids: List<Long>, state: String)

    /** Hash gespeichert (Zustand QUEUED). [size]/[dateModified] = MediaStore-Werte beim Hashen. */
    @Query(
        "UPDATE local_media SET sha256 = :sha, hashed_size = :size, hashed_date_modified = :dateModified, " +
            "content_length = :contentLength, hashed_redacted = :redacted, backup_state = 'QUEUED' " +
            "WHERE mediastore_id = :id AND cloud_media_id IS NULL",
    )
    abstract suspend fun setHash(id: Long, sha: String, size: Long, dateModified: Long, contentLength: Long, redacted: Boolean)

    /**
     * Erfolgreich gesichert bzw. schon vorhanden → verknüpfen. Nur wenn der gespeicherte Hash noch passt
     * (sonst hat der Scanner die Datei inzwischen als geändert zurückgesetzt, N1).
     */
    @Query(
        "UPDATE local_media SET cloud_media_id = :cloudId, trashed_cloud_id = NULL, backup_state = 'UPLOADED', " +
            "attempts = 0, next_attempt_at = 0, last_error = NULL WHERE mediastore_id = :id AND sha256 = :sha",
    )
    abstract suspend fun linkCloud(id: Long, sha: String, cloudId: String): Int

    /** Verknüpft alle lokalen Dateien mit gleichem Hash (nur für Medien, die NICHT im Papierkorb liegen). */
    @Query(
        "UPDATE local_media SET cloud_media_id = :cloudId, trashed_cloud_id = NULL, backup_state = 'UPLOADED', " +
            "attempts = 0, next_attempt_at = 0, last_error = NULL " +
            "WHERE sha256 = :sha AND (cloud_media_id IS NULL OR cloud_media_id <> :cloudId)",
    )
    abstract suspend fun linkBySha(sha: String, cloudId: String)

    /**
     * Cloud-Medium mit diesem Hash liegt im Papierkorb → lokale Kopien NICHT verknüpfen/ausblenden,
     * sondern als SKIPPED („In der Cloud im Papierkorb“) sichtbar lassen (H1).
     */
    @Query(
        "UPDATE local_media SET cloud_media_id = NULL, trashed_cloud_id = :cloudId, backup_state = 'SKIPPED', " +
            "last_error = :reason WHERE sha256 = :sha AND (cloud_media_id = :cloudId OR cloud_media_id IS NULL)",
    )
    abstract suspend fun markTrashedInCloud(sha: String, cloudId: String, reason: String)

    @Query(
        "UPDATE local_media SET cloud_media_id = NULL, trashed_cloud_id = NULL, backup_state = 'SKIPPED', last_error = :reason " +
            "WHERE cloud_media_id IN (:cloudIds) OR trashed_cloud_id IN (:cloudIds)",
    )
    abstract suspend fun unlinkCloudChunk(cloudIds: List<String>, reason: String)

    /** Cloud-Medium endgültig gelöscht → lokale Kopie nicht erneut hochladen (in Stücken). */
    @Transaction
    open suspend fun unlinkCloud(cloudIds: List<String>, reason: String) {
        // zwei Listen je Anweisung → halbe Stückgröße
        for (chunk in cloudIds.chunked(CloudMediaDao.CHUNK / 2)) unlinkCloudChunk(chunk, reason)
    }

    @Query(
        "UPDATE local_media SET cloud_media_id = NULL, trashed_cloud_id = NULL, attempts = 0, next_attempt_at = 0, " +
            "last_error = NULL, backup_state = CASE WHEN sha256 IS NULL THEN 'NEW' ELSE 'QUEUED' END " +
            "WHERE cloud_media_id IN (:cloudIds) OR trashed_cloud_id IN (:cloudIds)",
    )
    abstract suspend fun requeueForCloudChunk(cloudIds: List<String>)

    /** Cloud-Medium dem Server unbekannt (Neusynchronisierung) → lokale Kopien wieder sichern (in Stücken). */
    @Transaction
    open suspend fun requeueForCloud(cloudIds: List<String>) {
        for (chunk in cloudIds.chunked(CloudMediaDao.CHUNK / 2)) requeueForCloudChunk(chunk)
    }

    /** Fehlgeschlagen mit Backoff – nur für noch nicht verknüpfte Dateien (M1). */
    @Query(
        "UPDATE local_media SET backup_state = 'FAILED', attempts = :attempts, next_attempt_at = :nextAttemptAt, " +
            "last_error = :error WHERE mediastore_id = :id AND cloud_media_id IS NULL",
    )
    abstract suspend fun markFailed(id: Long, error: String, attempts: Int, nextAttemptAt: Long)

    /** „Jetzt sichern“: Wartezeiten aller offenen Dateien aufheben (Fehlversuche bleiben gezählt). */
    @Query("UPDATE local_media SET next_attempt_at = 0 WHERE backup_state IN ${PolderSchemaSql.PENDING_STATES} AND cloud_media_id IS NULL AND next_attempt_at > 0")
    abstract suspend fun clearBackoff()

    /** Kurz zurückstellen (Netzfehler), ohne Fehlversuch zu zählen (M7). */
    @Query("UPDATE local_media SET next_attempt_at = :until WHERE mediastore_id = :id AND cloud_media_id IS NULL")
    abstract suspend fun defer(id: Long, until: Long)

    /** Hash ungültig (hash_mismatch / Datei geändert) → neu beginnen. */
    @Query(
        "UPDATE local_media SET sha256 = NULL, hashed_size = NULL, hashed_date_modified = NULL, content_length = NULL, " +
            "hashed_redacted = 0, backup_state = 'NEW' WHERE mediastore_id = :id AND cloud_media_id IS NULL",
    )
    abstract suspend fun resetHash(id: Long)

    /**
     * Geschwärzt gehashte, noch nicht verknüpfte Dateien neu hashen, sobald ACCESS_MEDIA_LOCATION vorliegt (N4).
     * Bereits verknüpfte bleiben unverändert (sonst entstünde ein Duplikat in der Cloud).
     */
    @Query(
        "UPDATE local_media SET sha256 = NULL, hashed_size = NULL, hashed_date_modified = NULL, content_length = NULL, " +
            "hashed_redacted = 0, backup_state = 'NEW' WHERE hashed_redacted = 1 AND cloud_media_id IS NULL " +
            "AND backup_state IN ${PolderSchemaSql.PENDING_STATES}",
    )
    abstract suspend fun resetRedactedHashes(): Int

    @Query(
        "UPDATE local_media SET backup_state = 'NEW', attempts = 0, next_attempt_at = 0 " +
            "WHERE backup_state IN ('FAILED', 'SKIPPED') AND cloud_media_id IS NULL",
    )
    abstract suspend fun retryFailedAndSkipped()

    @Query("UPDATE local_media SET backup_state = 'NEW', attempts = 0, next_attempt_at = 0 WHERE backup_state = 'FAILED' AND cloud_media_id IS NULL")
    abstract suspend fun retryFailed()

    /** Nach dem Zurückspielen: Hash + Verknüpfung direkt übernehmen (kein erneutes Hashen/Hochladen). */
    @Query(
        "UPDATE local_media SET sha256 = :sha, hashed_size = size, hashed_date_modified = date_modified, " +
            "content_length = size, hashed_redacted = 0, cloud_media_id = :cloudId, trashed_cloud_id = NULL, " +
            "backup_state = 'UPLOADED', last_error = NULL WHERE mediastore_id = :id",
    )
    abstract suspend fun markRestored(id: Long, sha: String, cloudId: String)

    /**
     * Kontowechsel (N8): Cloud-Bezüge lösen, Hashes der Gerätedateien behalten (kein Neu-Hashen der Bibliothek).
     */
    @Query(
        "UPDATE local_media SET cloud_media_id = NULL, trashed_cloud_id = NULL, attempts = 0, next_attempt_at = 0, " +
            "last_error = NULL, backup_state = CASE WHEN sha256 IS NULL THEN 'NEW' ELSE 'QUEUED' END",
    )
    abstract suspend fun resetCloudState()

    // ---- Kategorien ----

    @Query("UPDATE local_media SET category_key = :key, category_label = :label WHERE mediastore_id = :id")
    abstract suspend fun updateCategory(id: Long, key: String, label: String)

    @Query("SELECT * FROM local_media WHERE mediastore_id > :afterId ORDER BY mediastore_id LIMIT :limit")
    abstract suspend fun pageAfter(afterId: Long, limit: Int): List<LocalMediaEntity>
}
