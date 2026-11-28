package com.lumamedien.polder.data.remote

import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.flow.SharedFlow
import kotlinx.coroutines.flow.asSharedFlow
import okhttp3.HttpUrl.Companion.toHttpUrlOrNull
import okhttp3.Interceptor
import okhttp3.MediaType
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.RequestBody
import okhttp3.Response
import okio.BufferedSink
import retrofit2.HttpException
import java.io.FileInputStream
import java.io.IOException
import java.util.Locale
import javax.inject.Inject
import javax.inject.Singleton

/** Liefert das aktuelle Sitzungs-Token (blockierend erlaubt – wird auf OkHttp-Threads aufgerufen). */
interface TokenProvider {
    fun currentToken(): String?
}

/** Zentrale Ereignisse rund um die Sitzung (vom Netzwerk ausgelöst, von AuthRepository verarbeitet). */
sealed interface SessionEvent {
    /** 401 mit aktuellem Token → Token löschen, zum Login. */
    data object Unauthorized : SessionEvent

    /** 403 account_pending → Warte-Bildschirm. */
    data object AccountPending : SessionEvent

    /** 403 account_blocked → Hinweis, abmelden. */
    data object AccountBlocked : SessionEvent
}

@Singleton
class SessionEvents @Inject constructor() {
    private val _events = MutableSharedFlow<SessionEvent>(extraBufferCapacity = 16)
    val events: SharedFlow<SessionEvent> = _events.asSharedFlow()

    fun emit(event: SessionEvent) {
        _events.tryEmit(event)
    }
}

/** Basis-URL und abgeleitete URLs (für Coil/Media3, die direkt per OkHttp laden). */
object ApiUrls {
    /** Basis der API des eingetragenen Servers (ServerAddress), mit „/“ am Ende. */
    val base: String get() = ServerAddress.apiBase()

    /** Host der API – nur dorthin wird das Token gesendet. */
    val host: String? get() = base.toHttpUrlOrNull()?.host

    fun original(mediaId: String): String = "${base}media/$mediaId/original"
    fun preview(mediaId: String, variant: String): String = "${base}media/$mediaId/previews/$variant"

    /** Inhalt einer Datei (Range); mit [versionId] eindeutig je Version (Cache-Schlüssel von Coil und ExoPlayer). */
    fun fileContent(nodeId: String, versionId: String?): String = withVersion("${base}files/nodes/$nodeId/content", versionId)

    /** Vom PC erzeugte Abspielversion eines 360°-Mediums (Range). */
    fun mediaPlayback(mediaId: String, playbackId: String): String = "${base}media/$mediaId/playback/$playbackId"

    /** Abspielversion einer 360°-Datei (LRV der Kamera bzw. vom PC erzeugt; Range, Rechte wie der Inhalt). */
    fun filePlayback(nodeId: String, playbackId: String): String = "${base}files/nodes/$nodeId/playback/$playbackId"

    /** Vorschau einer Datei ([variant] = thumb | large, WebP). */
    fun filePreview(nodeId: String, variant: String, versionId: String?): String =
        withVersion("${base}files/nodes/$nodeId/preview/$variant", versionId)

    private fun withVersion(url: String, versionId: String?): String =
        if (versionId.isNullOrEmpty()) url else "$url?version=" + java.net.URLEncoder.encode(versionId, "UTF-8")
}

/**
 * Setzt `Authorization: Bearer …` – ausschließlich für Anfragen an den API-Host
 * (nie an fremde Hosts, nie in der URL).
 */
class AuthInterceptor(private val tokens: TokenProvider) : Interceptor {
    override fun intercept(chain: Interceptor.Chain): Response {
        val request = chain.request()
        if (request.header("Authorization") != null || request.url.host != ApiUrls.host) {
            return chain.proceed(request)
        }
        val token = tokens.currentToken() ?: return chain.proceed(request)
        return chain.proceed(request.newBuilder().header("Authorization", "Bearer $token").build())
    }
}

/**
 * Sendet die App-Sprache (`de` oder `en`, sonst Englisch) als `Accept-Language` an den Server, damit Fehlertexte,
 * E-Mails und Meldungen in der Sprache der App kommen. Nur für den eigenen Server; eine gesetzte Kopfzeile bleibt.
 */
class LanguageInterceptor(private val language: () -> String = { Locale.getDefault().language }) : Interceptor {
    override fun intercept(chain: Interceptor.Chain): Response {
        val request = chain.request()
        if (request.header("Accept-Language") != null || request.url.host != ApiUrls.host) {
            return chain.proceed(request)
        }
        val tag = if (language().equals("de", ignoreCase = true)) "de" else "en"
        return chain.proceed(request.newBuilder().header("Accept-Language", tag).build())
    }
}

/**
 * Erkennt 401 und 403 account_pending/account_blocked für das AKTUELLE Token und meldet sie zentral.
 * Muss NACH [AuthInterceptor] in der Kette stehen.
 */
class SessionGuardInterceptor(
    private val tokens: TokenProvider,
    private val events: SessionEvents,
) : Interceptor {
    override fun intercept(chain: Interceptor.Chain): Response {
        val request = chain.request()
        val response = chain.proceed(request)
        val auth = request.header("Authorization") ?: return response
        val current = tokens.currentToken() ?: return response
        if (auth != "Bearer $current") return response // veraltete Anfrage mit altem Token
        when (response.code) {
            401 -> events.emit(SessionEvent.Unauthorized)
            403 -> {
                val code = try {
                    ApiErrorParser.parse(403, response.peekBody(8192).string()).code
                } catch (_: IOException) {
                    null
                }
                when (code) {
                    ApiException.ACCOUNT_PENDING -> events.emit(SessionEvent.AccountPending)
                    ApiException.ACCOUNT_BLOCKED -> events.emit(SessionEvent.AccountBlocked)
                }
            }
        }
        return response
    }
}

/** Fehlerabbildung für Retrofit-Antworten. */
fun retrofit2.Response<*>.toApiException(): ApiException =
    ApiErrorParser.parse(code(), errorBody()?.string(), headers()["Retry-After"])

fun HttpException.toApiException(): ApiException =
    response()?.toApiException() ?: ApiException(ApiErrorParser.defaultCode(code()), code(), message())

/** Dünne Hülle um [PolderApi]: wandelt HTTP-Fehler in [ApiException] um. */
@Singleton
class ApiClient @Inject constructor(val api: PolderApi) {

    suspend fun <T> call(block: suspend PolderApi.() -> T): T = try {
        api.block()
    } catch (e: HttpException) {
        throw e.toApiException()
    }

    /** Für Endpunkte mit 204 (Response<Unit>). */
    suspend fun callUnit(block: suspend PolderApi.() -> retrofit2.Response<Unit>) {
        val response = call(block)
        if (!response.isSuccessful) throw response.toApiException()
    }
}

/** Problem mit der lokalen Datei (nicht mit dem Netz) beim Hochladen. */
class LocalFileException(message: String, cause: Throwable? = null) : IOException(message, cause)

/**
 * Streamt den Bereich [offset, offset+length) einer Datei als PATCH-Body
 * (Content-Type application/offset+octet-stream). Kann bei Wiederholung erneut geöffnet werden.
 */
class FileRangeRequestBody(
    private val open: () -> FileInputStream,
    private val offset: Long,
    private val length: Long,
    private val onBytesWritten: (Long) -> Unit = {},
) : RequestBody() {

    override fun contentType(): MediaType = CONTENT_TYPE

    override fun contentLength(): Long = length

    /**
     * Fehler beim Lesen der lokalen Datei werden IMMER als [LocalFileException] (IOException) gemeldet:
     * Eine RuntimeException (SecurityException, IllegalArgumentException bei ausgehängtem Volume …) würde
     * OkHttp auf dem Dispatcher-Thread erneut werfen und damit den Prozess beenden (M4).
     * Schreibfehler zum Server bleiben normale IOExceptions (Netz).
     */
    override fun writeTo(sink: BufferedSink) {
        val input = local("File not readable") { open().also { it.channel.position(offset) } }
        input.use {
            val buffer = ByteArray(BUFFER_SIZE)
            var remaining = length
            while (remaining > 0) {
                val toRead = if (remaining < BUFFER_SIZE) remaining.toInt() else BUFFER_SIZE
                val n = local("File not readable") { input.read(buffer, 0, toRead) }
                if (n < 0) throw LocalFileException("File shorter than expected")
                sink.write(buffer, 0, n)
                remaining -= n
                onBytesWritten(n.toLong())
            }
        }
    }

    private inline fun <T> local(message: String, block: () -> T): T = try {
        block()
    } catch (e: LocalFileException) {
        throw e
    } catch (e: Exception) {
        throw LocalFileException(e.message ?: message, e)
    }

    companion object {
        private const val BUFFER_SIZE = 64 * 1024
        val CONTENT_TYPE: MediaType = "application/offset+octet-stream".toMediaType()
    }
}
