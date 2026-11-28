package com.lumamedien.polder.data.db

/**
 * Reines SQL rund um das Schema (ohne Android-Abhängigkeiten, per JVM-Test gegen SQLite geprüft):
 * Migrationen, Trigger für die Denormalisierung und die Kandidaten-Abfrage der Sicherung.
 *
 * Nur SQL verwenden, das SQLite 3.28 (Android 11) kann: kein DROP COLUMN, keine generierten Spalten.
 */
object PolderSchemaSql {

    /** Erste lokale Kopie (MediaStore-ID bzw. content-URI) der cloud_media-Zeile mit id = [idExpr]. */
    private fun firstLocalId(idExpr: String): String =
        "(SELECT l.mediastore_id FROM local_media l WHERE l.cloud_media_id = $idExpr ORDER BY l.mediastore_id LIMIT 1)"

    private fun firstLocalUri(idExpr: String): String =
        "(SELECT l.content_uri FROM local_media l WHERE l.cloud_media_id = $idExpr ORDER BY l.mediastore_id LIMIT 1)"

    private val FIRST_LOCAL_ID = firstLocalId("NEW.id")
    private val FIRST_LOCAL_URI = firstLocalUri("NEW.id")

    /**
     * Neuer Wert für cloud_media.local_ref_changed_at: um 1 größer als jeder bisherige Stand (größter updated_at bzw.
     * local_ref_changed_at aller Medien, beide indiziert). So liegt der neue Stand der Zeile sicher über dem, was die
     * Bildauswahl zuletzt abgeholt hat (EXTRA_SYNC_GENERATION), ohne Gerätezeit: eine vorgehende Geräteuhr würde den
     * Stand sonst über spätere Server-Zeitstempel heben (Änderungen gingen verloren), eine nachgehende unter den schon
     * abgeholten Stand (Verknüpfung käme nie an).
     */
    private const val NEXT_LOCAL_REF_STAMP =
        "(MAX(COALESCE((SELECT MAX(m.updated_at) FROM cloud_media m), 0), " +
            "COALESCE((SELECT MAX(m.local_ref_changed_at) FROM cloud_media m), 0)) + 1)"

    /**
     * Setzt cloud_media.local_id/local_uri für die Zeile(n), deren id = [idExpr] ist (Trigger-Baustein), und – nur wenn
     * sich dabei etwas ändert – local_ref_changed_at auf [NEXT_LOCAL_REF_STAMP]. Ohne Änderung wird nichts geschrieben.
     */
    private fun refreshLocalRef(idExpr: String): String {
        val id = firstLocalId("cloud_media.id")
        val uri = firstLocalUri("cloud_media.id")
        return "UPDATE cloud_media SET local_id = $id, local_uri = $uri, local_ref_changed_at = $NEXT_LOCAL_REF_STAMP " +
            "WHERE id = $idExpr AND (local_id IS NOT $id OR local_uri IS NOT $uri);"
    }

    /** Größerer von zwei Ständen; NULL zählt als kleinster Wert. */
    private fun maxStamp(a: String, b: String): String =
        "(CASE WHEN $a IS NULL THEN $b WHEN $b IS NULL OR $b < $a THEN $a ELSE $b END)"

    private val TRIGGER_NAMES = listOf("polder_local_ai", "polder_local_au", "polder_local_ad", "polder_cloud_ai", "polder_cloud_au")

    /**
     * Halten cloud_media.local_id/local_uri (erste lokale Kopie) aktuell – egal, über welchen Codepfad
     * local_media geändert wird (Scanner, Verknüpfen, Löschen, clearAllTables) – und erhöhen bei jeder echten
     * Änderung local_ref_changed_at (Stand der Bildauswahl, siehe [ProviderQueries.GENERATION]).
     * Ein Schreiben der Entity mit veralteten Werten (Upsert) wird von polder_cloud_au sofort korrigiert: lokale
     * Kopie wie vorher → alter (höherer) Stand bleibt; ein veralteter, kleinerer Stand wird ebenfalls zurückgesetzt.
     *
     * Jeder Trigger hat eine WHEN-Bedingung, die nach seiner eigenen Korrektur falsch wird: Ist
     * PRAGMA recursive_triggers aktiv (so auf Android-Geräten beobachtet), löste polder_cloud_au sich sonst
     * selbst bis zur Grenze aus („too many levels of trigger recursion“). Die Korrektur von polder_cloud_au setzt die
     * erste lokale Kopie und einen Stand, der nicht kleiner als der vorige ist – danach ist die Bedingung falsch.
     * Bei jedem Öffnen neu angelegt (DROP + CREATE), damit auch ältere Fassungen ersetzt werden.
     */
    val TRIGGERS: List<String> = TRIGGER_NAMES.map { "DROP TRIGGER IF EXISTS $it" } + listOf(
        "CREATE TRIGGER polder_local_ai AFTER INSERT ON local_media WHEN NEW.cloud_media_id IS NOT NULL BEGIN " +
            refreshLocalRef("NEW.cloud_media_id") + " END",
        "CREATE TRIGGER polder_local_au AFTER UPDATE OF cloud_media_id, content_uri ON local_media " +
            "WHEN OLD.cloud_media_id IS NOT NEW.cloud_media_id OR OLD.content_uri IS NOT NEW.content_uri BEGIN " +
            refreshLocalRef("OLD.cloud_media_id") + " " + refreshLocalRef("NEW.cloud_media_id") + " END",
        "CREATE TRIGGER polder_local_ad AFTER DELETE ON local_media WHEN OLD.cloud_media_id IS NOT NULL BEGIN " +
            refreshLocalRef("OLD.cloud_media_id") + " END",
        "CREATE TRIGGER polder_cloud_ai AFTER INSERT ON cloud_media " +
            "WHEN NEW.local_id IS NOT $FIRST_LOCAL_ID OR NEW.local_uri IS NOT $FIRST_LOCAL_URI BEGIN " +
            refreshLocalRef("NEW.id") + " END",
        "CREATE TRIGGER polder_cloud_au AFTER UPDATE OF local_id, local_uri, local_ref_changed_at ON cloud_media " +
            "WHEN NEW.local_id IS NOT $FIRST_LOCAL_ID OR NEW.local_uri IS NOT $FIRST_LOCAL_URI " +
            "OR (OLD.local_ref_changed_at IS NOT NULL AND (NEW.local_ref_changed_at IS NULL " +
            "OR NEW.local_ref_changed_at < OLD.local_ref_changed_at)) BEGIN " +
            "UPDATE cloud_media SET local_id = $FIRST_LOCAL_ID, local_uri = $FIRST_LOCAL_URI, local_ref_changed_at = " +
            "CASE WHEN OLD.local_id IS $FIRST_LOCAL_ID AND OLD.local_uri IS $FIRST_LOCAL_URI " +
            "THEN ${maxStamp("OLD.local_ref_changed_at", "NEW.local_ref_changed_at")} ELSE $NEXT_LOCAL_REF_STAMP END " +
            "WHERE id = NEW.id; END",
    )

    /** local_media in Version 2 (muss exakt dem entspricht, was Room aus [LocalMediaEntity] erzeugt). */
    private const val LOCAL_MEDIA_V2_COLUMNS =
        "(`mediastore_id` INTEGER NOT NULL, `volume_name` TEXT NOT NULL, `content_uri` TEXT NOT NULL, " +
            "`media_type` TEXT NOT NULL, `relative_path` TEXT, `bucket_display_name` TEXT, `owner_package_name` TEXT, " +
            "`display_name` TEXT NOT NULL, `mime_type` TEXT, `size` INTEGER NOT NULL, `date_taken` INTEGER, " +
            "`date_added` INTEGER NOT NULL, `date_modified` INTEGER NOT NULL, `generation_modified` INTEGER NOT NULL, " +
            "`width` INTEGER, `height` INTEGER, `orientation` INTEGER, `duration_ms` INTEGER, `is_favorite` INTEGER NOT NULL, " +
            "`mediastore_favorite` INTEGER NOT NULL DEFAULT 0, `is_raw` INTEGER NOT NULL, `taken_at` INTEGER NOT NULL, `local_sort_millis` INTEGER NOT NULL, " +
            "`local_date_epoch_day` INTEGER NOT NULL, `sha256` TEXT, `hashed_size` INTEGER, `hashed_date_modified` INTEGER, " +
            "`content_length` INTEGER, `hashed_redacted` INTEGER NOT NULL DEFAULT 0, `cloud_media_id` TEXT, " +
            "`trashed_cloud_id` TEXT, `backup_state` TEXT NOT NULL, `attempts` INTEGER NOT NULL, " +
            "`next_attempt_at` INTEGER NOT NULL, `last_error` TEXT, `category_key` TEXT NOT NULL, " +
            "`category_label` TEXT NOT NULL, `last_seen_scan` INTEGER NOT NULL, PRIMARY KEY(`mediastore_id`))"

    private const val LOCAL_COPY_COLUMNS =
        "mediastore_id, volume_name, content_uri, media_type, relative_path, bucket_display_name, owner_package_name, " +
            "display_name, mime_type, size, date_taken, date_added, date_modified, generation_modified, width, height, " +
            "orientation, duration_ms, is_favorite, is_raw, taken_at, local_sort_millis, local_date_epoch_day, sha256, " +
            "hashed_size, hashed_date_modified, attempts, next_attempt_at, category_key, category_label, last_seen_scan"

    /** Grund für lokale Dateien, deren Cloud-Kopie im Papierkorb liegt (H1). */
    const val REASON_TRASHED_IN_CLOUD = "In the cloud trash"

    /**
     * Version 1 → 2:
     * - cloud_media: local_id/local_uri (denormalisiert, per Trigger gepflegt), Indizes passend zur Zeitleisten-Sortierung,
     * - local_media: upload_id/upload_offset entfernt (nicht mehr persistiert), neu content_length, hashed_redacted,
     *   trashed_cloud_id, mediastore_favorite (MediaStore-Wert getrennt von der in der App gesetzten Markierung);
     *   Indizes für Zeitleiste/Kategorien; hängende Zustände bereinigt,
     * - lokale Dateien, deren Cloud-Medium im Papierkorb liegt, werden entkoppelt (SKIPPED, sichtbar),
     * - MediaStore-Generationen verworfen → der nächste Scan ist ein echter Vollabgleich.
     */
    val MIGRATION_1_2: List<String> = listOf(
        "ALTER TABLE `cloud_media` ADD COLUMN `local_id` INTEGER",
        "ALTER TABLE `cloud_media` ADD COLUMN `local_uri` TEXT",
        "DROP INDEX IF EXISTS `index_cloud_media_hidden_in_timeline_local_sort_millis`",
        "DROP INDEX IF EXISTS `index_cloud_media_category_key`",
        "CREATE INDEX IF NOT EXISTS `index_cloud_media_hidden_in_timeline_local_sort_millis_id` " +
            "ON `cloud_media` (`hidden_in_timeline`, `local_sort_millis`, `id`)",
        "CREATE INDEX IF NOT EXISTS `index_cloud_media_category_key_hidden_in_timeline_local_sort_millis_id` " +
            "ON `cloud_media` (`category_key`, `hidden_in_timeline`, `local_sort_millis`, `id`)",
        "CREATE TABLE IF NOT EXISTS `local_media_v2` $LOCAL_MEDIA_V2_COLUMNS",
        "INSERT INTO `local_media_v2` ($LOCAL_COPY_COLUMNS, mediastore_favorite, content_length, hashed_redacted, " +
            "cloud_media_id, trashed_cloud_id, backup_state, last_error) SELECT " +
            LOCAL_COPY_COLUMNS.split(",").joinToString(", ") { "l." + it.trim() } + ", l.is_favorite, NULL, 0, " +
            "CASE WHEN c.trashed_at IS NOT NULL THEN NULL ELSE l.cloud_media_id END, " +
            "CASE WHEN c.trashed_at IS NOT NULL THEN l.cloud_media_id ELSE NULL END, " +
            "CASE WHEN c.trashed_at IS NOT NULL THEN 'SKIPPED' " +
            "WHEN l.cloud_media_id IS NOT NULL THEN 'UPLOADED' " +
            "WHEN l.backup_state IN ('HASHING', 'UPLOADING') THEN (CASE WHEN l.sha256 IS NULL THEN 'NEW' ELSE 'QUEUED' END) " +
            "ELSE l.backup_state END, " +
            "CASE WHEN c.trashed_at IS NOT NULL THEN '$REASON_TRASHED_IN_CLOUD' ELSE l.last_error END " +
            "FROM local_media l LEFT JOIN cloud_media c ON c.id = l.cloud_media_id",
        "DROP TABLE `local_media`",
        "ALTER TABLE `local_media_v2` RENAME TO `local_media`",
        "CREATE INDEX IF NOT EXISTS `index_local_media_sha256` ON `local_media` (`sha256`)",
        "CREATE INDEX IF NOT EXISTS `index_local_media_backup_state` ON `local_media` (`backup_state`)",
        "CREATE INDEX IF NOT EXISTS `index_local_media_local_sort_millis` ON `local_media` (`local_sort_millis`)",
        "CREATE INDEX IF NOT EXISTS `index_local_media_cloud_media_id_local_sort_millis` " +
            "ON `local_media` (`cloud_media_id`, `local_sort_millis`)",
        "CREATE INDEX IF NOT EXISTS `index_local_media_category_key_local_sort_millis` " +
            "ON `local_media` (`category_key`, `local_sort_millis`)",
        "CREATE INDEX IF NOT EXISTS `index_local_media_trashed_cloud_id` ON `local_media` (`trashed_cloud_id`)",
        "UPDATE cloud_media SET " +
            "local_id = (SELECT l.mediastore_id FROM local_media l WHERE l.cloud_media_id = cloud_media.id ORDER BY l.mediastore_id LIMIT 1), " +
            "local_uri = (SELECT l.content_uri FROM local_media l WHERE l.cloud_media_id = cloud_media.id ORDER BY l.mediastore_id LIMIT 1)",
        "DELETE FROM kv WHERE kv_key LIKE 'mediastore!_gen:%' ESCAPE '!' OR kv_key = 'mediastore_full_scan_at'",
    ) + TRIGGERS

    /**
     * Version 2 → 3: Ordnersicherung. Muss exakt dem entsprechen, was Room aus [BackupFolderEntity] und
     * [BackupFileEntity] erzeugt (Spalten, NOT NULL, Standardwerte, Indizes).
     */
    val MIGRATION_2_3: List<String> = listOf(
        "CREATE TABLE IF NOT EXISTS `backup_folder` (`id` INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, `tree_uri` TEXT NOT NULL, " +
            "`display_name` TEXT NOT NULL, `added_at` INTEGER NOT NULL, `last_run_at` INTEGER, `last_error` TEXT)",
        "CREATE UNIQUE INDEX IF NOT EXISTS `index_backup_folder_tree_uri` ON `backup_folder` (`tree_uri`)",
        "CREATE TABLE IF NOT EXISTS `folder_file` (`id` INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, `folder_id` INTEGER NOT NULL, " +
            "`relative_path` TEXT NOT NULL, `uri` TEXT NOT NULL, `size` INTEGER NOT NULL, `last_modified` INTEGER NOT NULL, " +
            "`mime_type` TEXT, `deferred_ext` INTEGER NOT NULL DEFAULT 0, `sha256` TEXT, `hashed_size` INTEGER, " +
            "`hashed_modified` INTEGER, `content_length` INTEGER, `remote_node_id` TEXT, `state` TEXT NOT NULL, " +
            "`attempts` INTEGER NOT NULL DEFAULT 0, `next_attempt_at` INTEGER NOT NULL DEFAULT 0, `last_error` TEXT, " +
            "`uploaded_at` INTEGER)",
        "CREATE UNIQUE INDEX IF NOT EXISTS `index_folder_file_folder_id_relative_path` ON `folder_file` (`folder_id`, `relative_path`)",
        "CREATE INDEX IF NOT EXISTS `index_folder_file_state` ON `folder_file` (`state`)",
    )

    /**
     * Version 3 → 4: 360°-Aufnahmen. Drei nullbare TEXT-Spalten ohne Standardwert in cloud_media – genau das, was Room
     * aus den neuen Feldern von [CloudMediaEntity] erzeugt. Schon gespiegelte Medien bekommen die Werte (und
     * link_hidden für Proxy-Videos) über [MIGRATION_3_4_DATA].
     */
    val MIGRATION_3_4: List<String> = listOf(
        "ALTER TABLE `cloud_media` ADD COLUMN `projection` TEXT",
        "ALTER TABLE `cloud_media` ADD COLUMN `pano_json` TEXT",
        "ALTER TABLE `cloud_media` ADD COLUMN `video_codec` TEXT",
    )

    /**
     * Daten zu Version 4: Die schon gespiegelten Medien stammen aus Server-Antworten ohne die 360°-Felder (projection,
     * pano_json, video_codec, Verknüpfung proxy_of → link_hidden), und der Sync-Feed meldet sie nicht von selbst neu.
     * Deshalb einmal alle Medien neu abrufen ([KvKeys.MEDIA_REFETCH_PENDING], SyncRepository). Bewusst KEIN neuer
     * Erstsync (sync_initial_done/sync_cursor löschen): der würde in der Cloud endgültig gelöschte Medien, deren
     * Löschung noch im Feed wartet, nur „vergessen“ und ihre lokalen Kopien erneut hochladen.
     */
    val MIGRATION_3_4_DATA: List<String> = listOf(
        "INSERT OR REPLACE INTO `kv` (`kv_key`, `kv_value`) SELECT '${KvKeys.MEDIA_REFETCH_PENDING}', '1' " +
            "WHERE EXISTS (SELECT 1 FROM `cloud_media`)",
    )

    /**
     * Version 4 → 5: Stand der lokalen Verknüpfung für die Bildauswahl (CloudMediaProvider). Nullbare Spalte
     * local_ref_changed_at (von den Triggern gepflegt, siehe [TRIGGERS]) und Indizes auf updated_at bzw.
     * local_ref_changed_at, damit der Trigger den bisher größten Stand ohne Tabellendurchlauf findet – genau das, was
     * Room aus [CloudMediaEntity] erzeugt. Schon übernommene Medien brauchen keinen Wert: Die Sammlungs-Kennung der
     * Bildauswahl wechselt mit dieser Version (CloudPickerLogic.COLLECTION_VERSION), die Bildauswahl lädt dann ohnehin
     * alles neu.
     */
    val MIGRATION_4_5: List<String> = listOf(
        "ALTER TABLE `cloud_media` ADD COLUMN `local_ref_changed_at` INTEGER",
        "CREATE INDEX IF NOT EXISTS `index_cloud_media_updated_at` ON `cloud_media` (`updated_at`)",
        "CREATE INDEX IF NOT EXISTS `index_cloud_media_local_ref_changed_at` ON `cloud_media` (`local_ref_changed_at`)",
    )

    /**
     * Ordnersicherung zurücksetzen (Kontowechsel / Abmelden ohne Behalten): Die Knoten-IDs der Cloud gehören zum alten
     * Konto, die Ordnerauswahl ebenfalls. Getrennt von [RESET_CLOUD_DATA], weil die Tabellen erst ab Version 3 existieren.
     */
    val RESET_FOLDER_BACKUP: List<String> = listOf(
        "DELETE FROM folder_file",
        "DELETE FROM backup_folder",
    )

    /**
     * Kontowechsel / Abmelden ohne Behalten (N8): alle Cloud-Daten weg, aber Hashes und MediaStore-Stand der
     * Gerätedateien bleiben (sonst müsste die ganze Bibliothek neu gehasht werden).
     */
    val RESET_CLOUD_DATA: List<String> = listOf(
        "UPDATE local_media SET cloud_media_id = NULL, trashed_cloud_id = NULL, attempts = 0, next_attempt_at = 0, " +
            "last_error = NULL, backup_state = CASE WHEN sha256 IS NULL THEN 'NEW' ELSE 'QUEUED' END",
        "DELETE FROM cloud_source",
        "DELETE FROM media_link",
        "DELETE FROM album_media",
        "DELETE FROM person_media",
        "DELETE FROM album",
        "DELETE FROM person",
        "DELETE FROM source_rule",
        "DELETE FROM restore_queue",
        "DELETE FROM cloud_media",
        "DELETE FROM kv WHERE kv_key NOT LIKE 'mediastore%'",
    )

    // ---- Sicherung (als Konstanten, damit DAO und JVM-Test dasselbe SQL nutzen) ----

    /** Zustände, die noch gesichert werden müssen. */
    const val PENDING_STATES = "('NEW', 'QUEUED', 'HASHING', 'UPLOADING', 'FAILED')"

    /**
     * Kandidaten, neueste zuerst. Nur Zeilen ohne Cloud-Verknüpfung (verknüpfte sind fertig, M1).
     * Parameter: now, includeVideos (0/1), limit.
     */
    const val BACKUP_CANDIDATES =
        "SELECT * FROM local_media WHERE backup_state IN $PENDING_STATES AND cloud_media_id IS NULL " +
            "AND next_attempt_at <= :now AND (:includeVideos = 1 OR media_type = 'image') " +
            "ORDER BY local_sort_millis DESC, mediastore_id DESC LIMIT :limit"

    /** Offene Dateien (für Fortschritt/Vordergrund-Schwelle); ohne zurückgestellte Videos, wenn includeVideos = 0. */
    const val PENDING_COUNT =
        "SELECT COUNT(*) FROM local_media WHERE backup_state IN $PENDING_STATES AND cloud_media_id IS NULL " +
            "AND (:includeVideos = 1 OR media_type = 'image')"

    /**
     * Sicherheitsregel für das Entfernen lokaler Originale (Alias l = local_media, c = cloud_media): nur mit einem
     * Cloud-Medium verknüpfte Gerätedateien, Cloud-Kopie geprüft (verified) und nicht im Papierkorb, lokale Datei seit
     * dem Hashen unverändert und mit derselben Prüfsumme.
     */
    private const val VERIFIED_COPY_WHERE =
        "FROM local_media l JOIN cloud_media c ON c.id = l.cloud_media_id " +
            "WHERE c.backup_state = 'verified' AND c.trashed_at IS NULL " +
            "AND l.sha256 IS NOT NULL AND l.sha256 = c.sha256 " +
            "AND l.hashed_size = l.size AND l.hashed_date_modified = l.date_modified "

    /**
     * Erneute Prüfung unmittelbar vor dem endgültigen Löschen: welche der MediaStore-IDs :ids erfüllen die
     * Sicherheitsregel ([VERIFIED_COPY_WHERE]) noch? Vor endgültigen Anfragen läuft davor ein Sync
     * (`ServerStateRefresher`), damit `cloud_media` den Serverstand dieses Moments zeigt.
     */
    const val VERIFIED_LOCAL_IDS =
        "SELECT l.mediastore_id " + VERIFIED_COPY_WHERE + "AND l.mediastore_id IN (:ids)"

    /**
     * Gemeinsame Bedingung von „Speicher freigeben“: Sicherheitsregel ([VERIFIED_COPY_WHERE]), Aufnahme (taken_at)
     * spätestens :cutoff; Favoriten (in der App, im MediaStore oder in der Cloud markiert) nur bei :includeFavorites = 1.
     */
    private const val FREE_UP_WHERE =
        VERIFIED_COPY_WHERE +
            "AND l.taken_at <= :cutoff " +
            "AND (:includeFavorites = 1 OR (l.is_favorite = 0 AND l.mediastore_favorite = 0 AND c.is_favorite = 0))"

    /** Kandidaten für „Speicher freigeben“, älteste zuerst. Parameter: cutoff, includeFavorites (0/1), limit. */
    const val FREE_UP_CANDIDATES =
        "SELECT l.mediastore_id AS mediastore_id, l.content_uri AS content_uri, l.size AS size " +
            FREE_UP_WHERE + " ORDER BY l.taken_at ASC, l.mediastore_id ASC LIMIT :limit"

    /** Anzahl und Größe der Kandidaten. Parameter: cutoff, includeFavorites (0/1). */
    const val FREE_UP_STATS =
        "SELECT COUNT(*) AS item_count, COALESCE(SUM(l.size), 0) AS total_bytes " + FREE_UP_WHERE

    /**
     * Zähler für den Sicherungsstatus (H2): gesichert = verknüpftes Cloud-Medium „verified“ und nicht im Papierkorb;
     * auf dem Server, aber noch nicht geprüft; offen; im Cloud-Papierkorb; sonst übersprungen.
     */
    const val BACKUP_COUNTS =
        "SELECT " +
            "COALESCE(SUM(CASE WHEN l.cloud_media_id IS NOT NULL AND c.backup_state = 'verified' AND c.trashed_at IS NULL THEN 1 ELSE 0 END), 0) AS verified, " +
            "COALESCE(SUM(CASE WHEN l.cloud_media_id IS NOT NULL AND (c.id IS NULL OR c.backup_state <> 'verified') AND c.trashed_at IS NULL THEN 1 ELSE 0 END), 0) AS on_server, " +
            "COALESCE(SUM(CASE WHEN l.cloud_media_id IS NULL AND l.backup_state IN $PENDING_STATES AND l.backup_state <> 'FAILED' THEN 1 ELSE 0 END), 0) AS pending, " +
            "COALESCE(SUM(CASE WHEN l.cloud_media_id IS NULL AND l.backup_state = 'FAILED' THEN 1 ELSE 0 END), 0) AS failed, " +
            "COALESCE(SUM(CASE WHEN l.cloud_media_id IS NULL AND l.backup_state = 'SKIPPED' AND l.trashed_cloud_id IS NOT NULL THEN 1 ELSE 0 END), 0) AS trashed_in_cloud, " +
            "COALESCE(SUM(CASE WHEN l.cloud_media_id IS NULL AND l.backup_state = 'SKIPPED' AND l.trashed_cloud_id IS NULL THEN 1 ELSE 0 END), 0) AS skipped, " +
            "COUNT(*) AS total " +
            "FROM local_media l LEFT JOIN cloud_media c ON c.id = l.cloud_media_id"
}
