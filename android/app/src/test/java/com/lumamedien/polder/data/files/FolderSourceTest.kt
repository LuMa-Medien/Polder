package com.lumamedien.polder.data.files

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class FolderSourceTest {

    @Test
    fun existingSafTreeStaysTree() {
        val tree = "content://com.android.externalstorage.documents/tree/primary%3ADocuments"
        val source = FolderSources.parse(tree)
        assertEquals(FolderSource.Tree(tree), source)
        // Gespeicherter Wert unverändert – bestehende Ordner laufen weiter wie bisher
        assertEquals(tree, source.stored)
    }

    @Test
    fun fileUriIsLocalPath() {
        assertEquals(FolderSource.LocalPath("/storage/emulated/0/Download"), FolderSources.parse("file:///storage/emulated/0/Download"))
    }

    @Test
    fun localPathStoresFileUri() {
        assertEquals("file:///storage/emulated/0/Download", FolderSource.LocalPath("/storage/emulated/0/Download").stored)
    }

    @Test
    fun specialCharactersRoundTrip() {
        val path = "/storage/emulated/0/Download/Ä b%c?d#e;f:g [1] (2) +&=ß"
        val uri = FolderSources.fileUri(path)
        assertTrue(uri, uri.startsWith("file:///storage/emulated/0/Download/"))
        // Kein roher Sonderfall, der den URI zerlegen würde
        assertTrue(uri, !uri.contains(' ') && !uri.contains('#') && !uri.contains('?') && !uri.contains("Ä"))
        assertEquals(path, FolderSources.pathFromFileUri(uri))
        assertEquals(FolderSource.LocalPath(path), FolderSources.parse(FolderSource.LocalPath(path).stored))
    }

    @Test
    fun nonFileUrisHaveNoPath() {
        assertNull(FolderSources.pathFromFileUri("content://x/tree/primary%3ADownload"))
        assertNull(FolderSources.pathFromFileUri("/storage/emulated/0/Download"))
        assertNull(FolderSources.pathFromFileUri("file:relative/path"))
        assertNull(FolderSources.pathFromFileUri("file:///bad%zz"))
    }

    @Test
    fun brokenFileUriFallsBackToTree() {
        // Lieber als (nicht erreichbarer) SAF-Ordner behandeln als abstürzen
        assertEquals(FolderSource.Tree("file:///bad%zz"), FolderSources.parse("file:///bad%zz"))
    }
}
