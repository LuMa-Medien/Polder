package com.lumamedien.polder.provider

import java.io.IOException
import java.io.InputStream
import java.util.concurrent.Executor
import java.util.concurrent.RejectedExecutionException
import java.util.concurrent.locks.ReentrantLock
import kotlin.concurrent.withLock

/** Parsen, Formatieren und Auswerten von HTTP-Bereichsangaben (rein, unit-getestet). */
object ByteRanges {

    /** Obergrenze einer einzelnen Bereichsanfrage (Blockgröße × Vorausladen, mit Reserve). */
    const val MAX_FETCH: Long = 16L * 1024 * 1024

    /**
     * Antwortet der Server mit 200 statt 206, muss der Anfang übersprungen werden. Liegt der Start weiter hinten,
     * wäre das ein (Fast-)Vollabruf je Seek – dann lieber abbrechen.
     */
    const val MAX_SKIP_BYTES: Long = 8L * 1024 * 1024

    /** Antwort-Header "Content-Range: bytes <start>-<end>/<gesamt>" (gesamt kann "*" sein). */
    data class ContentRange(val start: Long, val endInclusive: Long, val total: Long?)

    /** Der Server hat den Range-Header ignoriert (200) und der Start liegt zu weit hinten. */
    class RangeNotHonoredException(message: String) : IOException(message)

    /** Anfrage-Header "Range: bytes=<start>-<ende>" (Ende einschließlich). */
    fun header(start: Long, endInclusive: Long): String = "bytes=$start-$endInclusive"

    private val CONTENT_RANGE = Regex("""^\s*bytes\s+(\d+)-(\d+)/(\d+|\*)\s*$""", RegexOption.IGNORE_CASE)

    fun parseContentRange(value: String?): ContentRange? {
        if (value == null) return null
        val m = CONTENT_RANGE.find(value) ?: return null
        val start = m.groupValues[1].toLongOrNull() ?: return null
        val end = m.groupValues[2].toLongOrNull() ?: return null
        if (end < start) return null
        return ContentRange(start, end, m.groupValues[3].toLongOrNull())
    }

    /**
     * Länge einer Bereichsanfrage [start, endInclusive]; wirft [IOException] für ungültige oder zu große Bereiche
     * (VOR dem Netzaufruf prüfen, damit keine Verbindung offen bleibt).
     */
    fun checkedLength(start: Long, endInclusive: Long): Int {
        val length = endInclusive - start + 1
        if (start < 0 || length <= 0) throw IOException("Invalid range $start-$endInclusive")
        if (length > MAX_FETCH) throw IOException("Range too large ($length bytes)")
        return length.toInt()
    }

    /**
     * Liest die Bytes [start, start + length) aus dem Rumpf einer Antwort auf eine Range-Anfrage.
     * - 206: [contentRange] (falls vorhanden) muss bei [start] beginnen.
     * - 200: Server ignoriert Range → Anfang überspringen, aber höchstens [skipLimit] Bytes
     *   (sonst [RangeNotHonoredException]).
     * - 416 und alle anderen Codes: [IOException].
     * Liefert genau [length] Bytes oder wirft [IOException] (zu kurze Antwort).
     */
    fun readRange(
        code: Int,
        contentRange: String?,
        start: Long,
        length: Int,
        input: InputStream,
        skipLimit: Long = MAX_SKIP_BYTES,
    ): ByteArray {
        when (code) {
            206 -> {
                val range = parseContentRange(contentRange)
                if (range != null && range.start != start) throw IOException("Wrong range from server (${range.start} instead of $start)")
            }
            200 -> {
                if (start > skipLimit) throw RangeNotHonoredException("Server ignores Range (start $start)")
                skipFully(input, start)
            }
            416 -> throw IOException("Range not satisfiable (416)")
            else -> throw IOException("Unexpected status $code")
        }
        return readFully(input, length)
    }

    fun skipFully(input: InputStream, count: Long) {
        var left = count
        while (left > 0) {
            val skipped = input.skip(left)
            if (skipped > 0) {
                left -= skipped
            } else {
                if (input.read() < 0) throw IOException("File shorter than expected")
                left--
            }
        }
    }

    fun readFully(input: InputStream, length: Int): ByteArray {
        val out = ByteArray(length)
        var off = 0
        while (off < length) {
            val n = input.read(out, off, length - off)
            if (n < 0) break
            off += n
        }
        if (off != length) throw IOException("Response too short ($off of $length bytes)")
        return out
    }
}

/**
 * Merkt sich den ersten ETag einer Datei und lehnt Antworten mit einem anderen ab (Datei hat sich zwischen zwei
 * Bereichsanfragen geändert – sonst entstünde ein Mischmasch aus alten und neuen Bytes). Thread-sicher.
 */
class EtagGuard {
    private var etag: String? = null

    @Synchronized
    fun check(value: String?) {
        if (value == null) return
        val known = etag
        if (known == null) etag = value else if (known != value) throw IOException("File has changed")
    }
}

/**
 * Blockweiser Leser mit LRU-Cache über einer Bereichsabfrage ([fetch]; Ende einschließlich).
 * Gedacht für ProxyFileDescriptorCallback.onRead: die Fremd-App liest in kleinen Stücken (meist 128 KiB),
 * geladen wird in größeren Blöcken. Zusammenhängende fehlende Blöcke gehen in EINER Anfrage.
 *
 * Nebenläufigkeit: [fetch] läuft NIE unter der Sperre. Blöcke, die gerade geladen werden, merkt sich der Leser;
 * ein zweiter Leser wartet darauf, statt doppelt zu laden. Bei fortlaufendem Lesen werden [readAheadBlocks] Blöcke
 * vorausgeladen: mit [prefetchExecutor] im Hintergrund (der laufende Read wartet nicht darauf), ohne Executor
 * sofort im Aufruf (Fehler dort werden ignoriert). [close] beendet wartende Leser und verwirft den Cache.
 * Reine Logik ohne Android, unit-getestet.
 */
class BlockReader(
    val size: Long,
    private val fetch: (start: Long, endInclusive: Long) -> ByteArray,
    private val blockSize: Int = DEFAULT_BLOCK_SIZE,
    private val maxCacheBytes: Long = DEFAULT_CACHE_BYTES,
    private val readAheadBlocks: Int = DEFAULT_READ_AHEAD,
    private val prefetchExecutor: Executor? = null,
) {
    init {
        require(blockSize > 0) { "blockSize" }
    }

    private val lock = ReentrantLock()
    private val changed = lock.newCondition()
    private val cache = LinkedHashMap<Long, ByteArray>(16, 0.75f, true)
    private val inFlight = HashSet<Long>()
    private var cachedBytes = 0L
    private var lastEnd = -1L
    private var closed = false

    /** Anzahl Blöcke im Cache (für Tests). */
    val cachedBlockCount: Int get() = lock.withLock { cache.size }

    /** Belegte Bytes im Cache (für Tests). */
    val cachedByteCount: Long get() = lock.withLock { cachedBytes }

    /** Verwirft den Cache, lässt wartende Leser mit [IOException] scheitern und lehnt weitere Reads ab. */
    fun close() {
        lock.withLock {
            closed = true
            cache.clear()
            cachedBytes = 0
            changed.signalAll()
        }
    }

    /**
     * Liest bis zu [length] Bytes ab [offset] nach [out] (ab Index 0). Liefert die Zahl gelesener Bytes,
     * 0 am Dateiende. Wirft [IOException], wenn eine Anfrage scheitert oder zu wenig liefert.
     */
    @Throws(IOException::class)
    fun read(offset: Long, length: Int, out: ByteArray): Int {
        val want = minOf(length, out.size)
        if (want <= 0 || offset < 0 || offset >= size) return 0
        val endExclusive = minOf(offset + want, size)
        val firstBlock = offset / blockSize
        val lastBlock = (endExclusive - 1) / blockSize
        val sequential = lock.withLock { offset == lastEnd }

        ensureBlocks(firstBlock, lastBlock)
        if (sequential && readAheadBlocks > 0) {
            val totalBlocks = (size + blockSize - 1) / blockSize
            val aheadEnd = minOf(lastBlock + readAheadBlocks, totalBlocks - 1)
            if (aheadEnd > lastBlock) startReadAhead(lastBlock + 1, aheadEnd)
        }

        var pos = offset
        var written = 0
        while (pos < endExclusive) {
            val index = pos / blockSize
            val block = blockAt(index)
            val inBlock = (pos - index * blockSize).toInt()
            val n = minOf(block.size - inBlock, (endExclusive - pos).toInt())
            if (n <= 0) throw IOException("Block $index too short")
            System.arraycopy(block, inBlock, out, written, n)
            written += n
            pos += n
        }
        lock.withLock { lastEnd = endExclusive }
        return written
    }

    private fun startReadAhead(first: Long, last: Long) {
        val executor = prefetchExecutor
        if (executor == null) {
            try {
                ensureBlocks(first, last)
            } catch (_: IOException) {
                // Vorausladen ist optional
            }
            return
        }
        try {
            executor.execute {
                try {
                    ensureBlocks(first, last)
                } catch (_: Exception) {
                    // Vorausladen ist optional
                }
            }
        } catch (_: RejectedExecutionException) {
            // Executor beendet – egal
        }
    }

    /** Lädt alle noch fehlenden Blöcke in [first, last]; zusammenhängende Läufe in einer Anfrage. */
    private fun ensureBlocks(first: Long, last: Long) {
        var i = first
        while (i <= last) {
            var runEnd = -1L
            lock.withLock {
                if (closed) throw IOException("Reader closed")
                try {
                    while (inFlight.contains(i) && !closed) changed.await()
                } catch (e: InterruptedException) {
                    Thread.currentThread().interrupt()
                    throw IOException("Unterbrochen", e)
                }
                if (closed) throw IOException("Reader closed")
                if (!cache.containsKey(i)) {
                    runEnd = i
                    while (runEnd + 1 <= last && !cache.containsKey(runEnd + 1) && !inFlight.contains(runEnd + 1)) runEnd++
                    for (b in i..runEnd) inFlight.add(b)
                }
            }
            if (runEnd >= 0) {
                loadClaimed(i, runEnd)
                i = runEnd + 1
            } else {
                i++
            }
        }
    }

    /** Lädt die bereits als "in Arbeit" markierten Blöcke [firstBlock, lastBlock] (ohne Sperre) und legt sie ab. */
    private fun loadClaimed(firstBlock: Long, lastBlock: Long) {
        try {
            val start = firstBlock * blockSize
            val endInclusive = minOf((lastBlock + 1) * blockSize, size) - 1
            val expected = endInclusive - start + 1
            val data = fetch(start, endInclusive)
            if (data.size.toLong() != expected) {
                throw IOException("Range $start-$endInclusive: ${data.size} instead of $expected bytes")
            }
            lock.withLock {
                if (closed) throw IOException("Reader closed")
                var index = firstBlock
                var from = 0
                while (index <= lastBlock) {
                    val to = minOf(from + blockSize.toLong(), data.size.toLong()).toInt()
                    put(index, data.copyOfRange(from, to))
                    from = to
                    index++
                }
            }
        } finally {
            lock.withLock {
                for (b in firstBlock..lastBlock) inFlight.remove(b)
                changed.signalAll()
            }
        }
    }

    private fun blockAt(index: Long): ByteArray {
        lock.withLock { cache[index]?.let { return it } }
        ensureBlocks(index, index)
        return lock.withLock { cache[index] } ?: throw IOException("Block $index missing")
    }

    /** Nur unter [lock] aufrufen. */
    private fun put(index: Long, block: ByteArray) {
        cache.put(index, block)?.let { cachedBytes -= it.size }
        cachedBytes += block.size
        while (cachedBytes > maxCacheBytes && cache.size > 1) {
            val eldest = cache.entries.iterator()
            val e = eldest.next()
            cachedBytes -= e.value.size
            eldest.remove()
        }
    }

    companion object {
        const val DEFAULT_BLOCK_SIZE = 1024 * 1024
        const val DEFAULT_CACHE_BYTES = 8L * 1024 * 1024
        const val DEFAULT_READ_AHEAD = 2
    }
}
