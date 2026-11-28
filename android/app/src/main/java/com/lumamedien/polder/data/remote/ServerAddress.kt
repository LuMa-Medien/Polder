package com.lumamedien.polder.data.remote

import android.content.Context
import com.lumamedien.polder.BuildConfig
import okhttp3.HttpUrl
import okhttp3.HttpUrl.Companion.toHttpUrlOrNull
import okhttp3.Interceptor
import okhttp3.Response

/**
 * Adresse des eigenen Polder-Servers. Es gibt keinen fest eingebauten Server: Die Adresse gibt man beim
 * Anmelden ein (optional vorbelegt mit BuildConfig.DEFAULT_SERVER_URL, wenn die Installation die App selbst
 * baut). Gespeichert in SharedPreferences, beim App-Start in [init] geladen.
 *
 * Retrofit braucht eine feste Basis-URL: Es bekommt [PLACEHOLDER_BASE], [BaseUrlInterceptor] setzt in jeder
 * Anfrage an den Platzhalter-Host den echten Server ein. Coil und Media3 nutzen [ApiUrls] und damit direkt
 * die gespeicherte Adresse.
 */
object ServerAddress {
    const val PLACEHOLDER_HOST = "polder.invalid"
    const val PLACEHOLDER_BASE = "https://$PLACEHOLDER_HOST/api/v1/"
    private const val PREFS = "polder_server"
    private const val KEY = "api_base"

    @Volatile
    private var current: String? = null

    fun init(context: Context) {
        val stored = context.getSharedPreferences(PREFS, Context.MODE_PRIVATE).getString(KEY, null)
        current = stored?.let { normalize(it) } ?: normalize(BuildConfig.DEFAULT_SERVER_URL)
    }

    /** Basis der API mit „/“ am Ende (…/api/v1/); ohne Server der Platzhalter. */
    fun apiBase(): String = current ?: PLACEHOLDER_BASE

    fun isConfigured(): Boolean = current != null

    /** Server-Adresse für die Anzeige (https://host[:port][/pfad]), null ohne Server. */
    fun serverUrl(): String? = current?.removeSuffix("api/v1/")?.removeSuffix("/")

    /** Neue Adresse speichern; false bei ungültiger Eingabe. */
    fun set(context: Context, input: String): Boolean {
        val n = normalize(input) ?: return false
        context.getSharedPreferences(PREFS, Context.MODE_PRIVATE).edit().putString(KEY, n).apply()
        current = n
        return true
    }

    /**
     * Eingabe → API-Basis: „polder.example.org“, „https://polder.example.org/“ oder „…/api/v1“ werden zu
     * „https://polder.example.org/api/v1/“. Nur https (http nur für Testserver im lokalen Netz des Emulators,
     * 10.0.2.2/localhost, in Debug-Builds); ohne Benutzerangabe, Abfrage und Fragment.
     */
    fun normalize(input: String?, allowHttpLocal: Boolean = BuildConfig.DEBUG): String? {
        val raw = input?.trim().orEmpty()
        if (raw.isEmpty()) return null
        val withScheme = if (raw.contains("://")) raw else "https://$raw"
        val url = withScheme.toHttpUrlOrNull() ?: return null
        val local = url.host == "localhost" || url.host == "10.0.2.2" || url.host == "127.0.0.1"
        if (url.scheme != "https" && !(allowHttpLocal && local)) return null
        if (url.username.isNotEmpty() || url.password.isNotEmpty() || url.query != null || url.fragment != null) return null
        if (url.host == PLACEHOLDER_HOST) return null
        val path = url.encodedPath.trimEnd('/').removeSuffix("/api/v1").trimEnd('/')
        val port = if ((url.scheme == "https" && url.port == 443) || (url.scheme == "http" && url.port == 80)) "" else ":${url.port}"
        return "${url.scheme}://${url.host}$port$path/api/v1/"
    }

    /** Anfrage an den Platzhalter → gleiche Anfrage an den gespeicherten Server (null ohne Server). */
    fun rewrite(url: HttpUrl): HttpUrl? {
        if (url.host != PLACEHOLDER_HOST) return url
        val base = current?.toHttpUrlOrNull() ?: return null
        val rest = url.encodedPath.removePrefix("/api/v1/")
        val b = base.newBuilder()
        rest.split('/').filter { it.isNotEmpty() }.forEach { b.addEncodedPathSegment(it) }
        b.encodedQuery(url.encodedQuery)
        return b.build()
    }
}

/** Setzt den echten Server in Anfragen an [ServerAddress.PLACEHOLDER_HOST] ein (siehe [ServerAddress]). */
class BaseUrlInterceptor : Interceptor {
    override fun intercept(chain: Interceptor.Chain): Response {
        val request = chain.request()
        if (request.url.host != ServerAddress.PLACEHOLDER_HOST) return chain.proceed(request)
        val target = ServerAddress.rewrite(request.url)
            ?: throw java.io.IOException("No Polder server configured")
        return chain.proceed(request.newBuilder().url(target).build())
    }
}
