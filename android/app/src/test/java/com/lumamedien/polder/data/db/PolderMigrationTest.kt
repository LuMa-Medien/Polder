package com.lumamedien.polder.data.db

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Migration 1 → 2 gegen echtes SQLite:
 * - Ergebnis-Schema = frisch erzeugtes Schema Version 2 (Room-Export app/schemas/…/2.json, falls vorhanden;
 *   sonst die erwarteten Spalten/Indizes unten) – genau das prüft Room beim Öffnen,
 * - Daten werden korrekt übernommen/bereinigt, Trigger halten local_id/local_uri aktuell.
 */
class PolderMigrationTest {

    private fun v1WithData(): SqliteTestDb {
        val db = SqliteTestDb()
        db.execAll(SqliteTestDb.V1_SCHEMA)
        fun cloud(id: String, sha: String, trashedAt: Long? = null, sort: Long = 1000) = db.exec(
            "INSERT INTO cloud_media (id, sha256, media_type, mime_type, is_raw, size, taken_at, local_sort_millis, local_date_epoch_day, " +
                "pack_period, is_favorite, trashed_at, backup_state, has_thumb, has_large, category_key, category_label, hidden_in_timeline, link_hidden) " +
                "VALUES (?, ?, 'image', 'image/jpeg', 0, 1, 1, ?, 0, '2024-05', 0, ?, 'verified', 1, 0, 'camera', 'Kamera', ?, 0)",
            id, sha, sort, trashedAt, if (trashedAt != null) 1 else 0,
        )
        fun local(id: Long, sha: String?, cloudId: String?, state: String) = db.exec(
            "INSERT INTO local_media (mediastore_id, volume_name, content_uri, media_type, display_name, size, date_added, date_modified, " +
                "generation_modified, is_favorite, is_raw, taken_at, local_sort_millis, local_date_epoch_day, sha256, cloud_media_id, backup_state, " +
                "upload_id, upload_offset, attempts, next_attempt_at, category_key, category_label, last_seen_scan) " +
                "VALUES (?, 'external_primary', ?, 'image', 'x.jpg', 1, 1, 1, 1, 0, 0, 1, 1, 0, ?, ?, ?, 'u', 77, 0, 0, 'camera', 'Kamera', 0)",
            id, "content://media/external/images/media/$id", sha, cloudId, state,
        )
        cloud("c1", "s1")
        cloud("c2", "s2", trashedAt = 5)
        local(1, "s1", "c1", "UPLOADED")
        local(2, "s2", "c2", "UPLOADED") // Cloud-Kopie im Papierkorb → entkoppeln
        local(3, "s3", null, "UPLOADING")
        local(4, null, null, "HASHING")
        local(5, "s5", null, "FAILED")
        local(6, "s1", "c1", "FAILED") // M1: verknüpft, aber hängengeblieben
        db.exec("INSERT INTO kv VALUES ('mediastore_gen:external_primary', '99'), ('mediastore_full_scan_at', '1'), ('mediastore_version', 'v'), ('sync_cursor', '1-2')")
        return db
    }

    private fun migrated(): SqliteTestDb = v1WithData().also { it.execAll(PolderSchemaSql.MIGRATION_1_2) }

    /**
     * Wie [migrated], danach weiter bis zur aktuellen Version und Trigger neu (wie onOpen): Die aktuellen Trigger lesen
     * Spalten späterer Versionen (local_ref_changed_at), Schreibzugriffe brauchen daher das aktuelle Schema.
     */
    private fun current(): SqliteTestDb = migrated().also {
        it.execAll(PolderSchemaSql.MIGRATION_2_3)
        it.execAll(PolderSchemaSql.MIGRATION_3_4)
        it.execAll(PolderSchemaSql.MIGRATION_4_5)
        it.execAll(PolderSchemaSql.TRIGGERS)
    }

    /** Frische Version 2: Room-Export, sonst V1 + Migration auf leerer DB (dann prüfen die Erwartungen unten). */
    private fun freshV2(): SqliteTestDb? {
        val schema = SqliteTestDb.roomSchema(2) ?: return null
        return SqliteTestDb().also { it.execAll(schema) }
    }

    @Test
    fun schemaMatchesRoomVersion2() {
        val db = migrated()
        val fresh = freshV2()
        val tables = db.query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'").map { it["name"] as String }.toSet()
        if (fresh != null) {
            val freshTables = fresh.query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'").map { it["name"] as String }.toSet()
            assertEquals(freshTables, tables)
            for (t in freshTables) {
                assertEquals("Spalten $t", fresh.columns(t), db.columns(t))
                assertEquals("Indizes $t", fresh.indices(t), db.indices(t))
            }
        }
        // Erwartungen unabhängig vom Export (Entities.kt, Version 2)
        val local = db.columns("local_media")
        assertTrue("upload_id entfernt", "upload_id" !in local && "upload_offset" !in local)
        assertEquals(listOf("INTEGER", "1", "0", "0"), local["hashed_redacted"])
        assertEquals(listOf("INTEGER", "0", null, "0"), local["content_length"])
        assertEquals(listOf("TEXT", "0", null, "0"), local["trashed_cloud_id"])
        assertEquals(listOf("INTEGER", "1", null, "1"), local["mediastore_id"])
        assertEquals(listOf("INTEGER", "1", "0", "0"), local["mediastore_favorite"])
        assertEquals(38, local.size)
        val cloud = db.columns("cloud_media")
        assertEquals(listOf("INTEGER", "0", null, "0"), cloud["local_id"])
        assertEquals(listOf("TEXT", "0", null, "0"), cloud["local_uri"])
        assertEquals(40, cloud.size)
        assertEquals(
            mapOf(
                "index_local_media_sha256" to listOf("sha256"),
                "index_local_media_backup_state" to listOf("backup_state"),
                "index_local_media_local_sort_millis" to listOf("local_sort_millis"),
                "index_local_media_cloud_media_id_local_sort_millis" to listOf("cloud_media_id", "local_sort_millis"),
                "index_local_media_category_key_local_sort_millis" to listOf("category_key", "local_sort_millis"),
                "index_local_media_trashed_cloud_id" to listOf("trashed_cloud_id"),
            ),
            db.indices("local_media"),
        )
        assertEquals(
            mapOf(
                "index_cloud_media_sha256" to listOf("sha256"),
                "index_cloud_media_hidden_in_timeline_local_sort_millis_id" to listOf("hidden_in_timeline", "local_sort_millis", "id"),
                "index_cloud_media_category_key_hidden_in_timeline_local_sort_millis_id" to listOf("category_key", "hidden_in_timeline", "local_sort_millis", "id"),
                "index_cloud_media_pack_period" to listOf("pack_period"),
                "index_cloud_media_trashed_at" to listOf("trashed_at"),
            ),
            db.indices("cloud_media"),
        )
        assertEquals(setOf("polder_local_ai", "polder_local_au", "polder_local_ad", "polder_cloud_ai", "polder_cloud_au"), db.triggers())
    }

    @Test
    fun dataIsMigrated() {
        val db = migrated()
        fun row(id: Long) = db.query("SELECT * FROM local_media WHERE mediastore_id = ?", id).single()
        assertEquals("UPLOADED", row(1)["backup_state"])
        assertEquals("c1", row(1)["cloud_media_id"])
        // Papierkorb: entkoppelt, sichtbar, „Wieder sichern“ möglich
        assertNull(row(2)["cloud_media_id"])
        assertEquals("c2", row(2)["trashed_cloud_id"])
        assertEquals("SKIPPED", row(2)["backup_state"])
        assertEquals(PolderSchemaSql.REASON_TRASHED_IN_CLOUD, row(2)["last_error"])
        assertEquals("QUEUED", row(3)["backup_state"]) // UPLOADING mit Hash → wartet
        assertEquals("NEW", row(4)["backup_state"]) // HASHING ohne Hash → neu
        assertEquals("FAILED", row(5)["backup_state"])
        assertEquals("UPLOADED", row(6)["backup_state"]) // M1 bereinigt
        // Denormalisierung
        val c1 = db.query("SELECT local_id, local_uri FROM cloud_media WHERE id = 'c1'").single()
        assertEquals(1, (c1["local_id"] as Number).toInt())
        assertEquals("content://media/external/images/media/1", c1["local_uri"])
        assertNull(db.query("SELECT local_id FROM cloud_media WHERE id = 'c2'").single()["local_id"])
        // Generationen verworfen → nächster Scan ist ein Vollabgleich; anderes bleibt
        val keys = db.query("SELECT kv_key FROM kv").map { it["kv_key"] as String }.toSet()
        assertEquals(setOf("mediastore_version", "sync_cursor"), keys)
    }

    @Test
    fun triggersKeepLocalReferenceCurrent() {
        val db = current()
        fun ref() = db.query("SELECT local_id, local_uri FROM cloud_media WHERE id = 'c1'").single().let { (it["local_id"] as Number?)?.toLong() to it["local_uri"] }
        assertEquals(1L to "content://media/external/images/media/1", ref())
        db.exec("DELETE FROM local_media WHERE mediastore_id = 1")
        assertEquals(6L, ref().first) // nächste lokale Kopie
        db.exec("UPDATE local_media SET cloud_media_id = NULL WHERE mediastore_id = 6")
        assertEquals(null to null, ref())
        db.exec("UPDATE local_media SET cloud_media_id = 'c1' WHERE mediastore_id = 5")
        assertEquals(5L, ref().first)
        // Upsert der Entity mit veraltetem Wert wird korrigiert
        db.exec("UPDATE cloud_media SET local_id = NULL, local_uri = NULL WHERE id = 'c1'")
        assertEquals(5L, ref().first)
        // Neues Cloud-Medium zu bereits verknüpfter lokaler Datei (Reihenfolge Sync)
        db.exec(
            "INSERT INTO local_media (mediastore_id, volume_name, content_uri, media_type, display_name, size, date_added, date_modified, " +
                "generation_modified, is_favorite, is_raw, taken_at, local_sort_millis, local_date_epoch_day, sha256, cloud_media_id, backup_state, " +
                "attempts, next_attempt_at, category_key, category_label, last_seen_scan) " +
                "VALUES (9, 'v', 'content://9', 'image', 'n', 1, 1, 1, 1, 0, 0, 1, 1, 0, 's9', 'c9', 'UPLOADED', 0, 0, 'k', 'l', 0)",
        )
        db.exec(
            "INSERT INTO cloud_media (id, sha256, media_type, mime_type, is_raw, size, taken_at, local_sort_millis, local_date_epoch_day, " +
                "pack_period, is_favorite, backup_state, has_thumb, has_large, category_key, category_label, hidden_in_timeline, link_hidden) " +
                "VALUES ('c9', 's9', 'image', 'image/jpeg', 0, 1, 1, 1, 0, '2024-05', 0, 'pending', 0, 0, 'k', 'l', 0, 0)",
        )
        assertEquals(9L, (db.scalar("SELECT local_id FROM cloud_media WHERE id = 'c9'") as Number).toLong())
    }

    @Test
    fun triggersAreIdempotentAndApplyToFreshSchema() {
        val db = current()
        db.execAll(PolderSchemaSql.TRIGGERS) // onOpen bei jedem Start
        assertEquals(5, db.triggers().size)
        freshV2()?.let { fresh ->
            fresh.execAll(PolderSchemaSql.TRIGGERS)
            assertEquals(5, fresh.triggers().size)
        }
    }

    @Test
    fun triggersTerminateWithRecursiveTriggersEnabled() {
        val db = current()
        db.exec("PRAGMA recursive_triggers = ON")
        db.execAll(PolderSchemaSql.TRIGGERS)
        // Upsert mit veralteten Werten, Verknüpfen, Entkoppeln, Neuanlage – darf nicht endlos rekursieren
        db.exec("UPDATE cloud_media SET local_id = 999, local_uri = 'x'")
        db.exec("UPDATE local_media SET cloud_media_id = cloud_media_id, content_uri = content_uri || '?'")
        db.exec("UPDATE local_media SET cloud_media_id = NULL WHERE mediastore_id = 1")
        db.exec(
            "INSERT INTO local_media (mediastore_id, volume_name, content_uri, media_type, display_name, size, date_added, date_modified, " +
                "generation_modified, is_favorite, is_raw, taken_at, local_sort_millis, local_date_epoch_day, sha256, cloud_media_id, backup_state, " +
                "attempts, next_attempt_at, category_key, category_label, last_seen_scan) " +
                "VALUES (19, 'v', 'content://19', 'image', 'n', 1, 1, 1, 1, 0, 0, 1, 1, 0, 's19', 'c19', 'UPLOADED', 0, 0, 'k', 'l', 0)",
        )
        db.exec(
            "INSERT INTO cloud_media (id, sha256, media_type, mime_type, is_raw, size, taken_at, local_sort_millis, local_date_epoch_day, " +
                "pack_period, is_favorite, backup_state, has_thumb, has_large, category_key, category_label, hidden_in_timeline, link_hidden) " +
                "VALUES ('c19', 's19', 'image', 'image/jpeg', 0, 1, 1, 1, 0, '2024-05', 0, 'pending', 0, 0, 'k', 'l', 0, 0)",
        )
        assertEquals(19L, (db.scalar("SELECT local_id FROM cloud_media WHERE id = 'c19'") as Number).toLong())
        assertEquals("content://19", db.scalar("SELECT local_uri FROM cloud_media WHERE id = 'c19'"))
        // Kein Cloud-Medium zeigt auf eine lokale Datei, die nicht mit ihm verknüpft ist
        assertEquals(
            0L,
            (db.scalar("SELECT COUNT(*) FROM cloud_media c WHERE c.local_id IS NOT NULL AND NOT EXISTS " +
                "(SELECT 1 FROM local_media l WHERE l.mediastore_id = c.local_id AND l.cloud_media_id = c.id)") as Number).toLong(),
        )
        db.execAll(PolderSchemaSql.TRIGGERS) // erneutes Öffnen ersetzt die Trigger
        assertEquals(5, db.triggers().size)
    }

    @Test
    fun resetCloudDataKeepsHashes() {
        val db = current()
        db.execAll(PolderSchemaSql.RESET_CLOUD_DATA)
        assertEquals(0L, (db.scalar("SELECT COUNT(*) FROM cloud_media") as Number).toLong())
        val rows = db.query("SELECT mediastore_id, sha256, backup_state, cloud_media_id, trashed_cloud_id FROM local_media ORDER BY mediastore_id")
        assertEquals(6, rows.size)
        assertTrue(rows.all { it["cloud_media_id"] == null && it["trashed_cloud_id"] == null })
        assertEquals("s1", rows[0]["sha256"])
        assertEquals("QUEUED", rows[0]["backup_state"])
        assertEquals("NEW", rows[3]["backup_state"]) // ohne Hash
        assertEquals(setOf("mediastore_version"), db.query("SELECT kv_key FROM kv").map { it["kv_key"] }.toSet())
    }
}
