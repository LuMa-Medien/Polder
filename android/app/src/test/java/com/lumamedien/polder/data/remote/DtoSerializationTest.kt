package com.lumamedien.polder.data.remote

import com.lumamedien.polder.data.remote.dto.AlbumDto
import com.lumamedien.polder.data.remote.dto.AuthResponse
import com.lumamedien.polder.data.remote.dto.BatchRequest
import com.lumamedien.polder.data.remote.dto.CreateUploadRequest
import com.lumamedien.polder.data.remote.dto.CreateUploadResponse
import com.lumamedien.polder.data.remote.dto.GoogleAuthRequest
import com.lumamedien.polder.data.remote.dto.MediaCheckResponse
import com.lumamedien.polder.data.remote.dto.MediaDto
import com.lumamedien.polder.data.remote.dto.PacksResponse
import com.lumamedien.polder.data.remote.dto.PersonDto
import com.lumamedien.polder.data.remote.dto.SessionsResponse
import com.lumamedien.polder.data.remote.dto.SourceRulesResponse
import com.lumamedien.polder.data.remote.dto.SyncChangesResponse
import com.lumamedien.polder.data.remote.dto.UploadMetaDto
import com.lumamedien.polder.data.remote.dto.UploadSourceDto
import com.lumamedien.polder.data.remote.dto.UserDto
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.boolean
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** DTOs gegen die Beispiel-JSONs aus docs/API.md (Kommentare entfernt). */
class DtoSerializationTest {

    // Gleiche Konfiguration wie AppModule.json()
    private val json = Json {
        ignoreUnknownKeys = true
        explicitNulls = false
        coerceInputValues = true
        encodeDefaults = true
        isLenient = true
    }

    private val mediaJson = """
        {
          "id": "6a1f0c1e-9d1b-4c55-8a7e-0d6b3c2f1a10",
          "sha256": "ABCDEF0123",
          "mediaType": "image",
          "mimeType": "image/jpeg",
          "isRaw": false,
          "fileExt": "jpg",
          "size": 3456789,
          "width": 4000, "height": 3000,
          "durationMs": null,
          "takenAt": "2024-05-01T08:00:00Z",
          "takenAtOffsetMin": 120,
          "takenAtSource": "exif",
          "latitude": 48.1, "longitude": 11.5, "altitude": 520.0,
          "description": null,
          "isFavorite": false,
          "archivedAt": null,
          "trashedAt": null,
          "purgeAt": null,
          "backupState": "verified",
          "previews": { "thumb": true, "large": false },
          "sources": [
            {
              "id": "11111111-1111-1111-1111-111111111111",
              "origin": "device",
              "deviceName": "Galaxy S24",
              "relativePath": "DCIM/Camera/",
              "bucketDisplayName": "Camera",
              "ownerPackageName": "com.sec.android.app.camera",
              "originalFilename": "20240501_100000.jpg",
              "takeoutPath": null, "takeoutAlbum": null, "takeoutDeviceFolder": null,
              "isPrimary": true,
              "createdAt": "2024-05-01T08:01:00Z"
            }
          ],
          "albumIds": ["22222222-2222-2222-2222-222222222222"],
          "personIds": ["33333333-3333-3333-3333-333333333333"],
          "links": [ { "kind": "edited_from", "mediaId": "44444444-4444-4444-4444-444444444444", "direction": "out" } ],
          "createdAt": "2024-05-01T08:01:00Z", "updatedAt": "2024-05-01T08:02:00Z",
          "somethingNew": { "nested": true }
        }
    """.trimIndent()

    @Test
    fun mediaFromApiExample() {
        val m = json.decodeFromString(MediaDto.serializer(), mediaJson)
        assertEquals("6a1f0c1e-9d1b-4c55-8a7e-0d6b3c2f1a10", m.id)
        assertEquals("image", m.mediaType)
        assertEquals(4000, m.width)
        assertNull(m.durationMs)
        assertEquals(120, m.takenAtOffsetMin)
        assertEquals(520.0, m.altitude!!, 0.0)
        assertEquals("verified", m.backupState)
        assertTrue(m.previews.thumb)
        assertFalse(m.previews.large)
        assertEquals(1, m.sources.size)
        assertTrue(m.sources[0].isPrimary)
        assertEquals("DCIM/Camera/", m.sources[0].relativePath)
        assertNull(m.sources[0].takeoutAlbum)
        assertEquals("edited_from", m.links[0].kind)
        assertEquals("out", m.links[0].direction)
        assertEquals(listOf("22222222-2222-2222-2222-222222222222"), m.albumIds)
    }

    @Test
    fun mediaMinimalUsesDefaults() {
        val m = json.decodeFromString(MediaDto.serializer(), """{"id":"x","sha256":"y"}""")
        assertEquals("pending", m.backupState)
        assertTrue(m.sources.isEmpty())
        assertFalse(m.isFavorite)
    }

    @Test
    fun userAndAuth() {
        val u = json.decodeFromString(
            UserDto.serializer(),
            """{ "id": 1, "email": "a@b.de", "displayName": "Max", "avatarUrl": null, "isAdmin": false, "status": "active" }""",
        )
        assertEquals(1L, u.id)
        assertEquals("Max", u.displayName)
        val auth = json.decodeFromString(
            AuthResponse.serializer(),
            """{ "token": "lmc_abc", "expiresAt": "2025-01-01T00:00:00Z", "user": { "id": 2, "email": "c@d.de" } }""",
        )
        assertEquals("lmc_abc", auth.token)
        assertEquals("active", auth.user.status)
    }

    @Test
    fun googleAuthRequestBody() {
        val body = json.encodeToString(GoogleAuthRequest.serializer(), GoogleAuthRequest("eyJ", "Galaxy S24", "SM-S921B", "1.0.0"))
        val obj = json.parseToJsonElement(body).jsonObject
        assertEquals("eyJ", obj["idToken"]!!.jsonPrimitive.content)
        assertEquals("Galaxy S24", obj["deviceName"]!!.jsonPrimitive.content)
        assertEquals("SM-S921B", obj["deviceModel"]!!.jsonPrimitive.content)
        assertEquals("1.0.0", obj["appVersion"]!!.jsonPrimitive.content)
    }

    @Test
    fun createUploadRequestMatchesApi() {
        val req = CreateUploadRequest(
            sha256 = "hex",
            size = 3456789,
            source = UploadSourceDto(
                originalFilename = "20240501_100000.jpg", relativePath = "DCIM/Camera/", bucketDisplayName = "Camera",
                ownerPackageName = "com.sec.android.app.camera", mediastoreId = 1234, dateAdded = 1714550400,
                dateModified = 1714550400, deviceName = "Galaxy S24",
            ),
            meta = UploadMetaDto(
                mediaType = "image", mimeType = "image/jpeg", width = 4000, height = 3000, durationMs = null,
                takenAt = "2024-05-01T08:00:00Z", takenAtOffsetMin = 120, takenAtSource = "exif",
                latitude = 48.1, longitude = 11.5, altitude = 520.0, isFavorite = false,
            ),
        )
        val obj = json.parseToJsonElement(json.encodeToString(CreateUploadRequest.serializer(), req)).jsonObject
        assertEquals("hex", obj["sha256"]!!.jsonPrimitive.content)
        val source = obj["source"]!!.jsonObject
        assertEquals("1234", source["mediastoreId"]!!.jsonPrimitive.content)
        assertEquals("1714550400", source["dateAdded"]!!.jsonPrimitive.content)
        val meta = obj["meta"]!!.jsonObject
        assertEquals("exif", meta["takenAtSource"]!!.jsonPrimitive.content)
        // null-Felder werden weggelassen, Standardwerte (isFavorite=false) gesendet
        assertFalse(meta.containsKey("durationMs"))
        assertFalse(meta["isFavorite"]!!.jsonPrimitive.boolean)
    }

    @Test
    fun createUploadResponses() {
        val exists = json.decodeFromString(CreateUploadResponse.serializer(), """{ "status": "exists", "media": $mediaJson }""")
        assertTrue(exists.exists)
        assertEquals("6a1f0c1e-9d1b-4c55-8a7e-0d6b3c2f1a10", exists.media!!.id)
        val upload = json.decodeFromString(
            CreateUploadResponse.serializer(),
            """{ "status": "upload", "uploadId": "u1", "offset": 1024, "chunkSize": 8388608, "expiresAt": "2024-05-08T08:00:00Z" }""",
        )
        assertFalse(upload.exists)
        assertEquals("u1", upload.uploadId)
        assertEquals(1024L, upload.offset)
        assertEquals(8388608L, upload.chunkSize)
    }

    @Test
    fun checkResponse() {
        val r = json.decodeFromString(MediaCheckResponse.serializer(), """{ "existing": { "abc": "m1" } }""")
        assertEquals("m1", r.existing["abc"])
    }

    @Test
    fun syncChanges() {
        val r = json.decodeFromString(
            SyncChangesResponse.serializer(),
            """
            { "cursor": "12890", "hasMore": false, "media": [$mediaJson], "deletedMedia": ["d1"],
              "albums": [ { "id": "a1", "origin": "google_takeout", "title": "Urlaub 2019", "description": null,
                            "mediaCount": 120, "coverMediaId": "c1", "createdAt": "2024-01-01T00:00:00Z", "updatedAt": "2024-01-01T00:00:00Z" } ],
              "deletedAlbums": [], "people": [ { "id": "p1", "name": "Lisa", "mediaCount": 40, "coverMediaId": "c2" } ],
              "deletedPeople": ["p0"], "sourceRulesVersion": "v7" }
            """.trimIndent(),
        )
        assertEquals("12890", r.cursor)
        assertFalse(r.hasMore)
        assertEquals(1, r.media.size)
        assertEquals(listOf("d1"), r.deletedMedia)
        assertEquals("Urlaub 2019", r.albums[0].title)
        assertEquals("Lisa", r.people[0].name)
        assertEquals("v7", r.sourceRulesVersion)
    }

    @Test
    fun albumPersonPacksSessionsRules() {
        val album = json.decodeFromString(AlbumDto.serializer(), """{ "id": "a", "title": "T", "mediaCount": 3 }""")
        assertEquals(3, album.mediaCount)
        val person = json.decodeFromString(PersonDto.serializer(), """{ "id": "p", "name": "N", "mediaCount": 1, "coverMediaId": null }""")
        assertNull(person.coverMediaId)
        val packs = json.decodeFromString(
            PacksResponse.serializer(),
            """{ "packs": [ { "id": "k", "period": "2024-05", "variant": "thumb", "segment": 1, "entryCount": 812, "size": 15234567, "createdAt": "x" } ] }""",
        )
        assertEquals("2024-05", packs.packs[0].period)
        assertEquals(812, packs.packs[0].entryCount)
        val sessions = json.decodeFromString(
            SessionsResponse.serializer(),
            """{ "sessions": [ { "id": "s", "deviceName": "Pixel", "deviceModel": "P8", "appVersion": "1.0.0", "createdAt": "a", "lastUsedAt": "b", "expiresAt": "c", "current": true } ] }""",
        )
        assertTrue(sessions.sessions[0].current)
        val rules = json.decodeFromString(
            SourceRulesResponse.serializer(),
            """{ "version": "v1", "rules": [ { "priority": 100, "categoryKey": "whatsapp", "label": "WhatsApp", "field": "ownerPackageName", "pattern": "^com\\.whatsapp(\\.w4b)?$" } ] }""",
        )
        assertEquals("^com\\.whatsapp(\\.w4b)?$", rules.rules[0].pattern)
    }

    @Test
    fun batchRequestBody() {
        val body = json.parseToJsonElement(json.encodeToString(BatchRequest.serializer(), BatchRequest(listOf("a", "b"), "trash"))) as JsonObject
        assertEquals("trash", body["action"]!!.jsonPrimitive.content)
    }

    @Test
    fun errorBodies() {
        val e = ApiErrorParser.parse(403, """{ "error": { "code": "account_pending", "message": "Konto wartet auf Freischaltung" } }""")
        assertEquals(ApiException.ACCOUNT_PENDING, e.code)
        assertEquals("Konto wartet auf Freischaltung", e.message)
        assertEquals(403, e.httpStatus)

        val m1 = ApiErrorParser.parse(409, """{ "error": { "code": "offset_mismatch", "message": "x" }, "offset": 4096 }""")
        assertEquals(4096L, m1.serverOffset)
        val m2 = ApiErrorParser.parse(409, """{ "error": { "code": "offset_mismatch", "message": "x", "offset": 8192 } }""")
        assertEquals(8192L, m2.serverOffset)

        val v = ApiErrorParser.parse(422, """{ "error": { "code": "validation_failed", "message": "x", "fields": { "size": "zu groß" } } }""")
        assertEquals(mapOf("size" to "zu groß"), v.fieldErrors)

        val s = ApiErrorParser.parse(503, "", "120")
        assertEquals(ApiException.STORAGE_UNAVAILABLE, s.code)
        assertEquals(120L, s.retryAfterSeconds)
        assertTrue(s.isTransient)

        val garbage = ApiErrorParser.parse(500, "<html>")
        assertEquals(ApiException.INTERNAL, garbage.code)
        assertFalse(ApiErrorParser.parse(404, null).isTransient)
    }
}
