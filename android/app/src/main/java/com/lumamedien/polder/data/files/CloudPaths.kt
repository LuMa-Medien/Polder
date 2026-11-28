package com.lumamedien.polder.data.files

import com.lumamedien.polder.util.FileNames

/** Zielort einer Datei in der Cloud: Ordnerpfad (für `POST /files/folders/ensure`) und Dateiname. */
data class RemoteTarget(val dirPath: String, val fileName: String)

/**
 * Pfadbildung für die Ordnersicherung (rein, unit-getestet): `Geräte/<Gerätename>/<Ordnername>/<relativer Pfad>`.
 * Namen werden so bereinigt, dass der Server sie annimmt (verboten sind leer, `.`, `..`, `/`, `\`, Steuerzeichen und
 * mehr als 255 Byte UTF-8); zusätzlich ersetzt die App die in Windows unzulässigen Zeichen `: * ? " < > |`, damit die
 * Dateien auch auf Rechnern mit dem Sync-Client ankommen.
 */
object CloudPaths {
    const val DEVICES_ROOT = "Geräte"

    /** Etwas unter dem Serverlimit von 255 Byte, damit Zusätze (z. B. „ (2)“ bei Namenskonflikten) noch passen. */
    const val MAX_NAME_BYTES = 240

    private val FORBIDDEN = charArrayOf('/', '\\', ':', '*', '?', '"', '<', '>', '|')

    /** Einen einzelnen Namen (Datei oder Ordner) bereinigen. Nie leer, nie `.`/`..`. */
    fun sanitizeName(name: String?, fallback: String = "_"): String {
        val raw = name.orEmpty().trim()
        var s = buildString(raw.length) {
            for (ch in raw) {
                when {
                    ch.code < 0x20 || ch.code == 0x7f || ch in FORBIDDEN -> append('_')
                    FileNames.isDeceptive(ch) -> Unit
                    else -> append(ch)
                }
            }
        }.trim()
        if (s.isEmpty() || s.all { it == '.' }) s = fallback
        return FileNames.limitBytes(s, MAX_NAME_BYTES)
    }

    /** Zerlegt einen relativen Pfad („a/b/c.txt“) in Ordnerteile und Dateinamen. */
    fun splitRelative(relativePath: String): Pair<List<String>, String> {
        val parts = relativePath.split('/').filter { it.isNotEmpty() }
        if (parts.isEmpty()) return emptyList<String>() to ""
        return parts.dropLast(1) to parts.last()
    }

    /** Wurzel eines gesicherten Ordners: `Geräte/<Gerätename>/<Ordnername>` (jeder Teil bereinigt). */
    fun folderRoot(deviceName: String, folderName: String): String =
        listOf(DEVICES_ROOT, sanitizeName(deviceName, "Android"), sanitizeName(folderName, "Ordner")).joinToString("/")

    /** Zielordner und Dateiname einer lokalen Datei im gesicherten Ordner. */
    fun targetFor(deviceName: String, folderName: String, relativePath: String): RemoteTarget {
        val (dirs, name) = splitRelative(relativePath)
        val dirPath = (listOf(folderRoot(deviceName, folderName)) + dirs.map { sanitizeName(it) }).joinToString("/")
        return RemoteTarget(dirPath, sanitizeName(name, "Datei"))
    }

    /** Ordnername eindeutig machen („Download“, „Download (2)“ …) – gleiche Namen würden sich in der Cloud vermischen. */
    fun uniqueName(base: String, existing: List<String>): String {
        val used = existing.map { it.lowercase() }.toSet()
        if (base.lowercase() !in used) return base
        var n = 2
        while ("$base ($n)".lowercase() in used) n++
        return "$base ($n)"
    }
}
