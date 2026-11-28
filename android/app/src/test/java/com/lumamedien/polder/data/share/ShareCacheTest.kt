package com.lumamedien.polder.data.share

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.rules.TemporaryFolder
import java.io.File

class ShareCacheTest {

    @get:Rule
    val tmp = TemporaryFolder()

    private val hour = 60L * 60 * 1000

    private fun cache(now: Long = 100 * hour) = ShareCache(File(tmp.root, "share"), { now })

    private fun File.write(content: String, modified: Long): File {
        parentFile?.mkdirs()
        writeText(content)
        setLastModified(modified)
        return this
    }

    @Test
    fun fileLayoutIsMediaIdAndName() {
        val c = cache()
        val f = c.fileFor("abc-123", "IMG_1.jpg")
        assertEquals(File(File(c.root, "abc-123"), "IMG_1.jpg"), f)
    }

    @Test
    fun nameIsSanitized() {
        val c = cache()
        val f = c.fileFor("../evil", "../../x.jpg")
        assertEquals(c.root, f.parentFile?.parentFile)
        assertFalse(f.path.contains(".." + File.separator))
    }

    @Test
    fun existingRequiresMatchingSize() {
        val c = cache()
        val f = c.fileFor("m1", "a.jpg").write("12345", 0)
        assertNotNull(c.existing(f, 5))
        assertNotNull(c.existing(f, 0))
        assertNull(c.existing(f, 6))
        assertNull(c.existing(c.fileFor("m1", "missing.jpg"), 5))
    }

    @Test
    fun emptyFileIsNotReused() {
        val c = cache()
        val f = c.fileFor("m1", "a.jpg").write("", 0)
        assertNull(c.existing(f, 0))
    }

    @Test
    fun reuseRefreshesTimestamp() {
        val now = 100 * hour
        val c = cache(now)
        val f = c.fileFor("m1", "a.jpg").write("x", 1 * hour)
        c.existing(f, 1)
        assertEquals(now, f.lastModified())
    }

    @Test
    fun cleanupRemovesOldFilesAndEmptyDirs() {
        val now = 100 * hour
        val c = cache(now)
        val old = c.fileFor("old", "a.jpg").write("x", now - 25 * hour)
        val oldPart = c.partFor(c.fileFor("old2", "b.mp4")).write("x", now - 30 * hour)
        val fresh = c.fileFor("fresh", "c.jpg").write("x", now - 23 * hour)
        assertEquals(2, c.cleanup())
        assertFalse(old.exists())
        assertFalse(oldPart.exists())
        assertFalse(old.parentFile!!.exists())
        assertFalse(oldPart.parentFile!!.exists())
        assertTrue(fresh.exists())
        assertTrue(c.root.exists())
    }

    @Test
    fun cleanupWithoutRootIsHarmless() {
        assertEquals(0, ShareCache(File(tmp.root, "nichts")).cleanup())
    }

    @Test
    fun partFileNameHasSuffix() {
        val c = cache()
        val f = c.fileFor("m", "a.jpg")
        assertEquals("a.jpg" + ShareCache.PART_SUFFIX, c.partFor(f).name)
        assertEquals(f.parentFile, c.partFor(f).parentFile)
    }

    @Test
    fun maxAgeIsOneDay() {
        assertEquals(24 * hour, ShareCache.MAX_AGE_MILLIS)
    }

    @Test
    fun isCompleteDoesNotTouchTheFile() {
        val c = cache()
        val f = c.fileFor("m1", "a.jpg").write("12345", 7)
        assertTrue(c.isComplete(f, 5))
        assertTrue(c.isComplete(f, 0))
        assertFalse(c.isComplete(f, 6))
        assertFalse(c.isComplete(c.fileFor("m1", "nein.jpg"), 0))
        assertEquals(7L, f.lastModified())
    }

    @Test
    fun trimDeletesOldestFirst() {
        val now = 100 * hour
        val c = cache(now)
        val a = c.fileFor("a", "a.bin").write("x".repeat(100), now - 5 * hour)
        val b = c.fileFor("b", "b.bin").write("x".repeat(100), now - 3 * hour)
        val d = c.fileFor("c", "c.bin").write("x".repeat(100), now - 1 * hour)
        assertEquals(300L, c.totalBytes())
        assertEquals(1, c.trim(200))
        assertFalse(a.exists())
        assertFalse("leerer Medienordner wird mit entfernt", a.parentFile!!.exists())
        assertTrue(b.exists() && d.exists())
        assertEquals(2, c.trim(0))
        assertEquals(0L, c.totalBytes())
        assertEquals(0, c.trim(0))
    }

    @Test
    fun trimKeepsProtectedFilesEvenIfOldest() {
        val now = 100 * hour
        val c = cache(now)
        val old = c.fileFor("a", "a.bin").write("x".repeat(100), now - 20 * hour)
        val newer = c.fileFor("b", "b.bin").write("x".repeat(100), now - 1 * hour)
        assertEquals(1, c.trim(100, keep = setOf(old)))
        assertTrue(old.exists())
        assertFalse(newer.exists())
        // Geschützte Dateien dürfen das Limit überschreiten (sie werden gerade gebraucht)
        assertEquals(0, c.trim(0, keep = setOf(old)))
        assertTrue(old.exists())
    }

    @Test
    fun reusedFilesAreTrimmedLast() {
        // LRU: existing() erneuert den Zeitstempel, die lange nicht benutzte Datei fliegt zuerst
        val now = 100 * hour
        val c = cache(now)
        val a = c.fileFor("a", "a.bin").write("x".repeat(100), now - 20 * hour)
        val b = c.fileFor("b", "b.bin").write("x".repeat(100), now - 10 * hour)
        c.existing(a, 100) // a wurde gerade wieder geteilt
        c.trim(100)
        assertTrue(a.exists())
        assertFalse(b.exists())
    }

    @Test
    fun freshEmptyDirectoryIsKeptButStaleOneGoes() {
        val now = 100 * hour
        val c = cache(now)
        val fresh = File(c.root, "fresh").apply { mkdirs(); setLastModified(now - 10 * 60 * 1000) }
        val stale = File(c.root, "stale").apply { mkdirs(); setLastModified(now - 2 * hour) }
        c.cleanup()
        assertTrue("frisch angelegter Ordner gehört vielleicht zu einem startenden Download", fresh.exists())
        assertFalse(stale.exists())
    }

    @Test
    fun cleanupKeepsFreshFilesInsideOldFolder() {
        val now = 100 * hour
        val c = cache(now)
        val old = c.fileFor("m", "old.jpg").write("x", now - 30 * hour)
        val fresh = c.fileFor("m", "fresh.jpg").write("x", now - 1 * hour)
        assertEquals(1, c.cleanup())
        assertFalse(old.exists())
        assertTrue(fresh.exists() && fresh.parentFile!!.exists())
    }

    @Test
    fun longNamesStayWithinFilesystemLimits() {
        val c = cache()
        val f = c.fileFor("m", "\u6F22".repeat(200) + ".mp4")
        assertTrue(f.name.toByteArray(Charsets.UTF_8).size + ShareCache.PART_SUFFIX.length <= 255)
        assertTrue(f.name.endsWith(".mp4"))
        assertTrue(c.partFor(f).name.toByteArray(Charsets.UTF_8).size <= 255)
    }
}
