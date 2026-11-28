package com.lumamedien.polder.data.remote

import com.lumamedien.polder.data.remote.dto.CreateWorkspaceLinkRequest
import com.lumamedien.polder.data.remote.dto.WorkspaceActivityResponse
import com.lumamedien.polder.data.remote.dto.WorkspaceDto
import com.lumamedien.polder.data.remote.dto.WorkspaceLinkDto
import com.lumamedien.polder.data.remote.dto.WorkspacesResponse
import com.lumamedien.polder.data.workspaces.ActivityAction
import com.lumamedien.polder.data.workspaces.LinkAccess
import com.lumamedien.polder.data.workspaces.LinkStatus
import com.lumamedien.polder.data.workspaces.WorkspaceRules
import com.lumamedien.polder.data.workspaces.WorkspaceStats
import com.lumamedien.polder.data.workspaces.toActivity
import com.lumamedien.polder.data.workspaces.toDetail
import com.lumamedien.polder.data.workspaces.toLink
import com.lumamedien.polder.data.workspaces.toWorkspace
import com.lumamedien.polder.util.MediaTime
import kotlinx.serialization.encodeToString
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.jsonObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** DTOs und Abbildungen der Workspace-Verwaltung gegen die Beispiele aus docs/API.md. */
class WorkspaceDtoSerializationTest {

    // Wie AppModules.json()
    private val json = Json {
        ignoreUnknownKeys = true
        explicitNulls = false
        coerceInputValues = true
        encodeDefaults = true
        isLenient = true
    }

    private val linkJson = """
        { "id": "l1", "workspaceId": "w1", "label": "Gäste", "canUpload": true, "canView": false,
          "passwordProtected": true, "expiresAt": "2026-12-24T22:59:59Z", "maxFileBytes": 5368709120,
          "url": "https://polder.example.org/#/w/lws_abc",
          "createdAt": "2026-11-01T10:00:00Z", "revokedAt": null, "lastUsedAt": "2026-11-01T12:00:00Z",
          "uploadCount": 12, "uploadBytes": 123456789, "kuenftigesFeld": 1 }
    """.trimIndent()

    @Test
    fun `Workspace-Liste wird gelesen`() {
        val body = """
            { "workspaces": [
              { "id": "w1", "name": "Hochzeit Anna & Ben",
                "folder": { "id": "f1", "name": "Hochzeit Anna & Ben", "path": "/Workspaces/Hochzeit Anna & Ben" },
                "createdAt": "2026-11-01T10:00:00Z", "updatedAt": "2026-11-01T11:00:00Z", "activeLinks": 2 },
              { "id": "w2", "name": "Alt", "folder": null, "createdAt": "2026-10-01T10:00:00Z", "updatedAt": "2026-10-01T10:00:00Z", "activeLinks": 0 }
            ] }
        """.trimIndent()
        val list = json.decodeFromString<WorkspacesResponse>(body).workspaces.map { it.toWorkspace() }
        assertEquals(2, list.size)
        val first = list[0]
        assertEquals("Hochzeit Anna & Ben", first.name)
        assertEquals("f1", first.folderId)
        assertEquals("/Workspaces/Hochzeit Anna & Ben", first.folderPath)
        assertEquals(2, first.activeLinks)
        assertEquals(MediaTime.parseIso("2026-11-01T10:00:00Z"), first.createdAt)
        assertFalse(first.folderMissing)
        assertTrue(list[1].folderMissing)
        assertNull(list[1].folderName)
    }

    @Test
    fun `Link wird vollständig abgebildet`() {
        val link = json.decodeFromString<WorkspaceLinkDto>(linkJson).toLink()
        assertEquals("Gäste", link.label)
        assertTrue(link.canUpload)
        assertFalse(link.canView)
        assertTrue(link.passwordProtected)
        assertEquals(5_368_709_120L, link.maxFileBytes)
        assertEquals("https://polder.example.org/#/w/lws_abc", link.url)
        assertEquals(12L, link.uploadCount)
        assertEquals(123_456_789L, link.uploadBytes)
        assertNull(link.revokedAt)
        assertEquals(MediaTime.parseIso("2026-12-24T22:59:59Z"), link.expiresAt)
        assertEquals(LinkAccess.UPLOAD_ONLY, link.access)
        assertTrue(link.editable)
    }

    @Test
    fun `fehlende Felder erhalten Standardwerte`() {
        val link = json.decodeFromString<WorkspaceLinkDto>("""{ "id": "l9" }""").toLink()
        assertEquals(WorkspaceRules.DEFAULT_MAX_FILE_BYTES, link.maxFileBytes)
        assertEquals(0L, link.uploadCount)
        assertNull(link.expiresAt)
        assertEquals(LinkAccess.NONE, link.access)
    }

    @Test
    fun `Detail ordnet aktive vor widerrufenen Links`() {
        val body = """
            { "id": "w1", "name": "W", "folder": { "id": "f1", "name": "W", "path": "/Workspaces/W" }, "activeLinks": 1,
              "links": [
                { "id": "old", "label": "Alt", "canUpload": true, "canView": false, "url": "u1", "revokedAt": "2026-10-01T00:00:00Z" },
                { "id": "new", "label": "Neu", "canUpload": false, "canView": true, "url": "u2", "revokedAt": null }
              ] }
        """.trimIndent()
        val detail = json.decodeFromString<WorkspaceDto>(body).toDetail()
        assertEquals(listOf("new", "old"), detail.links.map { it.id })
        assertEquals("w1", detail.workspace.id)
        assertFalse(detail.links[1].editable)
    }

    @Test
    fun `Liste ohne links-Feld ergibt leere Links`() {
        val ws = json.decodeFromString<WorkspaceDto>("""{ "id": "w1", "name": "W" }""")
        assertTrue(ws.links.isEmpty())
        assertNull(ws.folder)
    }

    @Test
    fun `Status eines Links`() {
        val base = json.decodeFromString<WorkspaceLinkDto>(linkJson).toLink()
        val expiry = base.expiresAt!!
        assertEquals(LinkStatus.ACTIVE, base.status(expiry - 1))
        assertEquals(LinkStatus.EXPIRED, base.status(expiry))
        assertEquals(LinkStatus.REVOKED, base.copy(revokedAt = 1L).status(expiry - 1))
        assertEquals(LinkStatus.ACTIVE, base.copy(expiresAt = null).status(Long.MAX_VALUE))
    }

    @Test
    fun `Statistik summiert über alle Links`() {
        val a = json.decodeFromString<WorkspaceLinkDto>(linkJson).toLink()
        val b = a.copy(id = "l2", uploadCount = 3, uploadBytes = 1000, lastUsedAt = a.lastUsedAt!! + 5000, revokedAt = 10L)
        val stats = WorkspaceStats.of(listOf(a, b), now = a.expiresAt!! - 1)
        assertEquals(1, stats.activeLinks)
        assertEquals(15L, stats.uploadCount)
        assertEquals(123_457_789L, stats.uploadBytes)
        assertEquals(b.lastUsedAt, stats.lastUsedAt)
        assertNull(WorkspaceStats.of(emptyList(), 0).lastUsedAt)
    }

    @Test
    fun `Aktivität wird gelesen, unbekannte Aktion wird OTHER`() {
        val body = """
            { "items": [
              { "at": "2026-11-01T12:00:00Z", "linkId": "l1", "linkLabel": "Gäste", "action": "upload", "name": "Foto.jpg", "size": 2048, "uploaderName": "Anna" },
              { "at": "2026-11-01T11:00:00Z", "linkId": "l1", "linkLabel": "Gäste", "action": "unlock_failed", "name": null, "size": null, "uploaderName": null },
              { "at": "2026-11-01T10:00:00Z", "action": "zip" },
              { "at": "2026-11-01T09:00:00Z", "action": "download", "uploaderName": "  " },
              { "action": "etwas_neues" }
            ] }
        """.trimIndent()
        val items = json.decodeFromString<WorkspaceActivityResponse>(body).items.map { it.toActivity() }
        assertEquals(
            listOf(ActivityAction.UPLOAD, ActivityAction.UNLOCK_FAILED, ActivityAction.ZIP, ActivityAction.DOWNLOAD, ActivityAction.OTHER),
            items.map { it.action },
        )
        assertEquals("Foto.jpg", items[0].name)
        assertEquals(2048L, items[0].size)
        assertEquals("Anna", items[0].uploaderName)
        assertNull(items[1].name)
        assertNull(items[3].uploaderName)
        assertNull(items[4].at)
    }

    @Test
    fun `neuer Link lässt nicht gesetzte Felder weg`() {
        val minimal = json.encodeToString(CreateWorkspaceLinkRequest(label = "Gäste", canUpload = true, canView = false))
        val obj = json.parseToJsonElement(minimal).jsonObject
        assertEquals(setOf("label", "canUpload", "canView"), obj.keys)

        val full = json.encodeToString(
            CreateWorkspaceLinkRequest("Gäste", true, true, password = "geheim123", expiresAt = "2026-12-24T22:59:59Z", maxFileBytes = 1024),
        )
        val keys = json.parseToJsonElement(full).jsonObject.keys
        assertEquals(setOf("label", "canUpload", "canView", "password", "expiresAt", "maxFileBytes"), keys)
    }
}
