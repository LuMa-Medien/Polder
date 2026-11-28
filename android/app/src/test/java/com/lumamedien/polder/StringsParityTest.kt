package com.lumamedien.polder

import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import org.w3c.dom.Element
import org.w3c.dom.Node
import java.io.File
import javax.xml.parsers.DocumentBuilderFactory

/**
 * Alle Texte gibt es in beiden Sprachen (values = Englisch, values-de = Deutsch): gleiche Schlüssel, gleiche Art
 * (string/plurals) und gleiche Platzhalter – Lint „MissingTranslation“ zusätzlich als Unit-Test.
 */
class StringsParityTest {
    private val res: File = listOf("src/main/res", "app/src/main/res").map { File(it) }.first { it.isDirectory }

    private class Entry(val kind: String, val placeholders: Set<String>)

    private val placeholder = Regex("%(?:\\d+\\$)?[-#+ 0,(]*\\d*(?:\\.\\d+)?[sdfxXc]|%%")

    private fun load(dir: String): Map<String, Entry> {
        val out = HashMap<String, Entry>()
        File(res, dir).listFiles { f -> f.name.startsWith("strings") && f.name.endsWith(".xml") }!!.forEach { file ->
            val doc = DocumentBuilderFactory.newInstance().newDocumentBuilder().parse(file)
            val nodes = doc.documentElement.childNodes
            for (i in 0 until nodes.length) {
                val n = nodes.item(i)
                if (n.nodeType != Node.ELEMENT_NODE) continue
                val e = n as Element
                val name = e.getAttribute("name")
                val text = if (e.tagName == "plurals") {
                    val items = e.getElementsByTagName("item")
                    (0 until items.length).joinToString(" ") { items.item(it).textContent }
                } else {
                    e.textContent
                }
                // Positionsnummer weglassen: Wortstellung darf sich zwischen den Sprachen ändern
                val types = placeholder.findAll(text).map { it.value.replace(Regex("\\d+\\$"), "") }.toSet()
                assertTrue("Doppelter Schlüssel $name in $dir", out.put(name, Entry(e.tagName, types)) == null)
            }
        }
        return out
    }

    @Test
    fun bothLanguagesHaveTheSameKeys() {
        val en = load("values")
        val de = load("values-de")
        assertEquals("Nur in values-de: " + (de.keys - en.keys), emptySet<String>(), de.keys - en.keys)
        assertEquals("Nur in values (Englisch): " + (en.keys - de.keys), emptySet<String>(), en.keys - de.keys)
        assertTrue(en.size > 500)
    }

    @Test
    fun kindAndPlaceholdersMatch() {
        val en = load("values")
        val de = load("values-de")
        for ((key, e) in en) {
            val d = de[key] ?: continue
            assertEquals("Art von $key", e.kind, d.kind)
            assertEquals("Platzhalter von $key", e.placeholders, d.placeholders)
        }
    }
}
