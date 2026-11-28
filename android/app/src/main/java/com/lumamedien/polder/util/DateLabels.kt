package com.lumamedien.polder.util

import java.time.LocalDate
import java.time.format.TextStyle
import java.util.Locale

/**
 * Datumsbeschriftungen im Stil der Samsung-Galerie, nach Sprache (Deutsch: „Mi., 15. Okt.“, Englisch: „Wed, Oct 15“).
 * Rein und ohne Android-Abhängigkeit; die Sprache ist standardmäßig die der App ([Locale.getDefault]).
 * Nur Deutsch und Englisch sind übersetzt, jede andere Sprache fällt auf Englisch zurück.
 */
object DateLabels {
    private fun lang(locale: Locale): Locale = if (locale.language == "de") Locale.GERMAN else Locale.ENGLISH

    private fun isGerman(l: Locale) = l.language == "de"

    private fun month(date: LocalDate, style: TextStyle, l: Locale): String = date.month.getDisplayName(style, l)

    private fun weekday(date: LocalDate, style: TextStyle, l: Locale): String = date.dayOfWeek.getDisplayName(style, l)

    /** „15. Okt.“ / „Oct 15“ (Tag und kurzer Monat). */
    private fun dayMonthShort(date: LocalDate, l: Locale): String =
        if (isGerman(l)) "${date.dayOfMonth}. ${month(date, TextStyle.SHORT, l)}" else "${month(date, TextStyle.SHORT, l)} ${date.dayOfMonth}"

    /** „Heute“, „Gestern“, sonst „15. Okt.“ (mit Jahr, wenn nicht das aktuelle) – wie die Samsung Galerie (One UI 7). */
    fun dayHeader(
        date: LocalDate,
        today: LocalDate,
        todayText: String,
        yesterdayText: String,
        locale: Locale = Locale.getDefault(),
    ): String {
        if (date == today) return todayText
        if (date == today.minusDays(1)) return yesterdayText
        val l = lang(locale)
        val base = dayMonthShort(date, l)
        if (date.year == today.year) return base
        return if (isGerman(l)) "$base ${date.year}" else "$base, ${date.year}"
    }

    /** „Okt. 2026“ / „Oct 2026“ (Überschrift der Monatsansicht). */
    fun shortMonthYear(date: LocalDate, locale: Locale = Locale.getDefault()): String {
        val l = lang(locale)
        return "${month(date, TextStyle.SHORT, l)} ${date.year}"
    }

    /** „Oktober 2026“ / „October 2026“ */
    fun monthYear(date: LocalDate, locale: Locale = Locale.getDefault()): String {
        val l = lang(locale)
        return "${month(date, TextStyle.FULL_STANDALONE, l)} ${date.year}"
    }

    /** „2026“ */
    fun year(date: LocalDate): String = date.year.toString()

    /** „Mittwoch, 15. Oktober 2026“ / „Wednesday, October 15, 2026“ */
    fun fullDate(date: LocalDate, locale: Locale = Locale.getDefault()): String {
        val l = lang(locale)
        val weekday = weekday(date, TextStyle.FULL, l)
        return if (isGerman(l)) "$weekday, ${date.dayOfMonth}. ${month(date, TextStyle.FULL, l)} ${date.year}"
        else "$weekday, ${month(date, TextStyle.FULL, l)} ${date.dayOfMonth}, ${date.year}"
    }

    /** „15. Oktober 2026“ / „October 15, 2026“ (Kopfzeile der Einzelansicht wie in der Samsung Galerie). */
    fun dayMonthYear(date: LocalDate, locale: Locale = Locale.getDefault()): String {
        val l = lang(locale)
        return if (isGerman(l)) "${date.dayOfMonth}. ${month(date, TextStyle.FULL, l)} ${date.year}"
        else "${month(date, TextStyle.FULL, l)} ${date.dayOfMonth}, ${date.year}"
    }

    /** „Mi., 15. Okt. 2026“ / „Wed, Oct 15, 2026“ (immer mit Jahr; Bedienungshilfen der Kacheln). */
    fun shortDateWithYear(date: LocalDate, locale: Locale = Locale.getDefault()): String {
        val l = lang(locale)
        val weekday = weekday(date, TextStyle.SHORT, l)
        return if (isGerman(l)) "$weekday, ${dayMonthShort(date, l)} ${date.year}" else "$weekday, ${dayMonthShort(date, l)}, ${date.year}"
    }
}
