package com.lumamedien.polder.data.workspaces

import com.lumamedien.polder.data.files.toItem
import com.lumamedien.polder.data.remote.dto.CreateWorkspaceLinkRequest
import com.lumamedien.polder.data.remote.dto.FileNodeDto
import com.lumamedien.polder.data.remote.dto.UsageRightsDto
import com.lumamedien.polder.data.remote.dto.WorkspaceActivityResponse
import com.lumamedien.polder.data.remote.dto.WorkspaceLinkDto
import com.lumamedien.polder.data.remote.dto.WorkspaceUploadDto
import com.lumamedien.polder.util.MediaTime
import kotlinx.serialization.encodeToString
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.jsonObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** Urhebernennung und Nutzungsrechte bei Link-Uploads: DTOs, Regeln, Bodies, Profil-Links (docs/API.md). */
class WorkspaceAttributionTest {

    // Wie AppModules.json()
    private val json = Json {
        ignoreUnknownKeys = true
        explicitNulls = false
        coerceInputValues = true
        encodeDefaults = true
        isLenient = true
    }

    // ---- DTOs ----

    @Test
    fun `Link mit Urhebernennung und Nutzungsrecht wird gelesen`() {
        val link = json.decodeFromString<WorkspaceLinkDto>(
            """
            { "id": "l1", "label": "Gäste", "canUpload": true, "canView": false, "url": "https://x/#/w/lws_a",
              "attributionEnabled": true, "usageRights": { "enabled": true, "text": "Ich bestätige, dass ich darf." } }
            """.trimIndent(),
        ).toLink()
        assertTrue(link.attributionEnabled)
        assertTrue(link.usageRights.enabled)
        assertEquals("Ich bestätige, dass ich darf.", link.usageRights.text)
    }

    @Test
    fun `Link ohne die neuen Felder bzw mit null-Text ist aus`() {
        val old = json.decodeFromString<WorkspaceLinkDto>("""{ "id": "l1" }""").toLink()
        assertFalse(old.attributionEnabled)
        assertEquals(UsageRights.OFF, old.usageRights)
        val off = json.decodeFromString<WorkspaceLinkDto>(
            """{ "id": "l1", "attributionEnabled": false, "usageRights": { "enabled": false, "text": null } }""",
        ).toLink()
        assertEquals(UsageRights.OFF, off.usageRights)
    }

    @Test
    fun `Aktivität zeigt Urheber und bestätigtes Nutzungsrecht`() {
        val items = json.decodeFromString<WorkspaceActivityResponse>(
            """
            { "items": [
              { "at": "2026-11-01T12:00:00Z", "action": "upload", "name": "a.jpg", "size": 1,
                "attribution": { "creditRequired": true, "instagram": "@max.mtb", "tiktok": null, "other": "Max" },
                "usageRightsAccepted": true },
              { "action": "upload", "name": "b.jpg", "attribution": { "creditRequired": false }, "usageRightsAccepted": false },
              { "action": "download", "name": "c.jpg" }
            ] }
            """.trimIndent(),
        ).items.map { it.toActivity() }
        val first = items[0].attribution!!
        assertTrue(first.creditRequired)
        assertEquals("max.mtb", first.instagram)
        assertNull(first.tiktok)
        assertEquals(listOf(CreatorNetwork.INSTAGRAM, CreatorNetwork.OTHER), first.handles.map { it.network })
        assertEquals(listOf("@max.mtb", "Max"), first.handles.map { it.display })
        assertTrue(items[0].usageRightsAccepted)
        // Weder Nennung verlangt noch Benutzernamen → nichts anzuzeigen
        assertNull(items[1].attribution)
        assertFalse(items[1].usageRightsAccepted)
        assertNull(items[2].attribution)
    }

    @Test
    fun `FileNode trägt den Nachweis eines Link-Uploads`() {
        val item = json.decodeFromString<FileNodeDto>(
            """
            { "id": "n1", "kind": "file", "name": "Foto (2).jpg", "origin": "workspace",
              "workspaceUpload": { "at": "2026-11-01T12:00:00Z", "workspaceId": "w1", "linkLabel": "Gäste",
                "uploaderName": "Max", "attribution": { "creditRequired": true, "instagram": "max.mtb", "tiktok": "max_tt", "other": null },
                "usageRights": { "accepted": true, "textId": "ab12" } } }
            """.trimIndent(),
        ).toItem()
        val upload = item.workspaceUpload!!
        assertEquals(MediaTime.parseIso("2026-11-01T12:00:00Z"), upload.at)
        assertEquals("Gäste", upload.linkLabel)
        assertEquals("Max", upload.uploaderName)
        assertTrue(upload.usageRightsAccepted)
        assertEquals("ab12", upload.usageTextId)
        assertNull(upload.usageText)
        assertEquals(
            listOf("https://www.instagram.com/max.mtb/", "https://www.tiktok.com/@max_tt"),
            upload.attribution!!.handles.map { it.url },
        )

        val plain = json.decodeFromString<FileNodeDto>("""{ "id": "n2", "name": "a.pdf", "workspaceUpload": null }""").toItem()
        assertNull(plain.workspaceUpload)
    }

    @Test
    fun `Nachweis mit Volltext aus GET workspace-upload`() {
        val upload = json.decodeFromString<WorkspaceUploadDto>(
            """
            { "at": "2026-11-01T12:00:00Z", "workspaceId": "w1", "linkLabel": "Gäste", "uploaderName": "",
              "attribution": null, "usageRights": { "accepted": true, "textId": "ab12", "text": "Zeile 1\nZeile 2" } }
            """.trimIndent(),
        ).toWorkspaceUpload()
        assertNull(upload.uploaderName)
        assertNull(upload.attribution)
        assertEquals("Zeile 1\nZeile 2", upload.usageText)
        val none = json.decodeFromString<WorkspaceUploadDto>("""{ "usageRights": { "accepted": false, "textId": null } }""").toWorkspaceUpload()
        assertFalse(none.usageRightsAccepted)
        assertNull(none.usageTextId)
    }

    // ---- Vorgabetext und Prüfung ----

    @Test
    fun `Vorgabetext setzt den Anzeigenamen ein`() {
        val text = AttributionRules.defaultText(" Max ", "m@example.org", "dem Inhaber")
        assertTrue(text.startsWith("Ich bestätige, dass ich die hochgeladenen Inhalte selbst erstellt habe"))
        assertTrue(text.contains("Ich räume Max unentgeltlich ein einfaches"))
        assertTrue(text.endsWith("Abgebildete Personen sind mit der Veröffentlichung einverstanden."))
        assertFalse(text.contains("<"))
        assertNull(AttributionRules.checkText(text))

        assertTrue(AttributionRules.defaultText("  ", "m@example.org", "dem Inhaber").contains("Ich räume m@example.org unentgeltlich"))
        assertTrue(AttributionRules.defaultText(null, null, "dem Inhaber dieses Links").contains("Ich räume dem Inhaber dieses Links unentgeltlich"))
    }

    @Test
    fun `Text 20 bis 4000 Zeichen`() {
        assertEquals(UsageTextProblem.TOO_SHORT, AttributionRules.checkText(""))
        assertEquals(UsageTextProblem.TOO_SHORT, AttributionRules.checkText("a".repeat(19)))
        // Leerraum am Rand zählt nicht
        assertEquals(UsageTextProblem.TOO_SHORT, AttributionRules.checkText("   " + "a".repeat(19) + "\n\n"))
        assertNull(AttributionRules.checkText("a".repeat(20)))
        assertNull(AttributionRules.checkText("a".repeat(4000)))
        assertEquals(UsageTextProblem.TOO_LONG, AttributionRules.checkText("a".repeat(4001)))
        // Zeichen, nicht UTF-16-Einheiten
        assertNull(AttributionRules.checkText("📷".repeat(4000)))
        assertEquals(UsageTextProblem.TOO_LONG, AttributionRules.checkText("📷".repeat(4001)))
        assertEquals(20, AttributionRules.textLength("  " + "📷".repeat(20) + " "))
    }

    @Test
    fun `Text ist Klartext mit Zeilenumbrüchen`() {
        assertNull(AttributionRules.checkText("Erste Zeile des Textes\nZweite Zeile\r\nDritte\tmit Tab"))
        assertNull(AttributionRules.checkText("Preis a < b und <3 sind erlaubt, kein Tag"))
        assertEquals(UsageTextProblem.HTML, AttributionRules.checkText("Ich bestätige <b>alles</b> hiermit"))
        assertEquals(UsageTextProblem.HTML, AttributionRules.checkText("Ich bestätige alles hiermit </p>"))
        assertEquals(UsageTextProblem.HTML, AttributionRules.checkText("Ich bestätige alles <!-- x --> hier"))
        assertEquals(UsageTextProblem.HTML, AttributionRules.checkText("Ich räume <Anzeigename> ein Recht ein"))
        assertEquals(UsageTextProblem.CONTROL_CHARS, AttributionRules.checkText("Ich bestätige alles\u0000 hiermit"))
        assertEquals("a\nb\nc", AttributionRules.normalizeText(" a\r\nb\rc \n"))
    }

    // ---- Bodies ----

    @Test
    fun `PATCH-Bodies für Urhebernennung und Nutzungsrecht`() {
        assertEquals(JsonObject(mapOf("attributionEnabled" to JsonPrimitive(true))), WorkspaceBodies.linkAttribution(true))
        assertEquals(setOf("attributionEnabled"), WorkspaceBodies.linkAttribution(false).keys)

        val on = WorkspaceBodies.linkUsageRights(true, "  Ich bestätige das hier.\r\nZweite Zeile ")
        assertEquals(setOf("usageRights"), on.keys)
        val rights = on["usageRights"]!!.jsonObject
        assertEquals(JsonPrimitive(true), rights["enabled"])
        assertEquals(JsonPrimitive("Ich bestätige das hier.\nZweite Zeile"), rights["text"])

        // Ausschalten: gespeicherter Text geht unverändert mit, ohne Text fehlt das Feld (nie ausdrückliches null)
        val offWithText = WorkspaceBodies.linkUsageRights(false, "Bisheriger Text des Rechts")["usageRights"]!!.jsonObject
        assertEquals(JsonPrimitive(false), offWithText["enabled"])
        assertEquals(JsonPrimitive("Bisheriger Text des Rechts"), offWithText["text"])
        val offWithout = WorkspaceBodies.linkUsageRights(false, null)["usageRights"]!!.jsonObject
        assertEquals(setOf("enabled"), offWithout.keys)
    }

    @Test(expected = IllegalArgumentException::class)
    fun `Einschalten ohne Text ist ein Programmfehler`() {
        WorkspaceBodies.linkUsageRights(true, "  ")
    }

    @Test
    fun `POST neuer Link mit Urhebernennung und Nutzungsrecht`() {
        val body = json.parseToJsonElement(
            json.encodeToString(
                CreateWorkspaceLinkRequest(
                    "Gäste", canUpload = true, canView = false,
                    attributionEnabled = true, usageRights = UsageRightsDto(enabled = true, text = "Ich bestätige das hier."),
                ),
            ),
        ).jsonObject
        assertEquals(setOf("label", "canUpload", "canView", "attributionEnabled", "usageRights"), body.keys)
        assertEquals(JsonPrimitive(true), body["attributionEnabled"])
        assertEquals(JsonPrimitive("Ich bestätige das hier."), body["usageRights"]!!.jsonObject["text"])

        // Ohne Nutzungsrecht fehlt das Feld ganz
        val plain = json.parseToJsonElement(
            json.encodeToString(CreateWorkspaceLinkRequest("Gäste", true, false, attributionEnabled = false)),
        ).jsonObject
        assertEquals(setOf("label", "canUpload", "canView", "attributionEnabled"), plain.keys)
        assertEquals(JsonPrimitive(false), plain["attributionEnabled"])
    }

    // ---- Benutzernamen und Profil-Links ----

    @Test
    fun `Benutzernamen ohne führendes @`() {
        assertEquals("max.mtb", AttributionRules.normalizeHandle(" @max.mtb "))
        assertEquals("max", AttributionRules.normalizeHandle("max"))
        assertNull(AttributionRules.normalizeHandle(" @ "))
        assertNull(AttributionRules.normalizeHandle(""))
        assertNull(AttributionRules.normalizeHandle(null))
    }

    @Test
    fun `Profil-Links nur für gültige Benutzernamen`() {
        assertEquals("https://www.instagram.com/max.mtb/", AttributionRules.profileUrl(CreatorNetwork.INSTAGRAM, "@max.mtb"))
        assertEquals("https://www.instagram.com/a/", AttributionRules.profileUrl(CreatorNetwork.INSTAGRAM, "a"))
        assertNull(AttributionRules.profileUrl(CreatorNetwork.INSTAGRAM, "a".repeat(31)))
        assertNull(AttributionRules.profileUrl(CreatorNetwork.INSTAGRAM, "max/../evil"))
        assertNull(AttributionRules.profileUrl(CreatorNetwork.INSTAGRAM, "max mtb"))
        assertNull(AttributionRules.profileUrl(CreatorNetwork.INSTAGRAM, "max?x=1"))

        assertEquals("https://www.tiktok.com/@max_tt", AttributionRules.profileUrl(CreatorNetwork.TIKTOK, "@max_tt"))
        assertNull(AttributionRules.profileUrl(CreatorNetwork.TIKTOK, "m"))
        assertNull(AttributionRules.profileUrl(CreatorNetwork.TIKTOK, "m".repeat(25)))
        assertNull(AttributionRules.profileUrl(CreatorNetwork.TIKTOK, "max@evil.com"))

        // Weitere Plattform hat keinen Profil-Link
        assertNull(AttributionRules.profileUrl(CreatorNetwork.OTHER, "Max"))
        assertEquals("Max Muster", CreatorHandle(CreatorNetwork.OTHER, "Max Muster").display)
        assertNull(CreatorHandle(CreatorNetwork.OTHER, "Max").url)
        assertEquals("@max.mtb", CreatorHandle(CreatorNetwork.INSTAGRAM, "max.mtb").display)
    }
}
