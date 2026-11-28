package com.lumamedien.polder.data.player

import android.content.Context
import android.net.Uri
import android.os.Looper
import androidx.annotation.OptIn
import androidx.media3.common.AudioAttributes
import androidx.media3.common.C
import androidx.media3.common.MediaItem
import androidx.media3.common.util.UnstableApi
import androidx.media3.database.StandaloneDatabaseProvider
import androidx.media3.datasource.DataSource
import androidx.media3.datasource.DefaultDataSource
import androidx.media3.datasource.cache.CacheDataSource
import androidx.media3.datasource.cache.LeastRecentlyUsedCacheEvictor
import androidx.media3.datasource.cache.SimpleCache
import androidx.media3.datasource.okhttp.OkHttpDataSource
import androidx.media3.exoplayer.ExoPlayer
import androidx.media3.exoplayer.source.DefaultMediaSourceFactory
import com.lumamedien.polder.data.model.GalleryItem
import com.lumamedien.polder.data.pano.PanoSource
import com.lumamedien.polder.data.remote.ApiUrls
import com.lumamedien.polder.data.settings.SettingsRepository
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.runBlocking
import okhttp3.OkHttpClient
import java.io.File
import javax.inject.Inject
import javax.inject.Singleton

/**
 * Video-Plattencache (LRU, cacheDir/video). Genau eine Instanz pro Verzeichnis.
 * [cache] blockiert beim ersten Zugriff (DataStore + Index laden) – nur aus Hintergrund-Threads verwenden
 * (PlayerFactory: Lade-Thread von ExoPlayer; warmUp/Settings/Abmelden: Dispatchers.IO).
 */
@Singleton
class VideoCache @Inject constructor(
    @ApplicationContext private val context: Context,
    private val settings: SettingsRepository,
) {
    @get:OptIn(UnstableApi::class)
    val cache: SimpleCache by lazy {
        val totalMb = runBlocking { settings.current().cacheSizeMb }
        // 40 % des Cache-Budgets für Videos, 60 % für Bilder (Coil)
        val bytes = totalMb.toLong() * 1024 * 1024 * 4 / 10
        createCache(bytes)
    }

    @OptIn(UnstableApi::class)
    private fun createCache(bytes: Long): SimpleCache =
        SimpleCache(File(context.cacheDir, "video"), LeastRecentlyUsedCacheEvictor(bytes), StandaloneDatabaseProvider(context))

    /** Alle zwischengespeicherten Videos verwerfen (Abmelden). */
    @OptIn(UnstableApi::class)
    fun clear() {
        val c = cache
        c.keys.toList().forEach { key -> c.removeResource(key) }
    }

    @OptIn(UnstableApi::class)
    fun sizeBytes(): Long = cache.cacheSpace
}

/**
 * Erzeugt ExoPlayer-Instanzen: Cloud-Videos per OkHttp (Authorization-Header über den Auth-Client,
 * HTTP-Range) mit CacheDataSource; lokale Videos direkt über die content-URI.
 * Der Aufrufer gibt den Player mit release() frei.
 *
 * [looper]: Thread des Players (Standard: der aufrufende Thread, z. B. Main). [manageAudio] = false für die
 * Video-Vorschau der System-Bildauswahl: dort regelt die Bildauswahl Audiofokus und Lautstärke selbst.
 */
@Singleton
class PlayerFactory @Inject constructor(
    @ApplicationContext private val context: Context,
    private val client: OkHttpClient,
    private val videoCache: VideoCache,
) {
    @OptIn(UnstableApi::class)
    fun create(looper: Looper? = null, manageAudio: Boolean = true): ExoPlayer {
        val http = OkHttpDataSource.Factory(client)
        // Der Cache (DataStore-Lesen + SimpleCache-Index laden) wird erst beim Erzeugen der DataSource angefasst –
        // das passiert auf ExoPlayers Lade-Thread, nie auf dem Main-Thread (create() läuft in der Composition).
        val cached = DataSource.Factory {
            CacheDataSource.Factory()
                .setCache(videoCache.cache)
                .setUpstreamDataSourceFactory(http)
                .setFlags(CacheDataSource.FLAG_IGNORE_CACHE_ON_ERROR)
                .createDataSource()
        }
        // DefaultDataSource: http(s) → Cache+OkHttp, content:// → ContentDataSource
        val upstream = DefaultDataSource.Factory(context, cached)
        val builder = ExoPlayer.Builder(context)
            .setMediaSourceFactory(DefaultMediaSourceFactory(upstream))
            // Audiofokus (Musik anderer Apps pausiert) und Pause beim Ausstecken der Kopfhörer
            .setAudioAttributes(
                AudioAttributes.Builder()
                    .setUsage(C.USAGE_MEDIA)
                    .setContentType(C.AUDIO_CONTENT_TYPE_MOVIE)
                    .build(),
                manageAudio,
            )
            .setHandleAudioBecomingNoisy(manageAudio)
        if (looper != null) builder.setLooper(looper)
        return builder.build()
    }

    /** Legt den Video-Cache vorab an (im Hintergrund), damit das erste Abspielen den Main-Thread nicht blockiert. */
    @OptIn(UnstableApi::class)
    fun warmUp() {
        try {
            videoCache.sizeBytes()
        } catch (_: Exception) {
            // wird beim Abspielen erneut versucht
        }
    }

    /** MediaItem: lokal vorhanden → content-URI, sonst Original-Stream vom Server. */
    fun mediaItemFor(item: GalleryItem): MediaItem? {
        val local = item.contentUri
        if (local != null) return MediaItem.fromUri(Uri.parse(local))
        val id = item.cloudId ?: return null
        return MediaItem.Builder().setUri(ApiUrls.original(id)).setMediaId(item.key).build()
    }

    /**
     * 360°-Quelle der Mediathek (Original, Proxy-Video der Kamera, vom PC erzeugte Abspielversion): lokale Kopie, sonst
     * Range-Stream vom Server.
     */
    fun mediaItemFor(source: PanoSource): MediaItem? {
        val local = source.localUri
        if (local != null) return MediaItem.fromUri(Uri.parse(local))
        val url = mediaStreamUrl(source) ?: return null
        return MediaItem.Builder().setUri(url).setMediaId("c:${source.mediaId}").build()
    }

    companion object {
        /** Server-URL einer 360°-Quelle der Mediathek: `/media/{id}/original` bzw. `/media/{id}/playback/{playbackId}`. */
        fun mediaStreamUrl(source: PanoSource): String? {
            val id = source.mediaId ?: return null
            val playbackId = source.playbackId ?: return ApiUrls.original(id)
            return ApiUrls.mediaPlayback(id, playbackId)
        }
    }
}
