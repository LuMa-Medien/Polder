package com.lumamedien.polder.data.share

import com.lumamedien.polder.data.remote.ApiException
import java.io.IOException
import java.io.InterruptedIOException
import java.net.ConnectException
import java.net.SocketException
import java.net.UnknownHostException

/** Ergebnis der Vorabprüfung [ShareLauncher.checkShare]. */
sealed interface ShareCheck {
    /** Ohne Rückfrage teilbar. [downloadCount] Elemente werden vorher aus der Cloud geladen ([downloadBytes] Bytes). */
    data class Ok(val downloadCount: Int, val downloadBytes: Long) : ShareCheck

    /** Rückfrage nötig: viel oder Video zu laden. [downloadBytes] ist 0, wenn die Größen unbekannt sind. */
    data class NeedsConfirmation(val downloadCount: Int, val downloadBytes: Long) : ShareCheck

    /** Mehr als [max] Elemente auf einmal. */
    data class TooMany(val count: Int, val max: Int) : ShareCheck

    /** Zu wenig freier Speicher: [neededBytes] (zu laden) + Reserve, frei sind [availableBytes]. */
    data class NotEnoughSpace(val neededBytes: Long, val availableBytes: Long) : ShareCheck

    /** Nichts, was sich teilen ließe. */
    data object NothingToShare : ShareCheck
}

/** Warum das Vorbereiten zum Teilen scheiterte. */
enum class ShareFailure {
    NOTHING_TO_SHARE,
    TOO_MANY,

    /** Kein Netz bzw. Server nicht erreichbar / Zeitüberschreitung. */
    OFFLINE,

    /** Server meldet „Speicher nicht erreichbar“ (503) o. ä. – später erneut versuchen. */
    SERVER_UNAVAILABLE,

    /** Anmeldung abgelaufen oder verweigert (401/403). */
    UNAUTHORIZED,

    /** Auf dem Gerät ist nicht genug Platz. */
    NO_SPACE,
    FAILED,
}

/** Ergebnis von [ShareLauncher.prepareShare]. */
sealed interface ShareResult {
    /** Chooser-Intent bereit; [skipped] Elemente waren nicht lesbar und fehlen. */
    data class Ready(val intent: android.content.Intent, val shared: Int, val skipped: Int) : ShareResult

    /** Vom Nutzer abgebrochen (Teilreste sind gelöscht). */
    data object Cancelled : ShareResult

    /** [neededBytes] > 0 bei [ShareFailure.NO_SPACE] (benötigter Platz), sonst 0. */
    data class Failed(val reason: ShareFailure, val cause: Throwable? = null, val neededBytes: Long = 0L) : ShareResult
}

/** Platz auf dem Gerät reicht nicht für die Downloads (intern; wird zu [ShareFailure.NO_SPACE]). */
class NotEnoughSpaceException(val neededBytes: Long, val availableBytes: Long) :
    IOException("Not enough free storage ($neededBytes bytes needed, $availableBytes free)")

/**
 * Regeln fürs Teilen (rein, unit-getestet): Obergrenzen, Rückfrage-Schwellen, Platzreserve, Fehlerzuordnung.
 */
object SharePolicy {
    /** Höchstzahl Elemente je Teilen (Binder-Limit des Intents: URIs stecken mehrfach darin). */
    const val MAX_ITEMS = 500

    /** Ab so vielen Downloads fragt die App vorher nach. */
    const val CONFIRM_DOWNLOADS = 8

    /** Ab so vielen zu ladenden Bytes fragt die App vorher nach (50 MiB). */
    const val CONFIRM_BYTES = 50L * 1024 * 1024

    /** Freier Speicher, der nach den Downloads mindestens übrig bleiben soll (256 MiB). */
    const val SPACE_RESERVE = 256L * 1024 * 1024

    /** Obergrenze des Share-Caches (2 GiB); ältere Dateien werden vor neuen Downloads entfernt. */
    const val MAX_CACHE_BYTES = 2L * 1024 * 1024 * 1024

    /**
     * Entscheidung vor dem Teilen.
     * @param totalItems Zahl der gewählten Elemente
     * @param downloadSizes Größen (Bytes; 0 = unbekannt) aller Elemente, die erst geladen werden müssen (nicht schon im Cache)
     * @param anyVideoDownload ist unter den Downloads ein Video?
     * @param usableBytes freier Speicher im Cache-Verzeichnis
     * @param shareable Zahl der Elemente, die sich überhaupt teilen lassen (lokal lesbar oder in der Cloud)
     */
    fun decide(
        totalItems: Int,
        downloadSizes: List<Long>,
        anyVideoDownload: Boolean,
        usableBytes: Long,
        shareable: Int = totalItems,
    ): ShareCheck {
        if (totalItems > MAX_ITEMS) return ShareCheck.TooMany(totalItems, MAX_ITEMS)
        if (totalItems <= 0 || shareable <= 0) return ShareCheck.NothingToShare
        val count = downloadSizes.size
        val bytes = downloadSizes.sumOf { it.coerceAtLeast(0L) }
        if (count > 0 && bytes + SPACE_RESERVE > usableBytes) return ShareCheck.NotEnoughSpace(bytes, usableBytes)
        val confirm = count >= CONFIRM_DOWNLOADS || bytes >= CONFIRM_BYTES || (anyVideoDownload && count > 0)
        return if (confirm) ShareCheck.NeedsConfirmation(count, bytes) else ShareCheck.Ok(count, bytes)
    }

    /** Fehler → Grund (für verständliche Meldungen). */
    fun classify(error: Throwable): ShareFailure = when (error) {
        is NotEnoughSpaceException -> ShareFailure.NO_SPACE
        is ApiException -> when {
            error.httpStatus == 401 || error.httpStatus == 403 -> ShareFailure.UNAUTHORIZED
            error.code == ApiException.STORAGE_UNAVAILABLE || error.code == ApiException.INSUFFICIENT_STORAGE ||
                error.httpStatus == 503 || error.httpStatus == 507 -> ShareFailure.SERVER_UNAVAILABLE
            else -> ShareFailure.FAILED
        }
        is UnknownHostException, is ConnectException, is SocketException, is InterruptedIOException -> ShareFailure.OFFLINE
        is IOException -> if (isNoSpace(error)) ShareFailure.NO_SPACE else ShareFailure.FAILED
        else -> ShareFailure.FAILED
    }

    private fun isNoSpace(e: Throwable): Boolean {
        var t: Throwable? = e
        var depth = 0
        while (t != null && depth < 5) {
            val m = t.message.orEmpty()
            if (m.contains("ENOSPC") || m.contains("No space left", ignoreCase = true)) return true
            t = t.cause
            depth++
        }
        return false
    }
}

/** Regeln für weitergegebene URIs (rein, unit-getestet). */
object ShareUris {
    /** Nur content:// darf an andere Apps gehen (file:// scheitert seit Android 7 mit FileUriExposedException). */
    fun isShareableScheme(scheme: String?): Boolean = scheme.equals("content", ignoreCase = true)
}
