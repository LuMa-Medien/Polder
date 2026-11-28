package com.lumamedien.polder.data.model

/** Medienart (Server: image | video). */
enum class MediaKind {
    IMAGE, VIDEO;

    val apiValue: String get() = if (this == VIDEO) "video" else "image"

    companion object {
        fun fromApi(value: String?): MediaKind = if (value.equals("video", ignoreCase = true)) VIDEO else IMAGE
    }
}

/** Status je Kachel für die Anzeige. */
enum class ItemState {
    /** Nur auf dem Gerät, noch nicht gesichert. */
    LOCAL_ONLY,

    /** Wird gerade gehasht/hochgeladen (oder ist in der Warteschlange). */
    UPLOADING,

    /** Auf dem Server angekommen, aber noch nicht auf der Storage Box geprüft. */
    PENDING_SERVER,

    /** Gesichert (verified) und auch lokal vorhanden. */
    BACKED_UP,

    /** Gesichert, nur in der Cloud. */
    CLOUD_ONLY;

    companion object {
        /** Reine Ableitung aus den Rohspalten der Zeitleisten-Abfrage. */
        fun derive(cloudId: String?, cloudBackupState: String?, localBackupState: String?, hasLocal: Boolean): ItemState {
            if (cloudId != null) {
                return if (cloudBackupState == "verified") {
                    if (hasLocal) BACKED_UP else CLOUD_ONLY
                } else {
                    PENDING_SERVER
                }
            }
            return when (localBackupState) {
                LocalBackupState.QUEUED.name, LocalBackupState.HASHING.name, LocalBackupState.UPLOADING.name -> UPLOADING
                else -> LOCAL_ONLY
            }
        }
    }
}

/** Sicherungszustand einer lokalen Datei (Spalte local_media.backup_state). */
enum class LocalBackupState { NEW, QUEUED, HASHING, UPLOADING, UPLOADED, FAILED, SKIPPED }

/**
 * Ein Eintrag der Zeitleiste bzw. eines Albums.
 *
 * [key] = "c:<uuid>" (Cloud-Medium, ggf. auch lokal vorhanden → [contentUri] gesetzt)
 *       | "l:<mediastoreId>" (nur lokal).
 */
data class GalleryItem(
    val key: String,
    val cloudId: String?,
    val localId: Long?,
    val contentUri: String?,
    /** Aufnahmezeitpunkt UTC. */
    val takenAtMillis: Long,
    /** Wanduhrzeit der Aufnahme (Ortszeit) als Millis – Sortierschlüssel. */
    val localSortMillis: Long,
    /** Kalendertag der Aufnahme in Ortszeit. */
    val localDateEpochDay: Long,
    val mediaType: MediaKind,
    val mimeType: String?,
    val isRaw: Boolean,
    val isFavorite: Boolean,
    val durationMs: Long?,
    val width: Int?,
    val height: Int?,
    val state: ItemState,
    /** JPEG mit zugehöriger RAW-Datei (eine Kachel mit RAW-Kennzeichen). */
    val hasRawPair: Boolean,
    /** Nur im Papierkorb: Zeitpunkt der endgültigen Löschung. */
    val purgeAtMillis: Long?,
    /** 360°-Aufnahme: equirectangular | dual_fisheye | null (Kennzeichen „360°“, 360°-Ansicht). */
    val projection: String? = null,
) {
    val isVideo: Boolean get() = mediaType == MediaKind.VIDEO
    val isLocal: Boolean get() = contentUri != null
    val isCloud: Boolean get() = cloudId != null
    val isPano: Boolean get() = projection != null

    companion object {
        fun cloudKey(id: String): String = "c:$id"
        fun localKey(id: Long): String = "l:$id"

        /** Liefert die Cloud-ID eines Schlüssels "c:<uuid>" oder null. */
        fun cloudIdOf(key: String): String? = if (key.startsWith("c:")) key.substring(2) else null

        /** Liefert die MediaStore-ID eines Schlüssels "l:<id>" oder null. */
        fun localIdOf(key: String): Long? = if (key.startsWith("l:")) key.substring(2).toLongOrNull() else null
    }
}

/** Kontext einer Liste (Zeitleiste, Album, Kategorie …) – auch als Navigationsargument kodierbar. */
sealed interface GalleryFilter {
    data object Timeline : GalleryFilter
    data object Favorites : GalleryFilter
    data object Videos : GalleryFilter
    data object Archive : GalleryFilter
    data object Trash : GalleryFilter

    /** Herkunfts-Kategorie; bei key = "other" trennt das Label (Ordnername) die Gruppen. */
    data class Category(val key: String, val label: String) : GalleryFilter
    data class Album(val id: String) : GalleryFilter
    data class Person(val id: String) : GalleryFilter

    /** Genau ein Element (z. B. „Original anzeigen“ eines ausgeblendeten Mediums). */
    data class Single(val key: String) : GalleryFilter

    fun encode(): String = when (this) {
        Timeline -> "timeline"
        Favorites -> "favorites"
        Videos -> "videos"
        Archive -> "archive"
        Trash -> "trash"
        is Category -> "category:$key:$label"
        is Album -> "album:$id"
        is Person -> "person:$id"
        is Single -> "single:$key"
    }

    companion object {
        const val OTHER_CATEGORY = "other"

        fun decode(value: String): GalleryFilter {
            val parts = value.split(":", limit = 3)
            return when (parts[0]) {
                "favorites" -> Favorites
                "videos" -> Videos
                "archive" -> Archive
                "trash" -> Trash
                "category" -> if (parts.size == 3) Category(parts[1], parts[2]) else Timeline
                "album" -> if (parts.size >= 2) Album(value.substringAfter(':')) else Timeline
                "person" -> if (parts.size >= 2) Person(value.substringAfter(':')) else Timeline
                "single" -> if (parts.size >= 2) Single(value.substringAfter(':')) else Timeline
                else -> Timeline
            }
        }
    }
}

/** Herkunfts-Kategorie (Ergebnis der Regel-Engine). */
data class CategoryRef(val key: String, val label: String)
