package com.lumamedien.polder.data.rules

import com.lumamedien.polder.data.model.CategoryRef
import com.lumamedien.polder.data.model.GalleryFilter
import java.util.regex.Pattern
import java.util.regex.PatternSyntaxException

/** Eine Regel wie von GET /source-rules geliefert. */
data class SourceRule(
    val priority: Int,
    val categoryKey: String,
    val label: String,
    val field: String,
    val pattern: String,
)

/** Rohdaten einer Herkunft (Cloud: media_sources; lokal: MediaStore mit origin = device). */
data class SourceFacts(
    val origin: String? = null,
    val ownerPackageName: String? = null,
    val relativePath: String? = null,
    val bucketDisplayName: String? = null,
    val takeoutDeviceFolder: String? = null,
    val originalFilename: String? = null,
    val isPrimary: Boolean = false,
)

/**
 * Leitet die Anzeige-Kategorie ab – exakt nach API.md:
 * Regeln nach priority aufsteigend; je Regel alle Herkünfte (primäre zuerst);
 * erste Übereinstimmung (Regex, case-insensitive, Teiltreffer wie preg_match) gewinnt.
 * Sonst „other“ mit bucketDisplayName der primären Herkunft bzw. „Sonstige“.
 */
class SourceRuleEngine(
    rules: List<SourceRule>,
    /** Meldung verworfener Regeln (unbekanntes Feld, ungültiges Muster) – z. B. ins Log. */
    onRejected: (rule: SourceRule, reason: String) -> Unit = { _, _ -> },
) {

    private class Compiled(val rule: SourceRule, val field: Field, val regex: Regex)

    private enum class Field { ORIGIN, OWNER_PACKAGE_NAME, RELATIVE_PATH, BUCKET_DISPLAY_NAME, TAKEOUT_DEVICE_FOLDER, ORIGINAL_FILENAME }

    /** Verworfene Regeln mit Grund (für Diagnose/Tests). */
    val rejected: List<Pair<SourceRule, String>>

    private val compiled: List<Compiled>

    init {
        val bad = ArrayList<Pair<SourceRule, String>>()
        compiled = rules
            .withIndex()
            .sortedWith(compareBy({ it.value.priority }, { it.index }))
            .mapNotNull { (_, rule) ->
                val field = fieldOf(rule.field)
                if (field == null) {
                    bad.add(rule to "unknown field \"${rule.field}\"")
                    return@mapNotNull null
                }
                val regex = compile(rule.pattern)
                if (regex == null) {
                    bad.add(rule to "invalid pattern")
                    return@mapNotNull null
                }
                Compiled(rule, field, regex)
            }
        rejected = bad
        bad.forEach { (rule, reason) -> onRejected(rule, reason) }
    }

    fun categorize(sources: List<SourceFacts>): CategoryRef {
        val ordered = orderSources(sources)
        for (c in compiled) {
            for (s in ordered) {
                val value = valueOf(s, c.field) ?: continue
                if (c.regex.containsMatchIn(value)) return CategoryRef(c.rule.categoryKey, c.rule.label)
            }
        }
        val primary = ordered.firstOrNull()
        val label = primary?.bucketDisplayName?.takeIf { it.isNotBlank() } ?: FALLBACK_LABEL
        return CategoryRef(GalleryFilter.OTHER_CATEGORY, label)
    }

    companion object {
        const val FALLBACK_LABEL = "Sonstige"

        /**
         * Muster wie der Server (PHP preg_match mit Flag `i`, ohne `u`): Groß-/Kleinschreibung nur für ASCII egal.
         * Bewusst `Pattern.CASE_INSENSITIVE` OHNE `UNICODE_CASE` – Kotlins `Regex(…, IGNORE_CASE)` würde
         * `UNICODE_CASE` hinzufügen (dann wäre z. B. „Ä“ = „ä“ anders als auf dem Server). null = ungültig.
         */
        fun compile(pattern: String): Regex? = try {
            Pattern.compile(pattern, Pattern.CASE_INSENSITIVE).toRegex()
        } catch (_: PatternSyntaxException) {
            null
        } catch (_: IllegalArgumentException) {
            null
        }

        /** Primäre Herkunft zuerst, sonst Reihenfolge beibehalten. */
        fun orderSources(sources: List<SourceFacts>): List<SourceFacts> =
            sources.filter { it.isPrimary } + sources.filter { !it.isPrimary }

        private fun fieldOf(name: String): Field? = when (name.replace("_", "").lowercase()) {
            "origin" -> Field.ORIGIN
            "ownerpackagename" -> Field.OWNER_PACKAGE_NAME
            "relativepath" -> Field.RELATIVE_PATH
            "bucketdisplayname" -> Field.BUCKET_DISPLAY_NAME
            "takeoutdevicefolder" -> Field.TAKEOUT_DEVICE_FOLDER
            "originalfilename" -> Field.ORIGINAL_FILENAME
            else -> null
        }

        private fun valueOf(s: SourceFacts, field: Field): String? = when (field) {
            Field.ORIGIN -> s.origin
            Field.OWNER_PACKAGE_NAME -> s.ownerPackageName
            Field.RELATIVE_PATH -> s.relativePath
            Field.BUCKET_DISPLAY_NAME -> s.bucketDisplayName
            Field.TAKEOUT_DEVICE_FOLDER -> s.takeoutDeviceFolder
            Field.ORIGINAL_FILENAME -> s.originalFilename
        }
    }
}
