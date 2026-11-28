package com.lumamedien.polder.data.share

import com.lumamedien.polder.data.remote.ApiException
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.IOException
import java.net.ConnectException
import java.net.SocketTimeoutException
import java.net.UnknownHostException

class SharePolicyTest {

    private val mib = 1024L * 1024
    private val plenty = 100L * 1024 * mib

    @Test
    fun localOnlyIsSharedAtOnce() {
        assertEquals(ShareCheck.Ok(0, 0L), SharePolicy.decide(10, emptyList(), false, plenty))
    }

    @Test
    fun fewSmallDownloadsNeedNoQuestion() {
        assertEquals(ShareCheck.Ok(3, 6 * mib), SharePolicy.decide(3, listOf(mib, 2 * mib, 3 * mib), false, plenty))
    }

    @Test
    fun manyDownloadsAskFirst() {
        val sizes = List(SharePolicy.CONFIRM_DOWNLOADS) { 1L }
        assertEquals(ShareCheck.NeedsConfirmation(8, 8L), SharePolicy.decide(8, sizes, false, plenty))
        assertTrue(SharePolicy.decide(7, sizes.drop(1), false, plenty) is ShareCheck.Ok)
    }

    @Test
    fun bigDownloadsAskFirst() {
        val c = SharePolicy.decide(1, listOf(SharePolicy.CONFIRM_BYTES), false, plenty)
        assertEquals(ShareCheck.NeedsConfirmation(1, SharePolicy.CONFIRM_BYTES), c)
        assertTrue(SharePolicy.decide(1, listOf(SharePolicy.CONFIRM_BYTES - 1), false, plenty) is ShareCheck.Ok)
    }

    @Test
    fun videoDownloadAsksEvenIfSizeIsUnknown() {
        assertEquals(ShareCheck.NeedsConfirmation(1, 0L), SharePolicy.decide(1, listOf(0L), true, plenty))
        // ein Video, das schon lokal liegt, löst keine Rückfrage aus
        assertTrue(SharePolicy.decide(1, emptyList(), true, plenty) is ShareCheck.Ok)
    }

    @Test
    fun tooManyItemsAreRefused() {
        assertEquals(
            ShareCheck.TooMany(SharePolicy.MAX_ITEMS + 1, SharePolicy.MAX_ITEMS),
            SharePolicy.decide(SharePolicy.MAX_ITEMS + 1, emptyList(), false, plenty),
        )
        assertTrue(SharePolicy.decide(SharePolicy.MAX_ITEMS, emptyList(), false, plenty) is ShareCheck.Ok)
    }

    @Test
    fun notEnoughSpaceIncludesTheReserve() {
        val need = 500 * mib
        assertEquals(
            ShareCheck.NotEnoughSpace(need, need),
            SharePolicy.decide(1, listOf(need), false, need),
        )
        // genau Download + Reserve reicht
        assertTrue(SharePolicy.decide(1, listOf(need), false, need + SharePolicy.SPACE_RESERVE) is ShareCheck.NeedsConfirmation)
        // ohne Downloads spielt der freie Platz keine Rolle
        assertTrue(SharePolicy.decide(2, emptyList(), false, 0L) is ShareCheck.Ok)
    }

    @Test
    fun nothingShareableIsReported() {
        assertEquals(ShareCheck.NothingToShare, SharePolicy.decide(0, emptyList(), false, plenty))
        assertEquals(ShareCheck.NothingToShare, SharePolicy.decide(3, emptyList(), false, plenty, shareable = 0))
    }

    @Test
    fun failuresAreClassified() {
        assertEquals(ShareFailure.OFFLINE, SharePolicy.classify(UnknownHostException("x")))
        assertEquals(ShareFailure.OFFLINE, SharePolicy.classify(ConnectException("x")))
        assertEquals(ShareFailure.OFFLINE, SharePolicy.classify(SocketTimeoutException("x")))
        assertEquals(ShareFailure.FAILED, SharePolicy.classify(IOException("Download unvollständig")))
        assertEquals(ShareFailure.NO_SPACE, SharePolicy.classify(IOException("write failed: ENOSPC (No space left on device)")))
        assertEquals(ShareFailure.NO_SPACE, SharePolicy.classify(IOException("x", IOException("No space left on device"))))
        assertEquals(ShareFailure.NO_SPACE, SharePolicy.classify(NotEnoughSpaceException(10, 5)))
        assertEquals(ShareFailure.FAILED, SharePolicy.classify(IllegalStateException("x")))
        assertEquals(ShareFailure.UNAUTHORIZED, SharePolicy.classify(ApiException(ApiException.UNAUTHORIZED, 401, "nein")))
        assertEquals(ShareFailure.UNAUTHORIZED, SharePolicy.classify(ApiException(ApiException.FORBIDDEN, 403, "nein")))
        assertEquals(ShareFailure.SERVER_UNAVAILABLE, SharePolicy.classify(ApiException(ApiException.STORAGE_UNAVAILABLE, 503, "weg")))
        assertEquals(ShareFailure.SERVER_UNAVAILABLE, SharePolicy.classify(ApiException(ApiException.INSUFFICIENT_STORAGE, 507, "voll")))
        assertEquals(ShareFailure.FAILED, SharePolicy.classify(ApiException(ApiException.NOT_FOUND, 404, "weg")))
    }

    @Test
    fun onlyContentUrisMayBeShared() {
        assertTrue(ShareUris.isShareableScheme("content"))
        assertTrue(ShareUris.isShareableScheme("CONTENT"))
        assertFalse(ShareUris.isShareableScheme("file"))
        assertFalse(ShareUris.isShareableScheme(null))
        assertFalse(ShareUris.isShareableScheme(""))
    }

    @Test
    fun limitsAreSane() {
        assertTrue(SharePolicy.MAX_CACHE_BYTES > SharePolicy.CONFIRM_BYTES)
        assertEquals(500, SharePolicy.MAX_ITEMS)
    }
}
