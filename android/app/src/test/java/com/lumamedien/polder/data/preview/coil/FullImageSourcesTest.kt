package com.lumamedien.polder.data.preview.coil

import com.lumamedien.polder.data.preview.coil.FullImageSource.Local
import com.lumamedien.polder.data.preview.coil.FullImageSource.Remote
import com.lumamedien.polder.data.remote.ApiUrls
import org.junit.Assert.assertEquals
import org.junit.Test

class FullImageSourcesTest {

    private fun req(cloudId: String? = "m1", uri: String? = "content://media/1", mime: String? = "image/jpeg", raw: Boolean = false, large: Boolean = false) =
        FullImageRequest(cloudId, uri, mime, raw, large)

    @Test
    fun localFirstThenOriginal() {
        // Lokale Datei gelöscht / Teilzugriff entzogen → Original vom Server (M8)
        assertEquals(listOf(Local("content://media/1"), Remote(ApiUrls.original("m1"))), FullImageSources.candidates(req()))
    }

    @Test
    fun localOnlyHasNoRemote() {
        assertEquals(listOf(Local("content://media/1")), FullImageSources.candidates(req(cloudId = null)))
    }

    @Test
    fun cloudOnlyLoadsOriginal() {
        assertEquals(listOf(Remote(ApiUrls.original("m1"))), FullImageSources.candidates(req(uri = null)))
    }

    @Test
    fun heicWithoutLocalPrefersLargeThenOriginal() {
        assertEquals(
            listOf(Remote(ApiUrls.preview("m1", "large")), Remote(ApiUrls.original("m1"))),
            FullImageSources.candidates(req(uri = null, mime = "image/heic", large = true)),
        )
    }

    @Test
    fun rawNeverFallsBackToUndecodableOriginal() {
        assertEquals(
            listOf(Remote(ApiUrls.preview("m1", "large")), Local("content://media/1")),
            FullImageSources.candidates(req(mime = "image/x-sony-arw", raw = true, large = true)),
        )
    }
}
