package com.lumamedien.polder.data.local

import com.lumamedien.polder.data.db.LocalMediaEntity
import com.lumamedien.polder.data.model.CategoryRef
import com.lumamedien.polder.data.model.LocalBackupState
import com.lumamedien.polder.util.MediaTime
import com.lumamedien.polder.util.MediaTypes
import kotlin.math.abs

/** Eine MediaStore-Zeile (Rohdaten, ohne Android-Typen). */
data class MediaStoreRow(
    val id: Long,
    val volume: String,
    val uri: String,
    val isVideo: Boolean,
    val relativePath: String?,
    val bucket: String?,
    val owner: String?,
    val displayName: String,
    val mime: String?,
    val size: Long,
    val dateTaken: Long?,
    val dateAdded: Long,
    val dateModified: Long,
    val generation: Long,
    val width: Int?,
    val height: Int?,
    val orientation: Int?,
    val duration: Long?,
    val favorite: Boolean,
)

/** Zugriffsrechte, die bestimmen, welche MediaStore-Zeilen sichtbar sind bzw. ob Originale lesbar sind. */
data class MediaAccess(
    val images: Boolean,
    val videos: Boolean,
    val partial: Boolean,
    val location: Boolean,
    /** „Zugriff auf alle Dateien“: macht Insta360-Originale (.insv/.insp/.lrv) im MediaStore sichtbar ([Insta360Files]). */
    val allFiles: Boolean = false,
) {
    /** Stabile Zeichenkette für kv („all“ nur, wenn erteilt – ältere gespeicherte Werte bleiben gleich). */
    val signature: String get() = "img=${b(images)};vid=${b(videos)};partial=${b(partial)};loc=${b(location)}" + if (allFiles) ";all=1" else ""

    private fun b(v: Boolean) = if (v) 1 else 0

    companion object {
        fun parse(signature: String?): MediaAccess? {
            if (signature == null) return null
            val map = signature.split(';').mapNotNull { part ->
                val i = part.indexOf('=')
                if (i <= 0) null else part.substring(0, i) to (part.substring(i + 1) == "1")
            }.toMap()
            return MediaAccess(map["img"] ?: return null, map["vid"] ?: return null, map["partial"] ?: false, map["loc"] ?: false, map["all"] ?: false)
        }
    }
}

/**
 * Reine Entscheidungslogik des MediaStore-Abgleichs (unit-getestet, K1/N3).
 *
 * - Ein **Vollabgleich** liest ALLE Zeilen (ohne Generationsfilter) und fügt fehlende hinzu – nötig nach
 *   Berechtigungsänderung (Teilzugriff → voll), neu eingebundenem Volume oder neuer MediaStore-Datenbank,
 *   weil diese Zeilen alte Generationen haben und der inkrementelle Scan sie nie sähe.
 * - **Entfernen** nur für Zeilen auf aktuell eingebundenen Volumes (eine kurz entfernte SD-Karte löscht nichts).
 */
object ScanLogic {

    /** Zeitfenster (Sekunden), in dem eine Bearbeitung mit gleicher Größe/Sekunde unentdeckt bliebe (N3). */
    const val SAME_SECOND_WINDOW_S = 2L

    fun volumesKey(volumes: Collection<String>): String = volumes.sorted().joinToString(",")

    /** Muss ein Vollabgleich laufen? */
    fun needsFullScan(
        requested: Boolean,
        storedMediaStoreVersion: String?,
        mediaStoreVersion: String,
        storedAccess: String?,
        access: MediaAccess,
        storedVolumes: String?,
        volumes: Collection<String>,
    ): Boolean = requested ||
        // Nur „ausgewählte Fotos“: neu freigegebene Fotos behalten ihre alte Generation → immer voll abgleichen
        // (die freigegebene Menge ist klein, der Vollabgleich daher billig)
        (access.partial && !access.images && !access.videos) ||
        storedMediaStoreVersion != mediaStoreVersion ||
        storedAccess != access.signature ||
        storedVolumes != volumesKey(volumes)

    /** Generationen verwerfen? (neue MediaStore-DB, oder Zugriff erweitert → alte Zeilen werden sichtbar) */
    fun resetGenerations(storedMediaStoreVersion: String?, mediaStoreVersion: String, storedAccess: String?, access: MediaAccess): Boolean =
        storedMediaStoreVersion != mediaStoreVersion || storedAccess != access.signature

    /** Wurde ACCESS_MEDIA_LOCATION neu erteilt? (→ geschwärzt gehashte Dateien neu hashen, N4) */
    fun locationGranted(storedAccess: String?, access: MediaAccess): Boolean =
        access.location && MediaAccess.parse(storedAccess)?.location == false

    /** Zu entfernende Zeilen: bekannt auf eingebundenen Volumes, aber im MediaStore nicht mehr sichtbar. */
    fun vanished(knownOnMountedVolumes: Collection<Long>, present: Set<Long>): List<Long> =
        knownOnMountedVolumes.filter { it !in present }

    /**
     * Hat sich der Inhalt geändert? Größe oder Änderungszeit anders – oder (N3) die Generation ist gestiegen,
     * während die Datei beim letzten Sehen erst wenige Sekunden alt war (Bearbeitung in derselben Sekunde mit
     * gleicher Größe wäre sonst unsichtbar).
     */
    fun contentChanged(old: LocalMediaEntity, row: MediaStoreRow): Boolean {
        if (old.size != row.size || old.dateModified != row.dateModified) return true
        if (row.generation > old.generationModified && old.sha256 != null) {
            val seenAtS = old.lastSeenScan / 1000
            if (abs(seenAtS - old.dateModified) <= SAME_SECOND_WINDOW_S) return true
        }
        return false
    }

    /**
     * Favorit: Eine in der App gesetzte Markierung (LocalFavoriteStore schreibt is_favorite) bleibt erhalten,
     * solange sich der MediaStore-Wert nicht ändert; ändert er sich (z. B. in der System-Galerie), gilt er.
     */
    fun effectiveFavorite(old: LocalMediaEntity?, row: MediaStoreRow): Boolean =
        if (old == null || old.mediastoreFavorite != row.favorite) row.favorite else old.isFavorite

    /**
     * Neue/aktualisierte Zeile für local_media oder null, wenn sich nichts geändert hat (kein Schreiben →
     * keine Invalidierung der Oberfläche beim Vollabgleich).
     */
    fun merge(old: LocalMediaEntity?, row: MediaStoreRow, category: CategoryRef, now: Long): LocalMediaEntity? {
        val changed = old == null || contentChanged(old, row)
        val takenAt = row.dateTaken?.takeIf { it > 0 }
            ?: (if (row.dateModified > 0) row.dateModified * 1000 else row.dateAdded * 1000)
        val localMillis = MediaTime.localMillis(takenAt, null)
        val ext = MediaTypes.ext(row.displayName)
        val base = LocalMediaEntity(
            mediastoreId = row.id,
            volumeName = row.volume,
            contentUri = row.uri,
            mediaType = if (row.isVideo) "video" else "image",
            relativePath = row.relativePath,
            bucketDisplayName = row.bucket,
            ownerPackageName = row.owner,
            displayName = row.displayName,
            mimeType = row.mime,
            size = row.size,
            dateTaken = row.dateTaken,
            dateAdded = row.dateAdded,
            dateModified = row.dateModified,
            generationModified = row.generation,
            width = row.width,
            height = row.height,
            orientation = row.orientation,
            durationMs = row.duration,
            isFavorite = effectiveFavorite(old, row),
            mediastoreFavorite = row.favorite,
            isRaw = MediaTypes.isRaw(ext) || MediaTypes.isRawMime(row.mime),
            takenAt = takenAt,
            localSortMillis = localMillis,
            localDateEpochDay = MediaTime.epochDay(localMillis),
            sha256 = null,
            hashedSize = null,
            hashedDateModified = null,
            contentLength = null,
            hashedRedacted = false,
            cloudMediaId = null,
            trashedCloudId = null,
            backupState = LocalBackupState.NEW,
            attempts = 0,
            nextAttemptAt = 0L,
            lastError = null,
            categoryKey = category.key,
            categoryLabel = category.label,
            lastSeenScan = now,
        )
        if (changed) return base
        val kept = base.copy(
            sha256 = old!!.sha256,
            hashedSize = old.hashedSize,
            hashedDateModified = old.hashedDateModified,
            contentLength = old.contentLength,
            hashedRedacted = old.hashedRedacted,
            cloudMediaId = old.cloudMediaId,
            trashedCloudId = old.trashedCloudId,
            backupState = old.backupState,
            attempts = old.attempts,
            nextAttemptAt = old.nextAttemptAt,
            lastError = old.lastError,
            lastSeenScan = old.lastSeenScan,
        )
        return if (kept == old) null else kept.copy(lastSeenScan = now)
    }
}
