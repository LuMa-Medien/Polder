package com.lumamedien.polder.data.db

import androidx.paging.PagingSource
import androidx.room.Dao
import androidx.room.Insert
import androidx.room.OnConflictStrategy
import androidx.room.Query
import androidx.room.RawQuery
import androidx.room.Transaction
import androidx.room.Upsert
import androidx.sqlite.db.SupportSQLiteQuery
import kotlinx.coroutines.flow.Flow

@Dao
abstract class AlbumDao {
    @Upsert
    abstract suspend fun upsertAlbums(albums: List<AlbumEntity>)

    @Query("DELETE FROM album WHERE id IN (:ids)")
    abstract suspend fun deleteAlbumRows(ids: List<String>)

    @Query("DELETE FROM album_media WHERE album_id IN (:ids)")
    abstract suspend fun deleteAlbumMembers(ids: List<String>)

    @Transaction
    open suspend fun deleteAlbums(ids: List<String>) {
        for (chunk in ids.chunked(CloudMediaDao.CHUNK)) {
            deleteAlbumMembers(chunk)
            deleteAlbumRows(chunk)
        }
    }

    @Query("SELECT id FROM album")
    abstract suspend fun albumIds(): List<String>

    /** Ersetzt die Albenliste (Erstsync): fehlende werden gelöscht. */
    @Transaction
    open suspend fun replaceAlbums(albums: List<AlbumEntity>) {
        val keep = albums.map { it.id }.toSet()
        deleteAlbums(albumIds().filter { it !in keep })
        upsertAlbums(albums)
    }

    @Query("SELECT * FROM album ORDER BY title COLLATE NOCASE")
    abstract fun observeAlbums(): Flow<List<AlbumEntity>>

    @Query("SELECT * FROM album WHERE id = :id")
    abstract fun observeAlbum(id: String): Flow<AlbumEntity?>

    @Query("SELECT a.* FROM album a JOIN album_media am ON am.album_id = a.id WHERE am.media_id = :mediaId ORDER BY a.title")
    abstract fun observeAlbumsOf(mediaId: String): Flow<List<AlbumEntity>>

    @Query("SELECT a.* FROM album a JOIN album_media am ON am.album_id = a.id WHERE am.media_id = :mediaId ORDER BY a.title")
    abstract suspend fun albumsOf(mediaId: String): List<AlbumEntity>

    @Upsert
    abstract suspend fun upsertPeople(people: List<PersonEntity>)

    @Query("DELETE FROM person WHERE id IN (:ids)")
    abstract suspend fun deletePersonRows(ids: List<String>)

    @Query("DELETE FROM person_media WHERE person_id IN (:ids)")
    abstract suspend fun deletePersonMembers(ids: List<String>)

    @Transaction
    open suspend fun deletePeople(ids: List<String>) {
        for (chunk in ids.chunked(CloudMediaDao.CHUNK)) {
            deletePersonMembers(chunk)
            deletePersonRows(chunk)
        }
    }

    @Query("SELECT id FROM person")
    abstract suspend fun personIds(): List<String>

    @Transaction
    open suspend fun replacePeople(people: List<PersonEntity>) {
        val keep = people.map { it.id }.toSet()
        deletePeople(personIds().filter { it !in keep })
        upsertPeople(people)
    }

    @Query("SELECT * FROM person ORDER BY name COLLATE NOCASE")
    abstract fun observePeople(): Flow<List<PersonEntity>>

    @Query("SELECT * FROM person WHERE id = :id")
    abstract fun observePerson(id: String): Flow<PersonEntity?>

    @Query("SELECT p.* FROM person p JOIN person_media pm ON pm.person_id = p.id WHERE pm.media_id = :mediaId ORDER BY p.name")
    abstract fun observePeopleOf(mediaId: String): Flow<List<PersonEntity>>
}

@Dao
abstract class RuleDao {
    @Query("SELECT * FROM source_rule ORDER BY priority, id")
    abstract suspend fun all(): List<SourceRuleEntity>

    @Query("DELETE FROM source_rule")
    abstract suspend fun clear()

    @Insert
    abstract suspend fun insertAll(rules: List<SourceRuleEntity>)

    @Transaction
    open suspend fun replaceAll(rules: List<SourceRuleEntity>) {
        clear()
        insertAll(rules)
    }
}

@Dao
interface KvDao {
    @Query("SELECT kv_value FROM kv WHERE kv_key = :key")
    suspend fun get(key: String): String?

    @Query("SELECT kv_value FROM kv WHERE kv_key = :key")
    fun observe(key: String): Flow<String?>

    @Upsert
    suspend fun put(entry: KvEntity)

    @Query("DELETE FROM kv WHERE kv_key = :key")
    suspend fun delete(key: String)

    @Query("DELETE FROM kv WHERE kv_key LIKE :prefix || '%'")
    suspend fun deletePrefix(prefix: String)
}

@Dao
interface RestoreDao {
    @Insert(onConflict = OnConflictStrategy.REPLACE)
    suspend fun enqueue(items: List<RestoreQueueEntity>)

    @Query("SELECT * FROM restore_queue WHERE state = 'PENDING' ORDER BY added_at LIMIT :limit")
    suspend fun nextPending(limit: Int): List<RestoreQueueEntity>

    @Query("UPDATE restore_queue SET state = :state, last_error = :error WHERE media_id = :mediaId")
    suspend fun setState(mediaId: String, state: String, error: String?)

    @Query("SELECT COUNT(*) FROM restore_queue WHERE state = 'PENDING'")
    fun observePendingCount(): Flow<Int>

    @Query("SELECT COUNT(*) FROM restore_queue WHERE state = 'PENDING'")
    suspend fun pendingCount(): Int

    @Query("DELETE FROM restore_queue WHERE state <> 'PENDING'")
    suspend fun clearFinished()

    @Query("SELECT * FROM restore_queue WHERE state = 'FAILED' ORDER BY added_at DESC")
    fun observeFailed(): Flow<List<RestoreQueueEntity>>
}

/**
 * Dynamische Zeitleisten-/Album-Abfragen (SQL aus [GalleryQueryBuilder]).
 * observedEntities sorgt für automatische Aktualisierung von Flow/PagingSource.
 *
 * Reine Cloud-Kontexte (Alben, Personen, Archiv, Papierkorb, einzelnes Cloud-Medium) beobachten local_media
 * NICHT: die lokale Kopie steht denormalisiert in cloud_media (Trigger), Änderungen an local_media während der
 * Sicherung lösen dort also keine Neuabfragen aus. Bitte die `…For(SqlQuery)`-Varianten verwenden.
 */
@Dao
abstract class GalleryDao {
    @RawQuery(
        observedEntities = [
            CloudMediaEntity::class, LocalMediaEntity::class, AlbumMediaEntity::class, PersonMediaEntity::class,
        ],
    )
    abstract fun pagingSource(query: SupportSQLiteQuery): PagingSource<Int, GalleryRow>

    @RawQuery(observedEntities = [CloudMediaEntity::class, AlbumMediaEntity::class, PersonMediaEntity::class])
    abstract fun pagingSourceCloud(query: SupportSQLiteQuery): PagingSource<Int, GalleryRow>

    @RawQuery(
        observedEntities = [
            CloudMediaEntity::class, LocalMediaEntity::class, AlbumMediaEntity::class, PersonMediaEntity::class,
        ],
    )
    abstract fun observeRows(query: SupportSQLiteQuery): Flow<List<GalleryRow>>

    @RawQuery(observedEntities = [CloudMediaEntity::class, AlbumMediaEntity::class, PersonMediaEntity::class])
    abstract fun observeRowsCloud(query: SupportSQLiteQuery): Flow<List<GalleryRow>>

    @RawQuery(
        observedEntities = [
            CloudMediaEntity::class, LocalMediaEntity::class, AlbumMediaEntity::class, PersonMediaEntity::class,
        ],
    )
    abstract fun observeCount(query: SupportSQLiteQuery): Flow<Int>

    @RawQuery(observedEntities = [CloudMediaEntity::class, AlbumMediaEntity::class, PersonMediaEntity::class])
    abstract fun observeCountCloud(query: SupportSQLiteQuery): Flow<Int>

    @RawQuery
    abstract suspend fun rows(query: SupportSQLiteQuery): List<GalleryRow>

    @RawQuery
    abstract suspend fun keys(query: SupportSQLiteQuery): List<String>

    @RawQuery
    abstract suspend fun count(query: SupportSQLiteQuery): Int

    /** PagingSource mit so wenig beobachteten Tabellen wie nötig. */
    open fun pagingSourceFor(query: SqlQuery): PagingSource<Int, GalleryRow> =
        if (query.readsLocal) pagingSource(query.toSupport()) else pagingSourceCloud(query.toSupport())

    open fun observeRowsFor(query: SqlQuery): Flow<List<GalleryRow>> =
        if (query.readsLocal) observeRows(query.toSupport()) else observeRowsCloud(query.toSupport())

    open fun observeCountFor(query: SqlQuery): Flow<Int> =
        if (query.readsLocal) observeCount(query.toSupport()) else observeCountCloud(query.toSupport())
}
