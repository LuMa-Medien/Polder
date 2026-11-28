package com.lumamedien.polder.data.remote.dto

import kotlinx.serialization.Serializable

// DTOs der Workspace-Verwaltung – exakt nach docs/API.md „Workspaces (öffentliche Links zu einem Ordner)“, Teil
// „Verwaltung“. Unbekannte Felder werden ignoriert, fehlende erhalten Standardwerte. Anfragen mit ausdrücklichem
// `null` (Passwort entfernen, Ablauf entfernen, neuer Ordner) baut [com.lumamedien.polder.data.workspaces.WorkspaceBodies]
// als JsonObject, weil der Json-Konverter `null` sonst weglässt.

/** Zielordner eines Workspace; `null` im Workspace, wenn der Ordner endgültig gelöscht wurde. */
@Serializable
data class WorkspaceFolderDto(
    val id: String,
    val name: String = "",
    /** z. B. „/Workspaces/Hochzeit Anna & Ben“ */
    val path: String? = null,
)

/** Workspace; in `GET /workspaces/{id}` zusätzlich mit [links]. */
@Serializable
data class WorkspaceDto(
    val id: String,
    val name: String = "",
    val folder: WorkspaceFolderDto? = null,
    val createdAt: String? = null,
    val updatedAt: String? = null,
    val activeLinks: Int = 0,
    /** Nur in der Detailantwort (aktive zuerst, widerrufene danach). */
    val links: List<WorkspaceLinkDto> = emptyList(),
)

@Serializable
data class WorkspacesResponse(val workspaces: List<WorkspaceDto> = emptyList())

@Serializable
data class WorkspaceLinkDto(
    val id: String,
    val workspaceId: String? = null,
    val label: String = "",
    val canUpload: Boolean = false,
    val canView: Boolean = false,
    val passwordProtected: Boolean = false,
    val expiresAt: String? = null,
    val maxFileBytes: Long? = null,
    /** Vollständiger Link (`…/#/w/lws_…`), jederzeit wieder abrufbar. */
    val url: String = "",
    val createdAt: String? = null,
    val revokedAt: String? = null,
    val lastUsedAt: String? = null,
    val uploadCount: Long = 0,
    val uploadBytes: Long = 0,
    /** Upload-Seite fragt Urhebernennung und Benutzernamen (Instagram, TikTok, weitere Plattform) ab. */
    val attributionEnabled: Boolean = false,
    /** Nutzungsrecht, das Gäste vor dem Upload bestätigen müssen; fehlt bei älteren Servern. */
    val usageRights: UsageRightsDto? = null,
)

/** `WorkspaceLink.usageRights` bzw. Anfragefeld; [text] 20…4000 Zeichen Klartext. */
@Serializable
data class UsageRightsDto(
    val enabled: Boolean = false,
    val text: String? = null,
)

/** `POST /workspaces/{id}/links`; weggelassene Felder (null) = Standard des Servers (kein Passwort, kein Ablauf, 5 GiB). */
@Serializable
data class CreateWorkspaceLinkRequest(
    val label: String,
    val canUpload: Boolean,
    val canView: Boolean,
    val password: String? = null,
    val expiresAt: String? = null,
    val maxFileBytes: Long? = null,
    /** null (weggelassen) = Standard des Servers (aus). */
    val attributionEnabled: Boolean? = null,
    /** null (weggelassen) = kein Nutzungsrecht einholen. */
    val usageRights: UsageRightsDto? = null,
)

@Serializable
data class WorkspaceActivityDto(
    val at: String? = null,
    val linkId: String? = null,
    val linkLabel: String? = null,
    /** upload | download | zip | unlock_failed */
    val action: String = "",
    val name: String? = null,
    val size: Long? = null,
    val uploaderName: String? = null,
    /** Nur bei `upload`: Angaben zur Urhebernennung (null = nicht abgefragt bzw. nichts angegeben). */
    val attribution: AttributionDto? = null,
    /** Nur bei `upload`: Nutzungsrecht bestätigt. */
    val usageRightsAccepted: Boolean = false,
)

@Serializable
data class WorkspaceActivityResponse(val items: List<WorkspaceActivityDto> = emptyList())

// ---- Urhebernennung und Nutzungsrechte (docs/API.md „Urhebernennung und Nutzungsrechte bei Link-Uploads“) ----

/** Angaben des Hochladenden; Benutzernamen ohne führendes `@`. */
@Serializable
data class AttributionDto(
    /** „Veröffentlichung nur mit Urhebernennung“ angekreuzt. */
    val creditRequired: Boolean = false,
    val instagram: String? = null,
    val tiktok: String? = null,
    val other: String? = null,
)

/** Nachweis des bestätigten Nutzungsrechts; [text] (Volltext) nur in `GET /files/nodes/{id}/workspace-upload`. */
@Serializable
data class UploadUsageRightsDto(
    val accepted: Boolean = false,
    /** SHA-256 (hex) des bestätigten Textes. */
    val textId: String? = null,
    val text: String? = null,
)

/**
 * `FileNode.workspaceUpload` bzw. Antwort von `GET /files/nodes/{id}/workspace-upload`: Herkunft einer über einen
 * Workspace-Link hochgeladenen Datei (bleibt gespeichert, solange die Datei existiert).
 */
@Serializable
data class WorkspaceUploadDto(
    val at: String? = null,
    val workspaceId: String? = null,
    val linkLabel: String? = null,
    val uploaderName: String? = null,
    val attribution: AttributionDto? = null,
    val usageRights: UploadUsageRightsDto? = null,
)
