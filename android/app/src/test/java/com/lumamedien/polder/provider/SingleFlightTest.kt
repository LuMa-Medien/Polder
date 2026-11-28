package com.lumamedien.polder.provider

import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicInteger

class SingleFlightTest {

    @Test
    fun sameKeyRunsOneAtATime() {
        val flights = SingleFlight<String>()
        val running = AtomicInteger()
        val maxRunning = AtomicInteger()
        val done = CountDownLatch(8)
        repeat(8) {
            Thread {
                flights.run("a") {
                    val now = running.incrementAndGet()
                    maxRunning.updateAndGet { m -> maxOf(m, now) }
                    Thread.sleep(10)
                    running.decrementAndGet()
                }
                done.countDown()
            }.start()
        }
        assertTrue(done.await(10, TimeUnit.SECONDS))
        assertEquals(1, maxRunning.get())
    }

    @Test
    fun laterCallersSeeTheResultOfTheFirst() {
        // Muster aus ProviderBackend.thumbFile: wer wartet, prüft danach, ob die Arbeit schon erledigt ist
        val flights = SingleFlight<String>()
        val available = java.util.concurrent.atomic.AtomicBoolean(false)
        val downloads = AtomicInteger()
        val done = CountDownLatch(6)
        repeat(6) {
            Thread {
                flights.run("thumb") {
                    if (!available.get()) {
                        downloads.incrementAndGet()
                        Thread.sleep(20)
                        available.set(true)
                    }
                }
                done.countDown()
            }.start()
        }
        assertTrue(done.await(10, TimeUnit.SECONDS))
        assertEquals(1, downloads.get())
    }

    @Test
    fun differentKeysRunInParallel() {
        val flights = SingleFlight<String>()
        val bothInside = CountDownLatch(2)
        val results = java.util.Collections.synchronizedList(ArrayList<Boolean>())
        val threads = listOf("a", "b").map { key ->
            Thread {
                flights.run(key) {
                    bothInside.countDown()
                    results.add(bothInside.await(5, TimeUnit.SECONDS))
                }
            }.apply { start() }
        }
        threads.forEach { it.join(10_000) }
        assertEquals(listOf(true, true), results.toList())
    }

    @Test
    fun locksAreReleasedAfterwardsEvenOnErrors() {
        val flights = SingleFlight<String>()
        assertEquals(42, flights.run("x") { 42 })
        try {
            flights.run("y") { throw IllegalStateException("boom") }
        } catch (_: IllegalStateException) {
            // erwartet
        }
        assertEquals(0, flights.activeKeys())
        assertEquals(1, flights.run("y") { 1 }) // nicht verklemmt
    }
}
