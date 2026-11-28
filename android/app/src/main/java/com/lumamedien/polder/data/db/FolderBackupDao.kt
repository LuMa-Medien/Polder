package com.lumamedien.polder.data.db

import androidx.room.Dao
import androidx.room.Insert
import androidx.room.OnConflictStrategy
import androidx.room.Query
import androidx.room.Transaction
import androidx.room.Upsert
import kotlinx.coroutines.flow.Flow

/** SQL der Ordnersicherung als Konstanten (DAO und JVM-Test nutzen dasselbe SQL). */
object FolderBackupSql {
    /**
     * Dateien, die jetzt hochgeladen werden dürfen, neueste zuerst. Archive/Programme (`deferred_ext = 1`) erst, wenn ihre
     * Änderungszeit höchstens :ageCutoff ist (siehe FolderBackupRules.ageCutoff). Parameter: folderId, now, ageCutoff, limit.
     */
    const val CANDIDATES =
        "SELECT * FROM folder_file WHERE folder_id = :folderId AND state IN ('PENDING', 'FAILED') " +
            "AND next_attempt_at <= :now AND (deferred_ext = 0 OR last_modified <= :ageCutoff) " +
            "ORDER BY last_modified DESC, id DESC LIMIT :limit"

    /** Zähler je Ordner: alle, gesichert, noch offen, fehlgeschlagen. */
    const val STATS =
        "SELECT folder_id AS folder_id, COUNT(*) AS file_count, " +
            "COALESCE(SUM(CASE WHEN state = 'UPLOADED' THEN 1 ELSE 0 END), 0) AS uploaded, " +
            "COALESCE(SUM(CASE WHEN state <> 'UPLOADED' THEN 1 ELSE 0 END), 0) AS pending, " +
            "COALESCE(SUM(CASE WHEN state = 'FAILED' THEN 1 ELSE 0 END), 0) AS failed " +
            "FROM folder_file GROUP BY folder_id"
}

@Dao
abstract class FolderBackupDao {

    // ---- Ordner ----

    @Insert(onConflict = OnConflictStrategy.IGNORE)
    abstract suspend fun insertFolder(folder: BackupFolderEntity): Long

    @Query("SELECT * FROM backup_folder ORDER BY added_at, id")
    abstract suspend fun folders(): List<BackupFolderEntity>

    @Query("SELECT * FROM backup_folder ORDER BY added_at, id")
    abstract fun observeFolders(): Flow<List<BackupFolderEntity>>

    @Query("SELECT * FROM backup_folder WHERE id = :id")
    abstract suspend fun folder(id: Long): BackupFolderEntity?

    @Query("SELECT * FROM backup_folder WHERE tree_uri = :treeUri LIMIT 1")
    abstract suspend fun folderByUri(treeUri: String): BackupFolderEntity?

    @Query("SELECT COUNT(*) FROM backup_folder")
    abstract suspend fun folderCount(): Int

    @Query("UPDATE backup_folder SET last_run_at = :at, last_error = :error WHERE id = :id")
    abstract suspend fun setFolderRun(id: Long, at: Long, error: String?)

    @Query("DELETE FROM folder_file WHERE folder_id = :folderId")
    abstract suspend fun deleteFilesOf(folderId: Long)

    @Query("DELETE FROM backup_folder WHERE id = :id")
    abstract suspend fun deleteFolderRow(id: Long)

    /** Ordner und seine Dateizeilen entfernen (die Dateien in der Cloud bleiben). */
    @Transaction
    open suspend fun removeFolder(id: Long) {
        deleteFilesOf(id)
        deleteFolderRow(id)
    }

    // ---- Dateien ----

    @Query("SELECT * FROM folder_file WHERE folder_id = :folderId")
    abstract suspend fun files(folderId: Long): List<BackupFileEntity>

    @Query("SELECT * FROM folder_file WHERE id = :id")
    abstract suspend fun file(id: Long): BackupFileEntity?

    @Upsert
    abstract suspend fun upsertFiles(items: List<BackupFileEntity>)

    @Query("DELETE FROM folder_file WHERE id IN (:ids)")
    abstract suspend fun deleteFileIdsChunk(ids: List<Long>)

    @Transaction
    open suspend fun deleteFileIds(ids: List<Long>) {
        for (chunk in ids.chunked(CloudMediaDao.CHUNK)) deleteFileIdsChunk(chunk)
    }

    @Query(FolderBackupSql.CANDIDATES)
    abstract suspend fun candidates(folderId: Long, now: Long, ageCutoff: Long, limit: Int): List<BackupFileEntity>

    @Query(
        "UPDATE folder_file SET sha256 = :sha256, hashed_size = :hashedSize, hashed_modified = :hashedModified, " +
            "content_length = :contentLength WHERE id = :id",
    )
    abstract suspend fun setHash(id: Long, sha256: String, hashedSize: Long, hashedModified: Long, contentLength: Long)

    @Query("UPDATE folder_file SET sha256 = NULL, hashed_size = NULL, hashed_modified = NULL, content_length = NULL WHERE id = :id")
    abstract suspend fun resetHash(id: Long)

    @Query(
        "UPDATE folder_file SET state = 'UPLOADED', remote_node_id = :nodeId, uploaded_at = :at, attempts = 0, " +
            "next_attempt_at = 0, last_error = NULL WHERE id = :id",
    )
    abstract suspend fun markUploaded(id: Long, nodeId: String?, at: Long)

    @Query("UPDATE folder_file SET state = 'FAILED', last_error = :error, attempts = :attempts, next_attempt_at = :nextAttemptAt WHERE id = :id")
    abstract suspend fun markFailed(id: Long, error: String, attempts: Int, nextAttemptAt: Long)

    /** Netzproblem: Datei kurz zurückstellen, ohne einen Fehlversuch zu zählen. */
    @Query("UPDATE folder_file SET next_attempt_at = :nextAttemptAt WHERE id = :id")
    abstract suspend fun defer(id: Long, nextAttemptAt: Long)

    /** „Jetzt sichern“: Wartezeiten aufheben. */
    @Query("UPDATE folder_file SET next_attempt_at = 0 WHERE state <> 'UPLOADED' AND next_attempt_at > 0")
    abstract suspend fun clearBackoff()

    // ---- Zähler ----

    @Query(FolderBackupSql.STATS)
    abstract fun observeStats(): Flow<List<FolderStatsRow>>

    /** Noch hochzuladende Dateien, die jetzt fällig sind (ohne Backoff, ohne zu junge Archive). */
    @Query(
        "SELECT COUNT(*) FROM folder_file WHERE state IN ('PENDING', 'FAILED') AND next_attempt_at <= :now " +
            "AND (deferred_ext = 0 OR last_modified <= :ageCutoff)",
    )
    abstract suspend fun readyCount(now: Long, ageCutoff: Long): Int
}
