package com.lumamedien.polder.data.remote.dto

import kotlinx.serialization.Serializable

// DTOs für Dateien, Freigaben, Einladungen, Kopplung und Geräte-Backups – exakt nach docs/API.md
// („Dateien“, „Freigaben“, „Geräte und Backups“). Unbekannte Felder werden ignoriert, fehlende erhalten Standardwerte.

@Serializable
data class SharedByDto(
    val id: Long? = null,
    val displayName: String? = null,
    val email: String? = null,
)

@Serializable
data class FileNodeDto(
    val id: String,
    val parentId: String? = null,
    /** file | folder */
    val kind: String = "file",
    val name: String = "",
    val size: Long = 0,
    val mimeType: String? = null,
    val sha256: String? = null,
    val versionId: String? = null,
    val modifiedAt: String? = null,
    val createdAt: String? = null,
    val updatedAt: String? = null,
    /** upload | web | android_backup | sync | google_drive | google_takeout */
    val origin: String? = null,
    /** Über einen Workspace-Link hochgeladen: Nachweis (Link, Name, Urhebernennung, Nutzungsrecht); sonst null. */
    val workspaceUpload: WorkspaceUploadDto? = null,
    val ownerId: Long? = null,
    /** owner | editor | viewer (Rolle des Anfragenden) */
    val role: String = "owner",
    val shared: Boolean = false,
    /** pending | stored | verified | failed (nur Dateien) */
    val backupState: String? = null,
    val trashedAt: String? = null,
    val purgeAt: String? = null,
    /** Nur Ordner in Listen. */
    val childCount: Int? = null,
    /** Nur in Suchergebnissen. */
    val path: String? = null,
    /** Nur in `GET /files/shared`. */
    val sharedBy: SharedByDto? = null,
    /** Vorschau (nur Dateien); null = keine Vorschau vorgesehen. */
    val preview: FilePreviewDto? = null,
) {
    val isFolder: Boolean get() = kind == "folder"
}

/**
 * `FileNode.preview` (docs/API.md „Vorschauen für Dateien“): [thumb]/[large] = false, solange die Erzeugung aussteht.
 * Projektion und Parameter wie bei Medien („360°-Aufnahmen“).
 */
@Serializable
data class FilePreviewDto(
    val thumb: Boolean = false,
    val large: Boolean = false,
    val width: Int? = null,
    val height: Int? = null,
    val durationMs: Long? = null,
    /** equirectangular | dual_fisheye | null */
    val projection: String? = null,
    val projectionParams: ProjectionParamsDto? = null,
    val videoCodec: String? = null,
    /** Abspielversionen (`lrv` | `generated`), nur bei Dateien mit [projection]. */
    val playback: List<PlaybackDto> = emptyList(),
)

@Serializable
data class PathEntryDto(val id: String, val name: String = "")

@Serializable
data class FolderChildrenResponse(
    val folder: FileNodeDto? = null,
    val path: List<PathEntryDto> = emptyList(),
    val items: List<FileNodeDto> = emptyList(),
    val nextCursor: String? = null,
)

/** Antwort mit Knotenliste (`/files/trash`, `/files/search`, `/files/shared`). */
@Serializable
data class FileListResponse(
    val items: List<FileNodeDto> = emptyList(),
    val nextCursor: String? = null,
)

@Serializable
data class CreateFolderRequest(
    val parentId: String? = null,
    val name: String,
    /** fail | reuse | rename */
    val onConflict: String? = null,
)

@Serializable
data class EnsureFolderRequest(
    val parentId: String? = null,
    /** z. B. „Geräte/Galaxy S24/Download“ */
    val path: String,
)

@Serializable
data class RestoreNodeRequest(
    /** rename | fail */
    val onConflict: String? = null,
)

/** `POST /files/uploads`; `parentId = null` (weggelassen) = Wurzel des Nutzers. */
@Serializable
data class FileUploadRequest(
    val sha256: String,
    val size: Long,
    val parentId: String? = null,
    val name: String,
    val modifiedAt: String? = null,
    val mimeType: String? = null,
    /** version | rename | fail */
    val onConflict: String? = null,
    val baseVersionId: String? = null,
    val origin: String? = null,
    val deviceName: String? = null,
)

/** Antwort auf `POST /files/uploads`: status = "exists" (file gesetzt) oder "upload" (uploadId/offset gesetzt). */
@Serializable
data class FileUploadResponse(
    val status: String,
    val file: FileNodeDto? = null,
    val uploadId: String? = null,
    val offset: Long = 0,
    val chunkSize: Long? = null,
    val expiresAt: String? = null,
) {
    val exists: Boolean get() = status == "exists"
}

@Serializable
data class FileEnvelope(val file: FileNodeDto)

// ---- Einladungen ----

@Serializable
data class InviterDto(
    val displayName: String? = null,
    val email: String? = null,
)

@Serializable
data class InvitationDto(
    val id: String,
    val folderName: String = "",
    /** viewer | editor */
    val role: String = "viewer",
    val invitedBy: InviterDto? = null,
    val invitedAt: String? = null,
    val expiresAt: String? = null,
)

@Serializable
data class InvitationsResponse(val invitations: List<InvitationDto> = emptyList())

@Serializable
data class AcceptTokenRequest(val token: String)

// ---- Kopplung und Geräte ----

@Serializable
data class PairInfoDto(
    val name: String = "",
    val platform: String = "",
    val kind: String = "",
    val hostname: String? = null,
    val expiresAt: String? = null,
)

@Serializable
data class PairApproveRequest(
    val code: String,
    val replacesDeviceId: String? = null,
)

@Serializable
data class DeviceBackupDto(
    val repoId: String? = null,
    val lastSuccessAt: String? = null,
    val lastRunStatus: String? = null,
    val nextDueAt: String? = null,
    val sizeBytes: Long = 0,
    val snapshotCount: Int = 0,
    val overdue: Boolean = false,
)

@Serializable
data class DeviceDto(
    val id: String,
    /** agent | app */
    val type: String = "agent",
    val name: String = "",
    /** windows | macos | linux | android | web */
    val platform: String = "",
    /** desktop | server | phone | browser */
    val kind: String = "",
    val hostname: String? = null,
    val online: Boolean = false,
    val lastSeenAt: String? = null,
    val backup: DeviceBackupDto? = null,
)

@Serializable
data class DevicesResponse(val devices: List<DeviceDto> = emptyList())

// ---- Backups durchsuchen (Passwort-Freischaltung) ----

@Serializable
data class BackupUnlockRequest(val password: String)

@Serializable
data class BackupUnlockResponse(
    val unlockToken: String,
    val expiresAt: String? = null,
)

@Serializable
data class SnapshotSummaryDto(
    val filesNew: Long = 0,
    val filesChanged: Long = 0,
    val dataAdded: Long = 0,
    val totalFilesProcessed: Long = 0,
    val totalBytesProcessed: Long = 0,
)

@Serializable
data class SnapshotDto(
    val id: String,
    val shortId: String? = null,
    val time: String? = null,
    val hostname: String? = null,
    val paths: List<String> = emptyList(),
    val tags: List<String> = emptyList(),
    val summary: SnapshotSummaryDto? = null,
)

@Serializable
data class SnapshotsResponse(val snapshots: List<SnapshotDto> = emptyList())

@Serializable
data class SnapshotEntryDto(
    val name: String = "",
    /** dir | file | symlink */
    val type: String = "file",
    val size: Long? = null,
    val mtime: String? = null,
    val path: String = "",
    /** Nur bei `ls` mit `depth > 1` an Ordnern: deren Inhalt (gleiche Form, rekursiv); fehlt bei [childrenTruncated]. */
    val children: List<SnapshotEntryDto>? = null,
    /** Ordner hat mehr als 500 Einträge: [children] fehlt, der Client fragt ihn einzeln an. */
    val childrenTruncated: Boolean = false,
)

@Serializable
data class SnapshotListingResponse(
    val path: String = "/",
    val entries: List<SnapshotEntryDto> = emptyList(),
    /** Antwort aus dem Ordnerbaum-Zwischenspeicher des Servers (`false`: direktes `ls`; `null`: älterer Server). */
    val cached: Boolean? = null,
)
