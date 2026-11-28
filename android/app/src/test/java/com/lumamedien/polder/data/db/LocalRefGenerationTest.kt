package com.lumamedien.polder.data.db

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Migration 4 → 5 und Stand der lokalen Verknüpfung (cloud_media.local_ref_changed_at) gegen echtes SQLite:
 * Trigger setzen den Stand nur bei echter Änderung, der Stand der Bildauswahl steigt beim Verknüpfen und Entfernen
 * der lokalen Kopie, veraltete Upserts senken ihn nicht.
 */
class LocalRefGenerationTest {

    private fun v5(recursive: Boolean = false): SqliteTestDb = SqliteTestDb().also {
        if (recursive) it.exec("PRAGMA recursive_triggers = ON")
        it.execAll(SqliteTestDb.V1_SCHEMA)
        it.execAll(PolderSchemaSql.MIGRATION_1_2)
        it.execAll(PolderSchemaSql.MIGRATION_2_3)
        it.execAll(PolderSchemaSql.MIGRATION_3_4)
        it.execAll(PolderSchemaSql.MIGRATION_4_5)
        it.execAll(PolderSchemaSql.TRIGGERS)
    }

    private fun SqliteTestDb.cloud(id: String, updatedAt: Long) = exec(
        "INSERT INTO cloud_media (id, sha256, media_type, mime_type, is_raw, size, taken_at, local_sort_millis, local_date_epoch_day, " +
            "pack_period, is_favorite, backup_state, has_thumb, has_large, created_at, updated_at, category_key, category_label, " +
            "hidden_in_timeline, link_hidden) " +
            "VALUES (?, ?, 'image', 'image/jpeg', 0, 1, 1, 1, 0, '2024-05', 0, 'verified', 1, 0, ?, ?, 'camera', 'Kamera', 0, 0)",
        id, "sha-$id", updatedAt, updatedAt,
    )

    private fun SqliteTestDb.local(id: Long, cloudId: String?) = exec(
        "INSERT INTO local_media (mediastore_id, volume_name, content_uri, media_type, display_name, size, date_added, date_modified, " +
            "generation_modified, is_favorite, is_raw, taken_at, local_sort_millis, local_date_epoch_day, sha256, cloud_media_id, backup_state, " +
            "attempts, next_attempt_at, category_key, category_label, last_seen_scan) " +
            "VALUES (?, 'external_primary', ?, 'image', 'x.jpg', 1, 1, 1, 1, 0, 0, 1, 1, 0, 's', ?, 'UPLOADED', 0, 0, 'camera', 'Kamera', 0)",
        id, "content://media/external_primary/images/media/$id", cloudId,
    )

    private fun SqliteTestDb.stamp(id: String): Long? =
        (scalar("SELECT local_ref_changed_at FROM cloud_media WHERE id = ?", id) as Number?)?.toLong()

    private fun SqliteTestDb.generation(id: String): Long =
        (scalar("SELECT ${ProviderQueries.GENERATION} FROM cloud_media c WHERE c.id = ?", id) as Number).toLong()

    private fun SqliteTestDb.maxGeneration(): Long {
        val q = ProviderQueries.maxGeneration()
        return (scalar(q.sql, *q.args.toTypedArray()) as Number).toLong()
    }

    private fun SqliteTestDb.changedIds(after: Long): Set<String> {
        val q = ProviderQueries.changedSince(after, 100, 0)
        return query(q.sql, *q.args.toTypedArray()).map { it["id"] as String }.toSet()
    }

    @Test
    fun migrationAddsColumnAndIndices() {
        val db = v5()
        assertEquals(listOf("INTEGER", "0", null, "0"), db.columns("cloud_media")["local_ref_changed_at"])
        assertEquals(44, db.columns("cloud_media").size)
        val idx = db.indices("cloud_media")
        assertEquals(listOf("updated_at"), idx["index_cloud_media_updated_at"])
        assertEquals(listOf("local_ref_changed_at"), idx["index_cloud_media_local_ref_changed_at"])
        assertEquals(5, db.triggers().size)
    }

    @Test
    fun migrationMatchesRoomExportWhenAvailable() {
        val schema = SqliteTestDb.roomSchema(5) ?: return // 5.json entsteht beim Build (KSP) und wird eingecheckt
        val fresh = SqliteTestDb().also { it.execAll(schema) }
        val migrated = v5()
        val tables = fresh.query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' AND name <> 'room_master_table'")
            .map { it["name"] as String }
        for (table in tables) {
            assertEquals("Spalten $table", fresh.columns(table), migrated.columns(table))
            assertEquals("Indizes $table", fresh.indices(table), migrated.indices(table))
        }
        fresh.execAll(PolderSchemaSql.TRIGGERS)
        assertEquals(5, fresh.triggers().size)
    }

    @Test
    fun stampIsSetOnlyWhenTheLocalReferenceChanges() {
        val db = v5()
        db.cloud("a", 1_000)
        db.cloud("b", 2_000)
        assertNull(db.stamp("a"))
        db.local(10, null) // ohne Verknüpfung: nichts
        assertNull(db.stamp("a"))

        db.local(11, "a") // verknüpfen
        val s1 = db.stamp("a")!!
        assertEquals(2_001L, s1) // größer als jeder bisherige Stand (updated_at von b)
        assertNull(db.stamp("b"))

        // Änderungen ohne Auswirkung auf die erste lokale Kopie: Stand bleibt
        db.exec("UPDATE local_media SET size = 5 WHERE mediastore_id = 11")
        db.local(12, "a") // weitere Kopie mit größerer ID – erste bleibt 11
        db.exec("UPDATE cloud_media SET is_favorite = 1 WHERE id = 'a'")
        assertEquals(s1, db.stamp("a"))
        assertEquals(11L, (db.scalar("SELECT local_id FROM cloud_media WHERE id = 'a'") as Number).toLong())

        // Erste Kopie entfernt → nächste Kopie, neuer Stand
        db.exec("DELETE FROM local_media WHERE mediastore_id = 11")
        val s2 = db.stamp("a")!!
        assertEquals(s1 + 1, s2)
        assertEquals(12L, (db.scalar("SELECT local_id FROM cloud_media WHERE id = 'a'") as Number).toLong())

        // URI geändert → neuer Stand
        db.exec("UPDATE local_media SET content_uri = 'content://media/external_primary/file/12' WHERE mediastore_id = 12")
        val s3 = db.stamp("a")!!
        assertTrue(s3 > s2)

        // Entkoppeln → keine lokale Kopie, neuer Stand
        db.exec("UPDATE local_media SET cloud_media_id = NULL WHERE mediastore_id = 12")
        assertNull(db.scalar("SELECT local_id FROM cloud_media WHERE id = 'a'"))
        assertTrue(db.stamp("a")!! > s3)
    }

    @Test
    fun pickerGenerationRisesWhenLinkingAndUnlinking() {
        val db = v5()
        db.cloud("a", 1_000)
        db.cloud("b", 5_000)
        // Bildauswahl hat alles bis zum aktuellen Stand abgeholt
        val seen = db.maxGeneration()
        assertEquals(5_000L, seen)
        assertEquals(emptySet<String>(), db.changedIds(seen))

        db.local(7, "a") // später verknüpft (z. B. nach dem Hochladen erkannt)
        assertEquals(setOf("a"), db.changedIds(seen))
        assertTrue(db.generation("a") > seen)
        val seen2 = db.maxGeneration()
        assertEquals(db.generation("a"), seen2)

        db.exec("DELETE FROM local_media WHERE mediastore_id = 7") // z. B. „Speicher freigeben“
        assertEquals(setOf("a"), db.changedIds(seen2))
        assertTrue(db.maxGeneration() > seen2)

        // Spätere Server-Änderung liegt weiter über dem Stand (kein Vorlauf durch die Geräteuhr)
        val seen3 = db.maxGeneration()
        db.exec("UPDATE cloud_media SET updated_at = 5010 WHERE id = 'b'")
        assertEquals(setOf("b"), db.changedIds(seen3))
    }

    @Test
    fun staleUpsertDoesNotLowerTheStamp() {
        for (recursive in listOf(false, true)) {
            val db = v5(recursive)
            db.cloud("a", 1_000)
            db.local(7, "a")
            val s = db.stamp("a")!!
            // Upsert mit dem Stand von vorher (Entity vor der Verknüpfung gelesen): alles wird korrigiert
            db.exec("UPDATE cloud_media SET local_id = NULL, local_uri = NULL, local_ref_changed_at = NULL, updated_at = 1000 WHERE id = 'a'")
            assertEquals(7L, (db.scalar("SELECT local_id FROM cloud_media WHERE id = 'a'") as Number).toLong())
            assertEquals(s, db.stamp("a"))
            // Nur der Stand veraltet
            db.exec("UPDATE cloud_media SET local_ref_changed_at = 3 WHERE id = 'a'")
            assertEquals(s, db.stamp("a"))
            // Upsert mit unveränderten Werten (Room schreibt alle Spalten)
            db.exec("UPDATE cloud_media SET local_id = local_id, local_uri = local_uri, local_ref_changed_at = local_ref_changed_at")
            assertEquals(s, db.stamp("a"))
            // Upsert mit falscher lokaler Kopie → korrigiert, gilt als Änderung gegenüber dem gespeicherten Wert nicht
            db.exec("UPDATE cloud_media SET local_id = 99, local_uri = 'x' WHERE id = 'a'")
            assertEquals(7L, (db.scalar("SELECT local_id FROM cloud_media WHERE id = 'a'") as Number).toLong())
            assertEquals(s, db.stamp("a"))
        }
    }

    @Test
    fun triggersTerminateWithRecursiveTriggersEnabled() {
        val db = v5(recursive = true)
        db.cloud("a", 1_000)
        db.cloud("b", 2_000)
        db.local(1, "a")
        db.local(2, "b")
        db.exec("UPDATE cloud_media SET local_id = 999, local_uri = 'x', local_ref_changed_at = NULL")
        db.exec("UPDATE local_media SET cloud_media_id = cloud_media_id, content_uri = content_uri || '?'")
        db.exec("UPDATE local_media SET cloud_media_id = 'b' WHERE mediastore_id = 1")
        db.exec("DELETE FROM local_media WHERE mediastore_id = 2")
        assertNull(db.scalar("SELECT local_id FROM cloud_media WHERE id = 'a'"))
        assertEquals(1L, (db.scalar("SELECT local_id FROM cloud_media WHERE id = 'b'") as Number).toLong())
        assertTrue(db.stamp("a")!! > 2_000)
        assertTrue(db.stamp("b")!! > db.stamp("a")!!)
    }
}
