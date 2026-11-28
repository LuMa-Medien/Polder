package com.lumamedien.polder.util

import java.util.Locale

/**
 * Formatierung von Größen, Fortschritt und Geschwindigkeit („12,4 MB“ / „12.4 MB“, „4,1 von 12,4 MB“ / „4.1 of 12.4 MB“,
 * „3,2 MB/s“). Android-frei; Dezimaltrenner und „von“/„of“ folgen der Sprache (standardmäßig [Locale.getDefault]).
 */
object ByteFormat {
    private val UNITS = listOf("KB", "MB", "GB", "TB")

    /** Bytes → „512 B“, „12,3 MB“ (eine Nachkommastelle, Dezimaltrenner der Sprache). */
    fun size(bytes: Long, locale: Locale = Locale.getDefault()): String {
        val b = bytes.coerceAtLeast(0L)
        if (b < 1024) return "$b B"
        val unitIndex = unitIndexOf(b)
        return String.format(numberLocale(locale), "%.1f %s", b / divisorOf(unitIndex), UNITS[unitIndex])
    }

    /** Geladen von gesamt in der Einheit des Gesamtwerts: „4,1 von 12,4 MB“. Ohne bekannte Größe: nur [size]. */
    fun progress(done: Long, total: Long, locale: Locale = Locale.getDefault()): String {
        if (total <= 0L) return size(done, locale)
        val of = if (locale.language == "de") "von" else "of"
        val d = done.coerceIn(0L, total)
        if (total < 1024) return "$d $of $total B"
        val unitIndex = unitIndexOf(total)
        val divisor = divisorOf(unitIndex)
        return String.format(numberLocale(locale), "%.1f $of %.1f %s", d / divisor, total / divisor, UNITS[unitIndex])
    }

    /** Geschwindigkeit: „3,2 MB/s“. */
    fun speed(bytesPerSecond: Long, locale: Locale = Locale.getDefault()): String = size(bytesPerSecond, locale) + "/s"

    /** Zahlen im Format der Sprache; ohne Sprachbezug (z. B. nur Region) Englisch. */
    private fun numberLocale(locale: Locale): Locale = if (locale.language.isEmpty()) Locale.ENGLISH else locale

    /** Index in [UNITS] für Werte ab 1 KB. */
    private fun unitIndexOf(bytes: Long): Int {
        var value = bytes / 1024.0
        var i = 0
        while (value >= 1024 && i < UNITS.lastIndex) {
            value /= 1024
            i++
        }
        return i
    }

    private fun divisorOf(unitIndex: Int): Double = Math.pow(1024.0, (unitIndex + 1).toDouble())
}
