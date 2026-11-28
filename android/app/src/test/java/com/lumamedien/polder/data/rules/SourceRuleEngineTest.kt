package com.lumamedien.polder.data.rules

import com.lumamedien.polder.data.model.CategoryRef
import org.junit.Assert.assertEquals
import org.junit.Test

class SourceRuleEngineTest {

    private val engine = SourceRuleEngine(DefaultSourceRules.RULES)

    private fun device(path: String?, bucket: String? = null, owner: String? = null, name: String? = null, primary: Boolean = true) =
        SourceFacts(origin = "device", relativePath = path, bucketDisplayName = bucket, ownerPackageName = owner, originalFilename = name, isPrimary = primary)

    @Test
    fun cameraByPath() {
        assertEquals(CategoryRef("camera", "Kamera"), engine.categorize(listOf(device("DCIM/Camera/", "Camera"))))
    }

    @Test
    fun whatsappByOwnerBeatsPath() {
        // owner-Regel (100) hat höhere Priorität als die Kamera-Pfadregel (400)
        val cat = engine.categorize(listOf(device("DCIM/Camera/", "Camera", owner = "com.whatsapp")))
        assertEquals("whatsapp", cat.key)
    }

    @Test
    fun whatsappByAndroidMediaPathCaseInsensitive() {
        val cat = engine.categorize(listOf(device("Android/media/com.whatsapp/whatsapp/Media/WhatsApp Images/", "WhatsApp Images")))
        assertEquals("whatsapp", cat.key)
        assertEquals("WhatsApp", cat.label)
    }

    @Test
    fun screenshotsAnywhereInPath() {
        assertEquals("screenshots", engine.categorize(listOf(device("Pictures/Screenshots/"))).key)
        assertEquals("screenshots", engine.categorize(listOf(device("DCIM/Screenshots/"))).key)
    }

    @Test
    fun takeoutOriginWins() {
        val takeout = SourceFacts(origin = "google_takeout", takeoutDeviceFolder = "WhatsApp Images", isPrimary = false)
        val cat = engine.categorize(listOf(device("DCIM/Camera/"), takeout))
        // Regel priority 10 (origin) wird für ALLE Herkünfte vor den anderen Regeln geprüft
        assertEquals("google_import", cat.key)
    }

    @Test
    fun primarySourceCheckedFirstWithinRule() {
        val rules = listOf(SourceRule(1, "a", "A", "bucketDisplayName", "^X$"), SourceRule(1, "b", "B", "bucketDisplayName", "^Y$"))
        val e = SourceRuleEngine(rules)
        // Gleiche Regel-Reihenfolge, aber Herkunftsreihenfolge: primär zuerst
        val cat = e.categorize(listOf(device(null, "Y", primary = false), device(null, "X", primary = true)))
        assertEquals("a", cat.key)
    }

    @Test
    fun priorityOrderNotListOrder() {
        val rules = listOf(SourceRule(200, "late", "Spät", "relativePath", "DCIM"), SourceRule(5, "early", "Früh", "relativePath", "Camera"))
        assertEquals("early", SourceRuleEngine(rules).categorize(listOf(device("DCIM/Camera/"))).key)
    }

    @Test
    fun fallbackUsesPrimaryBucket() {
        val cat = engine.categorize(listOf(device("Pictures/Urlaub/", "Urlaub")))
        assertEquals(CategoryRef("other", "Urlaub"), cat)
    }

    @Test
    fun fallbackWithoutBucket() {
        assertEquals(CategoryRef("other", "Sonstige"), engine.categorize(listOf(device("Foo/", null))))
        assertEquals(CategoryRef("other", "Sonstige"), engine.categorize(emptyList()))
    }

    @Test
    fun snakeCaseFieldNamesAccepted() {
        val e = SourceRuleEngine(listOf(SourceRule(1, "tg", "Telegram", "owner_package_name", "^org\\.telegram\\.")))
        assertEquals("tg", e.categorize(listOf(device(null, owner = "org.telegram.messenger"))).key)
    }

    @Test
    fun invalidRegexAndUnknownFieldSkipped() {
        val e = SourceRuleEngine(
            listOf(
                SourceRule(1, "bad", "Bad", "relativePath", "(unclosed"),
                SourceRule(2, "unknown", "Unknown", "colour", ".*"),
                SourceRule(3, "ok", "OK", "relativePath", "^DCIM/"),
            ),
        )
        assertEquals("ok", e.categorize(listOf(device("DCIM/Camera/"))).key)
        assertEquals(listOf("bad", "unknown"), e.rejected.map { it.first.categoryKey })
    }

    @Test
    fun rejectedRulesAreReported() {
        val reported = ArrayList<String>()
        SourceRuleEngine(listOf(SourceRule(1, "bad", "Bad", "relativePath", "[a-"))) { rule, _ -> reported.add(rule.categoryKey) }
        assertEquals(listOf("bad"), reported)
    }

    @Test
    fun caseInsensitiveOnlyForAsciiLikePhpPreg() {
        // Server: preg_match mit Flag i ohne u → nur ASCII ohne Groß-/Kleinschreibung
        val e = SourceRuleEngine(
            listOf(
                SourceRule(1, "ascii", "A", "relativePath", "^whatsapp/"),
                SourceRule(2, "umlaut", "U", "relativePath", "^Ärger/"),
            ),
        )
        assertEquals("ascii", e.categorize(listOf(device("WhatsApp/"))).key)
        assertEquals("umlaut", e.categorize(listOf(device("Ärger/"))).key)
        assertEquals("other", e.categorize(listOf(device("ärger/"))).key)
    }

    @Test
    fun originalFilenameRule() {
        val e = SourceRuleEngine(listOf(SourceRule(1, "scr", "Screenshots", "originalFilename", "^Screenshot_")))
        assertEquals("scr", e.categorize(listOf(device("DCIM/", name = "screenshot_20240101.png"))).key)
    }
}
