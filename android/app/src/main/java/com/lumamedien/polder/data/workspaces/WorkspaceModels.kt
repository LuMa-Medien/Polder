package com.lumamedien.polder.data.workspaces

import com.lumamedien.polder.data.remote.dto.WorkspaceActivityDto
import com.lumamedien.polder.data.remote.dto.WorkspaceDto
import com.lumamedien.polder.data.remote.dto.WorkspaceLinkDto
import com.lumamedien.polder.util.MediaTime

/** Workspace, wie die Oberfläche ihn braucht (Zeiten als UTC-Millis). */
data class Workspace(
    val id: String,
    val name: String,
    /** null = Zielordner endgültig gelöscht (Links ungültig). */
    val folderId: String?,
    val folderName: String?,
    val folderPath: String?,
    val createdAt: Long?,
    val updatedAt: Long?,
    val activeLinks: Int,
) {
    val folderMissing: Boolean get() = folderId == null
}

/** Zustand eines Links aus Sicht des Eigentümers. */
enum class LinkStatus { ACTIVE, EXPIRED, REVOKED }

/** Öffentlicher Link zu einem Workspace. */
data class WorkspaceLink(
    val id: String,
    val label: String,
    val canUpload: Boolean,
    val canView: Boolean,
    val passwordProtected: Boolean,
    val expiresAt: Long?,
    val maxFileBytes: Long,
    val url: String,
    val createdAt: Long?,
    val revokedAt: Long?,
    val lastUsedAt: Long?,
    val uploadCount: Long,
    val uploadBytes: Long,
    /** Upload-Seite fragt Urhebernennung und Benutzernamen ab. */
    val attributionEnabled: Boolean = false,
    /** Nutzungsrecht, das Gäste vor dem Upload bestätigen müssen. */
    val usageRights: UsageRights = UsageRights.OFF,
) {
    fun status(now: Long): LinkStatus = when {
        revokedAt != null -> LinkStatus.REVOKED
        expiresAt != null && expiresAt <= now -> LinkStatus.EXPIRED
        else -> LinkStatus.ACTIVE
    }

    /** Änderbar ist nur ein nicht widerrufener Link (auch abgelaufene lassen sich verlängern). */
    val editable: Boolean get() = revokedAt == null

    val access: LinkAccess get() = LinkAccess.of(canUpload, canView)
}

/** Was Gäste mit einem Link dürfen (für Hinweistexte). */
enum class LinkAccess {
    /** Nur hochladen – der Inhalt bleibt verborgen. */
    UPLOAD_ONLY,

    /** Nur ansehen und herunterladen. */
    VIEW_ONLY,

    /** Hochladen und alles sehen. */
    UPLOAD_AND_VIEW,

    /** Weder noch – vom Server abgelehnt (`422`). */
    NONE;

    companion object {
        fun of(canUpload: Boolean, canView: Boolean): LinkAccess = when {
            canUpload && canView -> UPLOAD_AND_VIEW
            canUpload -> UPLOAD_ONLY
            canView -> VIEW_ONLY
            else -> NONE
        }
    }
}

/** Art eines Aktivitätseintrags. */
enum class ActivityAction(val api: String) {
    UPLOAD("upload"),
    DOWNLOAD("download"),
    ZIP("zip"),
    UNLOCK_FAILED("unlock_failed"),
    OTHER("");

    companion object {
        fun of(value: String): ActivityAction = entries.firstOrNull { it != OTHER && it.api == value } ?: OTHER
    }
}

data class WorkspaceActivity(
    val at: Long?,
    val linkId: String?,
    val linkLabel: String?,
    val action: ActivityAction,
    val name: String?,
    val size: Long?,
    val uploaderName: String?,
    /** Nur bei Uploads: Urhebernennung und Benutzernamen (null = nicht abgefragt bzw. nichts angegeben). */
    val attribution: Attribution? = null,
    /** Nur bei Uploads: Nutzungsrecht bestätigt. */
    val usageRightsAccepted: Boolean = false,
)

/** Workspace mit seinen Links (Detailansicht). */
data class WorkspaceDetail(val workspace: Workspace, val links: List<WorkspaceLink>)

/** Zusammenfassung über alle Links eines Workspace. */
data class WorkspaceStats(
    val activeLinks: Int,
    val uploadCount: Long,
    val uploadBytes: Long,
    val lastUsedAt: Long?,
) {
    companion object {
        fun of(links: List<WorkspaceLink>, now: Long): WorkspaceStats = WorkspaceStats(
            activeLinks = links.count { it.status(now) == LinkStatus.ACTIVE },
            uploadCount = links.sumOf { it.uploadCount },
            uploadBytes = links.sumOf { it.uploadBytes },
            lastUsedAt = links.mapNotNull { it.lastUsedAt }.maxOrNull(),
        )
    }
}

fun WorkspaceDto.toWorkspace(): Workspace = Workspace(
    id = id,
    name = name,
    folderId = folder?.id,
    folderName = folder?.name,
    folderPath = folder?.path,
    createdAt = MediaTime.parseIso(createdAt),
    updatedAt = MediaTime.parseIso(updatedAt),
    activeLinks = activeLinks,
)

fun WorkspaceLinkDto.toLink(): WorkspaceLink = WorkspaceLink(
    id = id,
    label = label,
    canUpload = canUpload,
    canView = canView,
    passwordProtected = passwordProtected,
    expiresAt = MediaTime.parseIso(expiresAt),
    maxFileBytes = maxFileBytes ?: WorkspaceRules.DEFAULT_MAX_FILE_BYTES,
    url = url,
    createdAt = MediaTime.parseIso(createdAt),
    revokedAt = MediaTime.parseIso(revokedAt),
    lastUsedAt = MediaTime.parseIso(lastUsedAt),
    uploadCount = uploadCount,
    uploadBytes = uploadBytes,
    attributionEnabled = attributionEnabled,
    usageRights = usageRights.toUsageRights(),
)

/** Aktive Links zuerst (in Serverreihenfolge), widerrufene danach – unabhängig davon, wie der Server sortiert. */
fun WorkspaceDto.toDetail(): WorkspaceDetail {
    val links = links.map { it.toLink() }
    return WorkspaceDetail(toWorkspace(), links.filter { it.revokedAt == null } + links.filter { it.revokedAt != null })
}

fun WorkspaceActivityDto.toActivity(): WorkspaceActivity = WorkspaceActivity(
    at = MediaTime.parseIso(at),
    linkId = linkId,
    linkLabel = linkLabel,
    action = ActivityAction.of(action),
    name = name,
    size = size,
    uploaderName = uploaderName?.takeIf { it.isNotBlank() },
    attribution = attribution?.toAttribution(),
    usageRightsAccepted = usageRightsAccepted,
)
