package com.lumamedien.polder.data.db

import com.lumamedien.polder.data.model.GalleryFilter
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** DAO-SQL der Sicherung und der Zeitleiste gegen echtes SQLite (aktuelles Schema: Version 1 + Migrationen). */
class BackupSqlTest {

    private fun db(): SqliteTestDb = SqliteTestDb.current()

    private fun SqliteTestDb.local(
        id: Long,
        state: String,
        sort: Long = id,
        type: String = "image",
        cloudId: String? = null,
        next: Long = 0,
        trashedCloudId: String? = null,
        sha: String? = null,
    ) = exec(
        "INSERT INTO local_media (mediastore_id, volume_name, content_uri, media_type, display_name, size, date_added, date_modified, " +
            "generation_modified, is_favorite, is_raw, taken_at, local_sort_millis, local_date_epoch_day, sha256, cloud_media_id, trashed_cloud_id, " +
            "backup_state, attempts, next_attempt_at, category_key, category_label, last_seen_scan) " +
            "VALUES (?, 'external_primary', ?, ?, 'n', 1, 1, 1, 1, 0, 0, 1, ?, 0, ?, ?, ?, ?, 0, ?, 'camera', 'Kamera', 0)",
        id, "content://media/$id", type, sort, sha, cloudId, trashedCloudId, state, next,
    )

    private fun SqliteTestDb.cloud(id: String, state: String = "verified", trashed: Boolean = false, sort: Long = 0, hidden: Boolean = trashed) = exec(
        "INSERT INTO cloud_media (id, sha256, media_type, mime_type, is_raw, size, taken_at, local_sort_millis, local_date_epoch_day, " +
            "pack_period, is_favorite, trashed_at, backup_state, has_thumb, has_large, category_key, category_label, hidden_in_timeline, link_hidden) " +
            "VALUES (?, ?, 'image', 'image/jpeg', 0, 1, 1, ?, 0, '2024-05', 0, ?, ?, 1, 0, 'camera', 'Kamera', ?, 0)",
        id, "sha-$id", sort, if (trashed) 1L else null, state, if (hidden) 1 else 0,
    )

    private fun candidates(db: SqliteTestDb, now: Long = 100, includeVideos: Boolean = true, limit: Int = 100) =
        db.queryNamed(PolderSchemaSql.BACKUP_CANDIDATES, mapOf("now" to now, "includeVideos" to if (includeVideos) 1 else 0, "limit" to limit))
            .map { (it["mediastore_id"] as Number).toLong() }

    @Test
    fun candidatesNewestFirstOnlyUnlinkedAndDue() {
        val db = db()
        db.cloud("c1")
        db.local(1, "NEW", sort = 10)
        db.local(2, "QUEUED", sort = 30)
        db.local(3, "FAILED", sort = 20, next = 500) // Backoff läuft noch
        db.local(4, "FAILED", sort = 25, cloudId = "c1") // verknüpft → nie Kandidat (M1)
        db.local(5, "UPLOADED", sort = 40, cloudId = "c1")
        db.local(6, "SKIPPED", sort = 50, trashedCloudId = "c9")
        db.local(7, "NEW", sort = 60, type = "video")
        assertEquals(listOf(7L, 2L, 1L), candidates(db))
        assertEquals(listOf(2L, 1L), candidates(db, includeVideos = false))
        assertEquals(listOf(7L, 2L, 3L, 1L), candidates(db, now = 1000))
        fun pending(includeVideos: Int) =
            (db.queryNamed(PolderSchemaSql.PENDING_COUNT, mapOf("includeVideos" to includeVideos)).single().values.first() as Number).toLong()
        assertEquals(3L, pending(0)) // 1, 2, 3 (Video 7 zurückgestellt, 4 verknüpft)
        assertEquals(4L, pending(1))
    }

    @Test
    fun countsDistinguishVerifiedServerAndTrash() {
        val db = db()
        db.cloud("v", state = "verified")
        db.cloud("p", state = "pending")
        db.cloud("t", state = "verified", trashed = true)
        db.local(1, "UPLOADED", cloudId = "v")
        db.local(2, "UPLOADED", cloudId = "p")
        db.local(3, "SKIPPED", trashedCloudId = "t")
        db.local(4, "SKIPPED")
        db.local(5, "NEW")
        db.local(6, "FAILED")
        val c = db.query(PolderSchemaSql.BACKUP_COUNTS).single().mapValues { (it.value as Number).toInt() }
        assertEquals(1, c["verified"])
        assertEquals(1, c["on_server"])
        assertEquals(1, c["pending"])
        assertEquals(1, c["failed"])
        assertEquals(1, c["trashed_in_cloud"])
        assertEquals(1, c["skipped"])
        assertEquals(6, c["total"])
    }

    @Test
    fun countsOnEmptyTableAreZero() {
        val c = db().query(PolderSchemaSql.BACKUP_COUNTS).single()
        assertTrue(c.values.all { (it as Number).toInt() == 0 })
    }

    @Test
    fun timelineIsIndexMergedAndOrdered() {
        val db = db()
        db.cloud("a", sort = 300)
        db.cloud("b", sort = 100)
        db.cloud("z", sort = 300)
        db.cloud("h", sort = 999, trashed = true)
        db.local(1, "NEW", sort = 200)
        db.local(2, "UPLOADED", sort = 500, cloudId = "a") // nur als Cloud-Eintrag sichtbar
        db.local(3, "NEW", sort = 300)
        val q = GalleryQueryBuilder.list(GalleryFilter.Timeline)
        val keys = db.query("SELECT * FROM ( ${q.sql} ) LIMIT 50 OFFSET 0", *q.args.toTypedArray()).map { it["item_key"] }
        // gleiche Ortszeit: Cloud (TEXT) vor lokal (INTEGER), innerhalb absteigend
        assertEquals(listOf("c:z", "c:a", "l:3", "l:1", "c:b"), keys)
        val row = db.query(q.sql, *q.args.toTypedArray()).first { it["item_key"] == "c:a" }
        assertEquals("content://media/2", row["content_uri"])
        // Seitenweise wie Room (LIMIT/OFFSET um die Abfrage) – ohne Sortierung der ganzen Vereinigung
        val plan = db.query("EXPLAIN QUERY PLAN SELECT * FROM ( ${q.sql} ) LIMIT 50 OFFSET 2", *q.args.toTypedArray()).map { it["detail"].toString() }
        assertFalse(plan.toString(), plan.any { it.contains("TEMP B-TREE") })
        assertTrue(plan.toString(), plan.any { it.contains("index_cloud_media_hidden_in_timeline_local_sort_millis_id") })
        assertTrue(plan.toString(), plan.any { it.contains("index_local_media_cloud_media_id_local_sort_millis") })
        // Position passt zur Reihenfolge
        for ((index, key) in keys.withIndex()) {
            val r = db.query(GalleryQueryBuilder.byKey(key as String).sql, *GalleryQueryBuilder.byKey(key).args.toTypedArray()).single()
            val p = GalleryQueryBuilder.position(GalleryFilter.Timeline, (r["local_sort_millis"] as Number).toLong(), key)
            assertEquals(key, index.toLong(), (db.scalar(p.sql, *p.args.toTypedArray()) as Number).toLong())
        }
    }

    @Test
    fun allFiltersRunAndCount() {
        val db = db()
        db.cloud("a", sort = 1)
        db.local(1, "NEW")
        val filters = listOf(
            GalleryFilter.Timeline, GalleryFilter.Favorites, GalleryFilter.Videos, GalleryFilter.Archive, GalleryFilter.Trash,
            GalleryFilter.Category("camera", "Kamera"), GalleryFilter.Category("other", "X"),
            GalleryFilter.Album("al"), GalleryFilter.Person("p"), GalleryFilter.Single("c:a"), GalleryFilter.Single("l:1"),
        )
        for (f in filters) {
            for (q in listOf(GalleryQueryBuilder.list(f), GalleryQueryBuilder.keys(f), GalleryQueryBuilder.count(f), GalleryQueryBuilder.first(f))) {
                db.query(q.sql, *q.args.toTypedArray())
            }
        }
        val c = GalleryQueryBuilder.count(GalleryFilter.Timeline)
        assertEquals(2L, (db.scalar(c.sql, *c.args.toTypedArray()) as Number).toLong())
    }
}
