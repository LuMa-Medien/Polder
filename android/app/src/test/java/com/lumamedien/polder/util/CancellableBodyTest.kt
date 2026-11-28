package com.lumamedien.polder.util

import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.async
import kotlinx.coroutines.cancelAndJoin
import kotlinx.coroutines.launch
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.withTimeout
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Test
import java.io.IOException
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicBoolean

class CancellableBodyTest {

    /** Strom, dessen read() blockiert, bis close() aufgerufen wird (wie ein hängendes Netz-read). */
    private class HangingStream : AutoCloseable {
        val closed = AtomicBoolean(false)
        val entered = CountDownLatch(1)
        private val gate = CountDownLatch(1)

        fun read(): Int {
            entered.countDown()
            gate.await(10, TimeUnit.SECONDS)
            if (closed.get()) throw IOException("Stream closed")
            return 1
        }

        override fun close() {
            closed.set(true)
            gate.countDown()
        }
    }

    @Test
    fun successReturnsTheValueAndClosesTheObject() = runBlocking {
        val s = HangingStream()
        val v = s.runCancellable { 7 }
        assertEquals(7, v)
        assertTrue(s.closed.get())
    }

    @Test
    fun cancellationInterruptsABlockedRead() = runBlocking {
        val s = HangingStream()
        val job = async(Dispatchers.Default) { s.runCancellable { s.read() } }
        assertTrue(s.entered.await(5, TimeUnit.SECONDS))
        val started = System.nanoTime()
        job.cancelAndJoin()
        val ms = (System.nanoTime() - started) / 1_000_000
        assertTrue("Abbruch dauert nicht bis zum Timeout: $ms ms", ms < 3000)
        assertTrue(job.isCancelled)
        assertTrue(s.closed.get())
    }

    @Test
    fun cancellationIsNotReportedAsNetworkError() = runBlocking {
        val s = HangingStream()
        var caught: Throwable? = null
        val job = launch(Dispatchers.Default) {
            try {
                s.runCancellable { s.read() }
            } catch (e: Throwable) {
                caught = e
                throw e
            }
        }
        assertTrue(s.entered.await(5, TimeUnit.SECONDS))
        job.cancelAndJoin()
        assertTrue("CancellationException statt IOException: $caught", caught is CancellationException)
    }

    @Test
    fun realIoErrorsStayIoErrors() = runBlocking {
        val s = HangingStream()
        try {
            s.runCancellable<Int> { throw IOException("Verbindung zurückgesetzt") }
            fail("IOException erwartet")
        } catch (e: IOException) {
            assertEquals("Verbindung zurückgesetzt", e.message)
        }
        assertTrue(s.closed.get())
    }

    @Test
    fun timeoutAlsoInterruptsTheRead() = runBlocking {
        val s = HangingStream()
        try {
            withTimeout(200) { s.runCancellable { s.read() } }
            fail("Timeout erwartet")
        } catch (_: kotlinx.coroutines.TimeoutCancellationException) {
            // erwartet
        }
        assertTrue(s.closed.get())
    }

    @Test
    fun alreadyClosedObjectsAreFine() = runBlocking {
        val done = CompletableDeferred<Unit>()
        val closeable = AutoCloseable { done.complete(Unit); throw IOException("schon zu") }
        closeable.runCancellable { 1 }
        assertTrue(done.isCompleted)
    }
}
