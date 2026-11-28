package com.lumamedien.polder.data.files

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class FolderBackupRulesTest {
    private val day = FolderBackupRules.DAY_MILLIS
    private val now = 1_800_000_000_000L

    @Test
    fun deferredExtensions() {
        for (ext in listOf("apk", "apks", "xapk", "zip", "rar", "7z", "tar", "gz", "tgz", "bz2", "xz", "zst", "iso", "exe", "msi", "dmg")) {
            assertTrue(ext, FolderBackupRules.isDeferredType("datei.$ext"))
        }
        assertTrue("Groß-/Kleinschreibung egal", FolderBackupRules.isDeferredType("SETUP.EXE"))
        assertTrue("Endung der letzten Stelle", FolderBackupRules.isDeferredType("backup.tar.gz"))
        for (name in listOf("rechnung.pdf", "notizen.txt", "tabelle.xlsx", "foto.jpg", "film.mp4", "ohneendung", ".zip", "zip", null)) {
            assertFalse(name.toString(), FolderBackupRules.isDeferredType(name))
        }
    }

    @Test
    fun documentsAreAlwaysEligible() {
        assertTrue(FolderBackupRules.isEligible("rechnung.pdf", now, now, 30))
        assertTrue(FolderBackupRules.isEligible("foto.jpg", now + day, now, 90))
    }

    @Test
    fun archivesWaitForMinimumAge() {
        // genau 30 Tage alt → ja, eine Millisekunde jünger → nein
        assertTrue(FolderBackupRules.isEligible("app.apk", now - 30 * day, now, 30))
        assertFalse(FolderBackupRules.isEligible("app.apk", now - 30 * day + 1, now, 30))
        assertFalse(FolderBackupRules.isEligible("app.zip", now - 7 * day, now, 30))
        assertTrue(FolderBackupRules.isEligible("app.zip", now - 7 * day, now, 7))
    }

    @Test
    fun zeroDaysMeansImmediately() {
        assertTrue(FolderBackupRules.isEligible("setup.exe", now, now, 0))
    }

    @Test
    fun unknownModificationTimeCountsAsOld() {
        assertTrue(FolderBackupRules.isEligible("a.rar", 0L, now, 90))
    }

    @Test
    fun futureModificationTimeWaits() {
        assertFalse(FolderBackupRules.isEligible("a.rar", now + day, now, 7))
    }

    @Test
    fun ageSettingIsNormalized() {
        assertEquals(listOf(0, 7, 14, 30, 60, 90), FolderBackupRules.AGE_LEVELS)
        assertEquals(30, FolderBackupRules.DEFAULT_MIN_AGE_DAYS)
        assertEquals(60, FolderBackupRules.normalizeAgeDays(60))
        assertEquals(30, FolderBackupRules.normalizeAgeDays(5))
        assertEquals(30, FolderBackupRules.normalizeAgeDays(-1))
        assertEquals(now - 14 * day, FolderBackupRules.ageCutoff(now, 14))
    }
}
