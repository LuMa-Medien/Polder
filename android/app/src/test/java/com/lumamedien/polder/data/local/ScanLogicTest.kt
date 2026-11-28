package com.lumamedien.polder.data.local

import com.lumamedien.polder.data.model.CategoryRef
import com.lumamedien.polder.data.model.LocalBackupState
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class ScanLogicTest {

    private val full = MediaAccess(images = true, videos = true, partial = false, location = true)
    private val partial = MediaAccess(images = false, videos = false, partial = true, location = true)
    private val cat = CategoryRef("camera", "Kamera")

    private fun row(id: Long = 1, size: Long = 100, modified: Long = 1_000, generation: Long = 5, favorite: Boolean = false) = MediaStoreRow(
        id = id, volume = "external_primary", uri = "content://media/external/images/media/$id", isVideo = false,
        relativePath = "DCIM/Camera/", bucket = "Camera", owner = null, displayName = "IMG.jpg", mime = "image/jpeg",
        size = size, dateTaken = 900_000L, dateAdded = 900, dateModified = modified, generation = generation,
        width = 10, height = 10, orientation = 0, duration = null, favorite = favorite,
    )

    @Test
    fun accessSignatureRoundTrip() {
        assertEquals(partial, MediaAccess.parse(partial.signature))
        assertNull(MediaAccess.parse(null))
    }

    @Test
    fun fullScanAfterPermissionVolumeOrVersionChange() {
        val vols = setOf("external_primary")
        val key = ScanLogic.volumesKey(vols)
        assertFalse(ScanLogic.needsFullScan(false, "v", "v", full.signature, full, key, vols))
        // Teilzugriff → voll (K1): alte Fotos haben alte Generationen
        assertTrue(ScanLogic.needsFullScan(false, "v", "v", partial.signature, full, key, vols))
        assertTrue(ScanLogic.resetGenerations("v", "v", partial.signature, full))
        // SD-Karte wieder eingesteckt
        assertTrue(ScanLogic.needsFullScan(false, "v", "v", full.signature, full, key, vols + "1234-5678"))
        // neue MediaStore-Datenbank
        assertTrue(ScanLogic.needsFullScan(false, "v", "w", full.signature, full, key, vols))
        // erster Lauf
        assertTrue(ScanLogic.needsFullScan(false, null, "v", null, full, null, vols))
        assertTrue(ScanLogic.needsFullScan(true, "v", "v", full.signature, full, key, vols))
        // Teilzugriff: neu ausgewählte Fotos haben alte Generationen → stets voll
        assertTrue(ScanLogic.needsFullScan(false, "v", "v", partial.signature, partial, key, vols))
    }

    @Test
    fun locationGrantDetected() {
        val noLoc = full.copy(location = false)
        assertTrue(ScanLogic.locationGranted(noLoc.signature, full))
        assertFalse(ScanLogic.locationGranted(full.signature, full))
        assertFalse(ScanLogic.locationGranted(null, full))
    }

    @Test
    fun vanishedOnlyFromMountedVolumes() {
        // Zeilen einer ausgehängten SD-Karte sind gar nicht in „known“ → bleiben erhalten
        assertEquals(listOf(3L), ScanLogic.vanished(listOf(1L, 2L, 3L), setOf(1L, 2L)))
        assertEquals(emptyList<Long>(), ScanLogic.vanished(emptyList(), setOf(1L)))
    }

    @Test
    fun mergeNewRow() {
        val e = ScanLogic.merge(null, row(), cat, now = 5_000)!!
        assertEquals(LocalBackupState.NEW, e.backupState)
        assertNull(e.sha256)
        assertEquals("camera", e.categoryKey)
        assertEquals(900_000L, e.takenAt)
    }

    @Test
    fun unchangedRowIsNotRewritten() {
        val first = ScanLogic.merge(null, row(), cat, now = 5_000_000)!!
        val hashed = first.copy(sha256 = "abc", hashedSize = 100, hashedDateModified = 1_000, cloudMediaId = "c", backupState = LocalBackupState.UPLOADED)
        assertNull(ScanLogic.merge(hashed, row(), cat, now = 9_000_000))
    }

    @Test
    fun metadataChangeKeepsHashAndLink() {
        val old = ScanLogic.merge(null, row(), cat, now = 5_000_000)!!
            .copy(sha256 = "abc", hashedSize = 100, hashedDateModified = 1_000, cloudMediaId = "c", backupState = LocalBackupState.UPLOADED)
        val e = ScanLogic.merge(old, row(generation = 9, favorite = true), cat, now = 9_000_000)!!
        assertEquals("abc", e.sha256)
        assertEquals("c", e.cloudMediaId)
        assertEquals(LocalBackupState.UPLOADED, e.backupState)
        assertTrue(e.isFavorite)
    }

    @Test
    fun contentChangeResetsHashAndLink() {
        val old = ScanLogic.merge(null, row(), cat, now = 5_000_000)!!
            .copy(sha256 = "abc", hashedSize = 100, hashedDateModified = 1_000, cloudMediaId = "c", backupState = LocalBackupState.UPLOADED)
        val e = ScanLogic.merge(old, row(size = 101, generation = 9), cat, now = 9_000_000)!!
        assertNull(e.sha256)
        assertNull(e.cloudMediaId)
        assertEquals(LocalBackupState.NEW, e.backupState)
    }

    @Test
    fun appFavoriteSurvivesRescanUntilMediaStoreChanges() {
        val seen = ScanLogic.merge(null, row(favorite = false), cat, now = 5_000_000)!!
        // In der App als Favorit markiert (LocalFavoriteStore schreibt nur is_favorite)
        val marked = seen.copy(isFavorite = true)
        // Erneuter Scan, MediaStore unverändert (auch nach anderer Metadatenänderung): Markierung bleibt
        assertNull(ScanLogic.merge(marked, row(favorite = false), cat, now = 9_000_000))
        assertTrue(ScanLogic.merge(marked, row(favorite = false, generation = 9), cat, now = 9_000_000)!!.isFavorite)
        // In der System-Galerie geändert → MediaStore-Wert gilt
        val external = ScanLogic.merge(marked, row(favorite = true, generation = 10), cat, now = 9_000_000)!!
        assertTrue(external.isFavorite)
        assertTrue(external.mediastoreFavorite)
        val removed = ScanLogic.merge(external, row(favorite = false, generation = 11), cat, now = 9_500_000)!!
        assertFalse(removed.isFavorite)
        // In der App entfernt, MediaStore sagt weiter „Favorit“ → bleibt entfernt
        val unmarked = external.copy(isFavorite = false)
        assertFalse(ScanLogic.merge(unmarked, row(favorite = true, generation = 12), cat, now = 9_600_000)!!.isFavorite)
    }

    @Test
    fun sameSecondEditIsDetected() {
        // Zeile wurde in derselben Sekunde gesehen, in der die Datei geschrieben wurde (mtime 1000 s, Scan 1000,5 s)
        val old = ScanLogic.merge(null, row(), cat, now = 1_000_500)!!
            .copy(sha256 = "abc", hashedSize = 100, hashedDateModified = 1_000, cloudMediaId = "c", backupState = LocalBackupState.UPLOADED)
        val e = ScanLogic.merge(old, row(generation = 6), cat, now = 1_001_000)
        assertNotNull(e)
        assertNull(e!!.sha256)
        // Ältere Datei: nur Metadaten → Hash bleibt
        val older = old.copy(lastSeenScan = 9_000_000)
        assertEquals("abc", ScanLogic.merge(older, row(generation = 6), cat, now = 9_500_000)!!.sha256)
    }
}
