package com.lumamedien.polder.util

import java.util.Locale

/** Dateinamen und Endungen (rein, ohne Android; unit-getestet). */
object FileNames {
    private const val MAX_LENGTH = 120

    /** Obergrenze in UTF-8-Bytes (Dateisysteme erlauben 255 Bytes je Name; Platz für ".part" bleibt). */
    const val MAX_BYTES = 180

    /** Zeichen, die in Namen für das Dateisystem (Cache) nicht vorkommen sollen. */
    private val STRICT_FORBIDDEN = charArrayOf('/', '\\', ':', '*', '?', '"', '<', '>', '|')

    private val EXT_BY_MIME = mapOf(
        "image/jpeg" to "jpg",
        "image/jpg" to "jpg",
        "image/png" to "png",
        "image/gif" to "gif",
        "image/webp" to "webp",
        "image/heic" to "heic",
        "image/heif" to "heif",
        "image/avif" to "avif",
        "image/bmp" to "bmp",
        "image/tiff" to "tif",
        "image/x-adobe-dng" to "dng",
        "image/dng" to "dng",
        "video/mp4" to "mp4",
        "video/quicktime" to "mov",
        "video/3gpp" to "3gp",
        "video/x-matroska" to "mkv",
        "video/webm" to "webm",
        "video/x-msvideo" to "avi",
        "video/mpeg" to "mpg",
    )

    /** Endung (ohne Punkt, kleingeschrieben) oder "". */
    fun extension(name: String?): String {
        if (name.isNullOrEmpty()) return ""
        val dot = name.lastIndexOf('.')
        return if (dot <= 0 || dot == name.length - 1) "" else name.substring(dot + 1).lowercase(Locale.ROOT)
    }

    /** Übliche Endung für einen MIME-Typ oder null. */
    fun extensionForMime(mime: String?): String? {
        if (mime.isNullOrBlank()) return null
        return EXT_BY_MIME[mime.substringBefore(';').trim().lowercase(Locale.ROOT)]
    }

    /**
     * Zeichen, die in Namen nichts zu suchen haben und täuschen können: C1-Steuerzeichen, Zeilen-/Absatztrenner,
     * Bidi-Steuerzeichen (Endungen umdrehen: "foto\u202Egpj.exe"), Nullbreiten-Zeichen und BOM.
     * Das Zusammenfügen-Zeichen (U+200D, Emoji-Folgen) und U+200C bleiben erlaubt.
     */
    fun isDeceptive(ch: Char): Boolean {
        val c = ch.code
        return c in 0x80..0x9f || c == 0x061c || c == 0x200b || c == 0x200e || c == 0x200f ||
            c in 0x2028..0x202e || c in 0x2066..0x2069 || c == 0xfeff
    }

    /** Alle Zeichen "." (oder leer)? Dann ist es kein brauchbarer Dateiname ("." / ".." / "..."). */
    private fun onlyDots(s: String): Boolean = s.all { it == '.' }

    /**
     * Leichte Bereinigung für Anzeigenamen: Pfadtrenner und Steuerzeichen werden zu "_", täuschende Unicode-Zeichen
     * entfallen, Leerraum am Rand wird entfernt, die Länge ist auf [MAX_BYTES] UTF-8-Bytes begrenzt (Endung bleibt).
     * Leer oder nur Punkte → null.
     */
    fun display(name: String?): String? {
        if (name == null) return null
        val cleaned = buildString(name.length) {
            for (ch in name) {
                when {
                    isDeceptive(ch) -> Unit
                    ch == '/' || ch == '\\' || ch.code < 0x20 || ch.code == 0x7f -> append('_')
                    else -> append(ch)
                }
            }
        }.trim()
        if (cleaned.isEmpty() || onlyDots(cleaned)) return null
        return limitBytes(cleaned, MAX_BYTES)
    }

    /**
     * Kürzt [name] auf höchstens [maxBytes] UTF-8-Bytes, ohne ein Zeichen (auch Ersatzpaare) zu zerreißen.
     * Eine kurze Endung (bis 10 Zeichen) bleibt erhalten.
     */
    fun limitBytes(name: String, maxBytes: Int): String {
        if (utf8Length(name) <= maxBytes) return name
        val ext = extension(name)
        val keepExt = if (ext.isNotEmpty() && ext.length <= 10) ".$ext" else ""
        val base = name.substring(0, name.length - keepExt.length)
        val budget = (maxBytes - utf8Length(keepExt)).coerceAtLeast(0)
        val out = StringBuilder()
        var used = 0
        var i = 0
        while (i < base.length) {
            val cp = base.codePointAt(i)
            val n = utf8Length(cp)
            if (used + n > budget) break
            out.appendCodePoint(cp)
            used += n
            i += Character.charCount(cp)
        }
        return out.toString().trimEnd() + keepExt
    }

    private fun utf8Length(s: String): Int {
        var n = 0
        var i = 0
        while (i < s.length) {
            val cp = s.codePointAt(i)
            n += utf8Length(cp)
            i += Character.charCount(cp)
        }
        return n
    }

    private fun utf8Length(cp: Int): Int = when {
        cp < 0x80 -> 1
        cp < 0x800 -> 2
        cp < 0x10000 -> 3
        else -> 4
    }

    /**
     * Strenge Bereinigung für Dateien im Cache: keine Pfadtrenner/Sonderzeichen des Dateisystems,
     * kein "." / "..", begrenzte Länge ([MAX_LENGTH] Zeichen und [MAX_BYTES] Bytes; Endung bleibt erhalten). Nie leer.
     */
    fun safe(name: String?, fallback: String = "datei"): String {
        var s = buildString(name?.length ?: 0) {
            for (ch in name.orEmpty()) {
                when {
                    isDeceptive(ch) -> Unit
                    ch.code < 0x20 || ch.code == 0x7f || ch in STRICT_FORBIDDEN -> append('_')
                    else -> append(ch)
                }
            }
        }.trim()
        if (s.isEmpty() || onlyDots(s)) s = fallback
        if (s.length > MAX_LENGTH) {
            val ext = extension(s)
            val keepExt = if (ext.isNotEmpty() && ext.length <= 10) ".$ext" else ""
            s = s.substring(0, MAX_LENGTH - keepExt.length) + keepExt
        }
        return limitBytes(s, MAX_BYTES)
    }

    /**
     * ID (z. B. Medien-ID vom Server) als einzelner Pfadbestandteil: wie [safe], zusätzlich ohne führende Punkte
     * ("..x" würde als erste Zeichen eines Unterordners aus dem Zielordner herausführen). UUIDs bleiben unverändert.
     */
    fun safeId(id: String?): String = safe(id, "medium").replaceFirst(LEADING_DOTS, "_")

    private val LEADING_DOTS = Regex("^\\.+")

    /**
     * Dateiname eines Cloud-Mediums: Originalname (bereinigt), sonst die ID; fehlt die Endung,
     * wird sie aus [fileExt] bzw. dem MIME-Typ ergänzt.
     */
    fun forMedia(originalFilename: String?, mediaId: String, fileExt: String?, mimeType: String?): String {
        val base = display(originalFilename) ?: mediaId
        if (extension(base).isNotEmpty()) return base
        val ext = fileExt?.trim()?.trimStart('.')?.lowercase(Locale.ROOT)?.takeIf { it.isNotEmpty() }
            ?: extensionForMime(mimeType)
        return if (ext == null) base else "$base.$ext"
    }

    private val MIME_BY_EXT: Map<String, String> = buildMap {
        for ((mime, ext) in EXT_BY_MIME) putIfAbsent(ext, mime)
        put("jpeg", "image/jpeg")
        put("tiff", "image/tiff")
        put("mpeg", "video/mpeg")
        put("m4v", "video/mp4")
    }

    /** Üblicher MIME-Typ für eine Endung (ohne Punkt) oder null. */
    fun mimeForExtension(ext: String?): String? {
        val e = ext?.trim()?.trimStart('.')?.lowercase(Locale.ROOT) ?: return null
        return MIME_BY_EXT[e]
    }

    /**
     * Konkreter MIME-Typ eines Mediums: der gespeicherte, wenn er brauchbar ist (Haupt-/Untertyp, kein octet-stream),
     * sonst aus der Dateiendung, sonst „image/Stern“ bzw. „video/Stern“ aus der Medienart ([isVideo]).
     * (Kein Schrägstrich-Stern im Kommentar: Kotlin verschachtelt Blockkommentare.)
     */
    fun resolveMime(mime: String?, fileName: String?, fileExt: String?, isVideo: Boolean): String {
        val m = mime?.substringBefore(';')?.trim()?.lowercase(Locale.ROOT).orEmpty()
        val slash = m.indexOf('/')
        if (slash in 1 until m.length - 1 && m != "application/octet-stream" && ' ' !in m && '\n' !in m) return m
        mimeForExtension(fileExt)?.let { return it }
        mimeForExtension(extension(fileName))?.let { return it }
        return if (isVideo) "video/*" else "image/*"
    }

    /**
     * Macht gleiche Namen (ohne Beachtung der Groß-/Kleinschreibung) eindeutig: Kollisionen bekommen vor der
     * Endung einen kurzen Anhang aus der ID, z. B. "IMG_1 (a3f2).jpg". Namen ohne Kollision bleiben unverändert;
     * die Reihenfolge bleibt erhalten. [names] und [ids] sind gleich lang.
     */
    fun disambiguate(names: List<String>, ids: List<String>): List<String> {
        require(names.size == ids.size) { "names/ids" }
        val counts = HashMap<String, Int>()
        for (n in names) counts.merge(n.lowercase(Locale.ROOT), 1, Int::plus)
        val used = HashSet<String>()
        for (n in names) if ((counts[n.lowercase(Locale.ROOT)] ?: 0) == 1) used.add(n.lowercase(Locale.ROOT))
        val out = ArrayList<String>(names.size)
        for (i in names.indices) {
            val name = names[i]
            if ((counts[name.lowercase(Locale.ROOT)] ?: 0) == 1) {
                out.add(name)
                continue
            }
            val ext = extension(name)
            val dotExt = if (ext.isNotEmpty()) name.substring(name.length - ext.length - 1) else ""
            val base = name.substring(0, name.length - dotExt.length)
            val cleanId = ids[i].filter { it.isLetterOrDigit() }
            var len = 4
            var candidate: String
            do {
                val suffix = cleanId.take(len).ifEmpty { i.toString() }
                candidate = limitBytes("$base ($suffix)$dotExt", MAX_BYTES)
                len++
            } while (candidate.lowercase(Locale.ROOT) in used && len <= cleanId.length + 1)
            if (candidate.lowercase(Locale.ROOT) in used) {
                var n = 2
                var c2: String
                do {
                    c2 = limitBytes("$base ($cleanId-$n)$dotExt", MAX_BYTES)
                    n++
                } while (c2.lowercase(Locale.ROOT) in used)
                candidate = c2
            }
            used.add(candidate.lowercase(Locale.ROOT))
            out.add(candidate)
        }
        return out
    }
}
