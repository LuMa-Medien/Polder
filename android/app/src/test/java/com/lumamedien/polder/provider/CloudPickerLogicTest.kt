package com.lumamedien.polder.provider

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class CloudPickerLogicTest {

    @Test
    fun collectionIdIsStableAndAccountSpecific() {
        val a = CloudPickerLogic.collectionId(1, "a@example.com")
        assertEquals(a, CloudPickerLogic.collectionId(1, " A@Example.com "))
        assertNotEquals(a, CloudPickerLogic.collectionId(2, "a@example.com"))
        assertNotEquals(a, CloudPickerLogic.collectionId(1, "b@example.com"))
        assertEquals(16, a.length)
        assertTrue(a.all { it in '0'..'9' || it in 'a'..'f' })
    }

    @Test
    fun collectionIdWithoutAccountIsStillDefined() {
        assertEquals(16, CloudPickerLogic.collectionId(null, null).length)
    }

    @Test
    fun collectionIdChangedWithVersionSoThePickerReloadsOnce() {
        // Kennung der Fassung 1 (ohne Fassung im Ausgangswert): muss sich ändern, damit die Bildauswahl neu lädt
        val legacy = java.security.MessageDigest.getInstance("SHA-256").digest("polder:1:a@example.com".toByteArray())
            .take(8).joinToString("") { String.format(java.util.Locale.ROOT, "%02x", it.toInt() and 0xff) }
        assertEquals(2, CloudPickerLogic.COLLECTION_VERSION)
        assertNotEquals(legacy, CloudPickerLogic.collectionId(1, "a@example.com"))
        assertEquals(CloudPickerLogic.collectionId(1, "a@example.com"), CloudPickerLogic.collectionId(1, "a@example.com"))
    }

    @Test
    fun mediaStoreUriOnlyForConsistentMediaStoreUris() {
        assertEquals(
            "content://media/external_primary/images/media/42",
            CloudPickerLogic.mediaStoreUri(42, "content://media/external_primary/images/media/42"),
        )
        assertEquals("content://media/external/video/media/7", CloudPickerLogic.mediaStoreUri(7, "content://media/external/video/media/7"))
        assertEquals("content://media/1234-abcd/file/9", CloudPickerLogic.mediaStoreUri(9, "content://media/1234-abcd/file/9"))
        // Abfrage/Fragment entfernt
        assertEquals(
            "content://media/external_primary/images/media/42",
            CloudPickerLogic.mediaStoreUri(42, "content://media/external_primary/images/media/42?requireOriginal=1"),
        )
        // keine lokale Kopie / widersprüchlich / fremde Authority / nicht numerisch → null
        assertNull(CloudPickerLogic.mediaStoreUri(null, "content://media/external/images/media/42"))
        assertNull(CloudPickerLogic.mediaStoreUri(42, null))
        assertNull(CloudPickerLogic.mediaStoreUri(0, "content://media/external/images/media/0"))
        assertNull(CloudPickerLogic.mediaStoreUri(43, "content://media/external/images/media/42"))
        assertNull(CloudPickerLogic.mediaStoreUri(42, "content://com.example.files/external/images/media/42"))
        assertNull(CloudPickerLogic.mediaStoreUri(42, "file:///sdcard/DCIM/42"))
        assertNull(CloudPickerLogic.mediaStoreUri(42, "content://media/external/images/media/abc"))
        assertNull(CloudPickerLogic.mediaStoreUri(42, "content://media/external/audio/media/42"))
        assertNull(CloudPickerLogic.mediaStoreUri(42, "content://media/external/images/media/42/thumb"))
    }

    @Test
    fun pageSizeIsBounded() {
        assertEquals(CloudPickerLogic.DEFAULT_PAGE_SIZE, CloudPickerLogic.pageSize(0))
        assertEquals(CloudPickerLogic.DEFAULT_PAGE_SIZE, CloudPickerLogic.pageSize(-5))
        assertEquals(100, CloudPickerLogic.pageSize(100))
        assertEquals(CloudPickerLogic.MAX_PAGE_SIZE, CloudPickerLogic.pageSize(1_000_000))
    }

    @Test
    fun pageTokens() {
        assertEquals(0, CloudPickerLogic.pageOffset(null))
        assertEquals(0, CloudPickerLogic.pageOffset("müll"))
        assertEquals(0, CloudPickerLogic.pageOffset("o:-4"))
        assertEquals(0, CloudPickerLogic.pageOffset("o:x"))
        assertEquals(1500, CloudPickerLogic.pageOffset("o:1500"))
        assertEquals("o:1000", CloudPickerLogic.nextPageToken(500, 500, 500))
        assertNull(CloudPickerLogic.nextPageToken(500, 499, 500))
        assertEquals(1000, CloudPickerLogic.pageOffset(CloudPickerLogic.nextPageToken(500, 500, 500)))
    }

    @Test
    fun standardMimeExtension() {
        assertEquals(1, CloudPickerLogic.standardMimeExtension("image/gif"))
        assertEquals(1, CloudPickerLogic.standardMimeExtension("Image/GIF"))
        assertEquals(0, CloudPickerLogic.standardMimeExtension("image/jpeg"))
        assertEquals(0, CloudPickerLogic.standardMimeExtension(null))
    }

    @Test
    fun sampleSize() {
        assertEquals(1, ThumbMath.inSampleSize(400, 300, 400, 300))
        assertEquals(1, ThumbMath.inSampleSize(400, 300, 500, 500))
        assertEquals(2, ThumbMath.inSampleSize(800, 600, 400, 300))
        assertEquals(4, ThumbMath.inSampleSize(1600, 1200, 400, 300))
        assertEquals(1, ThumbMath.inSampleSize(1600, 1200, 1200, 1000))
        assertEquals(1, ThumbMath.inSampleSize(0, 100, 10, 10))
        assertEquals(1, ThumbMath.inSampleSize(100, 100, 0, 10))
    }

    // ---- Vorschau-Größen ----

    @Test
    fun previewKindThumbForGridAndExplicitThumbnail() {
        // Raster: ausdrücklich angefragt oder kleine Anfrage
        assertEquals(PreviewKind.THUMB, PreviewMath.kind(true, 1080, 2340))
        assertEquals(PreviewKind.THUMB, PreviewMath.kind(false, 360, 360))
        assertEquals(PreviewKind.THUMB, PreviewMath.kind(false, PreviewMath.THUMB_MAX_REQUEST, 100))
        // „Vorschau anzeigen“: Bildschirmgröße, ungültig oder „Originalgröße“ (negativ) → groß
        assertEquals(PreviewKind.FULL, PreviewMath.kind(false, 1080, 2340))
        assertEquals(PreviewKind.FULL, PreviewMath.kind(false, PreviewMath.THUMB_MAX_REQUEST + 1, 10))
        assertEquals(PreviewKind.FULL, PreviewMath.kind(false, 0, 0))
        assertEquals(PreviewKind.FULL, PreviewMath.kind(false, Int.MIN_VALUE, Int.MIN_VALUE))
    }

    @Test
    fun fullEdgeIsSteppedAndBounded() {
        assertEquals(2560, PreviewMath.fullEdge(1080, 2340)) // 2340 → 2560 (Stufe 256, Obergrenze)
        assertEquals(1536, PreviewMath.fullEdge(1440, 1000)) // 1440 → 1536
        assertEquals(1024, PreviewMath.fullEdge(1024, 1024)) // genau auf der Stufe
        assertEquals(PreviewMath.MIN_FULL_EDGE, PreviewMath.fullEdge(600, 400))
        assertEquals(PreviewMath.MAX_FULL_EDGE, PreviewMath.fullEdge(8000, 6000))
        assertEquals(PreviewMath.MAX_FULL_EDGE, PreviewMath.fullEdge(Int.MAX_VALUE, 1)) // kein Überlauf
        assertEquals(PreviewMath.DEFAULT_FULL_EDGE, PreviewMath.fullEdge(0, -1))
        // ähnliche Anfragen treffen dieselbe Cache-Datei
        assertEquals(PreviewMath.fullEdge(1300, 900), PreviewMath.fullEdge(1500, 1100))
    }

    @Test
    fun fitWithinKeepsAspectAndNeverUpscales() {
        assertEquals(Pair(2560, 1920), PreviewMath.fitWithin(4000, 3000, 2560))
        assertEquals(Pair(1920, 2560), PreviewMath.fitWithin(3000, 4000, 2560))
        assertEquals(Pair(800, 600), PreviewMath.fitWithin(800, 600, 2560))
        assertEquals(Pair(2560, 1), PreviewMath.fitWithin(100_000, 10, 2560)) // nie 0
        assertNull(PreviewMath.fitWithin(0, 100, 2560))
        assertNull(PreviewMath.fitWithin(100, 100, 0))
    }

    @Test
    fun sampleSizeForFullPreview() {
        // 12-MP-Bild auf 2560: Stufe 1 (4000/2 = 2000 < 2560); 48 MP (8000 × 6000) auf 1536: Stufe 4
        assertEquals(1, ThumbMath.inSampleSize(4000, 3000, 2560, 2560 * 3 / 4))
        assertEquals(4, ThumbMath.inSampleSize(8000, 6000, 1536, 1152))
    }

    @Test
    fun largePreviewOnlyForUndecodableOriginals() {
        // RAW (kein DNG) → große Vorschau, sofern vorhanden
        assertTrue(PreviewMath.preferLargePreview(true, true, "cr3", "image/x-canon-cr3", hasLocalCopy = true))
        assertFalse(PreviewMath.preferLargePreview(false, true, "cr3", "image/x-canon-cr3", hasLocalCopy = false))
        // DNG ist dekodierbar
        assertFalse(PreviewMath.preferLargePreview(true, true, "dng", "image/x-adobe-dng", hasLocalCopy = false))
        // HEIC nur ohne lokale Kopie
        assertTrue(PreviewMath.preferLargePreview(true, false, "heic", "image/heic", hasLocalCopy = false))
        assertFalse(PreviewMath.preferLargePreview(true, false, "heic", "image/heic", hasLocalCopy = true))
        // JPEG: Original
        assertFalse(PreviewMath.preferLargePreview(true, false, "jpg", "image/jpeg", hasLocalCopy = false))
    }

    @Test
    fun fullCacheNameContainsGenerationAndEdge() {
        assertEquals("abc-g42-p2048.jpg", PreviewMath.fullCacheName("abc", 42, 2048))
        assertNotEquals(PreviewMath.fullCacheName("abc", 42, 2048), PreviewMath.fullCacheName("abc", 43, 2048))
    }

    // ---- Cache-Aufräumen ----

    @Test
    fun cacheBelowLimitOnlyDropsStaleTempFiles() {
        val now = 1_000_000_000L
        val entries = listOf(
            CacheEntry("a.jpg", 10, now - 5),
            CacheEntry("b.jpg.1.tmp", 1, now - PreviewCachePolicy.STALE_TMP_MS - 1), // Rest eines Abbruchs
            CacheEntry("c.jpg.2.tmp", 1, now - 1_000), // wird gerade geschrieben
        )
        assertEquals(listOf("b.jpg.1.tmp"), PreviewCachePolicy.evictions(entries, now, maxBytes = 100, targetBytes = 50))
    }

    @Test
    fun cacheAboveLimitEvictsLeastRecentlyUsedDownToTarget() {
        val entries = listOf(
            CacheEntry("new.jpg", 40, 900),
            CacheEntry("old.jpg", 40, 100),
            CacheEntry("mid.jpg", 40, 500),
            CacheEntry("older.jpg", 40, 50),
        )
        // 160 > 100 → älteste zuerst, bis höchstens 70 übrig sind: older (120), old (80), mid (40)
        assertEquals(
            listOf("older.jpg", "old.jpg", "mid.jpg"),
            PreviewCachePolicy.evictions(entries, 10_000, maxBytes = 100, targetBytes = 70),
        )
    }

    @Test
    fun cacheNeverEvictsTheFileJustDelivered() {
        val entries = listOf(CacheEntry("just.jpg", 80, 1), CacheEntry("other.jpg", 80, 2))
        assertEquals(
            listOf("other.jpg"),
            PreviewCachePolicy.evictions(entries, 100, maxBytes = 100, targetBytes = 50, keep = setOf("just.jpg")),
        )
    }

    @Test
    fun cacheEvictionOrderIsStableForEqualTimes() {
        val entries = listOf(CacheEntry("b.jpg", 60, 1), CacheEntry("a.jpg", 60, 1))
        assertEquals(listOf("a.jpg"), PreviewCachePolicy.evictions(entries, 100, maxBytes = 100, targetBytes = 60))
    }

    // ---- Alben ----

    @Test
    fun albumIdsMapToFolders() {
        assertEquals(DocId.Album("u-1"), CloudPickerLogic.albumDir(DocId.Album("u-1").encode()))
        assertEquals(DocId.Album("a:b%c"), CloudPickerLogic.albumDir(DocId.Album("a:b%c").encode()))
        assertEquals(DocId.Category("camera", ""), CloudPickerLogic.albumDir(DocId.Category("camera", "Kamera").canonical().encode()))
        assertEquals(DocId.Category("other", "Urlaub"), CloudPickerLogic.albumDir(DocId.Category("other", "Urlaub").encode()))
        // frühere Favoriten-ID der Bildauswahl bleibt auflösbar
        assertEquals(DocId.Favorites, CloudPickerLogic.albumDir(CloudPickerLogic.LEGACY_FAVORITES_ALBUM_ID))
        assertEquals(DocId.Favorites, CloudPickerLogic.albumDir(DocId.Favorites.encode()))
        // keine Medien-Ordner: Personen, Zeitleiste, Medien, Unsinn, zusammengeführte Alben der Bildauswahl
        assertNull(CloudPickerLogic.albumDir(DocId.Person("p").encode()))
        assertNull(CloudPickerLogic.albumDir(DocId.Month(2024, 5).encode()))
        assertNull(CloudPickerLogic.albumDir(DocId.Media("m").encode()))
        assertNull(CloudPickerLogic.albumDir("Favorites"))
        assertNull(CloudPickerLogic.albumDir("Videos"))
        assertNull(CloudPickerLogic.albumDir(""))
        assertNull(CloudPickerLogic.albumDir(null))
    }

    @Test
    fun albumCoverPrefersVisibleServerCover() {
        assertEquals("srv", CloudPickerLogic.albumCover("srv", true, "new"))
        assertEquals("new", CloudPickerLogic.albumCover("srv", false, "new")) // Server-Cover archiviert/gelöscht
        assertEquals("new", CloudPickerLogic.albumCover(null, false, "new"))
        assertEquals("new", CloudPickerLogic.albumCover("", true, "new"))
        assertNull(CloudPickerLogic.albumCover(null, false, null))
    }

    @Test
    fun albumTitleFallback() {
        assertEquals("Urlaub", CloudPickerLogic.albumTitle(" Urlaub ", "Album"))
        assertEquals("Album", CloudPickerLogic.albumTitle("  ", "Album"))
        assertEquals("Album", CloudPickerLogic.albumTitle(null, "Album"))
    }

    // ---- Anfrage-Argumente ----

    @Test
    fun honoredArgsForMediaQueries() {
        // vollständige Synchronisierung mit Seiten
        assertEquals(
            CloudPickerLogic.Honored(albumId = false, syncGeneration = false, pageSize = true, pageToken = false),
            CloudPickerLogic.honoredForMedia(hasAlbumId = false, hasSyncGeneration = false, hasPageSize = true, hasPageToken = false),
        )
        // inkrementell: Stand muss als berücksichtigt gemeldet werden, sonst verwirft die Bildauswahl den Cursor
        assertTrue(CloudPickerLogic.honoredForMedia(false, true, true, true).syncGeneration)
        assertTrue(CloudPickerLogic.honoredForMedia(false, true, true, true).pageToken)
        // Album: Album-ID berücksichtigt, Stand nicht (Albuminhalt immer vollständig)
        val album = CloudPickerLogic.honoredForMedia(hasAlbumId = true, hasSyncGeneration = true, hasPageSize = false, hasPageToken = false)
        assertTrue(album.albumId)
        assertFalse(album.syncGeneration)
    }

    // ---- Video-Vorschau ----

    @Test
    fun playbackErrorsOnlyNetworkIsRetriable() {
        assertTrue(CloudPickerLogic.isRetriablePlaybackError(2001)) // Verbindung fehlgeschlagen
        assertTrue(CloudPickerLogic.isRetriablePlaybackError(2002)) // Zeitüberschreitung Verbindung
        assertTrue(CloudPickerLogic.isRetriablePlaybackError(1003)) // Zeitüberschreitung
        assertFalse(CloudPickerLogic.isRetriablePlaybackError(2004)) // HTTP-Status (404/403)
        assertFalse(CloudPickerLogic.isRetriablePlaybackError(2005)) // Datei fehlt
        assertFalse(CloudPickerLogic.isRetriablePlaybackError(3001)) // Format
        assertFalse(CloudPickerLogic.isRetriablePlaybackError(4001)) // Decoder
    }

    @Test
    fun videoDisplaySizeRespectsPixelRatio() {
        assertEquals(Pair(1920, 1080), CloudPickerLogic.videoDisplaySize(1920, 1080, 1f))
        assertEquals(Pair(1920, 1080), CloudPickerLogic.videoDisplaySize(1440, 1080, 4f / 3f)) // anamorph
        assertEquals(Pair(1080, 1920), CloudPickerLogic.videoDisplaySize(1080, 1920, 0f)) // ungültig → 1
        assertEquals(Pair(1080, 1920), CloudPickerLogic.videoDisplaySize(1080, 1920, Float.NaN))
        assertNull(CloudPickerLogic.videoDisplaySize(0, 1080, 1f))
    }
}
