package com.lumamedien.polder.data.files

import com.lumamedien.polder.data.db.FolderFileState

/** Datei, wie der Scan sie im gewählten Ordner gefunden hat. */
data class ScannedFile(
    /** Pfad unterhalb des Ordners, mit „/“ getrennt. */
    val relativePath: String,
    val uri: String,
    val size: Long,
    /** Millis, 0 = unbekannt. */
    val lastModified: Long,
    val mimeType: String?,
)

/** Bekannter Stand aus der Datenbank (nur, was die Entscheidung braucht). */
data class KnownFile(
    val relativePath: String,
    val size: Long,
    val lastModified: Long,
    val state: FolderFileState,
)

/** Wie sich eine gefundene Datei zum bekannten Stand verhält. */
enum class FileChange {
    /** Noch nie gesehen → hochladen. */
    NEW,

    /** Größe oder Änderungszeit anders → neue Version hochladen (`onConflict: version`). */
    CHANGED,

    /** Unverändert → Zustand (gesichert, offen, fehlgeschlagen) bleibt. */
    UNCHANGED,
}

/** Ergebnis des Abgleichs eines Scans mit der Datenbank. */
data class SyncPlan(
    val added: List<ScannedFile>,
    val changed: List<ScannedFile>,
    val unchanged: List<ScannedFile>,
    /** Relative Pfade, die lokal nicht mehr da sind (Datenbankzeile entfällt, die Datei bleibt in der Cloud). */
    val removed: List<String>,
)

/**
 * Einseitiger Abgleich der Ordnersicherung (rein, unit-getestet): Neues und Geändertes wird hochgeladen,
 * lokal Gelöschtes bleibt in der Cloud.
 */
object FolderSyncPlanner {
    /** Beim Hochladen geänderter Dateien: neue Version statt Konfliktkopie (docs/API.md „Hochladen einer Datei“). */
    const val ON_CONFLICT = "version"

    /** Herkunft der Dateien in der Cloud. */
    const val ORIGIN = "android_backup"

    fun classify(known: KnownFile?, scanned: ScannedFile): FileChange = when {
        known == null -> FileChange.NEW
        known.size != scanned.size || known.lastModified != scanned.lastModified -> FileChange.CHANGED
        else -> FileChange.UNCHANGED
    }

    /**
     * Gleicht [scanned] mit [known] (Schlüssel = relativer Pfad) ab. Doppelte Pfade im Scan zählen einmal.
     * [scanComplete] = false (ein Unterordner war nicht lesbar, Karte entfernt …): nichts wird als entfernt gemeldet,
     * sonst gingen Zeilen verloren, obwohl die Dateien noch da sind.
     */
    fun plan(known: Map<String, KnownFile>, scanned: List<ScannedFile>, scanComplete: Boolean): SyncPlan {
        val added = ArrayList<ScannedFile>()
        val changed = ArrayList<ScannedFile>()
        val unchanged = ArrayList<ScannedFile>()
        val seen = HashSet<String>()
        for (file in scanned) {
            if (!seen.add(file.relativePath)) continue
            when (classify(known[file.relativePath], file)) {
                FileChange.NEW -> added.add(file)
                FileChange.CHANGED -> changed.add(file)
                FileChange.UNCHANGED -> unchanged.add(file)
            }
        }
        val removed = if (scanComplete) known.keys.filter { it !in seen } else emptyList()
        return SyncPlan(added, changed, unchanged, removed)
    }

    /** Muss die Datei neu gehasht werden (nie gehasht oder seitdem verändert)? */
    fun needsHash(sha256: String?, hashedSize: Long?, hashedModified: Long?, size: Long, lastModified: Long): Boolean =
        sha256 == null || hashedSize != size || hashedModified != lastModified
}
