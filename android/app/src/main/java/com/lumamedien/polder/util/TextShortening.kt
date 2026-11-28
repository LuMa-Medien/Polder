package com.lumamedien.polder.util

/**
 * Kürzt [text] in der Mitte auf höchstens [maxChars] Zeichen („IMG_2026…_0123.jpg“), damit Anfang und Endung
 * (z. B. Dateityp) sichtbar bleiben. Rein und unit-getestet.
 */
fun middleEllipsis(text: String, maxChars: Int): String {
    if (maxChars < 3 || text.length <= maxChars) return text
    val keep = maxChars - 1
    val tail = keep / 2
    val head = keep - tail
    return text.substring(0, head) + "…" + text.substring(text.length - tail)
}
