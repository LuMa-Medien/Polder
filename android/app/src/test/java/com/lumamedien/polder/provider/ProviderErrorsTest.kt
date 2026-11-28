package com.lumamedien.polder.provider

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertSame
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.FileNotFoundException
import java.io.IOException

class ProviderErrorsTest {

    private class Canceled : RuntimeException() // Name „android.os.OperationCanceledException“ lässt sich hier nicht erzeugen

    @Test
    fun binderTransportableTypesPassUnchanged() {
        val passable = listOf(
            FileNotFoundException("x"), SecurityException("x"), IllegalArgumentException("x"), IllegalStateException("x"),
            UnsupportedOperationException("x"), NullPointerException("x"), kotlinx.coroutines.CancellationException("x"),
        )
        for (e in passable) {
            assertTrue(e.javaClass.name, ProviderErrors.isPassable(e))
            assertSame(e, ProviderErrors.sanitize(e))
            assertSame(e, ProviderErrors.sanitizeForFile(e))
        }
    }

    @Test
    fun otherExceptionsWouldCrashTheProcessSoTheyAreConverted() {
        val bad = listOf(IOException("Netz"), IndexOutOfBoundsException("i"), NoSuchElementException("n"), ArithmeticException("a"), Canceled())
        for (e in bad) {
            assertFalse(e.javaClass.name, ProviderErrors.isPassable(e))
            val q = ProviderErrors.sanitize(e)
            assertTrue(q is IllegalStateException)
            assertSame(e, q.cause)
            assertTrue(q.message!!.contains(e.javaClass.simpleName))
            val f = ProviderErrors.sanitizeForFile(e)
            assertTrue(f is FileNotFoundException)
        }
    }

    @Test
    fun messageSurvives() {
        assertEquals("IOException: Netz weg", ProviderErrors.sanitize(IOException("Netz weg")).message)
        assertEquals("IOException", ProviderErrors.sanitize(IOException()).message)
    }
}
