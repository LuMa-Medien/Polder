package com.lumamedien.polder.data.db

import androidx.room.ColumnInfo
import androidx.room.Entity
import androidx.room.Index
import androidx.room.PrimaryKey

/** Zustand einer Datei in der Ordnersicherung. */
enum class FolderFileState {
    /** Neu oder geändert – noch hochzuladen (evtl. wartet sie auf das Mindestalter, siehe FolderBackupRules). */
    PENDING,

    /** Aktueller Stand liegt in der Cloud. */
    UPLOADED,

    /** Letzter Versuch fehlgeschlagen (Backoff in `next_attempt_at`). */
    FAILED,
}

/** Vom Nutzer gewählter Ordner (Storage Access Framework, dauerhafte Leseberechtigung auf [treeUri]). */
@Entity(
    tableName = "backup_folder",
    indices = [Index(value = ["tree_uri"], unique = true)],
)
data class BackupFolderEntity(
    @PrimaryKey(autoGenerate = true) @ColumnInfo(name = "id") val id: Long = 0,
    @ColumnInfo(name = "tree_uri") val treeUri: String,
    /** Ordnername wie in der Cloud (`Geräte/<Gerät>/<display_name>/…`), unter den Ordnern eindeutig. */
    @ColumnInfo(name = "display_name") val displayName: String,
    @ColumnInfo(name = "added_at") val addedAt: Long,
    @ColumnInfo(name = "last_run_at") val lastRunAt: Long? = null,
    @ColumnInfo(name = "last_error") val lastError: String? = null,
)

/**
 * Datei in einem gesicherten Ordner: Erkennung von Neuem/Geändertem (Größe + Änderungszeit), SHA-256 und Ergebnis.
 * Lokal gelöschte Dateien verschwinden hier beim nächsten vollständigen Scan, bleiben aber in der Cloud.
 */
@Entity(
    tableName = "folder_file",
    indices = [
        Index(value = ["folder_id", "relative_path"], unique = true),
        Index("state"),
    ],
)
data class BackupFileEntity(
    @PrimaryKey(autoGenerate = true) @ColumnInfo(name = "id") val id: Long = 0,
    @ColumnInfo(name = "folder_id") val folderId: Long,
    /** Pfad unterhalb des gewählten Ordners, mit „/“ getrennt (z. B. `Fotos/2026/a.pdf`). */
    @ColumnInfo(name = "relative_path") val relativePath: String,
    /** Dokument-URI (aus dem Baum-URI abgeleitet) zum Lesen. */
    @ColumnInfo(name = "uri") val uri: String,
    @ColumnInfo(name = "size") val size: Long,
    /** Änderungszeit (Millis), 0 = unbekannt. */
    @ColumnInfo(name = "last_modified") val lastModified: Long,
    @ColumnInfo(name = "mime_type") val mimeType: String? = null,
    /** Archiv/Programm (siehe FolderBackupRules): erst ab Mindestalter sichern. */
    @ColumnInfo(name = "deferred_ext", defaultValue = "0") val deferredExt: Boolean = false,
    @ColumnInfo(name = "sha256") val sha256: String? = null,
    /** Größe/Änderungszeit beim Hashen – weichen sie ab, wird neu gehasht. */
    @ColumnInfo(name = "hashed_size") val hashedSize: Long? = null,
    @ColumnInfo(name = "hashed_modified") val hashedModified: Long? = null,
    /** Tatsächlich gehashte Bytes – wird als Upload-Größe gesendet. */
    @ColumnInfo(name = "content_length") val contentLength: Long? = null,
    @ColumnInfo(name = "remote_node_id") val remoteNodeId: String? = null,
    @ColumnInfo(name = "state") val state: FolderFileState = FolderFileState.PENDING,
    @ColumnInfo(name = "attempts", defaultValue = "0") val attempts: Int = 0,
    /** Frühester nächster Versuch nach Fehler oder Netzproblem (Millis). */
    @ColumnInfo(name = "next_attempt_at", defaultValue = "0") val nextAttemptAt: Long = 0,
    @ColumnInfo(name = "last_error") val lastError: String? = null,
    @ColumnInfo(name = "uploaded_at") val uploadedAt: Long? = null,
)

/** Zähler je gesichertem Ordner (siehe [FolderBackupSql.STATS]). */
data class FolderStatsRow(
    @ColumnInfo(name = "folder_id") val folderId: Long,
    @ColumnInfo(name = "file_count") val fileCount: Int,
    @ColumnInfo(name = "uploaded") val uploaded: Int,
    /** Noch nicht gesichert (inkl. Fehlgeschlagene und wartende Archive). */
    @ColumnInfo(name = "pending") val pending: Int,
    @ColumnInfo(name = "failed") val failed: Int,
)
