@file:OptIn(UnstableApi::class)

package com.lumamedien.polder.ui.viewer

import android.graphics.Bitmap
import android.view.TextureView
import androidx.annotation.OptIn
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableLongStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.media3.common.util.UnstableApi
import androidx.media3.exoplayer.ExoPlayer
import androidx.media3.exoplayer.SeekParameters
import androidx.media3.ui.PlayerView
import kotlin.math.abs
import kotlin.math.max
import kotlin.math.roundToInt

/**
 * Laufende Wiedergabe der aktuellen Videoseite. Die Seite ([VideoPage]) erzeugt Player und Sitzung, die Leisten
 * der Einzelansicht (Wiedergabe-Pill, Stummschalten, Standbild, Filmstreifen) bedienen sie über die [VideoBridge].
 */
@Stable
internal class VideoSession(val key: String, val player: ExoPlayer, val ui: PlayerUi) {
    /** Videofläche (TextureView in der PlayerView) für Standbilder. */
    var view: PlayerView? = null

    /** Gerade wird frei gespult (Filmstreifen oder Gedrückthalten auf dem Video). */
    var scrubbing by mutableStateOf(false)
        private set

    /** Zielposition beim Spulen (wird groß angezeigt). */
    var scrubPositionMs by mutableLongStateOf(0L)
        private set

    private var resumeAfterScrub = false
    private var lastSeekMs = -1L

    /** Gezeigte Position: beim Spulen das Ziel, sonst die Wiedergabeposition. */
    val shownPositionMs: Long get() = if (scrubbing) scrubPositionMs else ui.positionMs

    val durationMs: Long get() = ui.durationMs

    fun togglePlay() {
        when {
            ui.ended -> {
                player.seekTo(0L)
                player.play()
            }
            player.playWhenReady -> player.pause()
            else -> player.play()
        }
    }

    fun seekBy(deltaMs: Long) {
        val target = VideoLogic.seekTarget(player.currentPosition.coerceAtLeast(0L), deltaMs, ui.durationMs)
        player.seekTo(target)
        ui.positionMs = target
    }

    /** Spulen beginnt: Wiedergabe anhalten, schnelle Sprünge auf Schlüsselbilder. */
    fun beginScrub() {
        if (scrubbing) return
        resumeAfterScrub = player.playWhenReady && !ui.ended
        player.pause()
        player.setSeekParameters(SeekParameters.CLOSEST_SYNC)
        scrubPositionMs = player.currentPosition.coerceAtLeast(0L)
        lastSeekMs = -1L
        scrubbing = true
    }

    fun scrubTo(positionMs: Long) {
        if (!scrubbing) beginScrub()
        scrubPositionMs = positionMs
        // nicht bei jedem Pixel neu suchen: ab ca. 1/400 der Dauer (mind. 40 ms)
        val step = max(40L, ui.durationMs / 400)
        if (lastSeekMs < 0L || abs(positionMs - lastSeekMs) >= step) {
            lastSeekMs = positionMs
            player.seekTo(positionMs)
        }
    }

    /** Spulen endet: genau auf das Ziel springen, Wiedergabe ggf. fortsetzen. */
    fun endScrub() {
        if (!scrubbing) return
        player.setSeekParameters(SeekParameters.EXACT)
        player.seekTo(scrubPositionMs)
        ui.positionMs = scrubPositionMs
        scrubbing = false
        if (resumeAfterScrub) player.play()
    }

    /** Aktuelles Bild in Videoauflösung (aus der TextureView); null, wenn (noch) nichts gezeigt wird. */
    fun captureFrame(): Bitmap? {
        val texture = view?.videoSurfaceView as? TextureView ?: return null
        if (!texture.isAvailable) return null
        val size = player.videoSize
        var w = (size.width * size.pixelWidthHeightRatio).roundToInt()
        var h = size.height
        if (w <= 0 || h <= 0) return texture.bitmap
        // sehr große Videos (8K) begrenzen: Speicher
        val longest = max(w, h)
        if (longest > MAX_STILL_EDGE) {
            val factor = MAX_STILL_EDGE.toFloat() / longest
            w = (w * factor).roundToInt()
            h = (h * factor).roundToInt()
        }
        return texture.getBitmap(w, h)
    }

    private companion object {
        const val MAX_STILL_EDGE = 4096
    }
}

/** Verbindung zwischen der aktiven Videoseite und den Leisten der Einzelansicht. */
@Stable
internal class VideoBridge {
    var session by mutableStateOf<VideoSession?>(null)

    /** Zeitpunkt der letzten Bedienung (verlängert das automatische Ausblenden der Leisten). */
    var lastInteraction by mutableLongStateOf(0L)
        private set

    /** Leisten nicht automatisch ausblenden (z. B. Menü offen). */
    var chromeHeld by mutableStateOf(false)

    fun touch() {
        lastInteraction = System.nanoTime()
    }

    /** Sitzung des Videos [key], falls dieses gerade abgespielt wird. */
    fun sessionFor(key: String?): VideoSession? = session?.takeIf { key != null && it.key == key }
}
