package com.lumamedien.polder.data.share

import java.util.Locale

/** MIME-Zuordnung für Teilen-Intents (rein, ohne Android; unit-getestet). */
object ShareMime {

    private const val OCTET = "application/octet-stream"

    /**
     * Normalisiert einen MIME-Typ: kleingeschrieben, ohne Parameter. Unbrauchbare Angaben
     * (leer, ohne Schrägstrich, octet-stream) werden aus der Medienart abgeleitet (image oder video mit Stern).
     */
    fun normalize(mime: String?, isVideo: Boolean): String {
        val m = mime?.substringBefore(';')?.trim()?.lowercase(Locale.ROOT).orEmpty()
        val valid = m.isNotEmpty() && m != OCTET && m.indexOf('/') in 1 until m.length - 1
        return if (valid) m else if (isVideo) "video/*" else "image/*"
    }

    /**
     * Gemeinsamer Typ für mehrere Dateien: identisch → dieser Typ; gleiche Hauptart → Hauptart mit Platzhalter
     * (image/ bzw. video/ plus Stern); sonst der Platzhalter für alle Typen ([ALL]). Leere Liste → [ALL].
     */
    fun common(types: List<String>): String {
        if (types.isEmpty()) return ALL
        val first = types.first()
        if (types.all { it == first }) return first
        val major = first.substringBefore('/')
        return if (types.all { it.substringBefore('/') == major }) "$major/*" else ALL
    }

    /** Wie [common], aber direkt aus (MIME, istVideo)-Paaren. */
    fun commonOf(items: List<Pair<String?, Boolean>>): String =
        common(items.map { normalize(it.first, it.second) })

    const val ALL = "*/*"
}
