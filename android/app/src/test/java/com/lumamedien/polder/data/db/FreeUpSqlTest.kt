package com.lumamedien.polder.data.db

import org.junit.Assert.assertEquals
import org.junit.Test

/** SQL von „Speicher freigeben“ gegen echtes SQLite (aktuelles Schema: Version 1 + Migrationen). */
class FreeUpSqlTest {

    private fun db(): SqliteTestDb = SqliteTestDb.current()

    /** Gerätedatei, standardmäßig verknüpft, gehasht und seit dem Hashen unverändert. */
    private fun SqliteTestDb.local(
        id: Long,
        cloudId: String?,
        takenAt: Long,
        sha: String? = cloudId?.let { "sha-$it" },
        size: Long = 100,
        changed: Boolean = false,
        favorite: Boolean = false,
        mediastoreFavorite: Boolean = false,
    ) = exec(
        "INSERT INTO local_media (mediastore_id, volume_name, content_uri, media_type, display_name, size, date_added, date_modified, " +
            "generation_modified, is_favorite, mediastore_favorite, is_raw, taken_at, local_sort_millis, local_date_epoch_day, sha256, " +
            "hashed_size, hashed_date_modified, cloud_media_id, backup_state, attempts, next_attempt_at, category_key, category_label, last_seen_scan) " +
            "VALUES (?, 'external_primary', ?, 'image', 'n', ?, 1, 5, 1, ?, ?, 0, ?, ?, 0, ?, ?, ?, ?, 'UPLOADED', 0, 0, 'camera', 'Kamera', 0)",
        id, "content://media/$id", size, if (favorite) 1 else 0, if (mediastoreFavorite) 1 else 0, takenAt, takenAt, sha,
        size, if (changed) 9L else 5L, cloudId,
    )

    private fun SqliteTestDb.cloud(id: String, state: String = "verified", trashed: Boolean = false, favorite: Boolean = false) = exec(
        "INSERT INTO cloud_media (id, sha256, media_type, mime_type, is_raw, size, taken_at, local_sort_millis, local_date_epoch_day, " +
            "pack_period, is_favorite, trashed_at, backup_state, has_thumb, has_large, category_key, category_label, hidden_in_timeline, link_hidden) " +
            "VALUES (?, ?, 'image', 'image/jpeg', 0, 1, 1, 0, 0, '2024-05', ?, ?, ?, 1, 0, 'camera', 'Kamera', 0, 0)",
        id, "sha-$id", if (favorite) 1 else 0, if (trashed) 1L else null, state,
    )

    private fun candidates(db: SqliteTestDb, cutoff: Long, favorites: Boolean = false) =
        db.queryNamed(
            PolderSchemaSql.FREE_UP_CANDIDATES,
            mapOf("cutoff" to cutoff, "includeFavorites" to if (favorites) 1 else 0, "limit" to 500),
        ).map { (it["mediastore_id"] as Number).toLong() }

    @Test
    fun nurGepruefteNichtGeloeschteUnveraenderteUndAlteDateien() {
        val db = db()
        db.cloud("ok")
        db.cloud("ok2")
        db.cloud("pending", state = "pending")
        db.cloud("trash", trashed = true)
        db.cloud("other")
        db.cloud("young")
        db.local(1, "ok", takenAt = 10)
        db.local(2, "ok2", takenAt = 5) // älter → zuerst
        db.local(3, "pending", takenAt = 10) // noch nicht verified → nie
        db.local(4, "trash", takenAt = 10) // Cloud-Kopie im Papierkorb → nie
        db.local(5, null, takenAt = 10, sha = "sha-x") // nicht verknüpft → nie
        db.local(6, "other", takenAt = 10, sha = "sha-anders") // andere Prüfsumme → nie
        db.local(7, "ok", takenAt = 10, changed = true) // seit dem Hashen verändert → nie
        db.local(8, "young", takenAt = 500) // zu jung
        assertEquals(listOf(2L, 1L), candidates(db, cutoff = 100))
        // „Sofort“: Grenze = jetzt → auch die junge Datei
        assertEquals(listOf(2L, 1L, 8L), candidates(db, cutoff = 1000))
        val stats = db.queryNamed(PolderSchemaSql.FREE_UP_STATS, mapOf("cutoff" to 100, "includeFavorites" to 0)).single()
        assertEquals(2L, (stats["item_count"] as Number).toLong())
        assertEquals(200L, (stats["total_bytes"] as Number).toLong())
    }

    @Test
    fun favoritenBleibenStandardmaessigAufDemGeraet() {
        val db = db()
        db.cloud("a")
        db.cloud("b")
        db.cloud("c", favorite = true)
        db.cloud("d")
        db.local(1, "a", takenAt = 1, favorite = true) // in der App markiert
        db.local(2, "b", takenAt = 1, mediastoreFavorite = true) // MediaStore-Favorit
        db.local(3, "c", takenAt = 1) // Cloud-Favorit
        db.local(4, "d", takenAt = 1)
        assertEquals(listOf(4L), candidates(db, cutoff = 100))
        assertEquals(listOf(1L, 2L, 3L, 4L), candidates(db, cutoff = 100, favorites = true))
    }

    @Test
    fun ohneKandidatenNullStatt() {
        val db = db()
        val stats = db.queryNamed(PolderSchemaSql.FREE_UP_STATS, mapOf("cutoff" to 100, "includeFavorites" to 0)).single()
        assertEquals(0L, (stats["item_count"] as Number).toLong())
        assertEquals(0L, (stats["total_bytes"] as Number).toLong())
    }

    /** `:ids` (Liste) wie Room es expandiert: als Literalliste einsetzen. */
    private fun verifiedIds(db: SqliteTestDb, ids: List<Long>) =
        db.query(PolderSchemaSql.VERIFIED_LOCAL_IDS.replace(":ids", ids.joinToString(",")))
            .map { (it["mediastore_id"] as Number).toLong() }.toSet()

    @Test
    fun erneutePruefungVorDemEndgueltigenLoeschen() {
        val db = db()
        db.cloud("ok")
        db.cloud("pending", state = "pending")
        db.cloud("trash", trashed = true)
        db.cloud("fav", favorite = true)
        db.local(1, "ok", takenAt = 10)
        db.local(2, "pending", takenAt = 10) // nicht verified → nie endgültig
        db.local(3, "trash", takenAt = 10) // Cloud-Kopie im Papierkorb → nie
        db.local(4, null, takenAt = 10, sha = "sha-x") // nur lokal → nie
        db.local(5, "ok", takenAt = 10, changed = true) // seit dem Hashen verändert → nie
        db.local(6, "fav", takenAt = 999_999) // Favorit und jung: Frist/Favoriten zählen hier nicht
        db.local(7, "ok", takenAt = 10) // gesichert, aber nicht angefragt
        assertEquals(setOf(1L, 6L), verifiedIds(db, listOf(1L, 2L, 3L, 4L, 5L, 6L)))
        // Cloud-Kopie landet inzwischen im Papierkorb → bei der erneuten Prüfung nicht mehr sicher
        db.exec("UPDATE cloud_media SET trashed_at = 1 WHERE id = 'ok'")
        assertEquals(setOf(6L), verifiedIds(db, listOf(1L, 6L, 7L)))
    }
}
