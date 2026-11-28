package com.lumamedien.polder.provider

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class DocIdTest {

    private val samples: List<DocId> = listOf(
        DocId.Root,
        DocId.Media("0b9d1c3e-6f1a-4e43-8d21-2a1f5a8f9c10"),
        DocId.Timeline,
        DocId.Year(2024),
        DocId.Month(2024, 5),
        DocId.Month(1999, 12),
        DocId.Albums,
        DocId.Category("camera", ""),
        DocId.Category("other", "Ordner: Urlaub 100%"),
        DocId.Album("a1b2"),
        DocId.People,
        DocId.Person("p-7"),
        DocId.Favorites,
    )

    @Test
    fun encodeParseRoundtrip() {
        for (id in samples) {
            assertEquals(id.encode(), id, DocId.parse(id.encode()))
        }
    }

    @Test
    fun encodedFormsAreStable() {
        assertEquals("root", DocId.Root.encode())
        assertEquals("media:abc", DocId.Media("abc").encode())
        assertEquals("dir:timeline", DocId.Timeline.encode())
        assertEquals("dir:timeline:2024", DocId.Year(2024).encode())
        assertEquals("dir:timeline:2024:05", DocId.Month(2024, 5).encode())
        assertEquals("dir:albums", DocId.Albums.encode())
        assertEquals("dir:album:x1", DocId.Album("x1").encode())
        assertEquals("dir:people", DocId.People.encode())
        assertEquals("dir:person:p1", DocId.Person("p1").encode())
        assertEquals("dir:fav", DocId.Favorites.encode())
    }

    @Test
    fun freeTextWithColonAndPercentSurvives() {
        val id = DocId.Category("other", "A:B%3A:C")
        val encoded = id.encode()
        assertEquals(3, encoded.removePrefix("dir:").split(':').size)
        assertEquals(id, DocId.parse(encoded))
    }

    @Test
    fun invalidIdsAreRejected() {
        val invalid = listOf(
            null, "", "foo", "media:", "dir:", "dir:timeline:20", "dir:timeline:2024:5", "dir:timeline:2024:13",
            "dir:timeline:2024:00", "dir:timeline:2024:05:01", "dir:timeline:abcd", "dir:albums:x", "dir:cat:key",
            "dir:cat::label", "dir:album:", "dir:person", "dir:fav:1", "dir:unknown", "root:1",
            // zweite Schreibweisen derselben ID gibt es nicht: nur ASCII-Ziffern
            "dir:timeline:+123", "dir:timeline:-123", "dir:timeline:2024:+1", "dir:timeline: 123", "dir:timeline:٢٠٢٤",
        )
        for (s in invalid) assertNull("ID \"$s\"", DocId.parse(s))
    }

    @Test
    fun parentChain() {
        assertNull(DocId.Root.parent())
        assertNull(DocId.Media("x").parent())
        assertEquals(DocId.Root, DocId.Timeline.parent())
        assertEquals(DocId.Timeline, DocId.Year(2024).parent())
        assertEquals(DocId.Year(2024), DocId.Month(2024, 5).parent())
        assertEquals(DocId.Albums, DocId.Category("k", "l").parent())
        assertEquals(DocId.Albums, DocId.Album("a").parent())
        assertEquals(DocId.People, DocId.Person("p").parent())
        assertEquals(DocId.Root, DocId.Favorites.parent())
    }

    @Test
    fun staticNames() {
        assertEquals("Zeitleiste", DocId.Timeline.staticName())
        assertEquals("2024", DocId.Year(2024).staticName())
        assertEquals("05 Mai", DocId.Month(2024, 5).staticName())
        assertEquals("03 März", DocId.Month(2024, 3).staticName())
        assertEquals("Alben", DocId.Albums.staticName())
        assertEquals("Personen", DocId.People.staticName())
        assertEquals("Favoriten", DocId.Favorites.staticName())
        assertEquals("Kamera", DocId.Category("camera", "Kamera").staticName())
        assertEquals("Sonstiges", DocId.Category("other", "Sonstiges").staticName())
        assertEquals("camera", DocId.Category("camera", "").staticName())
        assertNull(DocId.Album("a").staticName())
        assertNull(DocId.Person("p").staticName())
        assertNull(DocId.Media("m").staticName())
    }

    @Test
    fun monthPeriodMatchesPackFormat() {
        assertEquals("2024-05", DocId.Month(2024, 5).period)
        assertEquals("0999-11", DocId.Month(999, 11).period)
    }

    @Test
    fun monthNames() {
        assertEquals("Januar", DocId.monthName(1))
        assertEquals("Dezember", DocId.monthName(12))
        assertEquals("13", DocId.monthName(13))
    }

    @Test
    fun topLevelFoldersHaveNames() {
        assertEquals(4, DocId.TOP_LEVEL.size)
        assertTrue(DocId.TOP_LEVEL.all { it.staticName() != null && it.parent() == DocId.Root })
    }

    @Test
    fun categoryIdIsStableWhenTheLabelChanges() {
        // Die Bezeichnung gehört nur bei "other" zur ID; sonst bliebe ein gespeicherter Verweis nicht gültig, wenn
        // sich die angezeigte Bezeichnung ändert.
        val a = DocId.Category("camera", "Kamera").encode()
        val b = DocId.Category("camera", "Camera roll").encode()
        assertEquals("dir:cat:camera:", a)
        assertEquals(a, b)
        assertEquals("dir:cat:other:Urlaub", DocId.Category("other", "Urlaub").encode())
        assertNotEquals(DocId.Category("other", "Urlaub").encode(), DocId.Category("other", "Arbeit").encode())
    }

    @Test
    fun oldCategoryIdsWithLabelAreCanonicalized() {
        assertEquals(DocId.Category("camera", ""), DocId.parse("dir:cat:camera:Kamera"))
        assertEquals(DocId.Category("camera", "").parent(), DocId.Albums)
        assertEquals(DocId.Category("other", "Urlaub"), DocId.parse("dir:cat:other:Urlaub"))
        // "other" ohne Bezeichnung bleibt gültig
        assertEquals(DocId.Category("other", ""), DocId.parse("dir:cat:other:"))
    }

    @Test
    fun canonical() {
        assertEquals(DocId.Category("camera", ""), DocId.Category("camera", "Kamera").canonical())
        val other = DocId.Category("other", "X")
        assertEquals(other, other.canonical())
    }

    @Test
    fun englishNames() {
        val en = java.util.Locale.ENGLISH
        assertEquals("Timeline", DocId.Timeline.staticName(en))
        assertEquals("Albums", DocId.Albums.staticName(en))
        assertEquals("People", DocId.People.staticName(en))
        assertEquals("Favorites", DocId.Favorites.staticName(en))
        assertEquals("05 May", DocId.Month(2024, 5).staticName(en))
        assertEquals("January", DocId.monthName(1, en))
        assertEquals("13", DocId.monthName(13, en))
    }
}
