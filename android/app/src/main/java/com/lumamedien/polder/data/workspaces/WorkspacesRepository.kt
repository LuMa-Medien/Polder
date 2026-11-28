package com.lumamedien.polder.data.workspaces

import com.lumamedien.polder.data.remote.ApiClient
import com.lumamedien.polder.data.remote.dto.CreateWorkspaceLinkRequest
import com.lumamedien.polder.data.remote.dto.UsageRightsDto
import com.lumamedien.polder.util.MediaTime
import kotlinx.serialization.json.JsonObject
import javax.inject.Inject
import javax.inject.Singleton

/** Neuer Link (Eingaben aus dem Dialog, bereits geprüft). */
data class NewLink(
    val label: String,
    val canUpload: Boolean,
    val canView: Boolean,
    /** null = kein Passwortschutz. */
    val password: String?,
    /** UTC-Millis; null = läuft nie ab. */
    val expiresAt: Long?,
    val maxFileBytes: Long,
    /** Upload-Seite fragt Urhebernennung ab. */
    val attributionEnabled: Boolean = false,
    /** Text des Nutzungsrechts, das Gäste bestätigen müssen; null = kein Nutzungsrecht einholen. */
    val usageRightsText: String? = null,
)

/**
 * Verwaltung der Workspaces (docs/API.md „Workspaces“, Teil „Verwaltung“): Liste, anlegen, umbenennen, löschen;
 * Links anlegen, ändern, widerrufen; Aktivität. Die öffentliche Seite ist Web – die App öffnet Links im Browser.
 * Alle Fehler kommen als `ApiException` an (fremde IDs → 404).
 */
@Singleton
class WorkspacesRepository @Inject constructor(private val apiClient: ApiClient) {

    /** Neueste zuerst. */
    suspend fun list(): List<Workspace> = apiClient.call { workspaces() }.workspaces.map { it.toWorkspace() }

    suspend fun detail(id: String): WorkspaceDetail = apiClient.call { workspace(id) }.toDetail()

    /** [folderId] = null → der Server legt „/Workspaces/<name>“ an. */
    suspend fun create(name: String, folderId: String?): Workspace =
        apiClient.call { createWorkspace(WorkspaceBodies.create(name, folderId)) }.toWorkspace()

    /** Ändert nur den Namen des Workspace, nicht den des Ordners. */
    suspend fun rename(id: String, name: String): Workspace =
        apiClient.call { patchWorkspace(id, WorkspaceBodies.rename(name)) }.toWorkspace()

    /** Löscht den Workspace und widerruft alle Links; der Ordner und sein Inhalt bleiben. */
    suspend fun delete(id: String) = apiClient.callUnit { deleteWorkspace(id) }

    suspend fun createLink(workspaceId: String, link: NewLink): WorkspaceLink = apiClient.call {
        createWorkspaceLink(
            workspaceId,
            CreateWorkspaceLinkRequest(
                label = link.label.trim(),
                canUpload = link.canUpload,
                canView = link.canView,
                password = link.password,
                expiresAt = link.expiresAt?.let { MediaTime.formatIso(it) },
                maxFileBytes = link.maxFileBytes,
                attributionEnabled = link.attributionEnabled,
                usageRights = link.usageRightsText?.let { UsageRightsDto(enabled = true, text = AttributionRules.normalizeText(it)) },
            ),
        )
    }.toLink()

    /** Einzelne Änderung eines aktiven Links ([body] aus [WorkspaceBodies]). */
    suspend fun updateLink(linkId: String, body: JsonObject): WorkspaceLink =
        apiClient.call { patchWorkspaceLink(linkId, body) }.toLink()

    suspend fun revokeLink(linkId: String) = apiClient.callUnit { revokeWorkspaceLink(linkId) }

    suspend fun activity(workspaceId: String): List<WorkspaceActivity> =
        apiClient.call { workspaceActivity(workspaceId, ACTIVITY_LIMIT) }.items.map { it.toActivity() }

    /**
     * Nachweis zu einer über einen Workspace-Link hochgeladenen Datei inkl. Volltext des bestätigten Nutzungsrechts
     * (`GET /files/nodes/{id}/workspace-upload`; auch im Papierkorb, dort nur für den Eigentümer).
     */
    suspend fun uploadRecord(nodeId: String): WorkspaceUpload =
        apiClient.call { fileWorkspaceUpload(nodeId) }.toWorkspaceUpload()

    private companion object {
        const val ACTIVITY_LIMIT = 100
    }
}
