package com.lumamedien.polder.data.files

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class StoragePathRulesTest {

    private val internal = "/storage/emulated/0"
    private val sd = "/storage/1234-ABCD"
    private val roots = listOf(internal, sd)

    @Test
    fun normalizeCleansSlashesAndRejectsTraversal() {
        assertEquals("/storage/emulated/0/Download", StoragePathRules.normalize("/storage//emulated/0/Download/"))
        assertEquals("/", StoragePathRules.normalize("/"))
        assertNull(StoragePathRules.normalize("storage/emulated/0"))
        assertNull(StoragePathRules.normalize("/storage/emulated/0/Download/../Android/data"))
        assertNull(StoragePathRules.normalize("/storage/emulated/0/./Download"))
        assertNull(StoragePathRules.normalize("/storage/emulated/0/Down\nload"))
    }

    @Test
    fun downloadDocumentsAndSubfoldersAreSelectable() {
        for (path in listOf("Download", "Documents", "Download/Rechnungen", "Documents/Arbeit/2026", "DCIM/Camera", "Android/media", "Android")) {
            assertEquals(path, PathCheck.OK, StoragePathRules.check("$internal/$path", roots))
        }
        assertEquals(PathCheck.OK, StoragePathRules.check("$sd/Download", roots))
    }

    @Test
    fun storageRootIsNotSelectable() {
        assertEquals(PathCheck.STORAGE_ROOT, StoragePathRules.check(internal, roots))
        assertEquals(PathCheck.STORAGE_ROOT, StoragePathRules.check("$internal/", roots))
        assertEquals(PathCheck.STORAGE_ROOT, StoragePathRules.check(sd, roots))
    }

    @Test
    fun androidDataAndObbAreRestricted() {
        for (path in listOf("Android/data", "Android/obb", "Android/data/com.example.app", "android/DATA", "ANDROID/Obb/x")) {
            assertEquals(path, PathCheck.RESTRICTED, StoragePathRules.check("$internal/$path", roots))
            assertTrue(path, StoragePathRules.isRestricted("$internal/$path", roots))
        }
        assertEquals(PathCheck.RESTRICTED, StoragePathRules.check("$sd/Android/data", roots))
    }

    @Test
    fun similarNamesAreNotRestricted() {
        assertFalse(StoragePathRules.isRestricted("$internal/Android/database", roots))
        assertFalse(StoragePathRules.isRestricted("$internal/Android/media", roots))
        assertFalse(StoragePathRules.isRestricted("$internal/Download/Android/data", roots))
        assertFalse(StoragePathRules.isRestricted("$internal/Android", roots))
    }

    @Test
    fun restrictedPatternWorksWithoutKnownRoot() {
        // SD-Karte gerade nicht in der Liste der Speicher: das AOSP-Muster greift trotzdem
        assertTrue(StoragePathRules.isRestricted("/storage/9999-0000/Android/obb/game", emptyList()))
        assertTrue(StoragePathRules.isRestricted("/storage/emulated/10/Android/data", emptyList()))
    }

    @Test
    fun pathsOutsideStorageAreRejected() {
        assertEquals(PathCheck.OUTSIDE, StoragePathRules.check("/storage/emulated", roots))
        assertEquals(PathCheck.OUTSIDE, StoragePathRules.check("/storage", roots))
        assertEquals(PathCheck.OUTSIDE, StoragePathRules.check("/data/data/com.lumamedien.polder", roots))
        assertEquals(PathCheck.OUTSIDE, StoragePathRules.check("/storage/emulated/01/Download", roots))
        assertEquals(PathCheck.OUTSIDE, StoragePathRules.check("relative", roots))
        assertEquals(PathCheck.OUTSIDE, StoragePathRules.check("$internal/Download", emptyList()))
    }

    @Test
    fun navigationWithinStorage() {
        assertEquals("$internal/Download", StoragePathRules.parentWithin("$internal/Download/Rechnungen", internal))
        assertEquals(internal, StoragePathRules.parentWithin("$internal/Download", internal))
        assertNull(StoragePathRules.parentWithin(internal, internal))
        assertNull(StoragePathRules.parentWithin("/storage/emulated", internal))
        assertEquals(listOf("Download", "Rechnungen"), StoragePathRules.crumbs("$internal/Download/Rechnungen", internal))
        assertEquals(emptyList<String>(), StoragePathRules.crumbs(internal, internal))
        assertEquals("$internal/Download", StoragePathRules.child(internal, "Download"))
        assertEquals("/x", StoragePathRules.child("/", "x"))
        assertEquals(internal, StoragePathRules.rootOf("$internal/Download", roots))
        assertEquals("Download/a", StoragePathRules.relativeTo("$internal/Download/a", internal))
    }

    @Test
    fun hiddenAndTransientNames() {
        assertTrue(StoragePathRules.isHiddenName(".thumbnails"))
        assertFalse(StoragePathRules.isHiddenName("Download"))
        assertTrue(StoragePathRules.isTransientName(".pending-1700000000-IMG_1.jpg"))
        assertTrue(StoragePathRules.isTransientName(".trashed-1700000000-Rechnung.pdf"))
        assertFalse(StoragePathRules.isTransientName(".nomedia"))
        assertFalse(StoragePathRules.isTransientName("pending-list.txt"))
    }
}
