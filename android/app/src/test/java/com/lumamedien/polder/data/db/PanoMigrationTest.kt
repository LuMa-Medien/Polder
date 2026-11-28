package com.lumamedien.polder.data.db

import com.lumamedien.polder.data.model.GalleryFilter
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

/** Migration 3 → 4 (360°-Spalten in cloud_media) gegen echtes SQLite; Vergleich mit Rooms Export 4.json, sobald eingecheckt. */
class PanoMigrationTest {

    /** Schema genau nach Migration 3 → 4 (ohne Trigger: die aktuellen lesen Spalten späterer Versionen). */
    private fun v4Only(): SqliteTestDb = SqliteTestDb().also {
        it.execAll(SqliteTestDb.V1_SCHEMA)
        it.execAll(PolderSchemaSql.MIGRATION_1_2)
        it.execAll(PolderSchemaSql.MIGRATION_2_3)
        it.execAll(PolderSchemaSql.MIGRATION_3_4)
    }

    /** Aktuelles Schema (enthält die Spalten von Version 4) mit Triggern. */
    private fun v4(): SqliteTestDb = SqliteTestDb.current()

    private fun SqliteTestDb.cloud(id: String, projection: String?) = exec(
        "INSERT INTO cloud_media (id, sha256, media_type, mime_type, is_raw, size, taken_at, local_sort_millis, local_date_epoch_day, " +
            "pack_period, is_favorite, backup_state, has_thumb, has_large, category_key, category_label, hidden_in_timeline, link_hidden, " +
            "projection, pano_json, video_codec) " +
            "VALUES (?, ?, 'video', 'video/mp4', 0, 1, 1, 1, 0, '2025-03', 0, 'verified', 1, 0, 'camera', 'Kamera', 0, 0, ?, ?, 'hevc')",
        id, "sha-$id", projection, if (projection != null) "{\"params\":{\"layout\":\"two_tracks\"}}" else null,
    )

    @Test
    fun addsNullableColumns() {
        val db = v4()
        val cols = db.columns("cloud_media")
        assertEquals(44, cols.size) // 43 in Version 4, + local_ref_changed_at (Version 5)
        for (c in listOf("projection", "pano_json", "video_codec")) {
            assertEquals(listOf("TEXT", "0", null, "0"), cols[c])
        }
        // Daten aus Version 3 bleiben, neue Spalten sind leer
        db.cloud("a", null)
        db.cloud("b", "dual_fisheye")
        val rows = db.query("SELECT id, projection FROM cloud_media ORDER BY id")
        assertNull(rows[0]["projection"])
        assertEquals("dual_fisheye", rows[1]["projection"])
    }

    @Test
    fun timelineQueryReturnsProjection() {
        val db = v4()
        db.cloud("a", null)
        db.cloud("b", "equirectangular")
        val q = GalleryQueryBuilder.list(GalleryFilter.Timeline)
        val rows = db.query(q.sql, *q.args.toTypedArray()).associateBy { it["cloud_id"] }
        assertEquals("equirectangular", rows["b"]?.get("projection"))
        assertNull(rows["a"]?.get("projection"))
    }

    private fun v3(): SqliteTestDb = SqliteTestDb().also {
        it.execAll(SqliteTestDb.V1_SCHEMA)
        it.execAll(PolderSchemaSql.MIGRATION_1_2)
        it.execAll(PolderSchemaSql.MIGRATION_2_3)
        it.execAll(PolderSchemaSql.TRIGGERS.filter { s -> s.startsWith("DROP") }) // Zwischenstand ohne Trigger (die aktuellen brauchen Version 5)
    }

    private fun SqliteTestDb.migrateTo4() {
        execAll(PolderSchemaSql.MIGRATION_3_4)
        execAll(PolderSchemaSql.MIGRATION_3_4_DATA)
        execAll(PolderSchemaSql.MIGRATION_4_5)
        execAll(PolderSchemaSql.TRIGGERS)
    }

    private fun SqliteTestDb.refetchFlag(): Any? =
        query("SELECT kv_value FROM kv WHERE kv_key = ?", KvKeys.MEDIA_REFETCH_PENDING).firstOrNull()?.get("kv_value")

    @Test
    fun migrationSchedulesRefetchOfMirroredMediaWithoutResettingSync() {
        val db = v3()
        db.exec(
            "INSERT INTO cloud_media (id, sha256, media_type, mime_type, is_raw, size, taken_at, local_sort_millis, local_date_epoch_day, " +
                "pack_period, is_favorite, backup_state, has_thumb, has_large, category_key, category_label, hidden_in_timeline, link_hidden) " +
                "VALUES ('a', 'sha-a', 'video', 'video/mp4', 0, 1, 1, 1, 0, '2025-03', 0, 'verified', 1, 0, 'camera', 'Kamera', 0, 0)",
        )
        db.exec("INSERT INTO kv (kv_key, kv_value) VALUES (?, '1'), (?, '88412-0')", KvKeys.SYNC_INITIAL_DONE, KvKeys.SYNC_CURSOR)
        db.migrateTo4()
        assertEquals("1", db.refetchFlag())
        // Erstsync-Stand bleibt (sonst würden im Feed wartende Löschungen nur „vergessen“)
        assertEquals("1", db.query("SELECT kv_value FROM kv WHERE kv_key = ?", KvKeys.SYNC_INITIAL_DONE).single()["kv_value"])
        assertEquals("88412-0", db.query("SELECT kv_value FROM kv WHERE kv_key = ?", KvKeys.SYNC_CURSOR).single()["kv_value"])
        assertEquals(1L, (db.scalar("SELECT COUNT(*) FROM cloud_media") as Number).toLong())
    }

    @Test
    fun migrationWithoutMirroredMediaNeedsNoRefetch() {
        val db = v3()
        db.migrateTo4()
        assertNull(db.refetchFlag())
    }

    @Test
    fun trashHidesProxyVideos() {
        val db = v4()
        db.cloud("insv", "dual_fisheye")
        db.cloud("lrv", "dual_fisheye")
        db.cloud("other", null)
        db.exec("UPDATE cloud_media SET trashed_at = 5, link_hidden = CASE WHEN id = 'lrv' THEN 1 ELSE 0 END")
        db.exec("INSERT INTO media_link (media_id, kind, related_media_id, direction) VALUES ('lrv', 'proxy_of', 'insv', 'out'), ('insv', 'proxy_of', 'lrv', 'in')")
        val q = GalleryQueryBuilder.list(GalleryFilter.Trash)
        val ids = db.query(q.sql, *q.args.toTypedArray()).map { it["cloud_id"] }.toSet()
        assertEquals(setOf("insv", "other"), ids)
        val c = GalleryQueryBuilder.count(GalleryFilter.Trash)
        assertEquals(2L, (db.scalar(c.sql, *c.args.toTypedArray()) as Number).toLong())
    }

    @Test
    fun migrationMatchesRoomExportWhenAvailable() {
        val schema = SqliteTestDb.roomSchema(4) ?: return // 4.json entsteht beim CI-Build (Artefakt „room-schemas“)
        val fresh = SqliteTestDb().also { it.execAll(schema) }
        val migrated = v4Only()
        for (table in listOf("cloud_media", "local_media", "backup_folder", "folder_file")) {
            assertEquals("Spalten $table", fresh.columns(table), migrated.columns(table))
            assertEquals("Indizes $table", fresh.indices(table), migrated.indices(table))
        }
    }
}
