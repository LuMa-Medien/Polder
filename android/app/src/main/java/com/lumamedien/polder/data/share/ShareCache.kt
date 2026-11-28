package com.lumamedien.polder.data.share

import com.lumamedien.polder.util.FileNames
import java.io.File

/**
 * Ablage der zum Teilen geladenen Originale: <root>/<mediaId>/<Originalname>.
 * Reine Dateilogik (java.io), unit-getestet. Geladen wird zuerst in "<Name>.part", dann umbenannt –
 * eine Datei ohne ".part" ist deshalb immer vollständig. Aufräumen: nach Alter ([cleanup]) und nach
 * Gesamtgröße, älteste zuerst ([trim]).
 */
class ShareCache(
    val root: File,
    private val clock: () -> Long = { System.currentTimeMillis() },
) {

    fun mediaDir(mediaId: String): File = File(root, FileNames.safe(mediaId, "medium"))

    /** Zieldatei für ein Medium; [name] wird dafür streng bereinigt. */
    fun fileFor(mediaId: String, name: String): File = File(mediaDir(mediaId), FileNames.safe(name))

    fun partFor(target: File): File = File(target.parentFile, target.name + PART_SUFFIX)

    /** Ist [target] eine vollständige Datei (passende Größe, falls [expectedSize] > 0)? Ändert nichts. */
    fun isComplete(target: File, expectedSize: Long): Boolean {
        if (!target.isFile) return false
        val length = target.length()
        if (length <= 0L) return false
        return expectedSize <= 0L || length == expectedSize
    }

    /**
     * Bereits vollständig geladene Datei oder null. Ist [expectedSize] > 0, muss die Größe passen.
     * Eine wiederverwendete Datei bekommt einen neuen Zeitstempel (damit sie nicht mitten im Teilen aufgeräumt wird).
     */
    fun existing(target: File, expectedSize: Long): File? {
        if (!isComplete(target, expectedSize)) return null
        target.setLastModified(clock())
        return target
    }

    /**
     * Löscht Dateien, die älter als [maxAgeMillis] sind (auch liegengebliebene ".part"-Dateien),
     * danach Medienordner, die dadurch leer wurden – oder schon länger leer sind ([EMPTY_DIR_GRACE_MILLIS]; ein
     * frisch angelegter, noch leerer Ordner gehört vielleicht zu einem gerade startenden Download).
     * Liefert die Zahl gelöschter Dateien.
     */
    fun cleanup(maxAgeMillis: Long = MAX_AGE_MILLIS): Int {
        val dirs = root.listFiles() ?: return 0
        val now = clock()
        var deleted = 0
        for (dir in dirs) {
            if (dir.isDirectory) {
                var removedHere = 0
                dir.listFiles()?.forEach { file ->
                    if (now - file.lastModified() > maxAgeMillis && file.delete()) removedHere++
                }
                deleted += removedHere
                if (dir.list().isNullOrEmpty() && (removedHere > 0 || now - dir.lastModified() > EMPTY_DIR_GRACE_MILLIS)) dir.delete()
            } else if (now - dir.lastModified() > maxAgeMillis && dir.delete()) {
                deleted++
            }
        }
        return deleted
    }

    /** Gesamtgröße aller Dateien im Cache. */
    fun totalBytes(): Long = root.walkTopDown().filter { it.isFile }.sumOf { it.length() }

    /**
     * Hält den Cache unter [maxBytes]: löscht die ältesten Dateien (nach Änderungszeit, LRU – benutzte Dateien
     * bekommen in [existing] einen neuen Zeitstempel), bis es passt. Dateien in [keep] bleiben immer erhalten
     * (z. B. die schon für das laufende Teilen geladenen). Liefert die Zahl gelöschter Dateien.
     */
    fun trim(maxBytes: Long, keep: Set<File> = emptySet()): Int {
        val files = root.walkTopDown().filter { it.isFile }.toList()
        var total = files.sumOf { it.length() }
        if (total <= maxBytes) return 0
        val protected = keep.map { it.absoluteFile }.toSet()
        var deleted = 0
        for (file in files.sortedBy { it.lastModified() }) {
            if (total <= maxBytes) break
            if (file.absoluteFile in protected) continue
            val size = file.length()
            if (file.delete()) {
                total -= size
                deleted++
                val parent = file.parentFile
                if (parent != null && parent != root && parent.list().isNullOrEmpty()) parent.delete()
            }
        }
        return deleted
    }

    companion object {
        const val PART_SUFFIX = ".part"

        /** Aufbewahrung geteilter Dateien: 24 Stunden. */
        const val MAX_AGE_MILLIS: Long = 24L * 60 * 60 * 1000

        /** Leere Medienordner werden erst nach dieser Zeit entfernt (eine Stunde), wenn nichts darin gelöscht wurde. */
        const val EMPTY_DIR_GRACE_MILLIS: Long = 60L * 60 * 1000
    }
}
