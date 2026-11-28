package com.lumamedien.polder.provider

import java.util.Locale

/**
 * Dokument-IDs des DocumentsProvider (rein, ohne Android; unit-getestet).
 *
 * Kodierung (stabil, parsebar):
 * - "root"                      Wurzel "Polder"
 * - "dir:timeline"              Zeitleiste; "dir:timeline:2024" Jahr; "dir:timeline:2024:05" Monat
 * - "dir:albums"                Alben (Kategorien + Google-Alben)
 * - "dir:cat:<Schlüssel>:<Bezeichnung>"  Herkunfts-Kategorie. Die Bezeichnung gehört nur bei "other" zur ID (sie
 *                               trennt dort die Ordner); sonst ist sie leer, damit die ID stabil bleibt, wenn sich
 *                               die angezeigte Bezeichnung ändert
 * - "dir:album:<id>"            Google-Album
 * - "dir:people"                Personen; "dir:person:<id>" eine Person
 * - "dir:fav"                   Favoriten
 * - "media:<uuid>"              Medium (dieselbe ID in jedem Ordner, in dem es erscheint)
 *
 * Freitext-Segmente werden mit [esc] kodiert (":" und "%").
 */
sealed interface DocId {

    fun encode(): String

    /** Alle Ordner unterhalb der Wurzel. */
    sealed interface Dir : DocId

    data object Root : DocId {
        override fun encode(): String = ROOT_ID
    }

    data class Media(val mediaId: String) : DocId {
        override fun encode(): String = "media:" + esc(mediaId)
    }

    data object Timeline : Dir {
        override fun encode(): String = "dir:timeline"
    }

    data class Year(val year: Int) : Dir {
        override fun encode(): String = "dir:timeline:" + String.format(Locale.ROOT, "%04d", year)
    }

    data class Month(val year: Int, val month: Int) : Dir {
        override fun encode(): String =
            "dir:timeline:" + String.format(Locale.ROOT, "%04d", year) + ":" + String.format(Locale.ROOT, "%02d", month)

        /** Paket-Periode "YYYY-MM" wie in cloud_media.pack_period. */
        val period: String get() = String.format(Locale.ROOT, "%04d-%02d", year, month)
    }

    data object Albums : Dir {
        override fun encode(): String = "dir:albums"
    }

    /**
     * Herkunfts-Kategorie. [label] ist nur bei [OTHER_KEY] Teil der Identität; für alle anderen Schlüssel wird
     * es in [encode] und [parse] weggelassen (siehe [canonical]).
     */
    data class Category(val key: String, val label: String) : Dir {
        override fun encode(): String = "dir:cat:" + esc(key) + ":" + esc(if (key == OTHER_KEY) label else "")

        /** Gleiche Kategorie mit kanonischer (für die ID maßgeblicher) Bezeichnung. */
        fun canonical(): Category = if (key == OTHER_KEY || label.isEmpty()) this else Category(key, "")
    }

    data class Album(val id: String) : Dir {
        override fun encode(): String = "dir:album:" + esc(id)
    }

    data object People : Dir {
        override fun encode(): String = "dir:people"
    }

    data class Person(val id: String) : Dir {
        override fun encode(): String = "dir:person:" + esc(id)
    }

    data object Favorites : Dir {
        override fun encode(): String = "dir:fav"
    }

    /** Übergeordneter Ordner in der Baumstruktur (Medien: null – sie liegen in mehreren Ordnern). */
    fun parent(): DocId? = when (this) {
        Root -> null
        is Media -> null
        Timeline, Albums, People, Favorites -> Root
        is Year -> Timeline
        is Month -> Year(year)
        is Category, is Album -> Albums
        is Person -> People
    }

    /** Feste Anzeigenamen (ohne Datenbank); null bei Album/Person (Name steht in der Datenbank) und Medien. */
    fun staticName(locale: Locale = Locale.getDefault()): String? {
        val german = locale.language == "de"
        return when (this) {
            Root -> null
            is Media -> null
            Timeline -> if (german) "Zeitleiste" else "Timeline"
            is Year -> String.format(Locale.ROOT, "%04d", year)
            is Month -> String.format(Locale.ROOT, "%02d", month) + " " + monthName(month, locale)
            Albums -> if (german) "Alben" else "Albums"
            is Category -> label.ifBlank { key }
            is Album -> null
            People -> if (german) "Personen" else "People"
            is Person -> null
            Favorites -> if (german) "Favoriten" else "Favorites"
        }
    }

    companion object {
        const val ROOT_ID = "root"

        /** Kategorie-Schlüssel, dessen Bezeichnung die Ordner trennt (Sammelkategorie "Sonstige"). */
        const val OTHER_KEY = "other"

        /** Ordner direkt unter der Wurzel, in Anzeigereihenfolge. */
        val TOP_LEVEL: List<Dir> = listOf(Timeline, Albums, People, Favorites)

        /** Monatsname (1–12) in der Sprache (Deutsch oder Englisch), sonst die Zahl. */
        fun monthName(month: Int, locale: Locale = Locale.getDefault()): String {
            if (month !in 1..12) return month.toString()
            val l = if (locale.language == "de") Locale.GERMAN else Locale.ENGLISH
            return java.time.Month.of(month).getDisplayName(java.time.format.TextStyle.FULL_STANDALONE, l)
        }

        /** ":" und "%" in Freitext-Segmenten maskieren. */
        fun esc(s: String): String = s.replace("%", "%25").replace(":", "%3A")

        fun unesc(s: String): String = s.replace("%3A", ":").replace("%25", "%")

        /** Wandelt eine Dokument-ID zurück; null bei unbekannter/fehlerhafter ID. */
        fun parse(id: String?): DocId? {
            if (id.isNullOrEmpty()) return null
            if (id == ROOT_ID) return Root
            if (id.startsWith("media:")) {
                val mediaId = unesc(id.substring("media:".length))
                return if (mediaId.isEmpty()) null else Media(mediaId)
            }
            if (!id.startsWith("dir:")) return null
            val parts = id.substring("dir:".length).split(':')
            return when (parts[0]) {
                "timeline" -> when (parts.size) {
                    1 -> Timeline
                    2 -> year(parts[1])?.let { Year(it) }
                    3 -> {
                        val y = year(parts[1])
                        val m = parts[2].takeIf { it.length == 2 && it.all(::isDigit) }?.toIntOrNull()
                        if (y != null && m != null && m in 1..12) Month(y, m) else null
                    }
                    else -> null
                }
                "albums" -> if (parts.size == 1) Albums else null
                "cat" -> if (parts.size == 3 && parts[1].isNotEmpty()) Category(unesc(parts[1]), unesc(parts[2])).canonical() else null
                "album" -> if (parts.size == 2 && parts[1].isNotEmpty()) Album(unesc(parts[1])) else null
                "people" -> if (parts.size == 1) People else null
                "person" -> if (parts.size == 2 && parts[1].isNotEmpty()) Person(unesc(parts[1])) else null
                "fav" -> if (parts.size == 1) Favorites else null
                else -> null
            }
        }

        private fun isDigit(c: Char): Boolean = c in '0'..'9'

        /** Nur genau vier ASCII-Ziffern ("+123" o. ä. würden sonst als zweite Schreibweise derselben ID durchgehen). */
        private fun year(s: String): Int? =
            s.takeIf { it.length == 4 && it.all(::isDigit) }?.toIntOrNull()?.takeIf { it in 1..9999 }
    }
}
