package com.lumamedien.polder.data.files

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class InputParsingTest {

    // ---- Kopplungscode ----

    @Test
    fun pairCodeIsFormatted() {
        assertEquals("", PairCode.normalize(""))
        assertEquals("AB", PairCode.normalize("ab"))
        assertEquals("ABCD", PairCode.normalize("abcd"))
        assertEquals("ABCD-2", PairCode.normalize("abcd2"))
        assertEquals("ABCD-2345", PairCode.normalize("abcd2345"))
    }

    @Test
    fun pairCodeIgnoresSeparatorsAndExtraCharacters() {
        assertEquals("ABCD-2345", PairCode.normalize(" abcd - 2345 "))
        assertEquals("ABCD-2345", PairCode.normalize("ABCD-2345"))
        assertEquals("ABCD-2345", PairCode.normalize("ABCD-2345-9999"))
        assertEquals("ABCD-2345", PairCode.normalize("a.b/c d_2ä345"))
    }

    @Test
    fun pairCodeCompleteness() {
        assertFalse(PairCode.isComplete("ABCD-234"))
        assertTrue(PairCode.isComplete("ABCD-2345"))
        assertTrue(PairCode.isComplete("abcd2345"))
        assertEquals("ABCD2345", PairCode.raw("abcd-2345"))
    }

    // ---- Einladungstoken ----

    @Test
    fun tokenFromLink() {
        val token = "AbCdEfGh0123456789_-AbCdEfGh0123456789"
        assertEquals(token, InviteToken.extract("https://polder.example.org/#/invitation/$token"))
        assertEquals(token, InviteToken.extract("  https://polder.example.org/#/invitation/$token \n"))
        assertEquals(token, InviteToken.extract("https://polder.example.org/#/invitation/$token?x=1"))
        assertEquals(token, InviteToken.extract("https://polder.example.org/#/einladung/$token"))
        assertEquals(token, InviteToken.extract("  https://polder.example.org/#/einladung/$token \n"))
        assertEquals(token, InviteToken.extract("https://polder.example.org/#/einladung/$token?x=1"))
    }

    @Test
    fun rawTokenIsAccepted() {
        val token = "a".repeat(64)
        assertEquals(token, InviteToken.extract(token))
    }

    @Test
    fun invalidInputIsRejected() {
        assertNull(InviteToken.extract(""))
        assertNull(InviteToken.extract("   "))
        assertNull(InviteToken.extract("kurz"))
        assertNull(InviteToken.extract("https://polder.example.org/#/dateien"))
        assertNull(InviteToken.extract("https://polder.example.org/#/invitation/"))
        assertNull(InviteToken.extract("https://polder.example.org/#/einladung/"))
        assertNull(InviteToken.extract("abc def ghi jkl mno pqr stu vwx"))
    }

    // ---- Snapshot-Pfade ----

    @Test
    fun snapshotParent() {
        assertNull(SnapshotPaths.parent("/"))
        assertNull(SnapshotPaths.parent(""))
        assertEquals("/", SnapshotPaths.parent("/etc"))
        assertEquals("/etc", SnapshotPaths.parent("/etc/nginx"))
        assertEquals("/etc", SnapshotPaths.parent("/etc/nginx/"))
    }

    @Test
    fun snapshotSegments() {
        assertEquals(emptyList<String>(), SnapshotPaths.segments("/"))
        assertEquals(listOf("C", "Users", "Max"), SnapshotPaths.segments("/C/Users/Max"))
        assertEquals("/C/Users", SnapshotPaths.upTo("/C/Users/Max", 1))
        assertEquals("/", SnapshotPaths.upTo("/C/Users/Max", -1))
        assertEquals("Max", SnapshotPaths.name("/C/Users/Max"))
        assertEquals("", SnapshotPaths.name("/"))
    }

    // ---- MIME ----

    @Test
    fun mimeFromServerWinsWhenConcrete() {
        assertEquals("application/pdf", FileMimes.resolve("application/pdf", "x.bin"))
        assertEquals("image/jpeg", FileMimes.resolve("Image/JPEG; charset=x", "a"))
    }

    @Test
    fun mimeFromExtensionOtherwise() {
        assertEquals("application/pdf", FileMimes.resolve(null, "Rechnung.PDF"))
        assertEquals("application/pdf", FileMimes.resolve("application/octet-stream", "r.pdf"))
        assertEquals("application/pdf", FileMimes.resolve("image/*", "r.pdf"))
        // Der Server nimmt nur [a-z0-9.+-] (kein Unterstrich) – sonst 422 und die Datei würde nie gesichert
        assertEquals("application/pdf", FileMimes.resolve("application/x_pdf", "r.pdf"))
        assertEquals(FileMimes.FALLBACK, FileMimes.resolve(null, "unbekannt.xyz"))
        assertEquals(FileMimes.FALLBACK, FileMimes.resolve(null, "ohneendung"))
        assertEquals(FileMimes.FALLBACK, FileMimes.resolve(null, null))
    }

    @Test
    fun fileKinds() {
        assertEquals(FileKind.FOLDER, FileKinds.of(true, null, "x"))
        assertEquals(FileKind.IMAGE, FileKinds.of(false, null, "a.png"))
        assertEquals(FileKind.VIDEO, FileKinds.of(false, "video/mp4", "a"))
        assertEquals(FileKind.AUDIO, FileKinds.of(false, null, "a.mp3"))
        assertEquals(FileKind.DOCUMENT, FileKinds.of(false, null, "a.pdf"))
        assertEquals(FileKind.DOCUMENT, FileKinds.of(false, null, "a.docx"))
        assertEquals(FileKind.ARCHIVE, FileKinds.of(false, null, "a.zip"))
        assertEquals(FileKind.OTHER, FileKinds.of(false, null, "a.bin"))
    }

    // ---- Cache-Schlüssel ----

    @Test
    fun cacheKeysAreStableAndDistinct() {
        assertEquals("n-v1", CacheKeys.forNode("v1", "node"))
        assertEquals("n-node", CacheKeys.forNode(null, "node"))
        assertEquals("z-node-5", CacheKeys.forZip("node", 5L))
        val a = CacheKeys.forSnapshot("d", "s", "/etc")
        assertEquals(a, CacheKeys.forSnapshot("d", "s", "/etc"))
        assertNotEquals(a, CacheKeys.forSnapshot("d", "s", "/etc2"))
        assertNotEquals(a, CacheKeys.forSnapshot("d", "s2", "/etc"))
        assertTrue(a.startsWith("b-") && a.length == 34)
    }
}
