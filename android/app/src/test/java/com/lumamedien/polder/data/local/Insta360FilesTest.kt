package com.lumamedien.polder.data.local

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class Insta360FilesTest {

    @Test
    fun typesAndMime() {
        assertTrue(Insta360Files.isCamera360("VID_20250301_101500_00_008.insv"))
        assertTrue(Insta360Files.isCamera360("IMG_20250301_101500_00_009.INSP"))
        assertTrue(Insta360Files.isCamera360("LRV_20250301_101500_01_008.lrv"))
        assertFalse(Insta360Files.isCamera360("VID_20250301_101500_00_008.mp4"))
        assertFalse(Insta360Files.isCamera360(null))
        assertTrue(Insta360Files.isVideo("a.insv"))
        assertTrue(Insta360Files.isVideo("a.lrv"))
        assertFalse(Insta360Files.isVideo("a.insp"))
        assertEquals("video/mp4", Insta360Files.mimeType("a.insv"))
        assertEquals("image/jpeg", Insta360Files.mimeType("a.insp"))
        assertTrue(Insta360Files.isProxy("LRV_20250301_101500_01_008.lrv"))
    }

    @Test
    fun captureKeyIgnoresLensAndProxyDigits() {
        assertEquals("20250301_101500_008", Insta360Files.captureKey("VID_20250301_101500_00_008.insv"))
        assertEquals("20250301_101500_008", Insta360Files.captureKey("LRV_20250301_101500_01_008.lrv"))
        assertEquals("20250301_101500_008", Insta360Files.captureKey("LRV_20250301_101500_11_008.lrv"))
        assertNull(Insta360Files.captureKey("IMG_1234.jpg"))
    }

    @Test
    fun originalPatternForProxy() {
        val p = Insta360Files.originalPatternFor("LRV_20250301_101500_01_008.lrv")
        assertEquals("%20250301\\_101500\\_%\\_008.insv", p)
        // als LIKE ausgewertet (ESCAPE '\'): passt auf das Original, nicht auf andere Aufnahmen
        val regex = Regex("^" + p!!.replace("\\_", "\u0000").replace("%", ".*").replace("\u0000", "_") + "$", RegexOption.IGNORE_CASE)
        assertTrue(regex.matches("VID_20250301_101500_00_008.insv"))
        assertFalse(regex.matches("VID_20250301_101501_00_008.insv"))
        assertFalse(regex.matches("VID_20250301_101500_00_009.insv"))
        assertNull(Insta360Files.originalPatternFor("VID_20250301_101500_00_008.insv"))
        assertNull(Insta360Files.originalPatternFor("LRV_kaputt.lrv"))
    }

    @Test
    fun selectionCoversAllCameraExtensions() {
        val sel = Insta360Files.selection("media_type", "_display_name", 1, 3)
        assertEquals(
            "(media_type NOT IN (1, 3) AND (lower(_display_name) LIKE '%.insv' OR lower(_display_name) LIKE '%.insp' OR lower(_display_name) LIKE '%.lrv'))",
            sel,
        )
    }

    @Test
    fun accessSignatureStaysStableWithoutAllFiles() {
        val a = MediaAccess(images = true, videos = true, partial = false, location = true)
        assertEquals("img=1;vid=1;partial=0;loc=1", a.signature)
        val b = a.copy(allFiles = true)
        assertEquals("img=1;vid=1;partial=0;loc=1;all=1", b.signature)
        assertEquals(b, MediaAccess.parse(b.signature))
        assertEquals(a, MediaAccess.parse(a.signature))
    }
}
