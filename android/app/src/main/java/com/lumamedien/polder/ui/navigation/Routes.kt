package com.lumamedien.polder.ui.navigation

import com.lumamedien.polder.data.model.GalleryFilter
import kotlinx.serialization.Serializable

/**
 * Typsichere Navigation-Compose-Routen (Navigation 2.9).
 * Kontext-Argumente sind kodierte [GalleryFilter] (GalleryFilter.encode()/decode()).
 */
sealed interface Route {
    /** Untere Navigation: Bilder */
    @Serializable
    data object Timeline : Route

    /** Untere Navigation: Videos (Zeitachse nur mit Videos, zeigt [AlbumDetail]-Inhalt mit Filter „videos“). */
    @Serializable
    data class Videos(val filter: String) : Route

    /** Untere Navigation: Alben */
    @Serializable
    data object Albums : Route

    /** Untere Navigation: Favoriten (Inhalt wie [AlbumDetail] mit Filter „favorites“). */
    @Serializable
    data class Favorites(val filter: String) : Route

    /** Album / Kategorie / Person / Favoriten / Videos / Archiv. */
    @Serializable
    data class AlbumDetail(val filter: String) : Route {
        constructor(filter: GalleryFilter) : this(filter.encode())
    }

    /**
     * Einzelansicht: Kontext + Start-Element. [index] = Position des Elements im Kontext, wenn das Raster sie kennt
     * (spart die Zählung über alle Medien; -1 = unbekannt, wird ermittelt).
     */
    @Serializable
    data class Viewer(val filter: String, val key: String, val index: Int = -1) : Route {
        constructor(filter: GalleryFilter, key: String, index: Int = -1) : this(filter.encode(), key, index)
    }

    @Serializable
    data object Trash : Route

    @Serializable
    data object BackupStatus : Route

    @Serializable
    data object Settings : Route

    @Serializable
    data object Sessions : Route

    /** Untere Navigation: Bereich „Dateien“ (Ordner, Freigaben, Papierkorb; die Ordnerebene hält das ViewModel, Brotkrumen/Zurück inklusive). */
    @Serializable
    data object Files : Route

    /**
     * Einzelansicht im Bereich „Dateien“: Dateien mit Vorschau desselben Ordners ([folderId] = null: eigene Wurzel),
     * Start bei [nodeId]. [sort]/[descending] wie in der Liste (falls der Ordner neu geladen werden muss).
     */
    @Serializable
    data class FileViewer(val nodeId: String, val folderId: String? = null, val sort: String = "name", val descending: Boolean = false) : Route

    /** Einladungen zu freigegebenen Ordnern. */
    @Serializable
    data object Invitations : Route

    /**
     * Workspaces (öffentliche Links zu einem Ordner). Mit [folderId] (aus „Als Workspace freigeben“ im Kontextmenü
     * eines Ordners) öffnet sich gleich der Dialog „Neuer Workspace“ mit diesem Ordner.
     */
    @Serializable
    data class Workspaces(val folderId: String? = null, val folderName: String? = null) : Route

    /** Ein Workspace mit seinen Links, Statistik und Aktivität. */
    @Serializable
    data class WorkspaceDetail(val id: String) : Route

    /** Gerät (PC/Server mit polder-agent) mit dem Code koppeln. */
    @Serializable
    data object PairDevice : Route

    /** Backups der Geräte durchsuchen (nach Eingabe des Backup-Passworts). */
    @Serializable
    data object DeviceBackups : Route
}

/** Kodierte Filter der Hauptziele (GalleryFilter.encode(); Konstanten für die Standardwerte der Routen). */
internal const val VIDEOS_FILTER = "videos"
internal const val FAVORITES_FILTER = "favorites"
