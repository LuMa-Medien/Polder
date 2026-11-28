package com.lumamedien.polder.data.db

import com.lumamedien.polder.data.model.GalleryFilter
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class GalleryQueryBuilderTest {

    private fun placeholders(sql: String) = sql.count { it == '?' }

    private val all = listOf(
        GalleryFilter.Timeline, GalleryFilter.Favorites, GalleryFilter.Videos, GalleryFilter.Archive, GalleryFilter.Trash,
        GalleryFilter.Category("camera", "Kamera"), GalleryFilter.Category("other", "Urlaub"),
        GalleryFilter.Album("a1"), GalleryFilter.Person("p1"), GalleryFilter.Single("c:x"), GalleryFilter.Single("l:5"),
    )

    @Test
    fun argumentCountMatchesPlaceholders() {
        for (f in all) {
            for (q in listOf(GalleryQueryBuilder.list(f), GalleryQueryBuilder.count(f), GalleryQueryBuilder.keys(f), GalleryQueryBuilder.first(f))) {
                assertEquals("$f: ${q.sql}", placeholders(q.sql), q.args.size)
            }
            val p = GalleryQueryBuilder.position(f, 100L, "c:x")
            assertEquals(placeholders(p.sql), p.args.size)
        }
    }

    @Test
    fun timelineUnionsLocalOnlyAndHidesHidden() {
        val sql = GalleryQueryBuilder.list(GalleryFilter.Timeline).sql
        assertTrue(sql.contains("UNION ALL"))
        assertTrue(sql.contains("c.hidden_in_timeline = 0"))
        assertTrue(sql.contains("l.cloud_media_id IS NULL"))
        assertTrue(sql.endsWith("ORDER BY local_sort_millis DESC, sort_tie DESC"))
        // ORDER BY direkt am UNION ALL (Index-Merge), keine korrelierten Unterabfragen mehr
        assertFalse(sql.startsWith("SELECT * FROM ("))
        assertFalse(sql.contains("l2."))
        assertTrue(sql.contains("c.local_uri AS content_uri"))
    }

    @Test
    fun cloudOnlyQueriesDoNotObserveLocalMedia() {
        assertFalse(GalleryQueryBuilder.list(GalleryFilter.Album("a")).readsLocal)
        assertFalse(GalleryQueryBuilder.count(GalleryFilter.Trash).readsLocal)
        assertFalse(GalleryQueryBuilder.byKey("c:x").readsLocal)
        assertTrue(GalleryQueryBuilder.list(GalleryFilter.Timeline).readsLocal)
        assertTrue(GalleryQueryBuilder.byKey("l:1").readsLocal)
    }

    @Test
    fun positionUsesTypedTie() {
        assertEquals("x", GalleryQueryBuilder.position(GalleryFilter.Timeline, 1L, "c:x").args.last())
        assertEquals(5L, GalleryQueryBuilder.position(GalleryFilter.Timeline, 1L, "l:5").args.last())
    }

    @Test
    fun cloudOnlyContextsHaveNoLocalPart() {
        for (f in listOf(GalleryFilter.Trash, GalleryFilter.Archive, GalleryFilter.Album("a"), GalleryFilter.Person("p"))) {
            assertFalse(GalleryQueryBuilder.list(f).sql.contains("UNION ALL"))
        }
    }

    @Test
    fun otherCategoryFiltersByLabel() {
        val q = GalleryQueryBuilder.list(GalleryFilter.Category("other", "Urlaub"))
        assertEquals(listOf<Any?>("other", "Urlaub", "other", "Urlaub"), q.args)
        val cam = GalleryQueryBuilder.list(GalleryFilter.Category("camera", "Kamera"))
        assertEquals(listOf<Any?>("camera", "camera"), cam.args)
    }

    @Test
    fun byKey() {
        assertEquals(listOf<Any?>("abc"), GalleryQueryBuilder.byKey("c:abc").args)
        assertEquals(listOf<Any?>(42L), GalleryQueryBuilder.byKey("l:42").args)
    }
}
