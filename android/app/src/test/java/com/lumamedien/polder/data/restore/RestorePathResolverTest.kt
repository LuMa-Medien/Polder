package com.lumamedien.polder.data.restore

import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

class RestorePathResolverTest {

    private fun device(path: String?, bucket: String? = null, name: String? = "IMG_1.jpg", primary: Boolean = true) =
        RestoreSource("device", path, bucket, name, null, primary)

    private fun input(vararg sources: RestoreSource, video: Boolean = false, esm: Boolean = false, album: String? = null) =
        RestoreInput("m1", video, "jpg", sources.toList(), album, 2019, esm)

    @Test
    fun cameraFolderViaImages() {
        val plan = RestorePathResolver.plan(input(device("DCIM/Camera/", "Camera")))
        assertEquals(RestoreTarget.MediaStoreTarget(TargetCollection.IMAGES, "DCIM/Camera/"), plan.target)
        assertEquals("IMG_1.jpg", plan.displayName)
    }

    @Test
    fun primaryWinsOverOthers() {
        val plan = RestorePathResolver.plan(
            input(device("Pictures/Other/", name = "b.jpg", primary = false), device("DCIM/Camera/", name = "a.jpg", primary = true)),
        )
        assertEquals("DCIM/Camera/", plan.target.relativePath)
        assertEquals("a.jpg", plan.displayName)
    }

    @Test
    fun downloadUsesDownloadsCollection() {
        val plan = RestorePathResolver.plan(input(device("Download/Foo")))
        assertEquals(RestoreTarget.MediaStoreTarget(TargetCollection.DOWNLOADS, "Download/Foo/"), plan.target)
    }

    @Test
    fun videoInMovies() {
        val plan = RestorePathResolver.plan(input(device("Movies/Clips/"), video = true))
        assertEquals(RestoreTarget.MediaStoreTarget(TargetCollection.VIDEO, "Movies/Clips/"), plan.target)
    }

    @Test
    fun imageInMoviesFallsBack() {
        val plan = RestorePathResolver.plan(input(device("Movies/Stills/", "Stills")))
        assertEquals(RestoreTarget.MediaStoreTarget(TargetCollection.IMAGES, "Pictures/Stills/"), plan.target)
    }

    @Test
    fun androidMediaNeedsAllFilesAccess() {
        val src = device("Android/media/com.whatsapp/WhatsApp/Media/WhatsApp Images/", "WhatsApp Images")
        assertEquals(
            RestoreTarget.MediaStoreTarget(TargetCollection.IMAGES, "Pictures/WhatsApp Images/"),
            RestorePathResolver.plan(input(src)).target,
        )
        assertEquals(
            RestoreTarget.DirectFile("Android/media/com.whatsapp/WhatsApp/Media/WhatsApp Images/"),
            RestorePathResolver.plan(input(src, esm = true)).target,
        )
    }

    @Test
    fun nonStandardTopLevel() {
        val src = device("Telegram/Telegram Images/", null)
        assertEquals(
            RestoreTarget.MediaStoreTarget(TargetCollection.IMAGES, "Pictures/Polder/"),
            RestorePathResolver.plan(input(src)).target,
        )
        assertEquals(RestoreTarget.DirectFile("Telegram/Telegram Images/"), RestorePathResolver.plan(input(src, esm = true)).target)
    }

    @Test
    fun fallbackUsesAlbumWithoutBucket() {
        val plan = RestorePathResolver.plan(input(device("Android/media/x/", null), album = "Urlaub"))
        assertEquals("Pictures/Urlaub/", plan.target.relativePath)
    }

    @Test
    fun takeoutGoesToGoogleImport() {
        val takeout = RestoreSource("google_takeout", null, null, "IMG_2.jpg", "Urlaub 2019", true)
        assertEquals("Pictures/Google-Import/Urlaub 2019/", RestorePathResolver.plan(input(takeout)).target.relativePath)
        val noAlbum = RestoreSource("google_takeout", null, null, "IMG_3.jpg", null, true)
        assertEquals("Pictures/Google-Import/2019/", RestorePathResolver.plan(input(noAlbum)).target.relativePath)
    }

    @Test
    fun caseOfTopLevelNormalized() {
        assertEquals("DCIM/Camera/", RestorePathResolver.plan(input(device("dcim/Camera"))).target.relativePath)
    }

    @Test
    fun normalizeAndSanitize() {
        assertEquals("DCIM/Camera/", RestorePathResolver.normalizePath("/DCIM//Camera/../"))
        assertEquals(null, RestorePathResolver.normalizePath("  "))
        assertEquals("a_b_c.jpg", RestorePathResolver.sanitizeFileName("a/b:c.jpg"))
        assertEquals("Datei", RestorePathResolver.sanitizeFileName("..."))
    }

    @Test
    fun sanitizeRemovesDeceptiveCharsAndLimitsBytes() {
        // Bidi-Umkehr (U+202E) würde "foto\u202Egpj.exe" als "fotoexe.jpg" anzeigen
        assertEquals("fotogpj.exe", RestorePathResolver.sanitizeFileName("foto\u202Egpj.exe"))
        val long = "ä".repeat(200) + ".jpg"
        val name = RestorePathResolver.sanitizeFileName(long)
        assertTrue(name.toByteArray(Charsets.UTF_8).size <= 180)
        assertTrue(name.endsWith(".jpg"))
    }

    @Test
    fun missingFilenameUsesIdAndExt() {
        val plan = RestorePathResolver.plan(input(device("DCIM/Camera/", name = null)))
        assertEquals("m1.jpg", plan.displayName)
    }

    @Test
    fun uniqueNames() {
        val existing = setOf("IMG.jpg", "IMG (1).jpg")
        assertEquals("IMG (2).jpg", RestorePathResolver.uniqueName("IMG.jpg") { it in existing })
        assertEquals("new.jpg", RestorePathResolver.uniqueName("new.jpg") { it in existing })
        assertEquals("noext (1)", RestorePathResolver.uniqueName("noext") { it == "noext" })
    }
}
