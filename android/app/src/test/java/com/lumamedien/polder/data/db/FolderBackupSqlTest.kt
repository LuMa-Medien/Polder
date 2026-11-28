package com.lumamedien.polder.data.db

import com.lumamedien.polder.data.files.FolderBackupRules
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Ordnersicherung gegen echtes SQLite: Migration 2 → 3 (Schema = Room-Export 3.json, falls eingecheckt) und das SQL
 * des DAO (Kandidaten mit Mindestalter für Archive/Programme, Zähler).
 */
class FolderBackupSqlTest {

    private val day = FolderBackupRules.DAY_MILLIS
    private val now = 1_800_000_000_000L

    private fun v3(): SqliteTestDb = SqliteTestDb().also {
        it.execAll(SqliteTestDb.V1_SCHEMA)
        it.execAll(PolderSchemaSql.MIGRATION_1_2)
        it.execAll(PolderSchemaSql.MIGRATION_2_3)
    }

    private fun SqliteTestDb.folder(id: Long, name: String = "Download") = exec(
        "INSERT INTO backup_folder (id, tree_uri, display_name, added_at) VALUES (?, ?, ?, 1)",
        id, "content://tree/$id", name,
    )

    private fun SqliteTestDb.file(
        id: Long,
        path: String,
        state: String = "PENDING",
        modified: Long = now - 100 * day,
        deferred: Boolean = FolderBackupRules.isDeferredType(path),
        next: Long = 0,
        folder: Long = 1,
    ) = exec(
        "INSERT INTO folder_file (id, folder_id, relative_path, uri, size, last_modified, deferred_ext, state, next_attempt_at) " +
            "VALUES (?, ?, ?, ?, 1, ?, ?, ?, ?)",
        id, folder, path, "content://doc/$id", modified, if (deferred) 1 else 0, state, next,
    )

    private fun candidates(db: SqliteTestDb, minAgeDays: Int = 30, at: Long = now, folder: Long = 1, limit: Int = 100) =
        db.queryNamed(
            FolderBackupSql.CANDIDATES,
            mapOf("folderId" to folder, "now" to at, "ageCutoff" to FolderBackupRules.ageCutoff(at, minAgeDays), "limit" to limit),
        ).map { (it["id"] as Number).toLong() }

    @Test
    fun migrationCreatesTablesAndIndices() {
        val db = v3()
        val folder = db.columns("backup_folder")
        assertEquals(listOf("INTEGER", "1", null, "1"), folder["id"])
        assertEquals(listOf("TEXT", "1", null, "0"), folder["tree_uri"])
        assertEquals(listOf("INTEGER", "0", null, "0"), folder["last_run_at"])
        assertEquals(6, folder.size)
        assertEquals(mapOf("index_backup_folder_tree_uri" to listOf("tree_uri")), db.indices("backup_folder"))

        val file = db.columns("folder_file")
        assertEquals(18, file.size)
        assertEquals(listOf("INTEGER", "1", "0", "0"), file["deferred_ext"])
        assertEquals(listOf("INTEGER", "1", "0", "0"), file["attempts"])
        assertEquals(listOf("INTEGER", "1", "0", "0"), file["next_attempt_at"])
        assertEquals(listOf("TEXT", "1", null, "0"), file["state"])
        assertEquals(listOf("TEXT", "0", null, "0"), file["remote_node_id"])
        assertEquals(
            mapOf(
                "index_folder_file_folder_id_relative_path" to listOf("folder_id", "relative_path"),
                "index_folder_file_state" to listOf("state"),
            ),
            db.indices("folder_file"),
        )
    }

    @Test
    fun migrationKeepsExistingTablesAndTriggers() {
        val db = v3()
        db.execAll(PolderSchemaSql.TRIGGERS)
        assertEquals(5, db.triggers().size)
        // vorhandene Tabellen unverändert
        assertEquals(38, db.columns("local_media").size)
        assertEquals(40, db.columns("cloud_media").size)
    }

    @Test
    fun migrationMatchesRoomExportWhenAvailable() {
        val schema = SqliteTestDb.roomSchema(3) ?: return // 3.json entsteht beim CI-Build (Artefakt „room-schemas“)
        val fresh = SqliteTestDb().also { it.execAll(schema) }
        val migrated = v3()
        for (table in listOf("backup_folder", "folder_file", "local_media", "cloud_media", "restore_queue")) {
            assertEquals("Spalten $table", fresh.columns(table), migrated.columns(table))
            assertEquals("Indizes $table", fresh.indices(table), migrated.indices(table))
        }
    }

    @Test
    fun relativePathIsUniquePerFolder() {
        val db = v3()
        db.folder(1)
        db.folder(2, "Dokumente")
        db.file(1, "a.txt")
        db.file(2, "a.txt", folder = 2) // anderer Ordner → erlaubt
        var failed = false
        try {
            db.file(3, "a.txt")
        } catch (_: Exception) {
            failed = true
        }
        assertTrue("doppelter Pfad im selben Ordner", failed)
    }

    @Test
    fun candidatesNewestFirstSkipUploadedAndBackoff() {
        val db = v3()
        db.folder(1)
        db.file(1, "alt.pdf", modified = now - 10 * day)
        db.file(2, "neu.pdf", modified = now - 1 * day)
        db.file(3, "fertig.pdf", state = "UPLOADED")
        db.file(4, "fehler.pdf", state = "FAILED", modified = now - 5 * day, next = now + 1000)
        db.file(5, "fehler2.pdf", state = "FAILED", modified = now - 6 * day, next = now - 1)
        assertEquals(listOf(2L, 5L, 1L), candidates(db))
        assertEquals(listOf(2L, 4L, 5L, 1L), candidates(db, at = now + 2000))
        assertEquals(listOf(2L), candidates(db, limit = 1))
    }

    @Test
    fun archivesAndProgramsWaitForMinimumAge() {
        val db = v3()
        db.folder(1)
        db.file(1, "doc.pdf", modified = now) // sofort
        db.file(2, "setup.exe", modified = now - 29 * day) // zu jung bei 30 Tagen
        db.file(3, "alt.zip", modified = now - 30 * day) // genau 30 Tage → ja
        db.file(4, "foto.jpg", modified = now) // sofort
        db.file(5, "app.apk", modified = 0) // unbekannte Zeit → alt genug
        assertEquals(setOf(1L, 3L, 4L, 5L), candidates(db, minAgeDays = 30).toSet())
        assertEquals(setOf(1L, 2L, 3L, 4L, 5L), candidates(db, minAgeDays = 0).toSet())
        assertEquals(setOf(1L, 4L, 5L), candidates(db, minAgeDays = 90).toSet())
    }

    @Test
    fun sqlAgreesWithTheRuleFunction() {
        val db = v3()
        db.folder(1)
        val names = listOf("a.pdf", "b.apk", "c.zip", "d.jpg", "e.tar.gz", "f.iso", "g.txt")
        val ages = listOf(0L, 6L, 7L, 29L, 30L, 31L, 100L)
        var id = 0L
        val expected = HashSet<Long>()
        for (name in names) for (age in ages) {
            id++
            val modified = now - age * day
            db.file(id, "$id-$name", modified = modified)
            if (FolderBackupRules.isEligible(name, modified, now, 30)) expected.add(id)
        }
        assertEquals(expected, candidates(db, minAgeDays = 30, limit = 1000).toSet())
    }

    @Test
    fun statsPerFolder() {
        val db = v3()
        db.folder(1)
        db.folder(2, "Dokumente")
        db.file(1, "a.pdf", state = "UPLOADED")
        db.file(2, "b.pdf", state = "UPLOADED")
        db.file(3, "c.pdf", state = "PENDING")
        db.file(4, "d.pdf", state = "FAILED")
        db.file(5, "e.pdf", state = "PENDING", folder = 2)
        val rows = db.query(FolderBackupSql.STATS).associateBy { (it["folder_id"] as Number).toLong() }
        val one = rows.getValue(1L)
        assertEquals(4, (one["file_count"] as Number).toInt())
        assertEquals(2, (one["uploaded"] as Number).toInt())
        assertEquals(2, (one["pending"] as Number).toInt())
        assertEquals(1, (one["failed"] as Number).toInt())
        val two = rows.getValue(2L)
        assertEquals(1, (two["file_count"] as Number).toInt())
        assertEquals(0, (two["uploaded"] as Number).toInt())
        assertEquals(1, (two["pending"] as Number).toInt())
    }

    @Test
    fun resetRemovesFoldersAndFiles() {
        val db = v3()
        db.folder(1)
        db.file(1, "a.pdf")
        db.execAll(PolderSchemaSql.RESET_FOLDER_BACKUP)
        assertEquals(0L, (db.scalar("SELECT COUNT(*) FROM folder_file") as Number).toLong())
        assertEquals(0L, (db.scalar("SELECT COUNT(*) FROM backup_folder") as Number).toLong())
    }
}
