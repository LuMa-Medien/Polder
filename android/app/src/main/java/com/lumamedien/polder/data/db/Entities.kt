package com.lumamedien.polder.data.db

import androidx.room.ColumnInfo
import androidx.room.Entity
import androidx.room.Index
import androidx.room.PrimaryKey
import com.lumamedien.polder.data.model.LocalBackupState

/**
 * Medium in der Cloud (Spiegel des Media-DTO) plus abgeleitete Spalten.
 * Zeitstempel als UTC-Millis.
 */
@Entity(
    tableName = "cloud_media",
    indices = [
        Index("sha256"),
        // Zeitleiste: Reihenfolge (local_sort_millis, id) direkt aus dem Index (siehe GalleryQueryBuilder)
        Index(value = ["hidden_in_timeline", "local_sort_millis", "id"]),
        Index(value = ["category_key", "hidden_in_timeline", "local_sort_millis", "id"]),
        Index("pack_period"),
        Index("trashed_at"),
        // Größter Stand für local_ref_changed_at (Trigger, PolderSchemaSql.TRIGGERS) ohne Tabellendurchlauf
        Index("updated_at"),
        Index("local_ref_changed_at"),
    ],
)
data class CloudMediaEntity(
    @PrimaryKey @ColumnInfo(name = "id") val id: String,
    @ColumnInfo(name = "sha256") val sha256: String,
    @ColumnInfo(name = "media_type") val mediaType: String,
    @ColumnInfo(name = "mime_type") val mimeType: String,
    @ColumnInfo(name = "is_raw") val isRaw: Boolean,
    @ColumnInfo(name = "file_ext") val fileExt: String?,
    @ColumnInfo(name = "size") val size: Long,
    @ColumnInfo(name = "width") val width: Int?,
    @ColumnInfo(name = "height") val height: Int?,
    @ColumnInfo(name = "duration_ms") val durationMs: Long?,
    @ColumnInfo(name = "taken_at") val takenAt: Long,
    @ColumnInfo(name = "taken_at_offset_min") val takenAtOffsetMin: Int?,
    @ColumnInfo(name = "taken_at_source") val takenAtSource: String?,
    /** Wanduhrzeit (Ortszeit) als Millis – Sortierung. */
    @ColumnInfo(name = "local_sort_millis") val localSortMillis: Long,
    @ColumnInfo(name = "local_date_epoch_day") val localDateEpochDay: Long,
    /** YYYY-MM wie Server-Pakete. */
    @ColumnInfo(name = "pack_period") val packPeriod: String,
    @ColumnInfo(name = "latitude") val latitude: Double?,
    @ColumnInfo(name = "longitude") val longitude: Double?,
    @ColumnInfo(name = "altitude") val altitude: Double?,
    @ColumnInfo(name = "description") val description: String?,
    @ColumnInfo(name = "is_favorite") val isFavorite: Boolean,
    @ColumnInfo(name = "archived_at") val archivedAt: Long?,
    @ColumnInfo(name = "trashed_at") val trashedAt: Long?,
    @ColumnInfo(name = "purge_at") val purgeAt: Long?,
    /** pending | stored | verified */
    @ColumnInfo(name = "backup_state") val backupState: String,
    @ColumnInfo(name = "has_thumb") val hasThumb: Boolean,
    @ColumnInfo(name = "has_large") val hasLarge: Boolean,
    @ColumnInfo(name = "created_at") val createdAt: Long?,
    @ColumnInfo(name = "updated_at") val updatedAt: Long?,
    @ColumnInfo(name = "category_key") val categoryKey: String,
    @ColumnInfo(name = "category_label") val categoryLabel: String,
    /** Nicht in der Zeitleiste: link_hidden ODER archiviert ODER im Papierkorb. */
    @ColumnInfo(name = "hidden_in_timeline") val hiddenInTimeline: Boolean,
    /** Ausgeblendet wegen Verknüpfung (Original einer Bearbeitung, Video-Teil eines Bewegungsfotos, RAW eines Paares). */
    @ColumnInfo(name = "link_hidden") val linkHidden: Boolean,
    /** Beim JPEG eines RAW-Paares: ID der RAW-Datei. */
    @ColumnInfo(name = "raw_pair_id") val rawPairId: String?,
    /** Bei der RAW-Datei eines Paares: ID des JPEG. */
    @ColumnInfo(name = "raw_pair_jpeg_id") val rawPairJpegId: String?,
    /** Bei bearbeiteter Version: ID des Originals („Original anzeigen“). */
    @ColumnInfo(name = "edited_original_id") val editedOriginalId: String?,
    /** Dauerhaft gespeicherte Vorschau (filesDir/thumbs/…) oder null. */
    @ColumnInfo(name = "local_thumb_path") val localThumbPath: String?,
    /** Beim Löschen in der App in den System-Papierkorb verschobene lokale URIs (für Wiederherstellen), getrennt durch \n. */
    @ColumnInfo(name = "local_trashed_uris") val localTrashedUris: String?,
    /**
     * Erste lokale Kopie (local_media mit cloud_media_id = id) – denormalisiert für die Zeitleiste,
     * gepflegt von SQLite-Triggern ([PolderSchemaSql.TRIGGERS]); vom Code nur durchgereicht, nie berechnet.
     */
    @ColumnInfo(name = "local_id") val localId: Long? = null,
    @ColumnInfo(name = "local_uri") val localUri: String? = null,
    /** 360°: equirectangular | dual_fisheye | null (Version 4) */
    @ColumnInfo(name = "projection") val projection: String? = null,
    /** Projektionsparameter und Proxy-Quellen als JSON ([com.lumamedien.polder.data.pano.PanoJson]) */
    @ColumnInfo(name = "pano_json") val panoJson: String? = null,
    /** Codec der ersten Videospur (h264, hevc, …) */
    @ColumnInfo(name = "video_codec") val videoCodec: String? = null,
    /**
     * Stand der letzten Änderung von [localId]/[localUri] (Version 5): von den Triggern gesetzt, immer größer als jeder
     * vorige Stand; fließt in den Synchronisierungsstand der Bildauswahl ein. Vom Code nur durchgereicht.
     */
    @ColumnInfo(name = "local_ref_changed_at") val localRefChangedAt: Long? = null,
)

@Entity(tableName = "cloud_source", indices = [Index("media_id")])
data class CloudSourceEntity(
    @PrimaryKey @ColumnInfo(name = "id") val id: String,
    @ColumnInfo(name = "media_id") val mediaId: String,
    @ColumnInfo(name = "position") val position: Int,
    @ColumnInfo(name = "origin") val origin: String,
    @ColumnInfo(name = "device_name") val deviceName: String?,
    @ColumnInfo(name = "relative_path") val relativePath: String?,
    @ColumnInfo(name = "bucket_display_name") val bucketDisplayName: String?,
    @ColumnInfo(name = "owner_package_name") val ownerPackageName: String?,
    @ColumnInfo(name = "original_filename") val originalFilename: String?,
    @ColumnInfo(name = "takeout_path") val takeoutPath: String?,
    @ColumnInfo(name = "takeout_album") val takeoutAlbum: String?,
    @ColumnInfo(name = "takeout_device_folder") val takeoutDeviceFolder: String?,
    @ColumnInfo(name = "is_primary") val isPrimary: Boolean,
    @ColumnInfo(name = "created_at") val createdAt: Long?,
)

@Entity(tableName = "album")
data class AlbumEntity(
    @PrimaryKey @ColumnInfo(name = "id") val id: String,
    @ColumnInfo(name = "origin") val origin: String,
    @ColumnInfo(name = "title") val title: String,
    @ColumnInfo(name = "description") val description: String?,
    @ColumnInfo(name = "media_count") val mediaCount: Int,
    @ColumnInfo(name = "cover_media_id") val coverMediaId: String?,
    @ColumnInfo(name = "created_at") val createdAt: Long?,
    @ColumnInfo(name = "updated_at") val updatedAt: Long?,
)

@Entity(tableName = "album_media", primaryKeys = ["album_id", "media_id"], indices = [Index("media_id")])
data class AlbumMediaEntity(
    @ColumnInfo(name = "album_id") val albumId: String,
    @ColumnInfo(name = "media_id") val mediaId: String,
)

@Entity(tableName = "person")
data class PersonEntity(
    @PrimaryKey @ColumnInfo(name = "id") val id: String,
    @ColumnInfo(name = "name") val name: String,
    @ColumnInfo(name = "media_count") val mediaCount: Int,
    @ColumnInfo(name = "cover_media_id") val coverMediaId: String?,
)

@Entity(tableName = "person_media", primaryKeys = ["person_id", "media_id"], indices = [Index("media_id")])
data class PersonMediaEntity(
    @ColumnInfo(name = "person_id") val personId: String,
    @ColumnInfo(name = "media_id") val mediaId: String,
)

/** Verknüpfung aus Sicht von media_id (direction out/in wie im DTO). */
@Entity(
    tableName = "media_link",
    primaryKeys = ["media_id", "kind", "related_media_id", "direction"],
    indices = [Index("related_media_id")],
)
data class MediaLinkEntity(
    @ColumnInfo(name = "media_id") val mediaId: String,
    @ColumnInfo(name = "kind") val kind: String,
    @ColumnInfo(name = "related_media_id") val relatedMediaId: String,
    @ColumnInfo(name = "direction") val direction: String,
)

/** MediaStore-Eintrag auf dem Gerät + Sicherungszustand. */
@Entity(
    tableName = "local_media",
    indices = [
        Index("sha256"),
        Index("backup_state"),
        Index("local_sort_millis"),
        // Zeitleiste (nur-lokale: cloud_media_id IS NULL) und Kategorien sortiert aus dem Index
        Index(value = ["cloud_media_id", "local_sort_millis"]),
        Index(value = ["category_key", "local_sort_millis"]),
        Index("trashed_cloud_id"),
    ],
)
data class LocalMediaEntity(
    @PrimaryKey @ColumnInfo(name = "mediastore_id") val mediastoreId: Long,
    @ColumnInfo(name = "volume_name") val volumeName: String,
    @ColumnInfo(name = "content_uri") val contentUri: String,
    /** image | video */
    @ColumnInfo(name = "media_type") val mediaType: String,
    @ColumnInfo(name = "relative_path") val relativePath: String?,
    @ColumnInfo(name = "bucket_display_name") val bucketDisplayName: String?,
    @ColumnInfo(name = "owner_package_name") val ownerPackageName: String?,
    @ColumnInfo(name = "display_name") val displayName: String,
    @ColumnInfo(name = "mime_type") val mimeType: String?,
    @ColumnInfo(name = "size") val size: Long,
    /** MediaStore DATE_TAKEN (Millis) oder null. */
    @ColumnInfo(name = "date_taken") val dateTaken: Long?,
    /** Sekunden. */
    @ColumnInfo(name = "date_added") val dateAdded: Long,
    /** Sekunden. */
    @ColumnInfo(name = "date_modified") val dateModified: Long,
    @ColumnInfo(name = "generation_modified") val generationModified: Long,
    @ColumnInfo(name = "width") val width: Int?,
    @ColumnInfo(name = "height") val height: Int?,
    @ColumnInfo(name = "orientation") val orientation: Int?,
    @ColumnInfo(name = "duration_ms") val durationMs: Long?,
    /** Wirksamer Favoriten-Status (auch in der App gesetzt, siehe LocalFavoriteStore). */
    @ColumnInfo(name = "is_favorite") val isFavorite: Boolean,
    /**
     * Zuletzt gesehener MediaStore-Wert IS_FAVORITE: Nur wenn er sich ändert, übernimmt der Scanner ihn in
     * [isFavorite] – eine in der App gesetzte Markierung wird sonst nicht überschrieben.
     */
    @ColumnInfo(name = "mediastore_favorite", defaultValue = "0") val mediastoreFavorite: Boolean = false,
    @ColumnInfo(name = "is_raw") val isRaw: Boolean,
    /** Aufnahmezeitpunkt UTC (DATE_TAKEN bzw. DATE_MODIFIED). */
    @ColumnInfo(name = "taken_at") val takenAt: Long,
    @ColumnInfo(name = "local_sort_millis") val localSortMillis: Long,
    @ColumnInfo(name = "local_date_epoch_day") val localDateEpochDay: Long,
    /** null bis gehasht. */
    @ColumnInfo(name = "sha256") val sha256: String?,
    /** Größe/Änderungszeit beim Hashen – weichen sie ab, wird neu gehasht. */
    @ColumnInfo(name = "hashed_size") val hashedSize: Long?,
    @ColumnInfo(name = "hashed_date_modified") val hashedDateModified: Long?,
    /** Tatsächlich gehashte Bytes (kann von MediaStore-SIZE abweichen) – wird als Upload-Größe gesendet. */
    @ColumnInfo(name = "content_length") val contentLength: Long? = null,
    /** Hash über den geschwärzten Stream (ohne ACCESS_MEDIA_LOCATION, GPS fehlt) statt über das Original. */
    @ColumnInfo(name = "hashed_redacted", defaultValue = "0") val hashedRedacted: Boolean = false,
    /** Verknüpfung per Hash mit cloud_media.id (nur nicht im Papierkorb liegende Medien). */
    @ColumnInfo(name = "cloud_media_id") val cloudMediaId: String?,
    /** Gleicher Hash liegt in der Cloud im Papierkorb → nicht verknüpft, Zustand SKIPPED („Wieder sichern“). */
    @ColumnInfo(name = "trashed_cloud_id") val trashedCloudId: String? = null,
    @ColumnInfo(name = "backup_state") val backupState: LocalBackupState,
    @ColumnInfo(name = "attempts") val attempts: Int,
    /** Frühester nächster Versuch nach Fehler (Millis). */
    @ColumnInfo(name = "next_attempt_at") val nextAttemptAt: Long,
    @ColumnInfo(name = "last_error") val lastError: String?,
    @ColumnInfo(name = "category_key") val categoryKey: String,
    @ColumnInfo(name = "category_label") val categoryLabel: String,
    /** Zeitpunkt des letzten Vollabgleichs, in dem der Eintrag gesehen wurde. */
    @ColumnInfo(name = "last_seen_scan") val lastSeenScan: Long,
)

@Entity(tableName = "source_rule")
data class SourceRuleEntity(
    @PrimaryKey(autoGenerate = true) @ColumnInfo(name = "id") val id: Long = 0,
    @ColumnInfo(name = "priority") val priority: Int,
    @ColumnInfo(name = "category_key") val categoryKey: String,
    @ColumnInfo(name = "label") val label: String,
    @ColumnInfo(name = "field") val field: String,
    @ColumnInfo(name = "pattern") val pattern: String,
)

/** Schlüssel/Wert (Sync-Cursor, Regelversion, MediaStore-Generationen …). */
@Entity(tableName = "kv")
data class KvEntity(
    @PrimaryKey @ColumnInfo(name = "kv_key") val key: String,
    @ColumnInfo(name = "kv_value") val value: String,
)

/** Warteschlange „Auf Gerät speichern“ (RestoreWorker). */
@Entity(tableName = "restore_queue", indices = [Index("state")])
data class RestoreQueueEntity(
    @PrimaryKey @ColumnInfo(name = "media_id") val mediaId: String,
    /** PENDING | DONE | FAILED | SKIPPED */
    @ColumnInfo(name = "state") val state: String,
    @ColumnInfo(name = "last_error") val lastError: String?,
    @ColumnInfo(name = "added_at") val addedAt: Long,
)

/** Ergebniszeile der Zeitleisten-/Album-Abfragen (Spalten siehe [GalleryQueryBuilder]). */
data class GalleryRow(
    @ColumnInfo(name = "item_key") val itemKey: String,
    @ColumnInfo(name = "cloud_id") val cloudId: String?,
    @ColumnInfo(name = "local_id") val localId: Long?,
    @ColumnInfo(name = "content_uri") val contentUri: String?,
    @ColumnInfo(name = "taken_at") val takenAt: Long,
    @ColumnInfo(name = "local_sort_millis") val localSortMillis: Long,
    @ColumnInfo(name = "local_date_epoch_day") val localDateEpochDay: Long,
    @ColumnInfo(name = "media_type") val mediaType: String,
    @ColumnInfo(name = "mime_type") val mimeType: String?,
    @ColumnInfo(name = "is_raw") val isRaw: Boolean,
    @ColumnInfo(name = "is_favorite") val isFavorite: Boolean,
    @ColumnInfo(name = "duration_ms") val durationMs: Long?,
    @ColumnInfo(name = "width") val width: Int?,
    @ColumnInfo(name = "height") val height: Int?,
    @ColumnInfo(name = "cloud_backup_state") val cloudBackupState: String?,
    @ColumnInfo(name = "local_backup_state") val localBackupState: String?,
    @ColumnInfo(name = "has_raw_pair") val hasRawPair: Boolean,
    @ColumnInfo(name = "purge_at") val purgeAt: Long?,
    @ColumnInfo(name = "projection") val projection: String? = null,
)

/** 360°-Angaben eines Cloud-Mediums ([CloudMediaDao.panoRow]). */
data class PanoRow(
    @ColumnInfo(name = "id") val id: String,
    @ColumnInfo(name = "projection") val projection: String?,
    @ColumnInfo(name = "pano_json") val panoJson: String?,
    @ColumnInfo(name = "video_codec") val videoCodec: String?,
    @ColumnInfo(name = "width") val width: Int?,
    @ColumnInfo(name = "height") val height: Int?,
    @ColumnInfo(name = "local_uri") val localUri: String?,
)

/** Kategorie-Kachel in der Alben-Übersicht. */
data class CategoryCountRow(
    @ColumnInfo(name = "category_key") val categoryKey: String,
    @ColumnInfo(name = "category_label") val categoryLabel: String,
    @ColumnInfo(name = "item_count") val itemCount: Int,
    @ColumnInfo(name = "cover_key") val coverKey: String,
    @ColumnInfo(name = "cover_uri") val coverUri: String?,
)

/** Gerätedatei, die „Speicher freigeben“ entfernen darf (siehe [PolderSchemaSql.FREE_UP_CANDIDATES]). */
data class FreeUpCandidate(
    @ColumnInfo(name = "mediastore_id") val mediastoreId: Long,
    @ColumnInfo(name = "content_uri") val contentUri: String,
    @ColumnInfo(name = "size") val size: Long,
)

/** Anzahl und Größe der Kandidaten von „Speicher freigeben“ (siehe [PolderSchemaSql.FREE_UP_STATS]). */
data class FreeUpStats(
    @ColumnInfo(name = "item_count") val itemCount: Int,
    @ColumnInfo(name = "total_bytes") val totalBytes: Long,
)

/** Zähler des Sicherungsstatus (siehe [PolderSchemaSql.BACKUP_COUNTS]). */
data class BackupCountsRow(
    /** Cloud-Medium „verified“ (auf der Storage Box geprüft) und nicht im Papierkorb = gesichert. */
    @ColumnInfo(name = "verified") val verified: Int,
    /** Auf dem Server angekommen, aber noch nicht geprüft. */
    @ColumnInfo(name = "on_server") val onServer: Int,
    /** Noch hochzuladen (ohne Fehlgeschlagene). */
    @ColumnInfo(name = "pending") val pending: Int,
    @ColumnInfo(name = "failed") val failed: Int,
    /** Gleiche Datei liegt in der Cloud im Papierkorb (Aktion „Wieder sichern“). */
    @ColumnInfo(name = "trashed_in_cloud") val trashedInCloud: Int,
    /** Sonst übersprungen (z. B. in der Cloud endgültig gelöscht). */
    @ColumnInfo(name = "skipped") val skipped: Int,
    @ColumnInfo(name = "total") val total: Int,
)

/** ID + Kategorie eines Cloud-Mediums (Neuberechnung nur bei Änderung). */
data class CloudCategoryRow(
    @ColumnInfo(name = "id") val id: String,
    @ColumnInfo(name = "category_key") val categoryKey: String,
    @ColumnInfo(name = "category_label") val categoryLabel: String,
)

/** Zähler je Sicherungszustand. */
data class StateCountRow(
    @ColumnInfo(name = "backup_state") val backupState: LocalBackupState,
    @ColumnInfo(name = "item_count") val itemCount: Int,
)

/** Komplettpaket eines Mediums für das Schreiben in einer Transaktion. */
data class CloudMediaBundle(
    val media: CloudMediaEntity,
    val sources: List<CloudSourceEntity>,
    val links: List<MediaLinkEntity>,
    val albumIds: List<String>,
    val personIds: List<String>,
)
