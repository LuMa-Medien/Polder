package com.lumamedien.polder.data.db

import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import java.io.File
import java.sql.Connection
import java.sql.DriverManager

/**
 * Echtes SQLite (sqlite-jdbc) für JVM-Tests von Migrationen und DAO-SQL.
 * Named-Parameter (`:name`) aus Room-Abfragen werden über [query]/[exec] mit Werten ersetzt.
 */
class SqliteTestDb : AutoCloseable {
    val conn: Connection = DriverManager.getConnection("jdbc:sqlite::memory:")

    fun exec(sql: String, vararg args: Any?) {
        conn.prepareStatement(sql).use { st ->
            args.forEachIndexed { i, a -> st.setObject(i + 1, a) }
            st.execute()
        }
    }

    fun execAll(statements: List<String>) = statements.forEach { exec(it) }

    fun query(sql: String, vararg args: Any?): List<Map<String, Any?>> =
        conn.prepareStatement(sql).use { st ->
            args.forEachIndexed { i, a -> st.setObject(i + 1, a) }
            st.executeQuery().use { rs ->
                val md = rs.metaData
                val out = ArrayList<Map<String, Any?>>()
                while (rs.next()) {
                    out.add((1..md.columnCount).associate { md.getColumnLabel(it) to rs.getObject(it) })
                }
                out
            }
        }

    /** Room-Abfrage mit `:name`-Parametern ausführen (Werte per Name). */
    fun queryNamed(sql: String, params: Map<String, Any?>): List<Map<String, Any?>> {
        val order = ArrayList<Any?>()
        val jdbc = Regex(":([A-Za-z_][A-Za-z0-9_]*)").replace(sql) { m ->
            order.add(params.getValue(m.groupValues[1]))
            "?"
        }
        return query(jdbc, *order.toTypedArray())
    }

    fun scalar(sql: String, vararg args: Any?): Any? = query(sql, *args).first().values.first()

    /** Spalten wie Room sie vergleicht: Name → (Typ, NOT NULL, Default, PK-Position). */
    fun columns(table: String): Map<String, List<Any?>> =
        query("PRAGMA table_info(`$table`)").associate {
            it["name"] as String to listOf((it["type"] as String).uppercase(), it["notnull"].toString(), it["dflt_value"]?.toString(), it["pk"].toString())
        }

    /** Indizes (ohne automatische) → Spaltenliste. */
    fun indices(table: String): Map<String, List<String>> =
        query("PRAGMA index_list(`$table`)")
            .filter { (it["origin"] as String) == "c" }
            .associate { idx ->
                val name = idx["name"] as String
                name to query("PRAGMA index_info(`$name`)").sortedBy { (it["seqno"] as Number).toInt() }.map { it["name"] as String }
            }

    fun triggers(): Set<String> = query("SELECT name FROM sqlite_master WHERE type = 'trigger'").map { it["name"] as String }.toSet()

    override fun close() = conn.close()

    companion object {
        /**
         * Aktuelles Schema: Version 1 + alle Migrationen + Trigger (wie nach dem Öffnen durch Room). Die Trigger lesen
         * Spalten der neuesten Version; auf einem Zwischenstand ließen sie Schreibzugriffe scheitern.
         */
        fun current(): SqliteTestDb = SqliteTestDb().also {
            it.execAll(V1_SCHEMA)
            it.execAll(PolderSchemaSql.MIGRATION_1_2)
            it.execAll(PolderSchemaSql.MIGRATION_2_3)
            it.execAll(PolderSchemaSql.MIGRATION_3_4)
            it.execAll(PolderSchemaSql.MIGRATION_4_5)
            it.execAll(PolderSchemaSql.TRIGGERS)
        }

        /** Room-Schema der Version 1 (so wie Room 2.7 es aus den Entities von Version 1 erzeugt hat). */
        val V1_SCHEMA: List<String> = listOf(
            "CREATE TABLE IF NOT EXISTS `cloud_media` (`id` TEXT NOT NULL, `sha256` TEXT NOT NULL, `media_type` TEXT NOT NULL, `mime_type` TEXT NOT NULL, `is_raw` INTEGER NOT NULL, `file_ext` TEXT, `size` INTEGER NOT NULL, `width` INTEGER, `height` INTEGER, `duration_ms` INTEGER, `taken_at` INTEGER NOT NULL, `taken_at_offset_min` INTEGER, `taken_at_source` TEXT, `local_sort_millis` INTEGER NOT NULL, `local_date_epoch_day` INTEGER NOT NULL, `pack_period` TEXT NOT NULL, `latitude` REAL, `longitude` REAL, `altitude` REAL, `description` TEXT, `is_favorite` INTEGER NOT NULL, `archived_at` INTEGER, `trashed_at` INTEGER, `purge_at` INTEGER, `backup_state` TEXT NOT NULL, `has_thumb` INTEGER NOT NULL, `has_large` INTEGER NOT NULL, `created_at` INTEGER, `updated_at` INTEGER, `category_key` TEXT NOT NULL, `category_label` TEXT NOT NULL, `hidden_in_timeline` INTEGER NOT NULL, `link_hidden` INTEGER NOT NULL, `raw_pair_id` TEXT, `raw_pair_jpeg_id` TEXT, `edited_original_id` TEXT, `local_thumb_path` TEXT, `local_trashed_uris` TEXT, PRIMARY KEY(`id`))",
            "CREATE INDEX IF NOT EXISTS `index_cloud_media_sha256` ON `cloud_media` (`sha256`)",
            "CREATE INDEX IF NOT EXISTS `index_cloud_media_hidden_in_timeline_local_sort_millis` ON `cloud_media` (`hidden_in_timeline`, `local_sort_millis`)",
            "CREATE INDEX IF NOT EXISTS `index_cloud_media_category_key` ON `cloud_media` (`category_key`)",
            "CREATE INDEX IF NOT EXISTS `index_cloud_media_pack_period` ON `cloud_media` (`pack_period`)",
            "CREATE INDEX IF NOT EXISTS `index_cloud_media_trashed_at` ON `cloud_media` (`trashed_at`)",
            "CREATE TABLE IF NOT EXISTS `cloud_source` (`id` TEXT NOT NULL, `media_id` TEXT NOT NULL, `position` INTEGER NOT NULL, `origin` TEXT NOT NULL, `device_name` TEXT, `relative_path` TEXT, `bucket_display_name` TEXT, `owner_package_name` TEXT, `original_filename` TEXT, `takeout_path` TEXT, `takeout_album` TEXT, `takeout_device_folder` TEXT, `is_primary` INTEGER NOT NULL, `created_at` INTEGER, PRIMARY KEY(`id`))",
            "CREATE INDEX IF NOT EXISTS `index_cloud_source_media_id` ON `cloud_source` (`media_id`)",
            "CREATE TABLE IF NOT EXISTS `album` (`id` TEXT NOT NULL, `origin` TEXT NOT NULL, `title` TEXT NOT NULL, `description` TEXT, `media_count` INTEGER NOT NULL, `cover_media_id` TEXT, `created_at` INTEGER, `updated_at` INTEGER, PRIMARY KEY(`id`))",
            "CREATE TABLE IF NOT EXISTS `album_media` (`album_id` TEXT NOT NULL, `media_id` TEXT NOT NULL, PRIMARY KEY(`album_id`, `media_id`))",
            "CREATE INDEX IF NOT EXISTS `index_album_media_media_id` ON `album_media` (`media_id`)",
            "CREATE TABLE IF NOT EXISTS `person` (`id` TEXT NOT NULL, `name` TEXT NOT NULL, `media_count` INTEGER NOT NULL, `cover_media_id` TEXT, PRIMARY KEY(`id`))",
            "CREATE TABLE IF NOT EXISTS `person_media` (`person_id` TEXT NOT NULL, `media_id` TEXT NOT NULL, PRIMARY KEY(`person_id`, `media_id`))",
            "CREATE INDEX IF NOT EXISTS `index_person_media_media_id` ON `person_media` (`media_id`)",
            "CREATE TABLE IF NOT EXISTS `media_link` (`media_id` TEXT NOT NULL, `kind` TEXT NOT NULL, `related_media_id` TEXT NOT NULL, `direction` TEXT NOT NULL, PRIMARY KEY(`media_id`, `kind`, `related_media_id`, `direction`))",
            "CREATE INDEX IF NOT EXISTS `index_media_link_related_media_id` ON `media_link` (`related_media_id`)",
            "CREATE TABLE IF NOT EXISTS `local_media` (`mediastore_id` INTEGER NOT NULL, `volume_name` TEXT NOT NULL, `content_uri` TEXT NOT NULL, `media_type` TEXT NOT NULL, `relative_path` TEXT, `bucket_display_name` TEXT, `owner_package_name` TEXT, `display_name` TEXT NOT NULL, `mime_type` TEXT, `size` INTEGER NOT NULL, `date_taken` INTEGER, `date_added` INTEGER NOT NULL, `date_modified` INTEGER NOT NULL, `generation_modified` INTEGER NOT NULL, `width` INTEGER, `height` INTEGER, `orientation` INTEGER, `duration_ms` INTEGER, `is_favorite` INTEGER NOT NULL, `is_raw` INTEGER NOT NULL, `taken_at` INTEGER NOT NULL, `local_sort_millis` INTEGER NOT NULL, `local_date_epoch_day` INTEGER NOT NULL, `sha256` TEXT, `hashed_size` INTEGER, `hashed_date_modified` INTEGER, `cloud_media_id` TEXT, `backup_state` TEXT NOT NULL, `upload_id` TEXT, `upload_offset` INTEGER NOT NULL, `attempts` INTEGER NOT NULL, `next_attempt_at` INTEGER NOT NULL, `last_error` TEXT, `category_key` TEXT NOT NULL, `category_label` TEXT NOT NULL, `last_seen_scan` INTEGER NOT NULL, PRIMARY KEY(`mediastore_id`))",
            "CREATE INDEX IF NOT EXISTS `index_local_media_sha256` ON `local_media` (`sha256`)",
            "CREATE INDEX IF NOT EXISTS `index_local_media_cloud_media_id` ON `local_media` (`cloud_media_id`)",
            "CREATE INDEX IF NOT EXISTS `index_local_media_backup_state` ON `local_media` (`backup_state`)",
            "CREATE INDEX IF NOT EXISTS `index_local_media_local_sort_millis` ON `local_media` (`local_sort_millis`)",
            "CREATE TABLE IF NOT EXISTS `source_rule` (`id` INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, `priority` INTEGER NOT NULL, `category_key` TEXT NOT NULL, `label` TEXT NOT NULL, `field` TEXT NOT NULL, `pattern` TEXT NOT NULL)",
            "CREATE TABLE IF NOT EXISTS `kv` (`kv_key` TEXT NOT NULL, `kv_value` TEXT NOT NULL, PRIMARY KEY(`kv_key`))",
            "CREATE TABLE IF NOT EXISTS `restore_queue` (`media_id` TEXT NOT NULL, `state` TEXT NOT NULL, `last_error` TEXT, `added_at` INTEGER NOT NULL, PRIMARY KEY(`media_id`))",
            "CREATE INDEX IF NOT EXISTS `index_restore_queue_state` ON `restore_queue` (`state`)",
        )

        /**
         * Vom Room-Compiler exportiertes Schema (app/schemas/…/<version>.json), falls vorhanden – entsteht bei jedem
         * Gradle-Build (KSP) und wird nach Schemaänderungen eingecheckt (CI-Artefakt „room-schemas“).
         * Liefert die CREATE-Anweisungen (Tabellen + Indizes) oder null.
         */
        fun roomSchema(version: Int): List<String>? {
            val rel = "schemas/com.lumamedien.polder.data.db.PolderDatabase/$version.json"
            val file = listOf(File(rel), File("app/$rel"), File("android/app/$rel")).firstOrNull { it.isFile } ?: return null
            val root = Json.parseToJsonElement(file.readText()).jsonObject
            val database = root["database"]!!.jsonObject
            val out = ArrayList<String>()
            for (entity in database["entities"]!!.jsonArray) {
                val e = entity.jsonObject
                val table = e["tableName"]!!.jsonPrimitive.content
                out.add(e["createSql"]!!.jsonPrimitive.content.replace("\${TABLE_NAME}", table))
                (e["indices"] as? JsonArray)?.forEach { idx ->
                    out.add((idx as JsonObject)["createSql"]!!.jsonPrimitive.content.replace("\${TABLE_NAME}", table))
                }
            }
            return out
        }
    }
}
