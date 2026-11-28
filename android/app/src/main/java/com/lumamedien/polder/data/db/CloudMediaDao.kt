package com.lumamedien.polder.data.db

import androidx.room.Dao
import androidx.room.Insert
import androidx.room.OnConflictStrategy
import androidx.room.Query
import androidx.room.Transaction
import androidx.room.Upsert
import kotlinx.coroutines.flow.Flow

@Dao
abstract class CloudMediaDao {

    // ---- 360° ----

    /** Projektion, Parameter und Quellen eines Mediums für die 360°-Ansicht. */
    @Query("SELECT id, projection, pano_json, video_codec, width, height, local_uri FROM cloud_media WHERE id = :id")
    abstract suspend fun panoRow(id: String): PanoRow?

    /** Lokale Kopie eines (Proxy-)Mediums, falls auf dem Gerät. */
    @Query("SELECT local_uri FROM cloud_media WHERE id = :id")
    abstract suspend fun localUriOf(id: String): String?

    // ---- Schreiben ----

    @Upsert
    abstract suspend fun upsertMedia(media: List<CloudMediaEntity>)

    @Upsert
    abstract suspend fun upsertOne(media: CloudMediaEntity)

    @Query("DELETE FROM cloud_source WHERE media_id IN (:mediaIds)")
    abstract suspend fun deleteSourcesOf(mediaIds: List<String>)

    @Insert(onConflict = OnConflictStrategy.REPLACE)
    abstract suspend fun insertSources(sources: List<CloudSourceEntity>)

    @Query("DELETE FROM media_link WHERE media_id IN (:mediaIds)")
    abstract suspend fun deleteLinksOf(mediaIds: List<String>)

    @Insert(onConflict = OnConflictStrategy.REPLACE)
    abstract suspend fun insertLinks(links: List<MediaLinkEntity>)

    @Query("DELETE FROM album_media WHERE media_id IN (:mediaIds)")
    abstract suspend fun deleteAlbumMembershipOf(mediaIds: List<String>)

    @Insert(onConflict = OnConflictStrategy.REPLACE)
    abstract suspend fun insertAlbumMembership(rows: List<AlbumMediaEntity>)

    @Query("DELETE FROM person_media WHERE media_id IN (:mediaIds)")
    abstract suspend fun deletePersonMembershipOf(mediaIds: List<String>)

    @Insert(onConflict = OnConflictStrategy.REPLACE)
    abstract suspend fun insertPersonMembership(rows: List<PersonMediaEntity>)

    @Query("DELETE FROM cloud_media WHERE id IN (:ids)")
    abstract suspend fun deleteMediaRows(ids: List<String>)

    /** Schreibt Medien samt Herkünften, Verknüpfungen und Album-/Personen-Zuordnung (ersetzt alte). */
    @Transaction
    open suspend fun saveBundles(bundles: List<CloudMediaBundle>) {
        if (bundles.isEmpty()) return
        for (chunk in bundles.chunked(CHUNK)) {
            val ids = chunk.map { it.media.id }
            deleteSourcesOf(ids)
            deleteLinksOf(ids)
            deleteAlbumMembershipOf(ids)
            deletePersonMembershipOf(ids)
            upsertMedia(chunk.map { it.media })
            insertSources(chunk.flatMap { it.sources })
            insertLinks(chunk.flatMap { it.links })
            insertAlbumMembership(chunk.flatMap { b -> b.albumIds.map { AlbumMediaEntity(it, b.media.id) } })
            insertPersonMembership(chunk.flatMap { b -> b.personIds.map { PersonMediaEntity(it, b.media.id) } })
        }
    }

    /** Entfernt Medien vollständig (endgültig gelöscht). */
    @Transaction
    open suspend fun deleteMedia(ids: List<String>) {
        for (chunk in ids.chunked(CHUNK)) {
            deleteSourcesOf(chunk)
            deleteLinksOf(chunk)
            deleteAlbumMembershipOf(chunk)
            deletePersonMembershipOf(chunk)
            deleteMediaRows(chunk)
        }
    }

    /** Angekommen, aber auf der Storage Box noch nicht geprüft (Server-Zustand pending/stored, nicht im Papierkorb). */
    @Query("SELECT COUNT(*) FROM cloud_media WHERE backup_state IN ('pending', 'stored') AND trashed_at IS NULL")
    abstract suspend fun unverifiedCount(): Int

    @Query("UPDATE cloud_media SET local_thumb_path = :path WHERE id = :id")
    abstract suspend fun setThumbPath(id: String, path: String?)

    @Query("UPDATE cloud_media SET category_key = :key, category_label = :label WHERE id = :id")
    abstract suspend fun updateCategory(id: String, key: String, label: String)

    @Query("UPDATE cloud_media SET local_trashed_uris = :uris WHERE id = :id")
    abstract suspend fun setLocalTrashedUris(id: String, uris: String?)

    // ---- Lesen ----

    @Query("SELECT * FROM cloud_media WHERE id = :id")
    abstract suspend fun get(id: String): CloudMediaEntity?

    @Query("SELECT * FROM cloud_media WHERE id = :id")
    abstract fun observe(id: String): Flow<CloudMediaEntity?>

    @Query("SELECT * FROM cloud_media WHERE id IN (:ids)")
    abstract suspend fun getManyChunk(ids: List<String>): List<CloudMediaEntity>

    /** Beliebig viele IDs (in Stücken, SQLite-Variablenlimit 999 unter Android 11). */
    open suspend fun getMany(ids: List<String>): List<CloudMediaEntity> =
        if (ids.size <= CHUNK) getManyChunk(ids) else ids.chunked(CHUNK).flatMap { getManyChunk(it) }

    @Query("SELECT * FROM cloud_media WHERE sha256 = :sha LIMIT 1")
    abstract suspend fun findBySha(sha: String): CloudMediaEntity?

    @Query("SELECT * FROM cloud_source WHERE media_id = :mediaId ORDER BY position")
    abstract suspend fun sourcesOf(mediaId: String): List<CloudSourceEntity>

    @Query("SELECT * FROM cloud_source WHERE media_id = :mediaId ORDER BY position")
    abstract fun observeSources(mediaId: String): Flow<List<CloudSourceEntity>>

    @Query("SELECT * FROM cloud_source WHERE media_id IN (:mediaIds) ORDER BY media_id, position")
    abstract suspend fun sourcesOfMany(mediaIds: List<String>): List<CloudSourceEntity>

    @Query("SELECT * FROM media_link WHERE media_id = :mediaId")
    abstract fun observeLinks(mediaId: String): Flow<List<MediaLinkEntity>>

    @Query("SELECT id FROM cloud_media WHERE id > :afterId ORDER BY id LIMIT :limit")
    abstract suspend fun idsAfter(afterId: String, limit: Int): List<String>

    @Query("SELECT id FROM cloud_media")
    abstract suspend fun allIds(): List<String>

    /** Für die Neuberechnung der Kategorien: nur ID + aktuelle Kategorie. */
    @Query("SELECT id, category_key, category_label FROM cloud_media WHERE id > :afterId ORDER BY id LIMIT :limit")
    abstract suspend fun categoriesAfter(afterId: String, limit: Int): List<CloudCategoryRow>

    /** Cloud-Medien (nicht im Papierkorb, nicht ausgeblendet), von denen es keine lokale Kopie gibt. */
    @Query(
        "SELECT c.id FROM cloud_media c WHERE c.trashed_at IS NULL AND c.link_hidden = 0 AND NOT EXISTS " +
            "(SELECT 1 FROM local_media l WHERE l.cloud_media_id = c.id OR l.sha256 = c.sha256) ORDER BY c.local_sort_millis DESC",
    )
    abstract suspend fun idsWithoutLocalCopy(): List<String>

    @Query("SELECT id FROM cloud_media WHERE trashed_at IS NOT NULL")
    abstract suspend fun trashedIds(): List<String>

    @Query("SELECT COUNT(*) FROM cloud_media")
    abstract suspend fun count(): Int

    /** Anzahl fehlender lokaler Thumbs in einer Paket-Periode. */
    @Query("SELECT COUNT(*) FROM cloud_media WHERE pack_period = :period AND has_thumb = 1 AND local_thumb_path IS NULL")
    abstract suspend fun missingThumbCount(period: String): Int

    @Query("SELECT id FROM cloud_media WHERE pack_period = :period AND local_thumb_path IS NULL")
    abstract suspend fun idsWithoutThumbPath(period: String): List<String>

    /** Mehrere Thumb-Pfade in einer Transaktion setzen (eine Invalidierung). */
    @Transaction
    open suspend fun setThumbPaths(paths: Map<String, String>) {
        for ((id, path) in paths) setThumbPath(id, path)
    }

    /** IDs ohne lokales Thumb, neueste zuerst. */
    @Query(
        "SELECT id FROM cloud_media WHERE has_thumb = 1 AND local_thumb_path IS NULL AND trashed_at IS NULL " +
            "ORDER BY local_sort_millis DESC LIMIT :limit",
    )
    abstract suspend fun missingThumbIds(limit: Int): List<String>

    /** Kategorie-Kacheln (inkl. nur-lokaler Medien), Cover = neuestes Element. */
    @Query(
        """
        SELECT category_key, category_label, item_count, cover_key, cover_uri FROM (
            SELECT category_key, category_label, COUNT(*) AS item_count, MAX(local_sort_millis) AS latest,
                   item_key AS cover_key, content_uri AS cover_uri
            FROM (
                SELECT c.category_key AS category_key, c.category_label AS category_label,
                       c.local_sort_millis AS local_sort_millis, 'c:' || c.id AS item_key, NULL AS content_uri
                FROM cloud_media c WHERE c.hidden_in_timeline = 0
                UNION ALL
                SELECT l.category_key AS category_key, l.category_label AS category_label,
                       l.local_sort_millis AS local_sort_millis, 'l:' || l.mediastore_id AS item_key, l.content_uri AS content_uri
                FROM local_media l WHERE l.cloud_media_id IS NULL
            )
            GROUP BY category_key, CASE WHEN category_key = 'other' THEN category_label ELSE '' END
        )
        ORDER BY item_count DESC
        """,
    )
    abstract fun observeCategories(): Flow<List<CategoryCountRow>>

    companion object {
        /** SQLite-Variablenlimit beachten. */
        const val CHUNK = 400
    }
}
