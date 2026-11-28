package com.lumamedien.polder.data.backups

import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.test.advanceUntilIdle
import kotlinx.coroutines.test.runCurrent
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** Backups schnell durchsuchen: Ordnerbaum aus `children`, Vorausladen, Verwerfen bei Sperre (docs/API.md). */
@OptIn(ExperimentalCoroutinesApi::class)
class BackupTreeCacheTest {

    private fun entry(path: String, dir: Boolean) = BackupEntry(
        name = path.substringAfterLast('/'),
        path = path,
        isDirectory = dir,
        isSymlink = false,
        size = if (dir) null else 1L,
        mtime = null,
    )

    private fun dir(path: String, children: List<BackupListingEntry>? = null, truncated: Boolean = false) =
        BackupListingEntry(entry(path, true), children, truncated)

    private fun file(path: String) = BackupListingEntry(entry(path, false))

    /** `ls /` mit depth=2: /a mit Inhalt, /b abgeschnitten, /c leer. */
    private fun root(cached: Boolean? = true) = BackupListing(
        path = "/",
        cached = cached,
        entries = listOf(
            file("/r.txt"),
            dir("/b", truncated = true),
            dir("/a", listOf(file("/a/f.txt"), dir("/a/x"))),
            dir("/c", emptyList()),
        ),
    )

    @Test
    fun treeFromChildren() {
        val tree = BackupTreeCache()
        val scope = tree.bind("d1", "s1", "lbu_1")
        val list = tree.ingest(scope, "/", root())
        assertEquals(listOf("/a", "/b", "/c", "/r.txt"), list.map { it.path }) // Ordner zuerst, nach Namen
        assertEquals(listOf("/a/x", "/a/f.txt"), tree.get("/a")?.map { it.path })
        assertEquals(emptyList<BackupEntry>(), tree.get("/c"))
        assertNull(tree.get("/b")) // childrenTruncated: einzeln anfragen
        assertNull(tree.get("/a/x")) // Tiefe erreicht
        assertEquals(true, tree.serverCached)
    }

    @Test
    fun deeperChildrenAndNormalizedPath() {
        val tree = BackupTreeCache()
        val scope = tree.bind("d1", "s1", "lbu_1")
        tree.ingest(scope, "/a/", BackupListing("/a", listOf(dir("/a/x", listOf(dir("/a/x/y", listOf(file("/a/x/y/z")))))), true))
        assertTrue(tree.has("/a/") && tree.has("/a"))
        assertEquals(listOf("z"), tree.get("/a/x/y")?.map { it.name })
    }

    @Test
    fun scopeChangeOrLockDiscards() {
        val tree = BackupTreeCache()
        var scope = tree.bind("d1", "s1", "lbu_1")
        tree.ingest(scope, "/", root())
        assertEquals(scope, tree.bind("d1", "s1", "lbu_1"))
        assertTrue(tree.has("/"))
        tree.bind("d1", "s1", "lbu_2") // neue Freischaltung
        assertFalse(tree.has("/"))
        scope = tree.bind("d1", "s1", "lbu_2")
        tree.ingest(scope, "/", root())
        tree.bind("d1", "s2", "lbu_2") // anderer Stand
        assertFalse(tree.has("/"))
        scope = tree.bind("d1", "s2", "lbu_2")
        tree.ingest(scope, "/", root())
        tree.bind("d2", "s2", "lbu_2") // anderes Gerät
        assertFalse(tree.has("/"))
        scope = tree.bind("d2", "s2", "lbu_2")
        tree.ingest(scope, "/", root())
        assertNull(tree.bind("d2", "s2", null)) // abgelaufen / gesperrt
        assertFalse(tree.has("/"))
        assertNull(tree.serverCached)
        tree.ingest(scope, "/", root()) // späte Antwort nach dem Sperren
        assertFalse(tree.has("/"))
    }

    @Test
    fun lockClearsTreeViaUnlockStore() {
        val store = BackupUnlockStore()
        val tree = BackupTreeCache()
        store.addClearListener { tree.clear() }
        store.set("lbu_1", System.currentTimeMillis() + 60_000L)
        tree.ingest(tree.bind("d1", "s1", store.current()), "/", root())
        assertTrue(tree.has("/a"))
        store.clear()
        assertFalse(tree.has("/a"))
        assertNull(tree.scope)

        // Ablauf: current() verwirft das Token und damit den Baum
        store.set("lbu_2", System.currentTimeMillis() + 60_000L)
        tree.ingest(tree.bind("d1", "s1", store.current()), "/", root())
        assertTrue(tree.has("/"))
        assertNull(store.current(System.currentTimeMillis() + 120_000L))
        assertFalse(tree.has("/"))
    }

    @Test
    fun touchExtendsUnlock() {
        val store = BackupUnlockStore()
        val now = System.currentTimeMillis()
        store.set("lbu_1", now + 1_000L)
        store.touch(now)
        assertNotNull(store.current(now + 10 * 60_000L))
        store.clear()
        store.touch(now)
        assertNull(store.current(now))
    }

    @Test
    fun memoryLimitDropsOldestFolders() {
        val tree = BackupTreeCache(maxEntries = 3)
        val scope = tree.bind("d1", "s1", "lbu_1")
        tree.ingest(scope, "/p", BackupListing("/p", listOf(file("/p/1"), file("/p/2")), true))
        tree.ingest(scope, "/q", BackupListing("/q", listOf(file("/q/1"), file("/q/2")), true))
        assertFalse(tree.has("/p"))
        assertTrue(tree.has("/q"))
        tree.ingest(scope, "/big", BackupListing("/big", (1..4).map { file("/big/$it") }, true))
        assertTrue(tree.has("/big"))
    }

    @Test
    fun prefetchPlanning() {
        val tree = BackupTreeCache()
        val scope = tree.bind("d1", "s1", "lbu_1")
        tree.ingest(scope, "/", root(cached = true))
        // /a bekannt, aber /a/x unbekannt → vorausladen; /b unbekannt → vorausladen; /c leer → nicht
        assertEquals(listOf("/a", "/b"), tree.prefetchTargets(listOf("/a", "/b", "/c")))
        assertEquals(listOf("/a"), tree.prefetchTargets(listOf("/a", "/b", "/c"), limit = 1))
        assertEquals(BackupTreeCache.PREFETCH_MAX, tree.prefetchTargets((0 until 50).map { "/n$it" }).size)

        val notCached = BackupTreeCache()
        notCached.ingest(notCached.bind("d1", "s1", "lbu_1"), "/", root(cached = false))
        assertEquals(emptyList<String>(), notCached.prefetchTargets(listOf("/a", "/b")))

        // Älterer Server: weder children noch cached → wie bisher, kein Vorausladen
        val old = BackupTreeCache()
        old.ingest(old.bind("d1", "s1", "lbu_1"), "/", BackupListing("/", listOf(dir("/a"), dir("/b")), null))
        assertEquals(emptyList<String>(), old.prefetchTargets(listOf("/a", "/b")))
        assertTrue(old.has("/"))
        assertFalse(old.has("/a"))
    }

    /** Antworten hält der Test offen, bis er sie beantwortet. */
    private class FakeFetch {
        val calls = LinkedHashMap<String, CompletableDeferred<BackupListing>>()
        val started = ArrayList<String>()
        suspend fun fetch(path: String): BackupListing {
            started += path
            return calls.getOrPut(path) { CompletableDeferred() }.await()
        }
        fun answer(path: String, entries: List<BackupListingEntry> = emptyList()) {
            calls.getOrPut(path) { CompletableDeferred() }.complete(BackupListing(path, entries, true))
        }
    }

    private fun foldersAt(tree: BackupTreeCache, scope: String?, vararg paths: String) {
        tree.ingest(scope, "/", BackupListing("/", paths.map { dir(it) }, true))
    }

    @Test
    fun prefetchAtMostTwoInParallel() = runTest {
        val tree = BackupTreeCache()
        val scope = tree.bind("d1", "s1", "lbu_1")
        foldersAt(tree, scope, "/a", "/b", "/c", "/d")
        val fake = FakeFetch()
        val p = BackupTreePrefetcher(this, tree) { fake.fetch(it) }
        p.schedule(scope, tree.prefetchTargets(listOf("/a", "/b", "/c", "/d")))
        runCurrent()
        assertEquals(listOf("/a", "/b"), fake.started)
        assertEquals(2, p.runningCount)
        fake.answer("/a", listOf(dir("/a/x", emptyList())))
        runCurrent()
        assertEquals(listOf("/a", "/b", "/c"), fake.started)
        assertTrue(tree.has("/a") && tree.has("/a/x"))
        fake.answer("/b")
        fake.answer("/c")
        fake.answer("/d")
        advanceUntilIdle()
        assertEquals(4, fake.started.size)
        assertEquals(0, p.runningCount)
        assertTrue(listOf("/a", "/b", "/c", "/d").all { tree.has(it) })
    }

    @Test
    fun leavingCancelsButClaimedRequestContinues() = runTest {
        val tree = BackupTreeCache()
        val scope = tree.bind("d1", "s1", "lbu_1")
        foldersAt(tree, scope, "/a", "/b", "/c")
        val fake = FakeFetch()
        val p = BackupTreePrefetcher(this, tree) { fake.fetch(it) }
        p.schedule(scope, listOf("/a", "/b", "/c"))
        runCurrent()
        val pending = p.claim("/a", scope) // Nutzer öffnet /a, während es vorausgeladen wird
        assertNotNull(pending)
        assertNull(p.claim("/a", "anderer Bereich"))
        p.cancel()
        assertEquals(1, p.runningCount) // /b abgebrochen, /a läuft weiter
        fake.answer("/a", listOf(file("/a/1")))
        assertEquals(listOf("/a/1"), pending!!.await()?.map { it.path })
        advanceUntilIdle()
        assertEquals(listOf("/a", "/b"), fake.started) // /c wurde nicht mehr gestartet
        assertFalse(tree.has("/b"))
    }

    @Test
    fun lockStopsEverythingAndLateAnswersStayOut() = runTest {
        val tree = BackupTreeCache()
        val scope = tree.bind("d1", "s1", "lbu_1")
        foldersAt(tree, scope, "/a", "/b", "/c")
        val fake = FakeFetch()
        val p = BackupTreePrefetcher(this, tree) { fake.fetch(it) }
        p.schedule(scope, listOf("/a", "/b", "/c"))
        runCurrent()
        p.claim("/a", scope)
        tree.clear()
        p.stop()
        assertEquals(0, p.runningCount)
        fake.answer("/a", listOf(file("/a/1")))
        advanceUntilIdle()
        assertFalse(tree.has("/a"))
        assertEquals(listOf("/a", "/b"), fake.started)
        // Späte Antwort des alten Bereichs nach neuer Freischaltung
        val fresh = tree.bind("d1", "s1", "lbu_2")
        assertTrue(fresh != scope)
        tree.ingest(scope, "/a", BackupListing("/a", listOf(file("/a/1")), true))
        assertFalse(tree.has("/a"))
    }

    @Test
    fun scopeChangeEmptiesQueue() = runTest {
        val tree = BackupTreeCache()
        val scope = tree.bind("d1", "s1", "lbu_1")
        foldersAt(tree, scope, "/a", "/b", "/c")
        val fake = FakeFetch()
        val p = BackupTreePrefetcher(this, tree) { fake.fetch(it) }
        p.schedule(scope, listOf("/a", "/b", "/c"))
        runCurrent()
        tree.bind("d1", "s2", "lbu_1") // anderer Stand
        fake.answer("/a")
        advanceUntilIdle()
        assertEquals(listOf("/a", "/b"), fake.started) // /c nicht mehr gestartet
        assertFalse(tree.has("/a"))
        p.stop()
    }

    @Test
    fun failedPrefetchIsSilent() = runTest {
        val tree = BackupTreeCache()
        val scope = tree.bind("d1", "s1", "lbu_1")
        foldersAt(tree, scope, "/a")
        val p = BackupTreePrefetcher(this, tree) { throw BackupLockedException() }
        p.schedule(scope, listOf("/a"))
        advanceUntilIdle()
        assertEquals(0, p.runningCount)
        assertFalse(tree.has("/a"))
    }
}
