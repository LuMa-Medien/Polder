package com.lumamedien.polder.data.files

import java.util.Locale

/** Ob sich ein Ordner im eigenen Ordner-Wähler sichern lässt. */
enum class PathCheck {
    OK,

    /** Wurzel eines Speichers (`/storage/emulated/0`, SD-Karte): bitte einzelne Ordner wählen. */
    STORAGE_ROOT,

    /** `Android/data`, `Android/obb` und darunter: Android verweigert dort auch mit „Zugriff auf alle Dateien“ den Zugriff. */
    RESTRICTED,

    /** Nicht unterhalb eines bekannten Speichers (oder kein gültiger Pfad). */
    OUTSIDE,
}

/**
 * Regeln für Ordner per Dateipfad (rein, unit-getestet): welche Pfade der eigene Ordner-Wähler anbietet, was der Scan
 * überspringt, Navigation innerhalb eines Speichers. Pfade werden mit „/“ getrennt; Android-Speicher sind
 * groß-/kleinschreibungsunabhängig (FUSE), deshalb vergleicht die Sperrliste ohne Rücksicht auf die Schreibweise.
 */
object StoragePathRules {
    /** Gesperrte Ordner unterhalb `Android/` jedes Speichers (klein geschrieben). */
    private val RESTRICTED_UNDER_ANDROID = setOf("data", "obb")

    /** Wie AOSP `ExternalStorageProvider`: `/storage/<Speicher>/[<Nutzer>/]Android/(data|obb)` – Rückfall, falls die Wurzel unbekannt ist. */
    private val RESTRICTED_PATTERN = Regex("^/storage/[^/]+/(?:[0-9]+/)?android/(?:data|obb)(?:/.*)?$", RegexOption.IGNORE_CASE)

    /**
     * Absoluter Pfad ohne doppelte und abschließende „/“; null bei relativem Pfad, `.`/`..`-Segmenten oder
     * Steuerzeichen. „/“ allein bleibt „/“.
     */
    fun normalize(path: String): String? {
        if (!path.startsWith("/")) return null
        if (path.any { it.code < 0x20 || it.code == 0x7f }) return null
        val segments = path.split('/').filter { it.isNotEmpty() }
        if (segments.any { it == "." || it == ".." }) return null
        return "/" + segments.joinToString("/")
    }

    /** Liegt [path] unterhalb von [root] (oder ist es [root])? Beide normalisiert. */
    fun isWithin(path: String, root: String): Boolean =
        path.equals(root, ignoreCase = true) || path.startsWith(withSlash(root), ignoreCase = true)

    /** Speicherwurzel, unter der [path] liegt (die längste passende), sonst null. */
    fun rootOf(path: String, roots: Collection<String>): String? =
        roots.mapNotNull { normalize(it) }.filter { isWithin(path, it) }.maxByOrNull { it.length }

    /** Relativer Pfad von [path] unterhalb von [root] („“ für die Wurzel selbst), sonst null. */
    fun relativeTo(path: String, root: String): String? = when {
        path.equals(root, ignoreCase = true) -> ""
        path.startsWith(withSlash(root), ignoreCase = true) -> path.substring(withSlash(root).length)
        else -> null
    }

    /** `Android/data`, `Android/obb` oder darunter (bezogen auf eine der [roots] oder nach dem AOSP-Muster)? */
    fun isRestricted(path: String, roots: Collection<String>): Boolean {
        val normalized = normalize(path) ?: return false
        if (RESTRICTED_PATTERN.matches(normalized)) return true
        val root = rootOf(normalized, roots) ?: return false
        val segments = relativeTo(normalized, root).orEmpty().split('/').filter { it.isNotEmpty() }
        return segments.size >= 2 &&
            segments[0].lowercase(Locale.ROOT) == "android" &&
            segments[1].lowercase(Locale.ROOT) in RESTRICTED_UNDER_ANDROID
    }

    /** Darf [path] als Ordner der Sicherung gewählt werden? */
    fun check(path: String, roots: Collection<String>): PathCheck {
        val normalized = normalize(path) ?: return PathCheck.OUTSIDE
        val root = rootOf(normalized, roots) ?: return PathCheck.OUTSIDE
        if (normalized.equals(root, ignoreCase = true)) return PathCheck.STORAGE_ROOT
        if (isRestricted(normalized, roots)) return PathCheck.RESTRICTED
        return PathCheck.OK
    }

    /** Übergeordneter Ordner innerhalb des Speichers; null an der Wurzel (oder außerhalb). */
    fun parentWithin(path: String, root: String): String? {
        if (path.equals(root, ignoreCase = true) || !isWithin(path, root)) return null
        val parent = path.substringBeforeLast('/')
        return if (parent.length < root.length) root else parent
    }

    /** Ordnernamen von der Wurzel bis [path] (ohne die Wurzel), für die Brotkrumen des Wählers. */
    fun crumbs(path: String, root: String): List<String> =
        relativeTo(path, root).orEmpty().split('/').filter { it.isNotEmpty() }

    /** Kind-Pfad (Name ohne Trenner). */
    fun child(parent: String, name: String): String = if (parent == "/") "/$name" else "$parent/$name"

    /** Versteckt (Punkt am Anfang): der Wähler blendet solche Ordner aus, gesichert werden sie innerhalb eines Ordners mit. */
    fun isHiddenName(name: String): Boolean = name.startsWith(".")

    /**
     * Zwischenstände des MediaStore (`.pending-…` = wird gerade geschrieben, `.trashed-…` = im System-Papierkorb):
     * keine fertigen Dateien des Nutzers, der Scan per Dateipfad überspringt sie.
     */
    fun isTransientName(name: String): Boolean =
        name.startsWith(".pending-", ignoreCase = true) || name.startsWith(".trashed-", ignoreCase = true)

    private fun withSlash(root: String): String = if (root.endsWith("/")) root else "$root/"
}
