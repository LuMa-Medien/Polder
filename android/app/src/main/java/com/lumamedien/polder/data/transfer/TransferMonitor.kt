package com.lumamedien.polder.data.transfer

import com.lumamedien.polder.data.remote.ApiUrls
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import okhttp3.HttpUrl.Companion.toHttpUrlOrNull
import okhttp3.Interceptor
import okhttp3.MediaType
import okhttp3.Response
import okhttp3.ResponseBody
import okio.Buffer
import okio.BufferedSource
import okio.ForwardingSource
import okio.buffer
import java.io.IOException
import java.util.concurrent.atomic.AtomicBoolean
import javax.inject.Inject
import javax.inject.Singleton

/**
 * Zählt die geladenen Bytes bestimmter Anfragen für die Ladeanzeige (Einzelansicht: Original bzw. große Vorschau,
 * Video-Stream). Gezählt wird nur, was gerade beobachtet wird ([watch]) – ohne Beobachter kostet der Interceptor
 * nichts und es bleibt nichts im Speicher. Ein Eintrag verschwindet, sobald der letzte Beobachter [Watch.close]
 * aufruft (die Oberfläche tut das beim Verlassen), die laufende Anfrage selbst bricht Coil bzw. ExoPlayer ab.
 */
@Singleton
class TransferMonitor @Inject constructor() {
    private val entries = HashMap<String, TransferEntry>()

    /** Beobachtet die Anfragen an [url]; mit [Watch.close] beenden. */
    @Synchronized
    fun watch(url: String): Watch {
        val key = normalize(url)
        val entry = entries.getOrPut(key) { TransferEntry() }
        entry.refs++
        return Watch(this, key, entry)
    }

    @Synchronized
    internal fun release(key: String, entry: TransferEntry) {
        entry.refs--
        if (entry.refs <= 0 && entries[key] === entry) entries.remove(key)
    }

    @Synchronized
    internal fun entryFor(key: String): TransferEntry? = entries[key]

    private fun normalize(url: String): String = url.toHttpUrlOrNull()?.toString() ?: url

    /** Beobachtung einer URL. */
    class Watch internal constructor(
        private val monitor: TransferMonitor,
        private val key: String,
        private val entry: TransferEntry,
    ) : AutoCloseable {
        private val closed = AtomicBoolean(false)
        val state: StateFlow<TransferSnapshot> get() = entry.state

        override fun close() {
            if (closed.compareAndSet(false, true)) monitor.release(key, entry)
        }
    }
}

/** Zähler einer beobachteten URL (mehrere Antworten nacheinander, z. B. Bereichsanfragen des Players). */
internal class TransferEntry {
    var refs = 0
    private val lock = Any()
    private val meter = SpeedMeter()
    private val _state = MutableStateFlow(TransferSnapshot.IDLE)
    val state: StateFlow<TransferSnapshot> = _state.asStateFlow()

    private var done = 0L
    private var total = 0L
    private var active = 0
    private var lastPublishMs = 0L

    /** Neue Antwort beginnt. [reset] = vollständige Antwort (200): von vorn zählen; Bereichsantworten summieren sich. */
    fun begin(knownTotal: Long, reset: Boolean, nowMs: Long = now()) = synchronized(lock) {
        if (reset) {
            done = 0L
            meter.clear()
        }
        if (knownTotal > 0L) total = knownTotal
        active++
        publish(nowMs, force = true)
    }

    fun add(bytes: Long, nowMs: Long = now()) = synchronized(lock) {
        done += bytes
        meter.add(nowMs, done)
        publish(nowMs, force = false)
    }

    fun end(nowMs: Long = now()) = synchronized(lock) {
        if (active > 0) active--
        publish(nowMs, force = true)
    }

    private fun publish(nowMs: Long, force: Boolean) {
        if (!force && nowMs - lastPublishMs < PUBLISH_INTERVAL_MS) return
        lastPublishMs = nowMs
        _state.value = TransferSnapshot(done, total, meter.bytesPerSecond(nowMs), active > 0)
    }

    private fun now(): Long = android.os.SystemClock.elapsedRealtime()

    private companion object {
        const val PUBLISH_INTERVAL_MS = 100L
    }
}

/**
 * Application-Interceptor: umhüllt den Antwortkörper beobachteter Anfragen mit einem Zähler. Andere Anfragen laufen
 * unverändert durch. Gilt für Coil (Original/große Vorschau) und Media3 (OkHttpDataSource, Bereichsanfragen) gleichermaßen.
 */
class TransferInterceptor(private val monitor: TransferMonitor) : Interceptor {
    override fun intercept(chain: Interceptor.Chain): Response {
        val request = chain.request()
        val url = request.url
        if (!TrackedUrls.isTracked(url.host, ApiUrls.host, url.encodedPath)) return chain.proceed(request)
        val entry = monitor.entryFor(url.toString()) ?: return chain.proceed(request)
        val response = chain.proceed(request)
        val body = response.body ?: return response
        if (!response.isSuccessful) return response
        val total = ContentRange.total(response.header("Content-Range")) ?: body.contentLength().coerceAtLeast(0L)
        entry.begin(total, reset = response.code == 200)
        return response.newBuilder().body(CountingBody(body, entry)).build()
    }
}

private class CountingBody(private val delegate: ResponseBody, private val entry: TransferEntry) : ResponseBody() {
    private val ended = AtomicBoolean(false)

    private fun end() {
        if (ended.compareAndSet(false, true)) entry.end()
    }

    private val buffered: BufferedSource by lazy {
        object : ForwardingSource(delegate.source()) {
            override fun read(sink: Buffer, byteCount: Long): Long {
                val n = try {
                    super.read(sink, byteCount)
                } catch (e: IOException) {
                    end()
                    throw e
                }
                if (n > 0L) entry.add(n) else if (n < 0L) end()
                return n
            }

            override fun close() {
                end()
                super.close()
            }
        }.buffer()
    }

    override fun contentType(): MediaType? = delegate.contentType()

    override fun contentLength(): Long = delegate.contentLength()

    override fun source(): BufferedSource = buffered

    override fun close() {
        end()
        delegate.close()
    }
}
