package com.lumamedien.polder.data.files

import com.lumamedien.polder.data.remote.dto.FileNodeDto
import com.lumamedien.polder.data.workspaces.Attribution
import com.lumamedien.polder.data.workspaces.WorkspaceUpload
import kotlinx.serialization.json.Json
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** Kennzeichnung „Urhebernennung erforderlich“: Angaben je Datei, Kennzeichen, Credit-Text, Filter. */
class FileCreditsTest {

    private val json = Json {
        ignoreUnknownKeys = true
        explicitNulls = false
        coerceInputValues = true
        isLenient = true
    }

    private fun file(
        id: String,
        upload: WorkspaceUpload? = null,
        folder: Boolean = false,
    ) = FileItem(
        id = id, parentId = "p", name = "$id.jpg", isFolder = folder, size = 1, mimeType = "image/jpeg", versionId = "v",
        modifiedAt = null, updatedAt = null, role = "owner", workspaceUpload = upload, shared = false, trashedAt = null,
        purgeAt = null, childCount = null, path = null, sharedBy = null,
    )

    private fun upload(name: String?, attribution: Attribution?) = WorkspaceUpload(
        at = null, workspaceId = "w", linkLabel = "Gäste", uploaderName = name, attribution = attribution,
        usageRightsAccepted = false, usageTextId = null, usageText = null,
    )

    private val all = Attribution(creditRequired = true, instagram = "max.mtb", tiktok = "max_rides", other = "Max M")
    private val required = file("a", upload("Max", all))
    private val tiktokOnly = file("b", upload(null, Attribution(true, null, "max_rides", null)))
    private val infoOnly = file("c", upload("Lena", null))
    private val plain = file("d")
    private val folder = file("e", upload("X", all), folder = true)

    @Test
    fun `Angaben kommen aus workspaceUpload`() {
        val c = FileCredits.of(required)!!
        assertTrue(c.required)
        assertEquals("Max", c.name)
        assertEquals(listOf("@max.mtb", "@max_rides", "Max M"), c.handles.map { it.display })
        assertEquals("https://www.instagram.com/max.mtb/", c.handles[0].url)
        assertEquals("https://www.tiktok.com/@max_rides", c.handles[1].url)
        assertNull(c.handles[2].url) // weitere Plattform ohne Link

        assertEquals(FileCredit(required = false, name = "Lena", handles = emptyList()), FileCredits.of(infoOnly))
        assertNull(FileCredits.of(plain))
        assertNull(FileCredits.of(folder))
        assertNull(FileCredits.of(file("f", upload("  ", null))))
        // Steuerzeichen im Namen fallen weg
        assertEquals("Max", FileCredits.of(file("g", upload("Ma\u0007x", null)))?.name)
    }

    @Test
    fun `Angaben aus der Serverantwort`() {
        val dto = json.decodeFromString<FileNodeDto>(
            """
            {"id":"n1","kind":"file","name":"Drop.mp4","size":5,"mimeType":"video/mp4","role":"owner",
             "workspaceUpload":{"at":"2026-10-01T10:00:00Z","workspaceId":"w","linkLabel":"Gäste","uploaderName":"Max",
               "attribution":{"creditRequired":true,"instagram":"@max.mtb","tiktok":null,"other":null},
               "usageRights":{"accepted":true,"textId":"abc"}}}
            """.trimIndent(),
        )
        val c = FileCredits.of(dto.toItem())!!
        assertTrue(c.required)
        assertEquals(listOf("@max.mtb"), c.handles.map { it.display })
    }

    @Test
    fun `Profil-Links nur fuer gueltige Benutzernamen`() {
        val c = FileCredits.of(file("x", upload(null, Attribution(true, "evil.com/../x", "a\"><b", null))))!!
        assertEquals(listOf(null, null), c.handles.map { it.url })
        assertEquals("@evil.com/../x", c.handles[0].display) // angezeigt (als Text), nicht verlinkt
    }

    @Test
    fun `Kennzeichen Pflicht deutlich, sonst dezent`() {
        assertEquals(FileCreditMark(required = true, primary = "@max.mtb"), FileCredits.mark(FileCredits.of(required)))
        assertEquals(FileCreditMark(required = true, primary = "@max_rides"), FileCredits.mark(FileCredits.of(tiktokOnly)))
        assertEquals(FileCreditMark(required = false, primary = "Lena"), FileCredits.mark(FileCredits.of(infoOnly)))
        // Pflicht nur mit Name; Angaben ohne Pflicht und ohne Name → erster Benutzername
        assertEquals("Ben", FileCredits.mark(FileCredits.of(file("h", upload("Ben", Attribution(true, null, null, null)))))?.primary)
        assertEquals("@lena", FileCredits.mark(FileCredits.of(file("i", upload(null, Attribution(false, "lena", null, null)))))?.primary)
        // Pflicht ganz ohne Angaben (Altbestand)
        assertEquals(FileCreditMark(required = true, primary = null), FileCredits.mark(FileCredits.of(file("j", upload(null, Attribution(true, null, null, null))))))
        assertNull(FileCredits.mark(null))
        assertEquals("Max · Instagram @max.mtb · TikTok @max_rides · Weitere Plattform Max M", FileCredits.who(FileCredits.of(required)!!))
    }

    @Test
    fun `Credit-Text nur mit angegebenen Benutzernamen`() {
        assertEquals("📷 @max.mtb (Instagram) · @max_rides (TikTok) · Max M (Weitere Plattform)", FileCredits.copyText(FileCredits.of(required)))
        assertEquals("📷 @max_rides (TikTok)", FileCredits.copyText(FileCredits.of(tiktokOnly)))
        assertEquals("📷 Lena", FileCredits.copyText(FileCredits.of(infoOnly)))
        assertNull(FileCredits.copyText(FileCredits.of(file("j", upload(null, Attribution(true, null, null, null))))))
        assertNull(FileCredits.copyText(null))
    }

    @Test
    fun `Filter nur mit Urhebernennung`() {
        val items = listOf(folder, plain, required, infoOnly, tiktokOnly)
        assertEquals(listOf("a", "b"), FileCredits.filterRequired(items).map { it.id })
        assertTrue(FileCredits.anyRequired(items))
        assertFalse(FileCredits.anyRequired(listOf(folder, plain, infoOnly)))
        assertTrue(FileCredits.filterRequired(emptyList()).isEmpty())
    }

    @Test
    fun `Dateiliste zeigt mit Filter nur Dateien mit Pflicht`() {
        val items = listOf(folder, plain, required, infoOnly, tiktokOnly)
        val state = com.lumamedien.polder.ui.files.FilesUiState(items = items)
        assertEquals(items, state.shownItems)
        assertTrue(state.showCreditFilter)
        val filtered = state.copy(creditOnly = true, selection = setOf("a", "c"))
        assertEquals(listOf("a", "b"), filtered.shownItems.map { it.id })
        assertEquals(listOf("a"), filtered.selectedItems.map { it.id }) // ausgeblendete zählen nicht zur Auswahl
        // Ohne solche Dateien keine Schnellwahl – außer sie ist schon aktiv; im Papierkorb nie
        assertFalse(state.copy(items = listOf(plain, infoOnly)).showCreditFilter)
        assertTrue(state.copy(items = listOf(plain), creditOnly = true).showCreditFilter)
        assertFalse(state.copy(tab = com.lumamedien.polder.ui.files.FilesTab.TRASH).showCreditFilter)
    }
}
