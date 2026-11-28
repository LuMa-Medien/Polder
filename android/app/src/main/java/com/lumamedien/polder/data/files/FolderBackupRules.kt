package com.lumamedien.polder.data.files

import com.lumamedien.polder.util.FileNames

/**
 * Regeln der Ordnersicherung (docs/KONZEPT-DATEIEN-BACKUP.md Abschnitt 7, rein und unit-getestet):
 * Dokumente und alles andere werden sofort gesichert; Archive und Programme erst, wenn ihre letzte Änderung
 * mindestens X Tage zurückliegt (Standard 30) – so landen halbfertige Downloads und kurzlebige Installationsdateien
 * nicht in der Cloud.
 */
object FolderBackupRules {
    /** Endungen (klein, ohne Punkt), die erst ab einem Mindestalter gesichert werden. */
    val DEFERRED_EXTENSIONS: Set<String> = setOf(
        "apk", "apks", "xapk", "zip", "rar", "7z", "tar", "gz", "tgz", "bz2", "xz", "zst", "iso", "exe", "msi", "dmg",
    )

    const val DEFAULT_MIN_AGE_DAYS = 30

    /** Wählbare Werte der Einstellung „Archive und Programme erst sichern ab … Tagen“ (0 = sofort). */
    val AGE_LEVELS: List<Int> = listOf(0, 7, 14, 30, 60, 90)

    const val DAY_MILLIS = 86_400_000L

    /** Gehört die Datei zu den Archiven/Programmen, die erst ab einem Mindestalter gesichert werden? */
    fun isDeferredType(fileName: String?): Boolean = FileNames.extension(fileName) in DEFERRED_EXTENSIONS

    /** Ungültige Werte der Einstellung → Standard. */
    fun normalizeAgeDays(days: Int): Int = if (days in AGE_LEVELS) days else DEFAULT_MIN_AGE_DAYS

    /** Spätester Änderungszeitpunkt (Millis), den ein Archiv/Programm haben darf, um jetzt gesichert zu werden. */
    fun ageCutoff(nowMillis: Long, minAgeDays: Int): Long = nowMillis - minAgeDays.coerceAtLeast(0) * DAY_MILLIS

    /**
     * Darf die Datei jetzt gesichert werden? Unbekannte Änderungszeit (0) gilt als alt genug; eine Änderungszeit in
     * der Zukunft wartet, bis sie das Mindestalter erreicht hat.
     */
    fun isEligible(fileName: String?, lastModifiedMillis: Long, nowMillis: Long, minAgeDays: Int): Boolean {
        if (!isDeferredType(fileName)) return true
        if (minAgeDays <= 0) return true
        return lastModifiedMillis <= ageCutoff(nowMillis, minAgeDays)
    }
}
