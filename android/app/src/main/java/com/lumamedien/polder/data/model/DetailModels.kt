package com.lumamedien.polder.data.model

import com.lumamedien.polder.data.preview.coil.ThumbRequest
import java.time.LocalDateTime

/** Herkunft (für Details und Zurückspielen). */
data class SourceInfo(
    val origin: String,
    val deviceName: String?,
    val relativePath: String?,
    val bucketDisplayName: String?,
    val ownerPackageName: String?,
    val originalFilename: String?,
    val takeoutAlbum: String?,
    val isPrimary: Boolean,
)

data class NamedRef(val id: String, val name: String)

/**
 * Alle Angaben der Einzelansicht („Details“ beim Hochwischen).
 * Datum: [takenAtLocal] = Ortszeit der Aufnahme; [offsetMin] null = Gerätezeitzone angenommen.
 */
data class MediaDetails(
    val key: String,
    val cloudId: String?,
    val localId: Long?,
    /** Lokale Datei (Anzeige/Teilen lädt dann lokal). */
    val contentUri: String?,
    val fileName: String?,
    val mimeType: String?,
    val mediaType: MediaKind,
    val isRaw: Boolean,
    val sizeBytes: Long?,
    val width: Int?,
    val height: Int?,
    val durationMs: Long?,
    val takenAtUtcMillis: Long,
    val takenAtLocal: LocalDateTime,
    val offsetMin: Int?,
    /** exif | json | mediastore | file | upload */
    val takenAtSource: String?,
    val latitude: Double?,
    val longitude: Double?,
    val altitude: Double?,
    val description: String?,
    val isFavorite: Boolean,
    val isArchived: Boolean,
    val isTrashed: Boolean,
    val purgeAtMillis: Long?,
    val state: ItemState,
    /** Kategorie (Kamera, WhatsApp …) */
    val categoryKey: String,
    val categoryLabel: String,
    /** Ordner der primären Herkunft (z. B. „DCIM/Camera/“). */
    val folder: String?,
    val deviceName: String?,
    val sources: List<SourceInfo>,
    val people: List<NamedRef>,
    val albums: List<NamedRef>,
    /** Bearbeitete Version → Schlüssel des Originals („Original anzeigen“). */
    val editedOriginalKey: String?,
    /** JPEG eines RAW-Paares → Schlüssel der RAW-Datei; RAW → Schlüssel des JPEG. */
    val rawPairKey: String?,
    val lastError: String?,
) {
    val hasLocation: Boolean get() = latitude != null && longitude != null
}

/** Kachel der Alben-Übersicht. */
data class AlbumTile(
    /** Server-Titel bzw. Kategorie-Label; bei Sonderalben leer (UI setzt Text). */
    val title: String,
    val count: Int,
    val cover: ThumbRequest?,
    val filter: GalleryFilter,
)

/** Alben-Übersicht: Kategorien (Herkunft), Google-Alben, Personen und Sonderalben. */
data class AlbumOverview(
    val categories: List<AlbumTile> = emptyList(),
    val googleAlbums: List<AlbumTile> = emptyList(),
    val people: List<AlbumTile> = emptyList(),
    val favorites: AlbumTile = AlbumTile("", 0, null, GalleryFilter.Favorites),
    val videos: AlbumTile = AlbumTile("", 0, null, GalleryFilter.Videos),
    val archive: AlbumTile = AlbumTile("", 0, null, GalleryFilter.Archive),
    val trash: AlbumTile = AlbumTile("", 0, null, GalleryFilter.Trash),
)
