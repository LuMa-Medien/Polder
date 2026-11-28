package com.lumamedien.polder.data.backup

import com.lumamedien.polder.data.remote.ApiErrorParser
import com.lumamedien.polder.data.remote.ApiException
import com.lumamedien.polder.data.remote.LocalFileException
import kotlinx.serialization.SerializationException
import org.junit.Assert.assertEquals
import org.junit.Test
import java.io.FileNotFoundException
import java.io.IOException
import java.net.SocketTimeoutException

class FailurePolicyTest {

    private fun api(status: Int, body: String? = null) = ApiErrorParser.parse(status, body)

    @Test
    fun authErrorsStop() {
        assertEquals(FailureAction.STOP, FailurePolicy.classify(api(401)))
        assertEquals(FailureAction.STOP, FailurePolicy.classify(api(403, """{"error":{"code":"account_blocked"}}""")))
    }

    @Test
    fun serverWideConditionsRetryTheRun() {
        assertEquals(FailureAction.RETRY_RUN, FailurePolicy.classify(api(503)))
        assertEquals(FailureAction.RETRY_RUN, FailurePolicy.classify(api(507)))
        assertEquals(FailureAction.RETRY_RUN, FailurePolicy.classify(api(429)))
    }

    @Test
    fun internalErrorOnlyFailsTheFile() {
        // H3: ein dauerhafter 500 einer Datei darf nicht alle anderen blockieren
        assertEquals(FailureAction.FAIL_ITEM, FailurePolicy.classify(api(500)))
        assertEquals(FailureAction.FAIL_ITEM, FailurePolicy.classify(api(502)))
        assertEquals(FailureAction.FAIL_ITEM, FailurePolicy.classify(api(422, """{"error":{"code":"validation_failed"}}""")))
        assertEquals(FailureAction.FAIL_ITEM, FailurePolicy.classify(SerializationException("kaputt")))
    }

    @Test
    fun localFileProblemsFailTheFile() {
        assertEquals(FailureAction.FAIL_ITEM, FailurePolicy.classify(LocalFileException("Datei kürzer als erwartet")))
        assertEquals(FailureAction.FAIL_ITEM, FailurePolicy.classify(FileNotFoundException("weg")))
        assertEquals(FailureAction.FAIL_ITEM, FailurePolicy.classify(SecurityException("kein Zugriff")))
        assertEquals(FailureAction.FAIL_ITEM, FailurePolicy.classify(IllegalArgumentException("Volume not found")))
    }

    @Test
    fun networkErrorsDeferTheFile() {
        assertEquals(FailureAction.DEFER_ITEM_RETRY_RUN, FailurePolicy.classify(IOException("reset")))
        assertEquals(FailureAction.DEFER_ITEM_RETRY_RUN, FailurePolicy.classify(SocketTimeoutException()))
    }

    @Test
    fun retryAfterOnlyForServerWideConditions() {
        assertEquals(120L, FailurePolicy.retryAfterSeconds(ApiErrorParser.parse(503, null, "120")))
        assertEquals(30L, FailurePolicy.retryAfterSeconds(ApiErrorParser.parse(429, null, " 30 ")))
        assertEquals(null, FailurePolicy.retryAfterSeconds(ApiErrorParser.parse(500, null, "120")))
        assertEquals(null, FailurePolicy.retryAfterSeconds(ApiErrorParser.parse(507, null, null)))
        assertEquals(null, FailurePolicy.retryAfterSeconds(IOException("x")))
        assertEquals(30L, FailurePolicy.clampDelaySeconds(1))
        assertEquals(6L * 3600, FailurePolicy.clampDelaySeconds(999_999))
    }

    @Test
    fun forbiddenWithoutCodeIsNotBlocked() {
        // N6: ein HTML-403 eines Proxys ist keine Kontosperre
        assertEquals(ApiException.FORBIDDEN, api(403, "<html>Forbidden</html>").code)
        assertEquals(ApiException.ACCOUNT_BLOCKED, api(403, """{"error":{"code":"account_blocked"}}""").code)
    }
}
