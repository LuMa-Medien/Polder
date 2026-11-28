package com.lumamedien.polder.provider

import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Test
import java.io.ByteArrayInputStream
import java.io.IOException
import java.util.concurrent.CountDownLatch
import java.util.concurrent.Executors
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicInteger

class BlockReaderTest {

    private class Source(size: Int) {
        val data = ByteArray(size) { (it * 31 + it / 7).toByte() }
        val requests = ArrayList<LongRange>()
        var failAt: Long? = null

        fun fetch(start: Long, endInclusive: Long): ByteArray {
            requests.add(start..endInclusive)
            if (failAt != null && start >= failAt!!) throw IOException("Netzfehler")
            return data.copyOfRange(start.toInt(), endInclusive.toInt() + 1)
        }
    }

    private fun reader(src: Source, block: Int = 100, cache: Long = 1000, ahead: Int = 0) =
        BlockReader(src.data.size.toLong(), src::fetch, block, cache, ahead)

    private fun BlockReader.readAt(offset: Long, length: Int): ByteArray {
        val buf = ByteArray(length)
        val n = read(offset, length, buf)
        return buf.copyOf(n)
    }

    @Test
    fun readsExactBytesAcrossBlocks() {
        val src = Source(1050)
        val r = reader(src)
        assertArrayEquals(src.data.copyOfRange(0, 10), r.readAt(0, 10))
        assertArrayEquals(src.data.copyOfRange(95, 305), r.readAt(95, 210))
        assertArrayEquals(src.data.copyOfRange(1000, 1050), r.readAt(1000, 50))
    }

    @Test
    fun clampsAtEndOfFile() {
        val src = Source(250)
        val r = reader(src)
        assertArrayEquals(src.data.copyOfRange(240, 250), r.readAt(240, 100))
        assertEquals(0, r.read(250, 10, ByteArray(10)))
        assertEquals(0, r.read(9999, 10, ByteArray(10)))
        assertEquals(0, r.read(-1, 10, ByteArray(10)))
        assertEquals(0, r.read(0, 0, ByteArray(10)))
    }

    @Test
    fun lastBlockIsRequestedWithExactEnd() {
        val src = Source(250)
        reader(src).readAt(200, 50)
        assertEquals(listOf(200L..249L), src.requests)
    }

    @Test
    fun secondReadComesFromCache() {
        val src = Source(500)
        val r = reader(src)
        r.readAt(0, 50)
        val before = src.requests.size
        assertArrayEquals(src.data.copyOfRange(10, 60), r.readAt(10, 50))
        assertEquals(before, src.requests.size)
    }

    @Test
    fun contiguousMissingBlocksAreOneRequest() {
        val src = Source(1000)
        val r = reader(src)
        r.readAt(50, 400) // Blöcke 0..4
        assertEquals(1, src.requests.size)
        assertEquals(0L..499L, src.requests[0])
    }

    @Test
    fun sequentialReadsPrefetchAhead() {
        val src = Source(1000)
        val r = reader(src, ahead = 2)
        r.readAt(0, 100) // erste Anfrage: nicht fortlaufend → kein Vorausladen
        assertEquals(1, src.requests.size)
        r.readAt(100, 100) // fortlaufend → Block 1 + Vorausladen 2..3
        val total = src.requests.sumOf { it.last - it.first + 1 }
        assertEquals(400L, total)
        // Block 2 kommt aus dem Cache; nur das Vorausladen läuft weiter (Blöcke 3..4, Block 3 liegt schon vor)
        assertArrayEquals(src.data.copyOfRange(200, 300), r.readAt(200, 100))
        assertEquals(4, src.requests.size)
        assertEquals(400L..499L, src.requests.last())
    }

    @Test
    fun prefetchFailureDoesNotFailTheRead() {
        val src = Source(1000)
        val r = reader(src, ahead = 2)
        r.readAt(0, 100)
        src.failAt = 200
        assertArrayEquals(src.data.copyOfRange(100, 200), r.readAt(100, 100))
    }

    @Test
    fun requiredFailureIsReported() {
        val src = Source(1000)
        src.failAt = 0
        try {
            reader(src).readAt(0, 10)
            fail("IOException erwartet")
        } catch (_: IOException) {
            // erwartet
        }
    }

    @Test
    fun shortResponseIsAnError() {
        val r = BlockReader(500, { s, e -> ByteArray((e - s).toInt()) }, 100, 1000, 0)
        try {
            r.read(0, 10, ByteArray(10))
            fail("IOException erwartet")
        } catch (_: IOException) {
            // erwartet
        }
    }

    @Test
    fun cacheEvictsLeastRecentlyUsed() {
        val src = Source(1000)
        val r = reader(src, block = 100, cache = 300)
        for (i in 0 until 10) r.readAt(i * 100L, 100)
        assertTrue("höchstens 3 Blöcke: ${r.cachedBlockCount}", r.cachedBlockCount <= 3)
        // Auch eine Anfrage über alle Blöcke bleibt korrekt (verdrängte Blöcke werden neu geladen)
        assertArrayEquals(src.data.copyOfRange(0, 1000), r.readAt(0, 1000))
    }

    @Test
    fun smallBufferLimitsLength() {
        val src = Source(500)
        val r = reader(src)
        val buf = ByteArray(20)
        assertEquals(20, r.read(0, 100, buf))
        assertArrayEquals(src.data.copyOfRange(0, 20), buf)
    }

    @Test
    fun contentRangeParsing() {
        assertEquals(ByteRanges.ContentRange(0, 99, 1000), ByteRanges.parseContentRange("bytes 0-99/1000"))
        assertEquals(ByteRanges.ContentRange(5, 9, null), ByteRanges.parseContentRange("bytes 5-9/*"))
        assertEquals(ByteRanges.ContentRange(5, 9, 10), ByteRanges.parseContentRange(" Bytes 5-9/10 "))
        assertNull(ByteRanges.parseContentRange("bytes */1000"))
        assertNull(ByteRanges.parseContentRange("bytes 9-5/10"))
        assertNull(ByteRanges.parseContentRange("items 0-1/2"))
        assertNull(ByteRanges.parseContentRange(null))
    }

    @Test
    fun rangeHeader() {
        assertEquals("bytes=0-1048575", ByteRanges.header(0, 1048575))
    }

    // ---- Antwortauswertung: 206 / 200 / 416 ----

    private fun body(total: Int) = ByteArray(total) { (it * 7).toByte() }

    @Test
    fun partialContentIsReadFromTheStartOfTheBody() {
        val data = body(100)
        val out = ByteRanges.readRange(206, "bytes 40-59/100", 40, 20, ByteArrayInputStream(data.copyOfRange(40, 60)))
        assertArrayEquals(data.copyOfRange(40, 60), out)
        // ohne Content-Range akzeptiert (manche Server lassen ihn weg)
        assertArrayEquals(data.copyOfRange(0, 10), ByteRanges.readRange(206, null, 0, 10, ByteArrayInputStream(data.copyOfRange(0, 10))))
    }

    @Test
    fun partialContentWithWrongRangeIsRejected() {
        try {
            ByteRanges.readRange(206, "bytes 0-19/100", 40, 20, ByteArrayInputStream(ByteArray(20)))
            fail("IOException erwartet")
        } catch (e: IOException) {
            assertTrue(e.message, e.message!!.contains("Wrong range"))
        }
    }

    @Test
    fun fullResponseSkipsTheBeginning() {
        val data = body(100)
        // Server ignoriert Range und liefert alles (200): der Anfang wird übersprungen
        val out = ByteRanges.readRange(200, null, 30, 20, ByteArrayInputStream(data))
        assertArrayEquals(data.copyOfRange(30, 50), out)
        assertArrayEquals(data.copyOfRange(0, 20), ByteRanges.readRange(200, null, 0, 20, ByteArrayInputStream(data)))
    }

    @Test
    fun fullResponseFarAheadIsNotReadThrough() {
        // Seek weit hinten in einer großen Datei: nicht Gigabytes überlesen, sondern abbrechen
        val counting = object : java.io.InputStream() {
            var read = 0L
            override fun read(): Int { read++; return 1 }
            override fun skip(n: Long): Long { read += n; return n }
        }
        try {
            ByteRanges.readRange(200, null, ByteRanges.MAX_SKIP_BYTES + 1, 10, counting)
            fail("RangeNotHonoredException erwartet")
        } catch (_: ByteRanges.RangeNotHonoredException) {
            assertEquals(0L, counting.read)
        }
        // genau an der Grenze wird noch übersprungen
        val ok = ByteRanges.readRange(200, null, 10, 5, ByteArrayInputStream(body(100)), skipLimit = 10)
        assertEquals(5, ok.size)
    }

    @Test
    fun unsatisfiableRangeAndOtherStatusAreErrors() {
        for (code in listOf(416, 204, 301, 500)) {
            try {
                ByteRanges.readRange(code, null, 0, 10, ByteArrayInputStream(ByteArray(10)))
                fail("IOException für $code erwartet")
            } catch (e: IOException) {
                assertTrue(e.message, e.message!!.contains(code.toString()))
            }
        }
    }

    @Test
    fun shortBodyIsAnError() {
        for (code in listOf(200, 206)) {
            try {
                ByteRanges.readRange(code, null, 0, 20, ByteArrayInputStream(ByteArray(5)))
                fail("IOException erwartet")
            } catch (_: IOException) {
                // erwartet
            }
        }
        try {
            ByteRanges.readRange(200, null, 50, 10, ByteArrayInputStream(ByteArray(20)))
            fail("Datei kürzer als erwartet")
        } catch (_: IOException) {
            // erwartet
        }
    }

    @Test
    fun checkedLengthRejectsBadRanges() {
        assertEquals(10, ByteRanges.checkedLength(5, 14))
        assertEquals(1, ByteRanges.checkedLength(0, 0))
        for ((s, e) in listOf(-1L to 5L, 10L to 9L, 0L to ByteRanges.MAX_FETCH)) {
            try {
                ByteRanges.checkedLength(s, e)
                fail("IOException erwartet für $s-$e")
            } catch (_: IOException) {
                // erwartet
            }
        }
        assertEquals(ByteRanges.MAX_FETCH.toInt(), ByteRanges.checkedLength(0, ByteRanges.MAX_FETCH - 1))
    }

    @Test
    fun etagGuardRejectsAChangedFile() {
        val g = EtagGuard()
        g.check(null)
        g.check("\"abc\"")
        g.check("\"abc\"")
        g.check(null) // Antwort ohne ETag stört nicht
        try {
            g.check("\"def\"")
            fail("IOException erwartet")
        } catch (e: IOException) {
            assertTrue(e.message, e.message!!.contains("changed"))
        }
    }

    // ---- Nebenläufigkeit ----

    @Test
    fun backgroundPrefetchDoesNotBlockTheRead() {
        val data = ByteArray(1000) { it.toByte() }
        val gate = CountDownLatch(1)
        val prefetchStarted = CountDownLatch(1)
        val fetches = AtomicInteger()
        val executor = Executors.newSingleThreadExecutor()
        try {
            val r = BlockReader(
                1000,
                { s, e ->
                    fetches.incrementAndGet()
                    if (s >= 200) { // Vorausladen hängt, bis das Tor geöffnet wird
                        prefetchStarted.countDown()
                        gate.await(5, TimeUnit.SECONDS)
                    }
                    data.copyOfRange(s.toInt(), e.toInt() + 1)
                },
                100, 10_000, 2, executor,
            )
            val buf = ByteArray(100)
            r.read(0, 100, buf)
            // fortlaufend: der Read liefert sofort, obwohl das Vorausladen (Blöcke 2..3) noch hängt
            val n = r.read(100, 100, buf)
            assertEquals(100, n)
            assertArrayEquals(data.copyOfRange(100, 200), buf)
            assertTrue(prefetchStarted.await(5, TimeUnit.SECONDS))
            gate.countDown()
            executor.shutdown()
            assertTrue(executor.awaitTermination(5, TimeUnit.SECONDS))
            assertTrue("Blöcke 2 und 3 liegen danach im Cache: ${r.cachedBlockCount}", r.cachedBlockCount >= 4)
        } finally {
            gate.countDown()
            executor.shutdownNow()
        }
    }

    @Test
    fun concurrentReadsOfTheSameBlockFetchOnce() {
        val data = ByteArray(300) { it.toByte() }
        val fetches = AtomicInteger()
        val started = CountDownLatch(1)
        val release = CountDownLatch(1)
        val r = BlockReader(
            300,
            { s, e ->
                fetches.incrementAndGet()
                started.countDown()
                release.await(5, TimeUnit.SECONDS)
                data.copyOfRange(s.toInt(), e.toInt() + 1)
            },
            100, 10_000, 0,
        )
        val results = arrayOfNulls<ByteArray>(2)
        val threads = (0..1).map { i ->
            Thread { results[i] = ByteArray(50).also { b -> r.read(0, 50, b) } }.apply { start() }
        }
        assertTrue(started.await(5, TimeUnit.SECONDS))
        Thread.sleep(100) // der zweite Leser wartet auf den laufenden Abruf
        release.countDown()
        threads.forEach { it.join(5000) }
        assertEquals(1, fetches.get())
        assertArrayEquals(data.copyOfRange(0, 50), results[0])
        assertArrayEquals(data.copyOfRange(0, 50), results[1])
    }

    @Test
    fun closeStopsWaitingReadersAndFurtherReads() {
        val release = CountDownLatch(1)
        val r = BlockReader(300, { _, _ -> release.await(5, TimeUnit.SECONDS); ByteArray(100) }, 100, 10_000, 0)
        var error: Throwable? = null
        val first = Thread { try { r.read(0, 10, ByteArray(10)) } catch (_: IOException) { /* Abruf endet mit dem Tor */ } }.apply { start() }
        Thread.sleep(100)
        val second = Thread { try { r.read(0, 10, ByteArray(10)) } catch (e: Throwable) { error = e } }.apply { start() }
        Thread.sleep(100)
        r.close()
        second.join(2000)
        assertTrue("wartender Leser endet nach close: $error", error is IOException)
        release.countDown()
        first.join(2000)
        try {
            r.read(0, 10, ByteArray(10))
            fail("IOException erwartet")
        } catch (_: IOException) {
            // erwartet
        }
        assertEquals(0, r.cachedBlockCount)
    }

    @Test
    fun failedFetchIsRetriedByTheNextRead() {
        val data = ByteArray(200) { it.toByte() }
        val calls = AtomicInteger()
        val r = BlockReader(200, { s, e ->
            if (calls.incrementAndGet() == 1) throw IOException("kurz weg")
            data.copyOfRange(s.toInt(), e.toInt() + 1)
        }, 100, 10_000, 0)
        try {
            r.read(0, 10, ByteArray(10))
            fail("IOException erwartet")
        } catch (_: IOException) {
            // erwartet
        }
        val buf = ByteArray(10)
        assertEquals(10, r.read(0, 10, buf))
        assertArrayEquals(data.copyOfRange(0, 10), buf)
    }

    @Test
    fun defaultCacheIsSmall() {
        assertEquals(8L * 1024 * 1024, BlockReader.DEFAULT_CACHE_BYTES)
    }
}
