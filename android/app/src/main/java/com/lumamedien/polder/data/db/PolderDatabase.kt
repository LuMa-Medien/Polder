package com.lumamedien.polder.data.db

import androidx.room.Database
import androidx.room.RoomDatabase
import androidx.room.migration.Migration
import androidx.sqlite.db.SimpleSQLiteQuery
import androidx.sqlite.db.SupportSQLiteDatabase
import androidx.sqlite.db.SupportSQLiteQuery
import javax.inject.Inject
import javax.inject.Singleton

@Database(
    entities = [
        CloudMediaEntity::class,
        CloudSourceEntity::class,
        AlbumEntity::class,
        AlbumMediaEntity::class,
        PersonEntity::class,
        PersonMediaEntity::class,
        MediaLinkEntity::class,
        LocalMediaEntity::class,
        SourceRuleEntity::class,
        KvEntity::class,
        RestoreQueueEntity::class,
        BackupFolderEntity::class,
        BackupFileEntity::class,
    ],
    version = PolderDatabase.VERSION,
    exportSchema = true,
)
abstract class PolderDatabase : RoomDatabase() {
    abstract fun cloudMediaDao(): CloudMediaDao
    abstract fun localMediaDao(): LocalMediaDao
    abstract fun albumDao(): AlbumDao
    abstract fun ruleDao(): RuleDao
    abstract fun kvDao(): KvDao
    abstract fun restoreDao(): RestoreDao
    abstract fun galleryDao(): GalleryDao
    abstract fun providerDao(): ProviderDao
    abstract fun uiDao(): UiDao
    abstract fun folderBackupDao(): FolderBackupDao

    companion object {
        /**
         * 2: denormalisierte lokale Kopie in cloud_media (+ Trigger), local_media ohne Upload-Offset, Papierkorb-Bezug.
         * 3: Ordnersicherung (Tabellen backup_folder und folder_file).
         * 4: 360°-Aufnahmen (cloud_media.projection, pano_json, video_codec).
         * 5: Stand der lokalen Verknüpfung für die Bildauswahl (cloud_media.local_ref_changed_at + Indizes).
         */
        const val VERSION = 5
        const val NAME = "polder.db"
    }
}

/**
 * Versionierte Migrationen. Jede Schemaänderung: VERSION erhöhen, Migration(n, n+1) hier ergänzen,
 * SQL in [PolderSchemaSql] (JVM-Test `PolderMigrationTest` prüft es gegen das von Room exportierte Schema),
 * exportiertes Schema (app/schemas, CI-Artefakt „room-schemas“) mit einchecken.
 */
object PolderMigrations {
    val MIGRATION_1_2: Migration = object : Migration(1, 2) {
        override fun migrate(db: SupportSQLiteDatabase) {
            for (sql in PolderSchemaSql.MIGRATION_1_2) db.execSQL(sql)
        }
    }

    val MIGRATION_2_3: Migration = object : Migration(2, 3) {
        override fun migrate(db: SupportSQLiteDatabase) {
            for (sql in PolderSchemaSql.MIGRATION_2_3) db.execSQL(sql)
        }
    }

    val MIGRATION_3_4: Migration = object : Migration(3, 4) {
        override fun migrate(db: SupportSQLiteDatabase) {
            for (sql in PolderSchemaSql.MIGRATION_3_4) db.execSQL(sql)
            for (sql in PolderSchemaSql.MIGRATION_3_4_DATA) db.execSQL(sql)
        }
    }

    val MIGRATION_4_5: Migration = object : Migration(4, 5) {
        override fun migrate(db: SupportSQLiteDatabase) {
            for (sql in PolderSchemaSql.MIGRATION_4_5) db.execSQL(sql)
        }
    }

    val ALL: Array<Migration> = arrayOf(MIGRATION_1_2, MIGRATION_2_3, MIGRATION_3_4, MIGRATION_4_5)

    /** Legt die Trigger für cloud_media.local_id/local_uri/local_ref_changed_at an (frische Installation und nach jeder Migration). */
    val CALLBACK: RoomDatabase.Callback = object : RoomDatabase.Callback() {
        override fun onOpen(db: SupportSQLiteDatabase) {
            for (sql in PolderSchemaSql.TRIGGERS) db.execSQL(sql)
        }
    }
}

fun SqlQuery.toSupport(): SupportSQLiteQuery = SimpleSQLiteQuery(sql, args.toTypedArray())

/** Bekannte Schlüssel in der kv-Tabelle. */
object KvKeys {
    const val SYNC_CURSOR = "sync_cursor"
    const val SYNC_INITIAL_STATE_CURSOR = "sync_initial_state_cursor"
    const val SYNC_INITIAL_MEDIA_CURSOR = "sync_initial_media_cursor"
    const val SYNC_INITIAL_DONE = "sync_initial_done"
    const val SYNC_LAST_AT = "sync_last_at"

    /** Einmaliger Neuabruf aller Medien steht aus (gesetzt von Migration 3 → 4, siehe PolderSchemaSql.MIGRATION_3_4_DATA). */
    const val MEDIA_REFETCH_PENDING = "media_refetch_pending"

    /** Seiten-Cursor des laufenden Neuabrufs (fortsetzbar). */
    const val MEDIA_REFETCH_CURSOR = "media_refetch_cursor"
    const val RULES_VERSION = "rules_version"
    const val RULES_APPLIED_VERSION = "rules_applied_version"
    const val MEDIASTORE_VERSION = "mediastore_version"
    const val MEDIASTORE_GEN_PREFIX = "mediastore_gen:"
    const val MEDIASTORE_FULL_SCAN_AT = "mediastore_full_scan_at"

    /** Stand der Medienberechtigungen beim letzten Scan (Änderung → Vollabgleich). */
    const val MEDIASTORE_ACCESS = "mediastore_access"

    /** Eingebundene Volumes beim letzten Scan (Änderung → Vollabgleich). */
    const val MEDIASTORE_VOLUMES = "mediastore_volumes"
    const val DB_USER_ID = "db_user_id"
    const val PACK_DONE_PREFIX = "pack_done:"
    const val BACKUP_LAST_RUN_AT = "backup_last_run_at"
    const val BACKUP_LAST_ERROR = "backup_last_error"
}

/** Typisierter Zugriff auf kv. */
@Singleton
class KvStore @Inject constructor(private val db: PolderDatabase) {
    private val dao get() = db.kvDao()

    suspend fun get(key: String): String? = dao.get(key)
    suspend fun getLong(key: String): Long? = dao.get(key)?.toLongOrNull()
    suspend fun put(key: String, value: String) = dao.put(KvEntity(key, value))
    suspend fun putLong(key: String, value: Long) = dao.put(KvEntity(key, value.toString()))
    suspend fun delete(key: String) = dao.delete(key)
    suspend fun deletePrefix(prefix: String) = dao.deletePrefix(prefix)
    fun observe(key: String) = dao.observe(key)
}
