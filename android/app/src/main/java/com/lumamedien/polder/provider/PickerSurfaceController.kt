package com.lumamedien.polder.provider

import android.content.ContentResolver
import android.graphics.Point
import android.os.Build
import android.os.Bundle
import android.os.Handler
import android.os.HandlerThread
import android.provider.CloudMediaProvider
import android.provider.CloudMediaProvider.CloudMediaSurfaceStateChangedCallback
import android.provider.CloudMediaProviderContract
import android.util.Log
import android.view.Surface
import androidx.annotation.OptIn
import androidx.annotation.RequiresApi
import androidx.media3.common.PlaybackException
import androidx.media3.common.Player
import androidx.media3.common.VideoSize
import androidx.media3.common.util.UnstableApi
import androidx.media3.exoplayer.ExoPlayer

/**
 * Video-Vorschau der System-Bildauswahl (ab Android 13): spielt Cloud-Videos per ExoPlayer direkt in die Surface
 * der Bildauswahl – über dieselbe authentifizierte OkHttp-Datenquelle (Range-Anfragen, Video-Cache) wie der Viewer,
 * bei vorhandener lokaler Kopie aus dieser (scheitert sie, einmal das Original vom Server).
 *
 * Ablauf (siehe RemotePreviewSession der Bildauswahl): onPlayerCreate → onSurfaceCreated(surfaceId, surface, mediaId)
 * → wir melden BUFFERING/READY und die Videogröße (MEDIA_SIZE_CHANGED, erst dann blendet die Bildauswahl das
 * Vorschaubild aus) → onMediaPlay → STARTED; Pause → PAUSED; Ende → COMPLETED (ohne Schleife); Fehler →
 * ERROR_RETRIABLE_FAILURE (Netz) bzw. ERROR_PERMANENT_FAILURE.
 *
 * Ein Player für alle Surfaces (es läuft immer nur das sichtbare Video). Alle Player-Zugriffe laufen auf einem eigenen
 * Thread ([thread]); die Binder-Aufrufe der Bildauswahl werden dorthin weitergereicht. Audiofokus und Stummschaltung
 * regelt die Bildauswahl (onConfigChange); der Player fordert selbst keinen Audiofokus an. Ohne Surface wird der
 * Player nach [IDLE_RELEASE_MS] freigegeben (die Bildauswahl kann beendet werden, ohne onDestroy zu rufen) und bei
 * Bedarf neu erzeugt; onDestroy beendet auch den Thread.
 */
@RequiresApi(Build.VERSION_CODES.TIRAMISU)
@OptIn(UnstableApi::class)
internal class PickerSurfaceController(
    private val backend: ProviderBackend,
    looping: Boolean,
    muted: Boolean,
    private val callback: CloudMediaSurfaceStateChangedCallback,
) : CloudMediaProvider.CloudMediaSurfaceController() {

    private val thread = HandlerThread("polder-picker-video").apply { start() }
    private val handler = Handler(thread.looper)

    @Volatile
    private var destroyed = false

    // ---- Zustand: nur auf [thread] ----
    private var player: ExoPlayer? = null
    private var looping = looping
    private var muted = muted
    private var surfaceId = NO_SURFACE
    private var mediaId: String? = null

    /** Spielt die aktuelle Quelle die lokale Kopie (dann bei einem Fehler einmal auf den Server ausweichen)? */
    private var playingLocal = false

    /** Videogröße für die aktuelle Quelle schon gemeldet? */
    private var sizeReported = false

    private val idleRelease = Runnable { releasePlayer() }

    private val listener = object : Player.Listener {
        override fun onPlaybackStateChanged(playbackState: Int) {
            when (playbackState) {
                Player.STATE_BUFFERING -> report(CloudMediaSurfaceStateChangedCallback.PLAYBACK_STATE_BUFFERING)
                Player.STATE_READY -> {
                    report(CloudMediaSurfaceStateChangedCallback.PLAYBACK_STATE_READY)
                    // Größe spätestens jetzt melden (vor STARTED): gleich große Videos nacheinander lösen nicht in
                    // jedem Fall ein eigenes onVideoSizeChanged aus, und ohne Größe zeigt die Bildauswahl nur das Standbild
                    if (!sizeReported) player?.let { reportSize(it.videoSize) }
                }
                Player.STATE_ENDED -> report(CloudMediaSurfaceStateChangedCallback.PLAYBACK_STATE_COMPLETED)
                else -> Unit
            }
        }

        override fun onIsPlayingChanged(isPlaying: Boolean) {
            val p = player ?: return
            when {
                isPlaying -> report(CloudMediaSurfaceStateChangedCallback.PLAYBACK_STATE_STARTED)
                // nur echte Pausen melden; Puffern/Ende/Fehler melden die anderen Rückrufe
                !p.playWhenReady -> report(CloudMediaSurfaceStateChangedCallback.PLAYBACK_STATE_PAUSED)
            }
        }

        override fun onVideoSizeChanged(videoSize: VideoSize) {
            reportSize(videoSize)
        }

        override fun onPlayerError(error: PlaybackException) {
            val p = player
            val id = mediaId
            if (p != null && id != null && playingLocal) {
                Log.w(TAG, "Lokale Kopie nicht abspielbar (${error.errorCodeName}) – Original vom Server")
                prepare(p, id, preferLocal = false)
                return
            }
            Log.w(TAG, "Wiedergabefehler: ${error.errorCodeName}")
            report(
                if (CloudPickerLogic.isRetriablePlaybackError(error.errorCode)) {
                    CloudMediaSurfaceStateChangedCallback.PLAYBACK_STATE_ERROR_RETRIABLE_FAILURE
                } else {
                    CloudMediaSurfaceStateChangedCallback.PLAYBACK_STATE_ERROR_PERMANENT_FAILURE
                },
            )
        }
    }

    override fun onPlayerCreate() = post { ensurePlayer() }

    override fun onPlayerRelease() = post { releasePlayer() }

    override fun onSurfaceCreated(surfaceId: Int, surface: Surface, mediaId: String) = post {
        handler.removeCallbacks(idleRelease)
        val p = ensurePlayer()
        // Läuft noch das vorige Video: anhalten. pause() setzt auch playWhenReady zurück – sonst startete das neue
        // Video von selbst, sobald es bereit ist (die Bildauswahl ruft onMediaPlay erst nach READY).
        p.pause()
        this.surfaceId = surfaceId
        this.mediaId = mediaId
        p.setVideoSurface(surface)
        prepare(p, mediaId, preferLocal = true)
    }

    override fun onSurfaceChanged(surfaceId: Int, format: Int, width: Int, height: Int) {
        // Größenänderungen der Surface übernimmt ExoPlayer selbst
    }

    override fun onSurfaceDestroyed(surfaceId: Int) = post {
        if (surfaceId != this.surfaceId) return@post // Player zeigt schon ein anderes Video
        player?.let {
            it.stop() // beendet auch das Laden übers Netz
            it.clearVideoSurface()
        }
        this.surfaceId = NO_SURFACE
        this.mediaId = null
        handler.postDelayed(idleRelease, IDLE_RELEASE_MS)
    }

    override fun onMediaPlay(surfaceId: Int) = post {
        if (surfaceId != this.surfaceId) return@post
        val p = player ?: return@post
        val id = mediaId
        when {
            // nach einem Fehler („Erneut versuchen“ der Bildauswahl): Quelle neu vorbereiten, jetzt vom Server
            (p.playerError != null || p.playbackState == Player.STATE_IDLE) && id != null -> prepare(p, id, preferLocal = false)
            // nach dem Ende (ohne Schleife) von vorn
            p.playbackState == Player.STATE_ENDED -> p.seekTo(0L)
        }
        p.play()
    }

    override fun onMediaPause(surfaceId: Int) = post {
        if (surfaceId != this.surfaceId) return@post
        player?.pause()
    }

    override fun onMediaSeekTo(surfaceId: Int, timestampMillis: Long) = post {
        if (surfaceId != this.surfaceId) return@post
        player?.seekTo(timestampMillis.coerceAtLeast(0L))
    }

    override fun onConfigChange(config: Bundle) {
        val loop = if (config.containsKey(CloudMediaProviderContract.EXTRA_LOOPING_PLAYBACK_ENABLED)) {
            config.getBoolean(CloudMediaProviderContract.EXTRA_LOOPING_PLAYBACK_ENABLED)
        } else {
            null
        }
        val mute = if (config.containsKey(CloudMediaProviderContract.EXTRA_SURFACE_CONTROLLER_AUDIO_MUTE_ENABLED)) {
            config.getBoolean(CloudMediaProviderContract.EXTRA_SURFACE_CONTROLLER_AUDIO_MUTE_ENABLED)
        } else {
            null
        }
        post {
            loop?.let { looping = it }
            mute?.let { muted = it }
            player?.let { applyConfig(it) }
        }
    }

    override fun onDestroy() {
        post {
            handler.removeCallbacks(idleRelease)
            releasePlayer()
            thread.quitSafely()
        }
        destroyed = true
    }

    // ---- intern (Player-Thread) ----

    private fun ensurePlayer(): ExoPlayer {
        player?.let { return it }
        val p = backend.createPreviewPlayer(thread.looper)
        p.addListener(listener)
        applyConfig(p)
        player = p
        return p
    }

    private fun applyConfig(p: ExoPlayer) {
        p.repeatMode = if (looping) Player.REPEAT_MODE_ONE else Player.REPEAT_MODE_OFF
        p.volume = if (muted) 0f else 1f
    }

    private fun releasePlayer() {
        val p = player ?: return
        player = null
        p.removeListener(listener)
        p.release()
        surfaceId = NO_SURFACE
        mediaId = null
    }

    /** Quelle des Mediums setzen und vorbereiten; unbekanntes Medium oder keine Anmeldung → dauerhafter Fehler. */
    private fun prepare(p: ExoPlayer, id: String, preferLocal: Boolean) {
        val row = try {
            backend.requireSignedIn()
            backend.media(id)
        } catch (e: Exception) {
            Log.w(TAG, "Video nicht verfügbar: ${e.javaClass.simpleName}")
            null
        }
        if (row == null) {
            report(CloudMediaSurfaceStateChangedCallback.PLAYBACK_STATE_ERROR_PERMANENT_FAILURE)
            return
        }
        val item = backend.videoMediaItem(row, preferLocal)
        playingLocal = preferLocal && row.localUri != null
        sizeReported = false
        p.setMediaItem(item)
        p.prepare()
    }

    private fun reportSize(videoSize: VideoSize) {
        val size = CloudPickerLogic.videoDisplaySize(videoSize.width, videoSize.height, videoSize.pixelWidthHeightRatio)
            ?: return
        val info = Bundle()
        info.putParcelable(ContentResolver.EXTRA_SIZE, Point(size.first, size.second))
        report(CloudMediaSurfaceStateChangedCallback.PLAYBACK_STATE_MEDIA_SIZE_CHANGED, info)
        sizeReported = true
    }

    private fun report(state: Int, info: Bundle? = null) {
        if (surfaceId == NO_SURFACE) return
        try {
            callback.setPlaybackState(surfaceId, state, info)
        } catch (e: Exception) {
            Log.w(TAG, "Status nicht übermittelt: ${e.javaClass.simpleName}")
        }
    }

    /** Auf dem Player-Thread ausführen; Fehler dort beenden nie den Prozess. */
    private fun post(block: () -> Unit) {
        if (destroyed) return
        handler.post {
            try {
                block()
            } catch (e: Exception) {
                Log.w(TAG, "Video-Vorschau: ${e.javaClass.simpleName}: ${e.message}")
            }
        }
    }

    private companion object {
        const val TAG = "CloudMediaProvider"
        const val NO_SURFACE = -1

        /** Ohne Surface so lange warten, bis der Player freigegeben wird. */
        const val IDLE_RELEASE_MS = 60_000L
    }
}
