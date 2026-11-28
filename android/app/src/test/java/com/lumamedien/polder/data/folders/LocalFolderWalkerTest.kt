package com.lumamedien.polder.data.folders

import com.lumamedien.polder.data.db.FolderFileState
import com.lumamedien.polder.data.files.FolderSources
import com.lumamedien.polder.data.files.FolderSyncPlanner
import com.lumamedien.polder.data.files.KnownFile
import com.lumamedien.polder.data.files.StoragePathRules
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Assume.assumeTrue
import org.junit.Rule
import org.junit.Test
import org.junit.rules.TemporaryFolder
import java.io.File
import java.nio.file.Files

class LocalFolderWalkerTest {

    @get:Rule
    val tmp = TemporaryFolder()

    private fun write(root: File, relative: String, content: String = "x", modified: Long = 1_700_000_000_000L): File {
        val f = File(root, relative)
        f.parentFile!!.mkdirs()
        f.writeText(content)
        f.setLastModified(modified)
        return f
    }

    /** Symbolischer Link, sofern das Dateisystem/die JVM ihn erlaubt (sonst wird der Test übersprungen). */
    private fun symlink(link: File, target: File) {
        val ok = try {
            Files.createSymbolicLink(link.toPath(), target.toPath())
            true
        } catch (_: Exception) {
            false
        }
        assumeTrue("Symbolische Links nicht verfügbar", ok)
    }

    private fun paths(result: ScanResult) = result.files.map { it.relativePath }.sorted()

    @Test
    fun scansRecursivelyWithSizeTimeAndFileUri() {
        val root = tmp.newFolder("Download")
        write(root, "a.pdf", "12345", modified = 1_700_000_001_000L)
        write(root, "Rechnungen/2026/b.txt")
        val result = LocalFolderWalker.scan(root)
        assertTrue(result.complete)
        assertEquals(listOf("Rechnungen/2026/b.txt", "a.pdf"), paths(result))
        val a = result.files.single { it.relativePath == "a.pdf" }
        assertEquals(5L, a.size)
        assertEquals(1_700_000_001_000L, a.lastModified)
        assertEquals(File(root, "a.pdf").path, FolderSources.pathFromFileUri(a.uri))
        assertNull(a.mimeType)
    }

    @Test
    fun hiddenFilesAreKeptTransientOnesSkipped() {
        val root = tmp.newFolder("Documents")
        write(root, ".notizen.txt")
        write(root, ".versteckt/c.txt")
        write(root, ".pending-1700000000-d.pdf")
        write(root, ".trashed-1700000000-e.pdf")
        assertEquals(listOf(".notizen.txt", ".versteckt/c.txt"), paths(LocalFolderWalker.scan(root)))
    }

    @Test
    fun symlinksAreNeverFollowed() {
        val outside = tmp.newFolder("outside")
        write(outside, "geheim.txt")
        val root = tmp.newFolder("Download")
        write(root, "echt.txt")
        symlink(File(root, "link-ordner"), outside)
        symlink(File(root, "link-datei.txt"), File(outside, "geheim.txt"))
        symlink(File(root, "schleife"), root)
        val result = LocalFolderWalker.scan(root)
        assertTrue(result.complete)
        assertEquals(listOf("echt.txt"), paths(result))
    }

    @Test
    fun rootThatIsASymlinkIsNotScanned() {
        val real = tmp.newFolder("real")
        write(real, "a.txt")
        val link = File(tmp.root, "link")
        symlink(link, real)
        val result = LocalFolderWalker.scan(link)
        assertFalse(result.complete)
        assertTrue(result.files.isEmpty())
        assertFalse(LocalFolderWalker.isRealDirectory(link))
        assertNull(LocalFolderWalker.listDirectories(link))
    }

    @Test
    fun blockedDirectoriesAreSkippedWithoutMakingTheScanIncomplete() {
        val storage = tmp.newFolder("0")
        val android = File(storage, "Android")
        write(android, "data/com.example/x.db")
        write(android, "obb/com.example/y.obb")
        write(android, "media/com.example/z.jpg")
        val roots = listOf(storage.path)
        val result = LocalFolderWalker.scan(android, isBlockedDir = { StoragePathRules.isRestricted(it, roots) })
        assertTrue(result.complete)
        assertEquals(listOf("media/com.example/z.jpg"), paths(result))
    }

    @Test
    fun missingRootIsIncomplete() {
        val result = LocalFolderWalker.scan(File(tmp.root, "fehlt"))
        assertFalse(result.complete)
        assertTrue(result.files.isEmpty())
    }

    @Test
    fun unreadableSubfolderMakesScanIncompleteSoNothingIsRemoved() {
        val root = tmp.newFolder("Documents")
        write(root, "a.txt")
        val locked = File(root, "gesperrt")
        write(locked, "b.txt")
        assumeTrue(locked.setReadable(false, false) && locked.list() == null) // als root-Nutzer nicht prüfbar
        try {
            val result = LocalFolderWalker.scan(root)
            assertFalse(result.complete)
            val plan = FolderSyncPlanner.plan(
                known = mapOf("gesperrt/b.txt" to KnownFile("gesperrt/b.txt", 1, 1, FolderFileState.UPLOADED)),
                scanned = result.files,
                scanComplete = result.complete,
            )
            assertTrue(plan.removed.isEmpty())
        } finally {
            locked.setReadable(true, false)
        }
    }

    @Test
    fun changeIsDetectedBySizeOrTime() {
        val root = tmp.newFolder("Documents")
        val f = write(root, "a.txt", "eins", modified = 1_700_000_000_000L)
        val first = LocalFolderWalker.scan(root).files.single()
        val known = mapOf("a.txt" to KnownFile("a.txt", first.size, first.lastModified, FolderFileState.UPLOADED))
        assertTrue(FolderSyncPlanner.plan(known, LocalFolderWalker.scan(root).files, true).unchanged.size == 1)
        f.writeText("eins zwei")
        f.setLastModified(1_700_000_000_000L)
        assertEquals(1, FolderSyncPlanner.plan(known, LocalFolderWalker.scan(root).files, true).changed.size)
        f.writeText("eins")
        f.setLastModified(1_700_000_060_000L)
        assertEquals(1, FolderSyncPlanner.plan(known, LocalFolderWalker.scan(root).files, true).changed.size)
    }

    @Test
    fun listDirectoriesForPickerHidesFilesHiddenAndLinks() {
        val root = tmp.newFolder("0")
        File(root, "Download").mkdirs()
        File(root, "documents").mkdirs()
        File(root, "Alarms").mkdirs()
        File(root, ".thumbnails").mkdirs()
        write(root, "datei.txt")
        symlink(File(root, "link"), File(root, "Download"))
        val dirs = LocalFolderWalker.listDirectories(root)!!
        assertEquals(listOf("Alarms", "documents", "Download"), dirs.map { it.name })
        assertEquals(File(root, "Download").path, dirs.last().path)
    }

    @Test
    fun cancellationIsChecked() {
        val root = tmp.newFolder("Download")
        write(root, "a/b.txt")
        var calls = 0
        try {
            LocalFolderWalker.scan(root, checkActive = { if (++calls > 1) throw IllegalStateException("abgebrochen") })
            throw AssertionError("Abbruch erwartet")
        } catch (e: IllegalStateException) {
            assertEquals("abgebrochen", e.message)
        }
    }
}
