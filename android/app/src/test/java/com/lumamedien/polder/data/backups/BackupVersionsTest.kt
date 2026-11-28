package com.lumamedien.polder.data.backups

import com.lumamedien.polder.data.remote.dto.FileVersionDto
import com.lumamedien.polder.data.remote.dto.FileVersionsResponse
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class BackupVersionsTest {

    private val a = "a".repeat(64)
    private val b = "b".repeat(64)
    private val c = "c".repeat(64)

    @Test
    fun antwortWirdZumModellNeuesteZuerst() {
        val dto = FileVersionsResponse(
            path = "/C/Plan.xlsx",
            versions = listOf(
                // absichtlich älteste zuerst: das Modell sortiert selbst
                FileVersionDto(snapshotId = b, time = "2026-10-02T10:00:00Z", firstSnapshotId = a, from = "2026-10-01T10:00:00Z", until = "2026-10-02T10:00:00Z", snapshotCount = 2, mtime = "2026-09-30T08:00:00Z", size = 100),
                FileVersionDto(snapshotId = c, time = "2026-10-03T10:00:00Z", from = "2026-10-03T10:00:00Z", until = "2026-10-03T10:00:00Z", size = 200, current = true),
                FileVersionDto(snapshotId = "", size = 1),
            ),
        )
        val m = BackupVersions.fromDto(dto)
        assertEquals("/C/Plan.xlsx", m.path)
        assertEquals(listOf(c, b), m.versions.map { it.snapshotId })
        val newest = m.versions[0]
        assertTrue(newest.current)
        assertTrue(newest.isSingle)
        assertEquals(200L, newest.size)
        val older = m.versions[1]
        assertFalse(older.isSingle)
        assertEquals(2, older.snapshotCount)
        assertEquals(1_790_848_800_000L, older.from)
        assertEquals(1_790_935_200_000L, older.until)
        assertEquals(1_790_755_200_000L, older.mtime)
        assertFalse(m.deletedInLatest)
        assertNull(m.deletedSince)
    }

    @Test
    fun geloeschteDateiUndFehlendeFelder() {
        val m = BackupVersions.fromDto(
            FileVersionsResponse(
                deletedInLatest = true,
                deletedSince = "2026-10-08T10:00:00Z",
                truncated = true,
                versions = listOf(FileVersionDto(snapshotId = a, time = "2026-10-01T10:00:00Z", snapshotCount = 0, size = -5)),
            ),
        )
        assertTrue(m.deletedInLatest)
        assertEquals(1_791_453_600_000L, m.deletedSince)
        assertTrue(m.truncated)
        val v = m.versions.single()
        // ohne from/until gilt der Zeitpunkt des Snapshots
        assertEquals(v.until, v.from)
        assertTrue(v.isSingle)
        assertEquals(1, v.snapshotCount)
        assertEquals(0L, v.size)
        assertNull(v.mtime)
    }

    @Test
    fun eintragZumHerunterladenBehaeltPfadUndName() {
        val entry = BackupEntry(name = "Plan.xlsx", path = "/C/Plan.xlsx", isDirectory = false, isSymlink = false, size = 999, mtime = 1L)
        val version = BackupFileVersion(snapshotId = a, from = 10L, until = 20L, snapshotCount = 1, mtime = 5L, size = 123, current = false)
        val e = BackupVersions.entryFor(entry, version)
        assertEquals("/C/Plan.xlsx", e.path)
        assertEquals("Plan.xlsx", e.name)
        assertEquals(123L, e.size)
        assertEquals(5L, e.mtime)
    }
}
