package com.lumamedien.polder.util

import java.time.Instant
import java.time.LocalDate
import java.time.LocalDateTime
import java.time.OffsetDateTime
import java.time.ZoneId
import java.time.ZoneOffset
import java.time.format.DateTimeParseException
import java.time.temporal.ChronoUnit
import java.util.Locale

/** Aufnahmezeitpunkt: UTC-Millis + Offset der Ortszeit in Minuten (null = unbekannt). */
data class TakenAt(val utcMillis: Long, val offsetMin: Int?)

/**
 * Reine Zeit-/Datumslogik (ohne Android-Abhängigkeiten, unit-getestet).
 * Konventionen wie Server: Ortszeit = takenAt + Offset; ohne Offset Gerätezeitzone.
 */
object MediaTime {
    const val DAY_MILLIS: Long = 86_400_000L

    /** Größter gültiger Zeitzonen-Offset in Minuten (±14 h). */
    const val MAX_OFFSET_MIN: Int = 14 * 60

    /** Lokale Ortszeit als "Millis seit Epoche in Wanduhrzeit" (für Sortierung und Tagesgruppen). */
    fun localMillis(utcMillis: Long, offsetMin: Int?, zone: ZoneId = ZoneId.systemDefault()): Long {
        val offsetMillis = if (offsetMin != null) {
            offsetMin * 60_000L
        } else {
            zone.rules.getOffset(Instant.ofEpochMilli(utcMillis)).totalSeconds * 1000L
        }
        return utcMillis + offsetMillis
    }

    /** Kalendertag (Epoch-Day) einer lokalen Wanduhrzeit. */
    fun epochDay(localMillis: Long): Long = Math.floorDiv(localMillis, DAY_MILLIS)

    /** Paket-Periode YYYY-MM exakt wie der Server: Ortszeit mit Offset, ohne Offset UTC. */
    fun period(utcMillis: Long, offsetMin: Int?): String {
        val local = utcMillis + (offsetMin ?: 0) * 60_000L
        val d = LocalDate.ofEpochDay(epochDay(local))
        return String.format(Locale.ROOT, "%04d-%02d", d.year, d.monthValue)
    }

    /** ISO 8601 → UTC-Millis; akzeptiert "Z", Offsets und Sekundenbruchteile. */
    fun parseIso(value: String?): Long? {
        if (value.isNullOrBlank()) return null
        return try {
            Instant.parse(value).toEpochMilli()
        } catch (_: DateTimeParseException) {
            try {
                OffsetDateTime.parse(value).toInstant().toEpochMilli()
            } catch (_: DateTimeParseException) {
                try {
                    // Ohne Zone → als UTC deuten
                    LocalDateTime.parse(value).toInstant(ZoneOffset.UTC).toEpochMilli()
                } catch (_: DateTimeParseException) {
                    null
                }
            }
        }
    }

    /** UTC-Millis → "2024-05-01T08:00:00Z" (sekundengenau, wie API). */
    fun formatIso(utcMillis: Long): String =
        Instant.ofEpochMilli(utcMillis).truncatedTo(ChronoUnit.SECONDS).toString()

    private val EXIF_DATE = Regex("""^\s*(\d{4})[:\-](\d{2})[:\-](\d{2})[ T](\d{2}):(\d{2}):(\d{2})""")
    private val EXIF_OFFSET = Regex("""^\s*([+-])(\d{2}):?(\d{2})\s*$""")
    private val VIDEO_DATE = Regex("""^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})(?:\.(\d{1,3}))?""")

    /** EXIF-Offset "+02:00" → 120; "Z" → 0; ungültig → null. */
    fun parseExifOffset(value: String?): Int? {
        if (value.isNullOrBlank()) return null
        if (value.trim().equals("Z", ignoreCase = true)) return 0
        val m = EXIF_OFFSET.find(value) ?: return null
        val sign = if (m.groupValues[1] == "-") -1 else 1
        val h = m.groupValues[2].toInt()
        val min = m.groupValues[3].toInt()
        if (h > 18 || min > 59) return null
        val total = sign * (h * 60 + min)
        // Reale Zeitzonen liegen in ±14 h (Server-Vertrag: takenAtOffsetMin ∈ [-840, 840]); sonst unbekannt
        return total.takeIf { it in -MAX_OFFSET_MIN..MAX_OFFSET_MIN }
    }

    /**
     * EXIF DateTimeOriginal ("2024:05:01 10:00:00") + OffsetTimeOriginal → [TakenAt].
     * Ohne Offset wird in [zone] gedeutet und der Offset bleibt unbekannt (null).
     */
    fun parseExifDateTime(dateTime: String?, offset: String?, zone: ZoneId = ZoneId.systemDefault()): TakenAt? {
        if (dateTime.isNullOrBlank()) return null
        val m = EXIF_DATE.find(dateTime) ?: return null
        val (y, mo, d, h, mi, s) = m.destructured
        val year = y.toInt()
        if (year < 1900) return null
        val ldt = try {
            LocalDateTime.of(year, mo.toInt(), d.toInt(), h.toInt(), mi.toInt(), s.toInt())
        } catch (_: java.time.DateTimeException) {
            return null
        }
        val off = parseExifOffset(offset)
        return if (off != null) {
            TakenAt(ldt.toInstant(ZoneOffset.ofTotalSeconds(off * 60)).toEpochMilli(), off)
        } else {
            TakenAt(ldt.atZone(zone).toInstant().toEpochMilli(), null)
        }
    }

    /** MediaMetadataRetriever METADATA_KEY_DATE ("20240501T080000.000Z", UTC) → Millis; 1904/1970-Platzhalter → null. */
    fun parseVideoDate(value: String?): Long? {
        if (value.isNullOrBlank()) return null
        val m = VIDEO_DATE.find(value.trim()) ?: return null
        val g = m.groupValues
        val year = g[1].toInt()
        if (year < 1971) return null
        return try {
            val ldt = LocalDateTime.of(year, g[2].toInt(), g[3].toInt(), g[4].toInt(), g[5].toInt(), g[6].toInt())
            val ms = g[7].takeIf { it.isNotEmpty() }?.padEnd(3, '0')?.toLong() ?: 0L
            ldt.toInstant(ZoneOffset.UTC).toEpochMilli() + ms
        } catch (_: java.time.DateTimeException) {
            null
        }
    }

    private val ISO6709 = Regex("""^([+-]\d+(?:\.\d+)?)([+-]\d+(?:\.\d+)?)([+-]\d+(?:\.\d+)?)?""")

    /** ISO 6709 ("+48.1000+011.5000+520.000/") → (lat, lon, alt?) */
    fun parseIso6709(value: String?): Triple<Double, Double, Double?>? {
        if (value.isNullOrBlank()) return null
        val m = ISO6709.find(value.trim()) ?: return null
        val lat = m.groupValues[1].toDoubleOrNull() ?: return null
        val lon = m.groupValues[2].toDoubleOrNull() ?: return null
        if (lat < -90.0 || lat > 90.0 || lon < -180.0 || lon > 180.0) return null
        val alt = m.groupValues[3].takeIf { it.isNotEmpty() }?.toDoubleOrNull()
        return Triple(lat, lon, alt)
    }
}
