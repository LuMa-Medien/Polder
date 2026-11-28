package com.lumamedien.polder.data.files

import com.lumamedien.polder.data.db.FolderFileState
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class FolderSyncPlannerTest {

    private fun scanned(path: String, size: Long = 10, modified: Long = 1000) =
        ScannedFile(path, "content://tree/$path", size, modified, null)

    private fun known(path: String, size: Long = 10, modified: Long = 1000, state: FolderFileState = FolderFileState.UPLOADED) =
        KnownFile(path, size, modified, state)

    @Test
    fun unknownFileIsNew() {
        assertEquals(FileChange.NEW, FolderSyncPlanner.classify(null, scanned("a.txt")))
    }

    @Test
    fun sameSizeAndTimeIsUnchanged() {
        assertEquals(FileChange.UNCHANGED, FolderSyncPlanner.classify(known("a.txt"), scanned("a.txt")))
    }

    @Test
    fun differentSizeOrTimeIsChanged() {
        assertEquals(FileChange.CHANGED, FolderSyncPlanner.classify(known("a.txt"), scanned("a.txt", size = 11)))
        assertEquals(FileChange.CHANGED, FolderSyncPlanner.classify(known("a.txt"), scanned("a.txt", modified = 2000)))
    }

    @Test
    fun unchangedKeepsPendingOrFailedState() {
        // „Unverändert“ ändert nichts am Zustand: offene und fehlgeschlagene Dateien bleiben in ihrer Warteschlange
        assertEquals(FileChange.UNCHANGED, FolderSyncPlanner.classify(known("a.txt", state = FolderFileState.FAILED), scanned("a.txt")))
        assertEquals(FileChange.UNCHANGED, FolderSyncPlanner.classify(known("a.txt", state = FolderFileState.PENDING), scanned("a.txt")))
    }

    @Test
    fun planSplitsScanIntoGroups() {
        val knownMap = mapOf(
            "same.txt" to known("same.txt"),
            "edited.txt" to known("edited.txt"),
            "gone.txt" to known("gone.txt"),
        )
        val plan = FolderSyncPlanner.plan(
            knownMap,
            listOf(scanned("same.txt"), scanned("edited.txt", size = 99), scanned("new.txt")),
            scanComplete = true,
        )
        assertEquals(listOf("new.txt"), plan.added.map { it.relativePath })
        assertEquals(listOf("edited.txt"), plan.changed.map { it.relativePath })
        assertEquals(listOf("same.txt"), plan.unchanged.map { it.relativePath })
        assertEquals(listOf("gone.txt"), plan.removed)
    }

    @Test
    fun locallyDeletedFilesAreOnlyDroppedFromTheListAfterACompleteScan() {
        val knownMap = mapOf("gone.txt" to known("gone.txt"))
        assertEquals(listOf("gone.txt"), FolderSyncPlanner.plan(knownMap, emptyList(), scanComplete = true).removed)
        // Teil-Scan (Unterordner nicht lesbar, Speicherkarte weg): nichts verwerfen
        assertTrue(FolderSyncPlanner.plan(knownMap, emptyList(), scanComplete = false).removed.isEmpty())
    }

    @Test
    fun duplicatePathsCountOnce() {
        val plan = FolderSyncPlanner.plan(emptyMap(), listOf(scanned("a.txt"), scanned("a.txt", size = 5)), scanComplete = true)
        assertEquals(1, plan.added.size)
        assertEquals(10L, plan.added[0].size)
    }

    @Test
    fun pathsAreCaseSensitive() {
        val plan = FolderSyncPlanner.plan(mapOf("A.txt" to known("A.txt")), listOf(scanned("a.txt")), scanComplete = true)
        assertEquals(listOf("a.txt"), plan.added.map { it.relativePath })
        assertEquals(listOf("A.txt"), plan.removed)
    }

    @Test
    fun changedFilesAreUploadedAsNewVersion() {
        assertEquals("version", FolderSyncPlanner.ON_CONFLICT)
        assertEquals("android_backup", FolderSyncPlanner.ORIGIN)
    }

    @Test
    fun hashIsRepeatedWhenFileChanged() {
        assertTrue(FolderSyncPlanner.needsHash(null, null, null, 10, 1000))
        assertFalse(FolderSyncPlanner.needsHash("abc", 10, 1000, 10, 1000))
        assertTrue(FolderSyncPlanner.needsHash("abc", 10, 1000, 11, 1000))
        assertTrue(FolderSyncPlanner.needsHash("abc", 10, 1000, 10, 1001))
    }
}
