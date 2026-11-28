package com.lumamedien.polder.data.backup

import com.lumamedien.polder.data.remote.ApiException
import com.lumamedien.polder.data.remote.LocalFileException
import kotlinx.serialization.SerializationException
import java.io.FileNotFoundException
import java.io.IOException

/** Was nach einem Fehler beim Sichern einer Datei passiert. */
enum class FailureAction {
    /** Abmelden/gesperrt → Lauf beenden, nicht wiederholen. */
    STOP,

    /** Server/Netz insgesamt nicht bereit (503, 507, 429) → Lauf später wiederholen; Datei bleibt vorne. */
    RETRY_RUN,

    /** Netzfehler → Datei kurz zurückstellen (ohne Fehlversuch zu zählen), Lauf später wiederholen. */
    DEFER_ITEM_RETRY_RUN,

    /** Fehler dieser Datei (inkl. 500, kaputte Antwort, Datei weg) → FAILED mit Backoff, nächste Datei. */
    FAIL_ITEM,
}

/**
 * Fehlerklassifikation der Sicherung (rein, unit-getestet; H3/M7).
 * Wichtig: Ein dauerhafter Fehler einer einzelnen Datei (z. B. 500) darf nie die ganze Sicherung blockieren.
 */
object FailurePolicy {
    /** Netzfehler: Datei für diese Zeit zurückstellen. */
    const val DEFER_MILLIS = 2L * 60 * 1000

    fun classify(e: Throwable): FailureAction = when (e) {
        is ApiException -> when {
            e.httpStatus == 401 || e.httpStatus == 403 -> FailureAction.STOP
            e.httpStatus == 503 || e.httpStatus == 507 || e.httpStatus == 429 -> FailureAction.RETRY_RUN
            else -> FailureAction.FAIL_ITEM
        }
        // Lokale Dateiprobleme sind Fehler der Datei, auch wenn sie als IOException ankommen
        is LocalFileException, is FileNotFoundException -> FailureAction.FAIL_ITEM
        is SecurityException, is IllegalArgumentException, is IllegalStateException -> FailureAction.FAIL_ITEM
        is SerializationException -> FailureAction.FAIL_ITEM
        is IOException -> FailureAction.DEFER_ITEM_RETRY_RUN
        else -> FailureAction.FAIL_ITEM
    }

    /** Retry-After des Servers (Sekunden) bei 503/507/429, sonst null. */
    fun retryAfterSeconds(e: Throwable): Long? =
        (e as? ApiException)?.takeIf { it.httpStatus == 503 || it.httpStatus == 507 || it.httpStatus == 429 }
            ?.retryAfterSeconds?.takeIf { it > 0 }

    /** Wartezeit für einen erneuten Lauf: Retry-After, begrenzt auf 30 s … 6 h. */
    fun clampDelaySeconds(retryAfter: Long): Long = retryAfter.coerceIn(30L, 6L * 60 * 60)

    /** Lesbare Meldung für die Fehlerliste. */
    fun message(e: Throwable): String = when (e) {
        is LocalFileException -> e.message ?: "File not readable"
        is FileNotFoundException -> "File no longer exists"
        is SecurityException -> "No access to the file"
        is SerializationException -> "Unexpected response from server"
        else -> e.message ?: e.javaClass.simpleName
    }
}
