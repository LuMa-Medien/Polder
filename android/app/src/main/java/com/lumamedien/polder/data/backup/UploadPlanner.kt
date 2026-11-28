package com.lumamedien.polder.data.backup

import java.io.InputStream
import java.security.MessageDigest

/** Nächstes Stück eines Uploads. */
data class ChunkPlan(val offset: Long, val length: Long)

/** Entscheidung nach einer PATCH-Antwort. */
sealed interface PatchDecision {
    /** Weiter ab [offset]. */
    data class Advance(val offset: Long) : PatchDecision

    /** Server-Stand übernehmen (409 offset_mismatch). */
    data class Resync(val offset: Long) : PatchDecision

    /** Server-Stand unbekannt → GET /uploads/{id} abfragen. */
    data object QueryStatus : PatchDecision

    /**
     * Ein anderer Request schreibt gerade an diesem Upload (Server: 409 mit unverändertem Offset, z. B. eine hängende
     * alte Verbindung nach Netzwechsel) → kurz warten und dasselbe Stück erneut senden, nicht im Sekundentakt.
     */
    data object Busy : PatchDecision

    /** Upload existiert nicht mehr (404/abgelaufen) → neu mit POST /uploads beginnen. */
    data object Restart : PatchDecision

    /** Sonstiger Fehler. */
    data object Fail : PatchDecision
}

/**
 * Reine Offset-Logik des fortsetzbaren Uploads (unit-getestet).
 */
object UploadPlanner {
    const val DEFAULT_CHUNK: Long = 8L * 1024 * 1024
    const val MAX_CHUNK: Long = 16L * 1024 * 1024
    const val MIN_CHUNK: Long = 256L * 1024

    fun effectiveChunkSize(serverChunk: Long?): Long =
        (serverChunk?.takeIf { it > 0 } ?: DEFAULT_CHUNK).coerceIn(MIN_CHUNK, MAX_CHUNK)

    /** null = alles übertragen. */
    fun nextChunk(offset: Long, size: Long, chunkSize: Long): ChunkPlan? {
        if (offset >= size) return null
        val start = offset.coerceAtLeast(0)
        return ChunkPlan(start, minOf(chunkSize, size - start))
    }

    /**
     * @param status HTTP-Status der PATCH-Antwort
     * @param headerOffset Header Upload-Offset (bei 204)
     * @param errorCode Fehlercode (bei Fehler)
     * @param bodyOffset "offset" aus dem Fehler-Body (bei 409 offset_mismatch)
     */
    fun afterPatch(
        sent: ChunkPlan,
        size: Long,
        status: Int,
        headerOffset: Long?,
        errorCode: String?,
        bodyOffset: Long?,
    ): PatchDecision {
        if (status in 200..299) {
            val next = headerOffset ?: (sent.offset + sent.length)
            return if (next in 0..size) PatchDecision.Advance(next) else PatchDecision.QueryStatus
        }
        if (status == 409 && errorCode == "offset_mismatch") {
            if (bodyOffset != null && bodyOffset == sent.offset) return PatchDecision.Busy
            return if (bodyOffset != null && bodyOffset in 0..size) PatchDecision.Resync(bodyOffset) else PatchDecision.QueryStatus
        }
        if (status == 404 || status == 410) return PatchDecision.Restart
        return PatchDecision.Fail
    }

    /** Wartezeit bei [PatchDecision.Busy]: 5, 10, 20, 30, 30 … s. */
    fun busyDelayMillis(attempt: Int): Long = minOf(5_000L shl attempt.coerceIn(0, 3), 30_000L)

    /** Nach so vielen Busy-Antworten in Folge (≈ 4 min) gilt das Stück als fehlgeschlagen (Datei später erneut). */
    const val MAX_BUSY = 10

    /** Wartezeit bis zum nächsten Versuch einer fehlgeschlagenen Datei (exponentiell, max. 6 h). */
    fun backoffMillis(attempts: Int): Long {
        val exp = attempts.coerceIn(0, 10)
        return minOf(60_000L shl exp, 6L * 60 * 60 * 1000)
    }
}

/** SHA-256 streamend (Kleinbuchstaben-Hex). */
object Sha256 {
    fun hex(input: InputStream, onBytes: (Long) -> Unit = {}): String {
        val md = MessageDigest.getInstance("SHA-256")
        val buffer = ByteArray(256 * 1024)
        while (true) {
            val n = input.read(buffer)
            if (n < 0) break
            if (n > 0) {
                md.update(buffer, 0, n)
                onBytes(n.toLong())
            }
        }
        return toHex(md.digest())
    }

    fun toHex(bytes: ByteArray): String {
        val chars = CharArray(bytes.size * 2)
        val digits = "0123456789abcdef"
        for (i in bytes.indices) {
            val v = bytes[i].toInt() and 0xff
            chars[i * 2] = digits[v ushr 4]
            chars[i * 2 + 1] = digits[v and 0x0f]
        }
        return String(chars)
    }
}
