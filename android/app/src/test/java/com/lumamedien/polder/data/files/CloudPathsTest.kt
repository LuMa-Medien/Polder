package com.lumamedien.polder.data.files

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class CloudPathsTest {

    @Test
    fun forbiddenCharactersAreReplaced() {
        // alle neun Zeichen aus dem Konzept: / \ : * ? " < > |
        assertEquals("a_b_c_d_e_f_g_h_i_j.txt", CloudPaths.sanitizeName("a/b\\c:d*e?f\"g<h>i|j.txt"))
        assertEquals("_________", CloudPaths.sanitizeName("/\\:*?\"<>|"))
        assertEquals("a_b", CloudPaths.sanitizeName("a|b"))
        assertEquals("x_y", CloudPaths.sanitizeName("x>y"))
        assertEquals("x_y", CloudPaths.sanitizeName("x<y"))
        assertEquals("x_y", CloudPaths.sanitizeName("x\"y"))
        assertEquals("x_y", CloudPaths.sanitizeName("x?y"))
        assertEquals("x_y", CloudPaths.sanitizeName("x*y"))
        assertEquals("x_y", CloudPaths.sanitizeName("x:y"))
        assertEquals("x_y", CloudPaths.sanitizeName("x\\y"))
        assertEquals("x_y", CloudPaths.sanitizeName("x/y"))
    }

    @Test
    fun controlCharactersAreReplaced() {
        assertEquals("a_b_c", CloudPaths.sanitizeName("a\u0000b\u001Fc"))
        assertEquals("a_b", CloudPaths.sanitizeName("a\u007Fb"))
        assertEquals("a_b", CloudPaths.sanitizeName("a\nb"))
    }

    @Test
    fun unusableNamesGetFallback() {
        assertEquals("_", CloudPaths.sanitizeName(""))
        assertEquals("_", CloudPaths.sanitizeName("   "))
        assertEquals("_", CloudPaths.sanitizeName("."))
        assertEquals("_", CloudPaths.sanitizeName(".."))
        assertEquals("_", CloudPaths.sanitizeName(null))
        assertEquals("Datei", CloudPaths.sanitizeName("..", "Datei"))
    }

    @Test
    fun normalNamesStayUnchanged() {
        assertEquals("Rechnung März 2026 (final).pdf", CloudPaths.sanitizeName("Rechnung März 2026 (final).pdf"))
        assertEquals(".hidden", CloudPaths.sanitizeName(".hidden"))
        assertEquals("名前.txt", CloudPaths.sanitizeName("名前.txt"))
    }

    @Test
    fun surroundingWhitespaceIsTrimmed() {
        assertEquals("a.txt", CloudPaths.sanitizeName("  a.txt \t"))
    }

    @Test
    fun deceptiveUnicodeIsRemoved() {
        assertEquals("fotogpj.exe", CloudPaths.sanitizeName("foto‮gpj.exe"))
    }

    @Test
    fun longNamesAreCutByBytesKeepingExtension() {
        val name = "ä".repeat(300) + ".pdf"
        val out = CloudPaths.sanitizeName(name)
        assertTrue(out.toByteArray(Charsets.UTF_8).size <= CloudPaths.MAX_NAME_BYTES)
        assertTrue(out.endsWith(".pdf"))
        assertFalse(out.contains('/'))
    }

    @Test
    fun splitRelative() {
        assertEquals(listOf("Fotos", "2026") to "a.pdf", CloudPaths.splitRelative("Fotos/2026/a.pdf"))
        assertEquals(emptyList<String>() to "a.pdf", CloudPaths.splitRelative("a.pdf"))
        assertEquals(emptyList<String>() to "", CloudPaths.splitRelative(""))
        assertEquals(listOf("x") to "y", CloudPaths.splitRelative("/x//y"))
    }

    @Test
    fun targetPathFollowsConcept() {
        val t = CloudPaths.targetFor("Galaxy S24", "Download", "Rechnungen/2026/Miete: Mai.pdf")
        assertEquals("Geräte/Galaxy S24/Download/Rechnungen/2026", t.dirPath)
        assertEquals("Miete_ Mai.pdf", t.fileName)
    }

    @Test
    fun fileDirectlyInFolderGoesToFolderRoot() {
        val t = CloudPaths.targetFor("Pixel", "Dokumente", "a.txt")
        assertEquals("Geräte/Pixel/Dokumente", t.dirPath)
        assertEquals("a.txt", t.fileName)
    }

    @Test
    fun deviceAndFolderNamesAreSanitizedToo() {
        assertEquals("Geräte/Max_s Handy/A_B", CloudPaths.folderRoot("Max/s Handy", "A:B"))
        assertEquals("Geräte/Android/Ordner", CloudPaths.folderRoot("", ""))
    }

    @Test
    fun folderNamesAreMadeUnique() {
        assertEquals("Download", CloudPaths.uniqueName("Download", emptyList()))
        assertEquals("Download (2)", CloudPaths.uniqueName("Download", listOf("Download")))
        assertEquals("download (3)", CloudPaths.uniqueName("download", listOf("Download", "download (2)")))
        assertEquals("Dokumente", CloudPaths.uniqueName("Dokumente", listOf("Download")))
    }
}
