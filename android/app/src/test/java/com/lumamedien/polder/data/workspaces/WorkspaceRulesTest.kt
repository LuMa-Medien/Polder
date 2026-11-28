package com.lumamedien.polder.data.workspaces

import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import java.time.ZoneOffset

class WorkspaceRulesTest {

    @Test
    fun `Namen 1 bis 100 Zeichen ohne Steuerzeichen`() {
        assertNull(WorkspaceRules.checkName("Hochzeit Anna & Ben"))
        assertNull(WorkspaceRules.checkName("  Gäste  "))
        assertEquals(InputProblem.EMPTY, WorkspaceRules.checkName(""))
        assertEquals(InputProblem.EMPTY, WorkspaceRules.checkName("   "))
        assertNull(WorkspaceRules.checkName("a".repeat(100)))
        assertEquals(InputProblem.TOO_LONG, WorkspaceRules.checkName("a".repeat(101)))
        assertEquals(InputProblem.CONTROL_CHARS, WorkspaceRules.checkName("Zeile\nzwei"))
        assertEquals(InputProblem.CONTROL_CHARS, WorkspaceRules.checkName("Tab\tdrin"))
        assertEquals(InputProblem.CONTROL_CHARS, WorkspaceRules.checkName("Null\u0000"))
    }

    @Test
    fun `Namenslänge zählt Zeichen, nicht UTF-16-Einheiten`() {
        // 100 Emojis = 200 UTF-16-Einheiten, aber 100 Zeichen
        assertNull(WorkspaceRules.checkName("📷".repeat(100)))
        assertEquals(InputProblem.TOO_LONG, WorkspaceRules.checkName("📷".repeat(101)))
    }

    @Test
    fun `Passwort 8 bis 200 Zeichen`() {
        assertEquals(InputProblem.EMPTY, WorkspaceRules.checkPassword(""))
        assertEquals(InputProblem.TOO_SHORT, WorkspaceRules.checkPassword("1234567"))
        assertNull(WorkspaceRules.checkPassword("12345678"))
        assertNull(WorkspaceRules.checkPassword("x".repeat(200)))
        assertEquals(InputProblem.TOO_LONG, WorkspaceRules.checkPassword("x".repeat(201)))
        // Leerzeichen zählen mit (kein Trimmen)
        assertNull(WorkspaceRules.checkPassword("   abcde"))
    }

    @Test
    fun `mindestens Hochladen oder Ansehen`() {
        assertTrue(WorkspaceRules.isValidAccess(canUpload = true, canView = false))
        assertTrue(WorkspaceRules.isValidAccess(canUpload = false, canView = true))
        assertTrue(WorkspaceRules.isValidAccess(canUpload = true, canView = true))
        assertFalse(WorkspaceRules.isValidAccess(canUpload = false, canView = false))
        assertEquals(LinkAccess.UPLOAD_ONLY, LinkAccess.of(canUpload = true, canView = false))
        assertEquals(LinkAccess.VIEW_ONLY, LinkAccess.of(canUpload = false, canView = true))
        assertEquals(LinkAccess.UPLOAD_AND_VIEW, LinkAccess.of(canUpload = true, canView = true))
        assertEquals(LinkAccess.NONE, LinkAccess.of(canUpload = false, canView = false))
    }

    @Test
    fun `Dateigröße 1 MiB bis 50 GiB, Auswahl und Standard`() {
        assertTrue(WorkspaceRules.isValidMaxFileBytes(1024L * 1024))
        assertFalse(WorkspaceRules.isValidMaxFileBytes(1024L * 1024 - 1))
        assertTrue(WorkspaceRules.isValidMaxFileBytes(50L * 1024 * 1024 * 1024))
        assertFalse(WorkspaceRules.isValidMaxFileBytes(50L * 1024 * 1024 * 1024 + 1))
        assertEquals(5_368_709_120L, WorkspaceRules.DEFAULT_MAX_FILE_BYTES)
        assertTrue(WorkspaceRules.DEFAULT_MAX_FILE_BYTES in WorkspaceRules.MAX_FILE_SIZE_OPTIONS)
        assertTrue(WorkspaceRules.MAX_FILE_SIZE_OPTIONS.all { WorkspaceRules.isValidMaxFileBytes(it) })
        assertEquals(
            listOf("100 MB", "1 GB", "5 GB", "10 GB", "50 GB"),
            WorkspaceRules.MAX_FILE_SIZE_OPTIONS.map { WorkspaceRules.sizeLabel(it) },
        )
    }

    @Test
    fun `Größenangabe für krumme Werte`() {
        assertEquals("2,5 GB", WorkspaceRules.sizeLabel(2_684_354_560L))
        assertEquals("1 MB", WorkspaceRules.sizeLabel(1024L * 1024))
        assertEquals("512 B", WorkspaceRules.sizeLabel(512))
    }

    @Test
    fun `Ablauf gilt bis zum Ende des gewählten Tages in der Gerätezeitzone`() {
        val berlin = ZoneId.of("Europe/Berlin")
        // Auswahl liefert Mitternacht UTC des 24.12.2026
        val picked = LocalDate.of(2026, 12, 24).atStartOfDay(ZoneOffset.UTC).toInstant().toEpochMilli()
        val expiry = WorkspaceRules.expiryFromPicker(picked, berlin)
        assertEquals(Instant.parse("2026-12-24T22:59:59Z").toEpochMilli(), expiry)
        // Und zurück in die Vorauswahl
        assertEquals(picked, WorkspaceRules.pickerMillisFor(expiry, berlin))

        // Westlich von UTC (Tag darf nicht verrutschen)
        val ny = ZoneId.of("America/New_York")
        val expiryNy = WorkspaceRules.expiryFromPicker(picked, ny)
        assertEquals(Instant.parse("2026-12-25T04:59:59Z").toEpochMilli(), expiryNy)
        assertEquals(picked, WorkspaceRules.pickerMillisFor(expiryNy, ny))
    }

    @Test
    fun `wählbar sind heute und spätere Tage, Ablauf in der Zukunft`() {
        val today = LocalDate.of(2026, 11, 1)
        fun day(d: LocalDate) = d.atStartOfDay(ZoneOffset.UTC).toInstant().toEpochMilli()
        assertTrue(WorkspaceRules.isSelectableDay(day(today), today))
        assertTrue(WorkspaceRules.isSelectableDay(day(today.plusDays(30)), today))
        assertFalse(WorkspaceRules.isSelectableDay(day(today.minusDays(1)), today))
        assertTrue(WorkspaceRules.isValidExpiry(1001, now = 1000))
        assertFalse(WorkspaceRules.isValidExpiry(1000, now = 1000))
    }

    @Test
    fun `Bodies enthalten ausdrückliches null`() {
        val newFolder = WorkspaceBodies.create("  Hochzeit  ", null)
        assertEquals(JsonPrimitive("Hochzeit"), newFolder["name"])
        assertEquals(JsonNull, newFolder["folderId"])
        assertEquals(JsonPrimitive("f1"), WorkspaceBodies.create("W", "f1")["folderId"])

        assertEquals(JsonNull, WorkspaceBodies.linkPassword(null)["password"])
        assertEquals(JsonPrimitive("geheim123"), WorkspaceBodies.linkPassword("geheim123")["password"])

        assertEquals(JsonNull, WorkspaceBodies.linkExpiry(null)["expiresAt"])
        val expiry = Instant.parse("2026-12-24T22:59:59Z").toEpochMilli()
        assertEquals(JsonPrimitive("2026-12-24T22:59:59Z"), WorkspaceBodies.linkExpiry(expiry)["expiresAt"])
    }

    @Test
    fun `PATCH-Bodies enthalten nur die geänderten Felder`() {
        assertEquals(setOf("name"), WorkspaceBodies.rename("Neu").keys)
        assertEquals(setOf("label"), WorkspaceBodies.linkLabel(" Familie ").keys)
        assertEquals(JsonPrimitive("Familie"), WorkspaceBodies.linkLabel(" Familie ")["label"])
        val access = WorkspaceBodies.linkAccess(canUpload = false, canView = true)
        assertEquals(setOf("canUpload", "canView"), access.keys)
        assertEquals(JsonPrimitive(false), access["canUpload"])
        assertEquals(JsonPrimitive(1_073_741_824L), WorkspaceBodies.linkMaxFileBytes(1_073_741_824L)["maxFileBytes"])
    }
}
