package com.lumamedien.polder.data.db

import com.lumamedien.polder.provider.DocId
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

/** Alben-SQL des CloudMediaProviders gegen echtes SQLite (Schema = Version 1 + Migrationen bis 5). */
class ProviderAlbumSqlTest {

    private fun db(): SqliteTestDb = SqliteTestDb().also {
        it.execAll(SqliteTestDb.V1_SCHEMA)
        it.execAll(PolderSchemaSql.MIGRATION_1_2)
        it.execAll(PolderSchemaSql.MIGRATION_2_3)
        it.execAll(PolderSchemaSql.MIGRATION_3_4)
        it.execAll(PolderSchemaSql.MIGRATION_4_5)
    }

    private fun SqliteTestDb.cloud(
        id: String,
        sort: Long,
        type: String = "image",
        mime: String = "image/jpeg",
        hidden: Boolean = false,
        trashed: Boolean = false,
        linkHidden: Boolean = false,
    ) = exec(
        "INSERT INTO cloud_media (id, sha256, media_type, mime_type, is_raw, size, width, height, taken_at, local_sort_millis, " +
            "local_date_epoch_day, pack_period, is_favorite, trashed_at, backup_state, has_thumb, has_large, category_key, " +
            "category_label, hidden_in_timeline, link_hidden) " +
            "VALUES (?, ?, ?, ?, 0, 1, 4000, 3000, ?, ?, 0, '2024-05', 0, ?, 'verified', 1, 0, 'camera', 'Kamera', ?, ?)",
        id, "sha-$id", type, mime, sort * 10, sort, if (trashed) 1L else null,
        if (hidden || trashed || linkHidden) 1 else 0, if (linkHidden) 1 else 0,
    )

    private fun SqliteTestDb.album(id: String, title: String, cover: String?, vararg media: String) {
        exec("INSERT INTO album (id, origin, title, media_count, cover_media_id) VALUES (?, 'google_takeout', ?, 0, ?)", id, title, cover)
        media.forEach { exec("INSERT INTO album_media (album_id, media_id) VALUES (?, ?)", id, it) }
    }

    private fun SqliteTestDb.run(q: SqlQuery) = query(q.sql, *q.args.toTypedArray())

    @Test
    fun albumsCountOnlyVisibleMediaWithCoverAndDate() {
        val db = db()
        db.cloud("a", 1)
        db.cloud("b", 3)
        db.cloud("archived", 9, hidden = true)
        db.cloud("trash", 8, trashed = true)
        db.cloud("linked", 7, linkHidden = true)
        db.album("x", "Urlaub", "a", "a", "b", "archived", "trash", "linked")
        db.album("y", "alles weg", "archived", "archived", "trash") // nur Unsichtbares → fehlt
        db.album("z", "Auto", "archived", "b") // Server-Cover archiviert → neuestes sichtbares
        val rows = db.run(ProviderQueries.userAlbums())
        assertEquals(listOf("z", "x"), rows.map { it["album_id"] }) // nach Titel: Auto, Urlaub
        val x = rows[1]
        assertEquals(2, (x["item_count"] as Number).toInt())
        assertEquals(30L, (x["newest_taken_at"] as Number).toLong()) // b: taken_at = 3 × 10
        assertEquals(1, (x["cover_visible"] as Number).toInt())
        assertEquals("b", x["newest_id"])
        val z = rows[0]
        assertEquals(0, (z["cover_visible"] as Number).toInt())
        assertEquals("b", z["newest_id"])
    }

    @Test
    fun albumsHonorMimeFilter() {
        val db = db()
        db.cloud("img", 1)
        db.cloud("vid", 5, type = "video", mime = "video/mp4")
        db.cloud("png", 2, mime = "image/png")
        db.album("x", "Mix", null, "img", "vid", "png")
        db.album("v", "Nur Video", null, "vid")
        val images = db.run(ProviderQueries.userAlbums(listOf("image/*")))
        assertEquals(listOf("x"), images.map { it["album_id"] })
        assertEquals(2, (images[0]["item_count"] as Number).toInt())
        assertEquals("png", images[0]["newest_id"]) // neuestes Bild, nicht das Video
        val png = db.run(ProviderQueries.userAlbums(listOf("image/png")))
        assertEquals(1, (png[0]["item_count"] as Number).toInt())
        assertEquals(2, db.run(ProviderQueries.userAlbums()).size)
    }

    @Test
    fun albumContentMatchesCountAndCarriesPickerColumns() {
        val db = db()
        db.cloud("a", 1)
        db.cloud("b", 3)
        db.cloud("archived", 9, hidden = true)
        db.album("x", "Urlaub", null, "a", "b", "archived")
        // lokale Kopie von a: local_uri pflegen die Trigger
        db.exec(
            "INSERT INTO local_media (mediastore_id, volume_name, content_uri, media_type, display_name, size, date_added, " +
                "date_modified, generation_modified, is_favorite, mediastore_favorite, is_raw, taken_at, local_sort_millis, " +
                "local_date_epoch_day, sha256, cloud_media_id, backup_state, attempts, next_attempt_at, category_key, " +
                "category_label, last_seen_scan) " +
                "VALUES (1, 'external_primary', 'content://media/1', 'image', 'n', 1, 1, 5, 1, 0, 0, 0, 10, 10, 0, 'sha-a', " +
                "'a', 'UPLOADED', 0, 0, 'camera', 'Kamera', 0)",
        )
        val rows = db.run(ProviderQueries.mediaIn(DocId.Album("x"), 100, 0, timelineVisibleOnly = true)!!)
        assertEquals(listOf("b", "a"), rows.map { it["id"] }) // neueste zuerst, ohne Archiv
        assertEquals(4000, (rows[0]["width"] as Number).toInt())
        assertEquals(3000, (rows[0]["height"] as Number).toInt())
        assertNull(rows[0]["local_uri"])
        assertEquals("content://media/1", rows[1]["local_uri"])
    }

    @Test
    fun categoriesHonorMimeFilter() {
        val db = db()
        db.cloud("img", 1)
        db.cloud("vid", 2, type = "video", mime = "video/mp4")
        val all = db.run(ProviderQueries.categories())
        assertEquals(2, (all.single()["item_count"] as Number).toInt())
        val videos = db.run(ProviderQueries.categories(ProviderQueries.mimeFilter(listOf("video/*"))))
        assertEquals(1, (videos.single()["item_count"] as Number).toInt())
        val cover = db.run(
            ProviderQueries.mediaIn(DocId.Category("camera", ""), 1, 0, true, ProviderQueries.mimeFilter(listOf("video/*")))!!,
        )
        assertEquals("vid", cover.single()["id"])
    }
}
