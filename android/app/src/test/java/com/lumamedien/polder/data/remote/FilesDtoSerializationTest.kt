package com.lumamedien.polder.data.remote

import com.lumamedien.polder.data.files.FileSortKey
import com.lumamedien.polder.data.files.FileSorting
import com.lumamedien.polder.data.files.PathEntry
import com.lumamedien.polder.data.files.buildCrumbs
import com.lumamedien.polder.data.files.toInvitation
import com.lumamedien.polder.data.files.toItem
import com.lumamedien.polder.data.remote.dto.BackupUnlockResponse
import com.lumamedien.polder.data.remote.dto.CreateFolderRequest
import com.lumamedien.polder.data.remote.dto.DevicesResponse
import com.lumamedien.polder.data.remote.dto.EnsureFolderRequest
import com.lumamedien.polder.data.remote.dto.FileListResponse
import com.lumamedien.polder.data.remote.dto.FileNodeDto
import com.lumamedien.polder.data.remote.dto.FileUploadRequest
import com.lumamedien.polder.data.remote.dto.FileUploadResponse
import com.lumamedien.polder.data.remote.dto.FolderChildrenResponse
import com.lumamedien.polder.data.remote.dto.InvitationsResponse
import com.lumamedien.polder.data.remote.dto.PairInfoDto
import com.lumamedien.polder.data.remote.dto.SnapshotListingResponse
import com.lumamedien.polder.data.remote.dto.SnapshotsResponse
import kotlinx.serialization.encodeToString
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.put
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** DTOs und Abbildungen der Dateien-Endpunkte gegen die Beispiele aus docs/API.md. */
class FilesDtoSerializationTest {

    private val json = Json {
        ignoreUnknownKeys = true
        explicitNulls = false
        coerceInputValues = true
        encodeDefaults = true
        isLenient = true
    }

    private val fileJson = """
        {
          "id": "n1", "parentId": "f1", "kind": "file",
          "name": "Rechnung.pdf", "size": 123456, "mimeType": "application/pdf",
          "sha256": "abc", "versionId": "v1", "modifiedAt": "2026-10-01T08:00:00Z",
          "createdAt": "2026-10-01T08:00:01Z", "updatedAt": "2026-10-02T08:00:00Z",
          "origin": "upload", "ownerId": 1, "role": "editor", "shared": true,
          "backupState": "verified", "trashedAt": null, "purgeAt": null, "childCount": null,
          "unbekannt": 1
        }
    """.trimIndent()

    @Test
    fun fileNodeIsParsedAndMapped() {
        val dto = json.decodeFromString<FileNodeDto>(fileJson)
        assertEquals("n1", dto.id)
        assertFalse(dto.isFolder)
        val item = dto.toItem()
        assertEquals("Rechnung.pdf", item.name)
        assertEquals(123456L, item.size)
        assertEquals("v1", item.versionId)
        assertTrue(item.canEdit)
        assertTrue(item.shared)
        assertEquals(1_790_841_600_000L, item.modifiedAt)
        assertNull(item.trashedAt)
    }

    @Test
    fun viewerCannotEdit() {
        val item = json.decodeFromString<FileNodeDto>(fileJson.replace("\"editor\"", "\"viewer\"")).toItem()
        assertFalse(item.canEdit)
    }

    @Test
    fun folderWithNullSizeUsesDefaults() {
        val dto = json.decodeFromString<FileNodeDto>(
            """{"id":"f1","parentId":null,"kind":"folder","name":"Belege","size":null,"mimeType":null,"role":"owner","childCount":3}""",
        )
        assertTrue(dto.isFolder)
        assertEquals(0L, dto.size)
        assertEquals(3, dto.toItem().childCount)
        assertTrue(dto.toItem().isFolder)
    }

    @Test
    fun childrenResponseWithPath() {
        val r = json.decodeFromString<FolderChildrenResponse>(
            """{"folder":{"id":"f2","kind":"folder","name":"2026"},"path":[{"id":"root","name":"Meine Dateien"},{"id":"f1","name":"Belege"},{"id":"f2","name":"2026"}],"items":[],"nextCursor":null}""",
        )
        val folder = r.folder!!.toItem()
        val crumbs = buildCrumbs(r.path.map { PathEntry(it.id, it.name) }, folder)
        assertEquals(listOf("Belege", "2026"), crumbs.map { it.name })
    }

    @Test
    fun crumbsAddTheFolderItselfIfMissing() {
        val folder = json.decodeFromString<FileNodeDto>("""{"id":"f2","kind":"folder","name":"2026"}""").toItem()
        assertEquals(listOf("Belege", "2026"), buildCrumbs(listOf(PathEntry("f1", "Belege")), folder).map { it.name })
        assertEquals(listOf("2026"), buildCrumbs(emptyList(), folder).map { it.name })
        assertTrue(buildCrumbs(emptyList(), null).isEmpty())
    }

    @Test
    fun uploadResponses() {
        val exists = json.decodeFromString<FileUploadResponse>("""{"status":"exists","file":$fileJson}""")
        assertTrue(exists.exists)
        assertEquals("n1", exists.file?.id)
        val upload = json.decodeFromString<FileUploadResponse>(
            """{"status":"upload","uploadId":"u1","offset":0,"chunkSize":8388608,"expiresAt":"2026-10-08T08:00:00Z"}""",
        )
        assertFalse(upload.exists)
        assertEquals("u1", upload.uploadId)
        assertEquals(8388608L, upload.chunkSize)
    }

    @Test
    fun uploadRequestUsesVersionConflictAndOmitsNulls() {
        val body = json.encodeToString(
            FileUploadRequest(sha256 = "abc", size = 3, parentId = "f1", name = "a.txt", onConflict = "version", origin = "android_backup", deviceName = "Galaxy"),
        )
        val obj = json.parseToJsonElement(body).jsonObject
        assertEquals("version", (obj["onConflict"] as JsonPrimitive).content)
        assertEquals("android_backup", (obj["origin"] as JsonPrimitive).content)
        assertFalse("baseVersionId nicht senden", obj.containsKey("baseVersionId"))
        assertFalse(obj.containsKey("modifiedAt"))
    }

    @Test
    fun rootParentIsOmittedInCreateRequests() {
        val folder = json.parseToJsonElement(json.encodeToString(CreateFolderRequest(parentId = null, name = "Neu"))).jsonObject
        assertFalse(folder.containsKey("parentId"))
        val ensure = json.parseToJsonElement(json.encodeToString(EnsureFolderRequest(path = "Geräte/Galaxy S24/Download"))).jsonObject
        assertEquals("Geräte/Galaxy S24/Download", (ensure["path"] as JsonPrimitive).content)
    }

    @Test
    fun moveToRootSendsExplicitNull() {
        // PATCH /files/nodes/{id}: „parentId: null“ = in die Wurzel verschieben (kein Weglassen)
        val body: JsonObject = buildJsonObject { put("parentId", null as String?) }
        assertEquals(JsonNull, body["parentId"])
        assertEquals("""{"parentId":null}""", body.toString())
        val rename = buildJsonObject { put("name", "Neu.txt") }
        assertEquals("""{"name":"Neu.txt"}""", rename.toString())
    }

    @Test
    fun listResponses() {
        val r = json.decodeFromString<FileListResponse>("""{"items":[{"id":"a","kind":"file","name":"x","sharedBy":{"id":2,"displayName":"Lisa","email":"l@x.de"}}]}""")
        assertEquals("Lisa", r.items[0].toItem().sharedBy)
        val noName = json.decodeFromString<FileListResponse>("""{"items":[{"id":"a","kind":"file","name":"x","sharedBy":{"id":2,"displayName":"","email":"l@x.de"}}]}""")
        assertEquals("l@x.de", noName.items[0].toItem().sharedBy)
    }

    @Test
    fun invitations() {
        val r = json.decodeFromString<InvitationsResponse>(
            """{"invitations":[{"id":"i1","folderName":"Urlaub","role":"editor","invitedBy":{"displayName":"Max","email":"m@x.de"},"invitedAt":"2026-10-01T08:00:00Z","expiresAt":"2026-10-31T08:00:00Z"}]}""",
        )
        val inv = r.invitations[0].toInvitation()
        assertEquals("Urlaub", inv.folderName)
        assertEquals("editor", inv.role)
        assertEquals("Max", inv.inviter)
        assertEquals("m@x.de", inv.inviterEmail)
        assertEquals(1_793_433_600_000L, inv.expiresAt)
    }

    @Test
    fun pairInfoAndDevices() {
        val info = json.decodeFromString<PairInfoDto>("""{"name":"Arbeits-PC","platform":"windows","kind":"desktop","hostname":"DESKTOP-1","expiresAt":"2026-10-16T12:15:00Z"}""")
        assertEquals("Arbeits-PC", info.name)
        assertEquals("DESKTOP-1", info.hostname)
        val devices = json.decodeFromString<DevicesResponse>(
            """{"devices":[{"id":"d1","type":"agent","name":"PC","platform":"windows","kind":"desktop","online":true,"backup":{"repoId":"r1","lastSuccessAt":"2026-10-16T01:00:00Z","sizeBytes":123,"snapshotCount":40,"overdue":false}},{"id":"d2","type":"app","name":"Handy","platform":"android","kind":"phone","backup":null}]}""",
        )
        assertEquals(40, devices.devices[0].backup?.snapshotCount)
        assertNull(devices.devices[1].backup)
    }

    @Test
    fun snapshotsAndListing() {
        val unlock = json.decodeFromString<BackupUnlockResponse>("""{"unlockToken":"lbu_abc","expiresAt":"2026-10-16T12:15:00Z"}""")
        assertEquals("lbu_abc", unlock.unlockToken)
        val snaps = json.decodeFromString<SnapshotsResponse>(
            """{"snapshots":[{"id":"abcdef0123","shortId":"abcdef01","time":"2026-10-16T01:00:00Z","hostname":"pc","paths":["/C"],"tags":["polder"],"summary":{"filesNew":1,"filesChanged":2,"dataAdded":3,"totalFilesProcessed":400,"totalBytesProcessed":5000}}]}""",
        )
        assertEquals(400L, snaps.snapshots[0].summary?.totalFilesProcessed)
        val ls = json.decodeFromString<SnapshotListingResponse>(
            """{"path":"/etc","entries":[{"name":"nginx","type":"dir","size":0,"mtime":"2026-10-01T00:00:00Z","path":"/etc/nginx"},{"name":"hosts","type":"file","size":120,"mtime":"2026-10-01T00:00:00Z","path":"/etc/hosts"}]}""",
        )
        assertEquals("dir", ls.entries[0].type)
        assertEquals("/etc/hosts", ls.entries[1].path)
    }

    @Test
    fun listingWithChildren() {
        // ls mit depth=2 (docs/API.md „Schnelles Durchsuchen“): children, childrenTruncated, cached
        val ls = json.decodeFromString<SnapshotListingResponse>(
            """{"path":"/","cached":true,"entries":[
              {"name":"etc","type":"dir","size":null,"mtime":null,"path":"/etc","children":[{"name":"hosts","type":"file","size":1,"mtime":null,"path":"/etc/hosts"}]},
              {"name":"var","type":"dir","size":null,"mtime":null,"path":"/var","childrenTruncated":true}
            ]}""",
        )
        assertEquals(true, ls.cached)
        assertEquals("/etc/hosts", ls.entries[0].children?.single()?.path)
        assertNull(ls.entries[1].children)
        assertEquals(true, ls.entries[1].childrenTruncated)
        // Älterer Server ohne die Felder
        val old = json.decodeFromString<SnapshotListingResponse>("""{"path":"/","entries":[{"name":"etc","type":"dir","path":"/etc"}]}""")
        assertNull(old.cached)
        assertNull(old.entries[0].children)
        assertEquals(false, old.entries[0].childrenTruncated)
    }

    @Test
    fun sortingKeepsFoldersFirst() {
        val items = json.decodeFromString<FileListResponse>(
            """{"items":[
              {"id":"1","kind":"file","name":"b.txt","size":5,"modifiedAt":"2026-10-03T00:00:00Z"},
              {"id":"2","kind":"folder","name":"Zeta"},
              {"id":"3","kind":"file","name":"A.txt","size":50,"modifiedAt":"2026-10-01T00:00:00Z"},
              {"id":"4","kind":"folder","name":"alpha"}
            ]}""",
        ).items.map { it.toItem() }
        assertEquals(listOf("alpha", "Zeta", "A.txt", "b.txt"), FileSorting.sort(items, FileSortKey.NAME, false).map { it.name })
        assertEquals(listOf("Zeta", "alpha", "b.txt", "A.txt"), FileSorting.sort(items, FileSortKey.NAME, true).map { it.name })
        assertEquals(listOf("A.txt", "b.txt"), FileSorting.sort(items, FileSortKey.SIZE, true).filter { !it.isFolder }.map { it.name })
        assertEquals(listOf("b.txt", "A.txt"), FileSorting.sort(items, FileSortKey.SIZE, false).filter { !it.isFolder }.map { it.name })
        assertEquals(listOf("A.txt", "b.txt"), FileSorting.sort(items, FileSortKey.MODIFIED, false).filter { !it.isFolder }.map { it.name })
        assertEquals(listOf("b.txt", "A.txt"), FileSorting.sort(items, FileSortKey.MODIFIED, true).filter { !it.isFolder }.map { it.name })
    }
}
