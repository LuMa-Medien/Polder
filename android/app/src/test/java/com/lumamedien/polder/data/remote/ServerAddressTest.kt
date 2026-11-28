package com.lumamedien.polder.data.remote

import okhttp3.HttpUrl.Companion.toHttpUrl
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class ServerAddressTest {

    @Test
    fun normalizesUserInput() {
        val want = "https://polder.example.org/api/v1/"
        for (input in listOf("polder.example.org", " https://polder.example.org ", "https://polder.example.org/", "https://polder.example.org/api/v1", "HTTPS://polder.example.org/api/v1/")) {
            assertEquals(input, want, ServerAddress.normalize(input, allowHttpLocal = false))
        }
        assertEquals("https://polder.example.org:8443/cloud/api/v1/", ServerAddress.normalize("polder.example.org:8443/cloud/", allowHttpLocal = false))
    }

    @Test
    fun rejectsUnsafeAddresses() {
        for (input in listOf("", "   ", "http://polder.example.org", "https://user:pw@polder.example.org", "https://polder.example.org/?x=1",
            "https://polder.example.org/#a", "ftp://polder.example.org", "https://polder.invalid")) {
            assertNull(input, ServerAddress.normalize(input, allowHttpLocal = false))
        }
        assertNull(ServerAddress.normalize("http://10.0.2.2:8080", allowHttpLocal = false))
        assertEquals("http://10.0.2.2:8080/api/v1/", ServerAddress.normalize("http://10.0.2.2:8080", allowHttpLocal = true))
    }

    @Test
    fun placeholderStaysWithoutServer() {
        val url = "https://polder.example.org/api/v1/me".toHttpUrl()
        assertEquals(url, ServerAddress.rewrite(url))
    }
}
