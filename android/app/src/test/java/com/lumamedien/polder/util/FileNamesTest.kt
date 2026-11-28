package com.lumamedien.polder.util

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class FileNamesTest {

    @Test
    fun extension() {
        assertEquals("jpg", FileNames.extension("IMG_1.JPG"))
        assertEquals("", FileNames.extension("IMG_1"))
        assertEquals("", FileNames.extension(".hidden"))
        assertEquals("", FileNames.extension("ende."))
        assertEquals("gz", FileNames.extension("a.tar.gz"))
        assertEquals("", FileNames.extension(null))
    }

    @Test
    fun extensionForMime() {
        assertEquals("jpg", FileNames.extensionForMime("image/jpeg"))
        assertEquals("mp4", FileNames.extensionForMime("Video/MP4; codecs=avc1"))
        assertEquals("dng", FileNames.extensionForMime("image/x-adobe-dng"))
        assertNull(FileNames.extensionForMime("application/x-unknown"))
        assertNull(FileNames.extensionForMime(null))
    }

    @Test
    fun displayKeepsNameButRemovesSeparators() {
        assertEquals("IMG 1 (2).jpg", FileNames.display("  IMG 1 (2).jpg "))
        assertEquals("a_b_c.jpg", FileNames.display("a/b\\c.jpg"))
        assertEquals("a_b.jpg", FileNames.display("a\nb.jpg"))
        assertNull(FileNames.display("   "))
        assertNull(FileNames.display(null))
        assertEquals("Größe: groß?.jpg", FileNames.display("Größe: groß?.jpg"))
    }

    @Test
    fun safeIsStrict() {
        assertEquals("a_b_c_d.jpg", FileNames.safe("a/b\\c:d.jpg"))
        assertEquals("datei", FileNames.safe(".."))
        assertEquals("datei", FileNames.safe("."))
        assertEquals("datei", FileNames.safe(""))
        assertEquals("x", FileNames.safe(null, "x"))
        assertEquals(".._x.jpg", FileNames.safe("../x.jpg"))
        assertEquals("a_b_.jpg", FileNames.safe("a*b?.jpg"))
    }

    @Test
    fun safeIdIsOneHarmlessPathComponent() {
        val uuid = "0b8f6c1e-5d7a-4c1b-9a43-2f6d1e8c7a90"
        assertEquals(uuid, FileNames.safeId(uuid))
        assertEquals("medium", FileNames.safeId(".."))
        assertEquals("medium", FileNames.safeId(""))
        assertEquals("medium", FileNames.safeId(null))
        // Server-ID als Pfad: weder Trenner noch führende Punkte (der Präfix-Ordner "..") bleiben übrig
        val evil = FileNames.safeId("../../databases/polder.db")
        assertTrue(evil, !evil.contains('/') && !evil.startsWith("."))
        assertTrue(!FileNames.safeId("..x").startsWith("."))
        assertTrue(!FileNames.safeId("..x").take(2).contains("."))
    }

    @Test
    fun safeLimitsLengthButKeepsExtension() {
        val long = "x".repeat(300) + ".jpeg"
        val safe = FileNames.safe(long)
        assertEquals(120, safe.length)
        assertTrue(safe.endsWith(".jpeg"))
    }

    @Test
    fun forMediaUsesOriginalName() {
        assertEquals("IMG_1.jpg", FileNames.forMedia("IMG_1.jpg", "id1", "jpg", "image/jpeg"))
    }

    @Test
    fun forMediaAddsMissingExtension() {
        assertEquals("IMG_1.heic", FileNames.forMedia("IMG_1", "id1", ".heic", "image/heic"))
        assertEquals("IMG_1.mp4", FileNames.forMedia("IMG_1", "id1", null, "video/mp4"))
        assertEquals("IMG_1", FileNames.forMedia("IMG_1", "id1", null, null))
    }

    @Test
    fun forMediaFallsBackToId() {
        assertEquals("id1.jpg", FileNames.forMedia(null, "id1", "jpg", null))
        assertEquals("id1.png", FileNames.forMedia("  ", "id1", null, "image/png"))
    }

    @Test
    fun deceptiveCharactersAreRemoved() {
        // Bidi-Umkehr ("foto\u202Egpj.exe" würde als "fotoexe.jpg" erscheinen), Nullbreiten-Zeichen, C1, BOM
        assertEquals("fotogpj.exe", FileNames.display("foto\u202Egpj.exe"))
        assertEquals("ab.jpg", FileNames.display("a\u200Bb\u2066.jpg"))
        assertEquals("ab", FileNames.display("a\u0085b\uFEFF"))
        assertEquals("fotogpj.exe", FileNames.safe("foto\u202Egpj.exe"))
        // Emoji-Folgen mit Zusammenfügen-Zeichen (ZWJ) bleiben heil
        assertEquals("\uD83D\uDC68\u200D\uD83D\uDC69.jpg", FileNames.display("\uD83D\uDC68\u200D\uD83D\uDC69.jpg"))
    }

    @Test
    fun dotOnlyNamesAreNoNames() {
        assertNull(FileNames.display("."))
        assertNull(FileNames.display(".."))
        assertNull(FileNames.display(" ... "))
        assertEquals("id1.jpg", FileNames.forMedia("..", "id1", "jpg", null))
        assertEquals("id1", FileNames.forMedia(".", "id1", null, null))
        assertEquals(".hidden", FileNames.display(".hidden"))
    }

    @Test
    fun lengthIsLimitedInBytesNotCharacters() {
        // 100 CJK-Zeichen = 300 Bytes; erlaubt sind höchstens 180 Bytes, die Endung bleibt, nichts wird zerrissen
        val cjk = "\u6F22".repeat(100) + ".jpg"
        for (name in listOf(FileNames.safe(cjk), FileNames.display(cjk)!!)) {
            assertTrue(name.toByteArray(Charsets.UTF_8).size <= FileNames.MAX_BYTES)
            assertTrue(name, name.endsWith(".jpg"))
            assertTrue(name.startsWith("\u6F22"))
        }
        // Emoji (4 Bytes, Ersatzpaar) wird nicht in der Mitte getrennt
        val emoji = "\uD83D\uDE00".repeat(80) + ".png"
        val cut = FileNames.safe(emoji)
        assertTrue(cut.toByteArray(Charsets.UTF_8).size <= FileNames.MAX_BYTES)
        assertEquals(cut, String(cut.toByteArray(Charsets.UTF_8), Charsets.UTF_8))
        assertTrue(cut.endsWith(".png"))
        // kurze Namen bleiben unverändert
        assertEquals("IMG_1.jpg", FileNames.limitBytes("IMG_1.jpg", 180))
    }

    @Test
    fun mimeFromExtensionAndKind() {
        assertEquals("image/jpeg", FileNames.mimeForExtension("JPG"))
        assertEquals("image/jpeg", FileNames.mimeForExtension(".jpeg"))
        assertEquals("video/mp4", FileNames.mimeForExtension("mp4"))
        assertNull(FileNames.mimeForExtension("xyz"))
        assertNull(FileNames.mimeForExtension(null))
        // gespeicherter MIME-Typ zuerst
        assertEquals("image/heic", FileNames.resolveMime("Image/HEIC; q=1", null, null, false))
        // unbrauchbar → Endung → Medienart
        assertEquals("video/mp4", FileNames.resolveMime("application/octet-stream", "a.MP4", null, true))
        assertEquals("image/png", FileNames.resolveMime("", "x", "png", false))
        assertEquals("video/*", FileNames.resolveMime(null, null, null, true))
        assertEquals("image/*", FileNames.resolveMime("kaputt", "datei", null, false))
        assertEquals("image/*", FileNames.resolveMime("image/jp eg", null, null, false))
    }

    @Test
    fun equalNamesGetShortIdSuffix() {
        val names = listOf("IMG_1.jpg", "img_1.JPG", "other.png", "IMG_1.jpg")
        val ids = listOf("aaaa1111", "bbbb2222", "cccc3333", "dddd4444")
        val out = FileNames.disambiguate(names, ids)
        assertEquals(listOf("IMG_1 (aaaa).jpg", "img_1 (bbbb).JPG", "other.png", "IMG_1 (dddd).jpg"), out)
        assertEquals(out.size, out.map { it.lowercase() }.toSet().size)
    }

    @Test
    fun disambiguateKeepsUniqueNamesAndHandlesMissingExtension() {
        assertEquals(listOf("a.jpg", "b.jpg"), FileNames.disambiguate(listOf("a.jpg", "b.jpg"), listOf("1", "2")))
        assertEquals(listOf("x (id01)", "x (id02)"), FileNames.disambiguate(listOf("x", "x"), listOf("id01x", "id02x")))
        assertTrue(FileNames.disambiguate(emptyList(), emptyList()).isEmpty())
    }

    @Test
    fun disambiguateGrowsTheSuffixOnPrefixClashes() {
        // gleiche ersten 4 Zeichen der IDs → der Anhang wird verlängert, bis die Namen verschieden sind
        val out = FileNames.disambiguate(listOf("a.jpg", "a.jpg"), listOf("abcd1", "abcd2"))
        assertEquals(2, out.toSet().size)
        assertTrue(out.all { it.startsWith("a (abcd") && it.endsWith(").jpg") })
        // auch wenn ein Name schon wie ein Anhang aussieht
        val out2 = FileNames.disambiguate(listOf("a.jpg", "a.jpg", "a (abcd).jpg"), listOf("abcd1", "abcd2", "z"))
        assertEquals(3, out2.map { it.lowercase() }.toSet().size)
    }
}
