package com.lumamedien.polder.provider

import com.lumamedien.polder.data.db.ProviderQueries
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class ProviderQueriesTest {

    @Test
    fun monthFiltersPeriodAndVisibility() {
        val q = ProviderQueries.mediaIn(DocId.Month(2024, 5))!!
        assertTrue(q.sql.contains("c.hidden_in_timeline = 0 AND c.pack_period = ?"))
        assertEquals(listOf<Any?>("2024-05"), q.args)
        assertTrue(q.sql.endsWith("ORDER BY c.local_sort_millis DESC, c.id"))
    }

    @Test
    fun categoryOtherSplitsByLabel() {
        val q = ProviderQueries.mediaIn(DocId.Category("other", "Urlaub"))!!
        assertTrue(q.sql.contains("c.category_key <> 'other' OR c.category_label = ?"))
        assertEquals(listOf<Any?>("other", "Urlaub"), q.args)
    }

    @Test
    fun albumAndPersonExcludeTrashAndLinkHidden() {
        val a = ProviderQueries.mediaIn(DocId.Album("a1"))!!
        assertTrue(a.sql.contains("c.trashed_at IS NULL AND c.link_hidden = 0"))
        assertTrue(a.sql.contains("album_media"))
        assertEquals(listOf<Any?>("a1"), a.args)
        val p = ProviderQueries.mediaIn(DocId.Person("p1"))!!
        assertTrue(p.sql.contains("person_media"))
        assertEquals(listOf<Any?>("p1"), p.args)
    }

    @Test
    fun favorites() {
        val q = ProviderQueries.mediaIn(DocId.Favorites)!!
        assertTrue(q.sql.contains("c.is_favorite = 1 AND c.trashed_at IS NULL"))
        assertTrue(q.args.isEmpty())
    }

    @Test
    fun foldersWithoutDirectMediaHaveNoQuery() {
        assertNull(ProviderQueries.mediaIn(DocId.Timeline))
        assertNull(ProviderQueries.mediaIn(DocId.Year(2024)))
        assertNull(ProviderQueries.mediaIn(DocId.Albums))
        assertNull(ProviderQueries.mediaIn(DocId.People))
        assertNull(ProviderQueries.contains(DocId.Timeline, "x"))
    }

    @Test
    fun limitAndOffset() {
        val q = ProviderQueries.mediaIn(DocId.Favorites, 50, 100)!!
        assertTrue(q.sql.endsWith(" LIMIT 50 OFFSET 100"))
        val first = ProviderQueries.mediaIn(DocId.Favorites, 50, 0)!!
        assertTrue(first.sql.endsWith(" LIMIT 50"))
        val all = ProviderQueries.mediaIn(DocId.Favorites)!!
        assertTrue(all.sql.endsWith("ORDER BY c.local_sort_millis DESC, c.id"))
    }

    @Test
    fun placeholdersMatchArguments() {
        val queries = listOf(
            ProviderQueries.mediaIn(DocId.Month(2020, 1)), ProviderQueries.mediaIn(DocId.Category("k", "l")),
            ProviderQueries.mediaIn(DocId.Album("a")), ProviderQueries.mediaIn(DocId.Person("p")),
            ProviderQueries.mediaIn(DocId.Favorites), ProviderQueries.mediaById("m"), ProviderQueries.recent(10),
            ProviderQueries.search("abc", 10), ProviderQueries.changedSince(5, 10, 0), ProviderQueries.removedSince(5),
            ProviderQueries.maxGeneration(), ProviderQueries.contains(DocId.Album("a"), "m"),
            ProviderQueries.contains(DocId.Month(2020, 1), "m"), ProviderQueries.inAnyPerson("m"),
            ProviderQueries.years(), ProviderQueries.months(2020), ProviderQueries.categories(), ProviderQueries.favoriteCount(),
            ProviderQueries.favoriteCount(timelineVisibleOnly = true), ProviderQueries.visibleById("m"),
            ProviderQueries.inYear(2020, "m"), ProviderQueries.inAnyAlbumFolder("m"), ProviderQueries.categoryLabel("camera"),
            ProviderQueries.mediaIn(DocId.Favorites, 10, 0, timelineVisibleOnly = true),
            ProviderQueries.mediaIn(DocId.Category("other", "x"), 10, 5, timelineVisibleOnly = true),
            ProviderQueries.mediaIn(DocId.Album("a"), 10, 0, true, ProviderQueries.mimeFilter(listOf("image/png", "video/*"))),
            ProviderQueries.userAlbums(), ProviderQueries.userAlbums(listOf("image/jpeg", "image/png")),
            ProviderQueries.categories(ProviderQueries.mimeFilter(listOf("image/gif"))),
        )
        for (q in queries) {
            assertNotNull(q)
            assertEquals(q!!.sql, q.sql.count { it == '?' }, q.args.size)
        }
    }

    @Test
    fun searchEscapesWildcards() {
        val q = ProviderQueries.search("100%_a\\b", 20)
        assertEquals(listOf<Any?>("%100\\%\\_a\\\\b%"), q.args)
        assertTrue(q.sql.contains("ESCAPE '\\'"))
    }

    @Test
    fun escapeLike() {
        assertEquals("abc", ProviderQueries.escapeLike("abc"))
        assertEquals("a\\%b\\_c\\\\", ProviderQueries.escapeLike("a%b_c\\"))
    }

    @Test
    fun monthsQueryUsesPaddedYear() {
        assertEquals(listOf<Any?>("0999"), ProviderQueries.months(999).args)
    }

    @Test
    fun containsAppendsIdArgument() {
        val q = ProviderQueries.contains(DocId.Month(2024, 5), "m1")!!
        assertEquals(listOf<Any?>("2024-05", "m1"), q.args)
        assertTrue(q.sql.startsWith("SELECT COUNT(*)"))
    }

    @Test
    fun pickerAlbumsOnlyContainWhatTheMainQueryContains() {
        // Favoriten/Alben der App enthalten Archiviertes; der Bildauswahl-Provider darf es nicht zeigen
        val plain = ProviderQueries.mediaIn(DocId.Favorites)!!
        assertTrue(!plain.sql.contains("hidden_in_timeline"))
        val picker = ProviderQueries.mediaIn(DocId.Favorites, 10, 0, timelineVisibleOnly = true)!!
        assertTrue(picker.sql.contains("c.hidden_in_timeline = 0 AND (c.is_favorite = 1"))
        assertTrue(picker.sql.endsWith(" LIMIT 10"))
        assertTrue(ProviderQueries.favoriteCount(true).sql.contains("AND c.hidden_in_timeline = 0"))
        assertTrue(!ProviderQueries.favoriteCount().sql.contains("hidden_in_timeline"))
        // Reihenfolge der Argumente bleibt, auch mit vorangestellter Sichtbarkeit
        val cat = ProviderQueries.mediaIn(DocId.Category("other", "x"), 0, 0, timelineVisibleOnly = true)!!
        assertEquals(listOf<Any?>("other", "x"), cat.args)
        assertNull(ProviderQueries.mediaIn(DocId.Albums, 10, 0, timelineVisibleOnly = true))
    }

    @Test
    fun removedSinceReportsEverythingTheMainQueryNoLongerReturns() {
        val removed = ProviderQueries.removedSince(5)
        // gleiche Menge wie „nicht mehr in changedSince“: ausgeblendet = Papierkorb, Archiv oder verknüpft-ausgeblendet
        assertTrue(removed.sql.contains("c.hidden_in_timeline = 1"))
        assertTrue(removed.sql.contains("c.trashed_at IS NOT NULL"))
        assertTrue(removed.sql.contains("c.link_hidden = 1"))
        assertEquals(listOf<Any?>(5L), removed.args)
        assertTrue(ProviderQueries.changedSince(5, 10, 0).sql.contains("c.hidden_in_timeline = 0"))
    }

    @Test
    fun visibilityQueriesFollowTheListing() {
        assertTrue(ProviderQueries.visibleById("m").sql.contains("c.hidden_in_timeline = 0"))
        val year = ProviderQueries.inYear(999, "m")
        assertEquals(listOf<Any?>("m", "0999"), year.args)
        assertTrue(year.sql.contains("c.hidden_in_timeline = 0"))
        val albums = ProviderQueries.inAnyAlbumFolder("m")
        assertTrue(albums.sql.contains("album_media"))
        assertTrue(albums.sql.contains("c.hidden_in_timeline = 0"))
        val label = ProviderQueries.categoryLabel("camera")
        assertEquals(listOf<Any?>("camera"), label.args)
        assertTrue(label.sql.endsWith("LIMIT 1"))
    }

    @Test
    fun mimeFilterFromPickerExtras() {
        assertNull(ProviderQueries.mimeFilter(null))
        assertNull(ProviderQueries.mimeFilter(emptyList()))
        assertNull(ProviderQueries.mimeFilter(listOf("image/*", "*/*"))) // alles erlaubt
        val images = ProviderQueries.mimeFilter(listOf("image/*"))!!
        assertEquals("c.media_type = 'image'", images.sql)
        assertTrue(images.args.isEmpty())
        val mixed = ProviderQueries.mimeFilter(listOf(" Image/PNG ", "video/*"), alias = "c2")!!
        assertEquals("LOWER(c2.mime_type) = ? OR c2.media_type = 'video'", mixed.sql)
        assertEquals(listOf<Any?>("image/png"), mixed.args)
        // unbekannter Haupttyp passt auf nichts
        assertEquals("0", ProviderQueries.mimeFilter(listOf("audio/*"))!!.sql)
    }

    @Test
    fun userAlbumsOnlyCountWhatTheMainQueryReturns() {
        val q = ProviderQueries.userAlbums()
        assertTrue(q.sql.contains("c.hidden_in_timeline = 0 AND c.trashed_at IS NULL AND c.link_hidden = 0"))
        assertTrue(q.sql.contains("c2.hidden_in_timeline = 0"))
        assertTrue(q.sql.contains("GROUP BY a.id"))
        assertTrue(q.args.isEmpty())
        // Filter-Argumente: zuerst die Unterabfrage (Ersatz-Cover), dann WHERE
        val filtered = ProviderQueries.userAlbums(listOf("image/jpeg"))
        assertEquals(listOf<Any?>("image/jpeg", "image/jpeg"), filtered.args)
        assertTrue(filtered.sql.contains("LOWER(c2.mime_type) = ?"))
        assertTrue(filtered.sql.contains("LOWER(c.mime_type) = ?"))
    }

    @Test
    fun mediaInAppendsExtraConditionAfterFolderArguments() {
        val q = ProviderQueries.mediaIn(DocId.Category("other", "x"), 1, 0, true, ProviderQueries.mimeFilter(listOf("image/png")))!!
        assertEquals(listOf<Any?>("other", "x", "image/png"), q.args)
        assertTrue(q.sql.contains(") AND (LOWER(c.mime_type) = ?)"))
        val cats = ProviderQueries.categories(ProviderQueries.mimeFilter(listOf("video/*")))
        assertTrue(cats.sql.contains("WHERE c.hidden_in_timeline = 0 AND (c.media_type = 'video') GROUP BY"))
        assertTrue(ProviderQueries.categories().sql.contains("WHERE c.hidden_in_timeline = 0 GROUP BY"))
    }

    @Test
    fun generationIncludesLocalReferenceChanges() {
        val g = ProviderQueries.GENERATION
        assertTrue(g.contains("c.local_ref_changed_at"))
        assertTrue(ProviderQueries.mediaById("m").sql.contains("$g AS generation_millis"))
        assertTrue(ProviderQueries.changedSince(5, 10, 0).sql.contains("$g > ?"))
        assertTrue(ProviderQueries.removedSince(5).sql.contains("$g > ?"))
        assertTrue(ProviderQueries.maxGeneration().sql.contains("MAX($g)"))
    }

    @Test
    fun mediaRowsCarryPickerColumns() {
        val q = ProviderQueries.mediaById("m")
        for (col in listOf("c.width AS width", "c.height AS height", "c.is_raw AS is_raw", "c.has_large AS has_large", "c.local_uri AS local_uri", "c.local_id AS local_id")) {
            assertTrue(col, q.sql.contains(col))
        }
    }
}
