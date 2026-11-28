package com.lumamedien.polder.ui.viewer

import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.media3.common.MediaItem
import androidx.media3.exoplayer.ExoPlayer
import com.lumamedien.polder.data.model.GalleryItem
import com.lumamedien.polder.data.pano.DecodeSupport
import com.lumamedien.polder.data.pano.PanoDisplay
import com.lumamedien.polder.data.pano.PanoSource
import com.lumamedien.polder.data.pano.PanoSpec
import com.lumamedien.polder.data.preview.coil.FullImageRequest
import com.lumamedien.polder.data.preview.coil.FullImageSource
import com.lumamedien.polder.data.preview.coil.FullImageSources
import com.lumamedien.polder.data.preview.coil.fullImageRequest
import com.lumamedien.polder.data.preview.coil.thumbRequest
import com.lumamedien.polder.data.settings.SettingsRepository
import com.lumamedien.polder.data.transfer.TransferMonitor
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.launch

/**
 * Was die Seiten der Einzelansicht ([VideoPage], 360°-Seiten) vom ViewModel brauchen. Umgesetzt von der Einzelansicht
 * der Medien ([ViewerViewModel]) und der Einzelansicht im Bereich „Dateien“ – die Seiten selbst (Zoom, Player,
 * Spulen, 360°) sind dieselben, nur die Quellen unterscheiden sich.
 */
interface ViewerPlaybackHost {
    /** Zählt die geladenen Bytes für die Ladeanzeige. */
    val transfers: TransferMonitor

    /** Video, dessen Player läuft (null = alle Videos zeigen ihr Standbild). */
    val startedVideoKey: String?

    /** Ton aus – gilt für alle Videos der Ansicht. */
    val videoMuted: Boolean

    fun playbackOf(key: String): PlaybackSnapshot?

    fun savePlayback(key: String, positionMs: Long, playing: Boolean)

    /** Player für [key] starten: an [positionMs] (sonst am gemerkten Stand), abspielend oder angehalten. */
    fun startVideo(key: String, positionMs: Long? = null, play: Boolean = true)

    fun toggleVideoMuted()

    /** Leisten gezielt ein-/ausblenden (Video: automatisches Ausblenden während der Wiedergabe). */
    fun setChromeVisible(visible: Boolean)

    /** Neuer ExoPlayer (Aufrufer gibt ihn mit release() frei). */
    fun createPlayer(): ExoPlayer

    fun mediaItemFor(item: GalleryItem): MediaItem?

    fun mediaItemFor(source: PanoSource): MediaItem?

    /** Server-URL des Video-Streams (für die Ladeanzeige); null = lokal bzw. unbekannt. */
    fun streamUrlFor(item: GalleryItem): String?

    fun streamUrlFor(source: PanoSource): String?

    /** Projektion, Parameter und Quellen einer 360°-Aufnahme. */
    suspend fun panoSpec(item: GalleryItem): PanoSpec?

    fun decodeSupport(source: PanoSource): DecodeSupport

    /** 360°-Ansicht für [key] aktivieren bzw. mit null beenden. */
    fun setPanoActive(key: String?)

    /** Gewählte Darstellung der 360°-Ansicht (pro Gerät gemerkt, [SettingsRepository.panoDisplay]). */
    val panoDisplay: StateFlow<PanoDisplay>

    /** Darstellung wählen und merken. */
    fun setPanoDisplay(display: PanoDisplay)

    /** Aktuelles Element auf dem Gerät speichern (360°-Video, das hier nicht abspielbar ist). */
    fun saveToDevice()
}

/**
 * Gemerkte Darstellung der 360°-Ansicht für beide Einzelansichten: früh geladen (bis die 360°-Ansicht geöffnet wird,
 * ist der DataStore gelesen), Änderungen werden im Hintergrund gespeichert.
 */
class PanoDisplayPreference(private val settings: SettingsRepository, private val scope: CoroutineScope) {
    val display: StateFlow<PanoDisplay> = settings.panoDisplay.stateIn(scope, SharingStarted.Eagerly, PanoDisplay.DEFAULT)

    fun set(value: PanoDisplay) {
        scope.launch { settings.setPanoDisplay(value) }
    }
}

/** Wiedergabestand eines Videos (überlebt Drehen des Geräts, nicht den Prozess). */
class PlaybackSnapshot(val positionMs: Long, val playing: Boolean)

/**
 * Gemeinsamer Video-Zustand beider Einzelansichten: laufendes Video, Ton aus, Wiedergabestand je Element.
 * Lebt im ViewModel (Compose-State, damit die Seiten neu zeichnen).
 */
class VideoPlaybackState {
    private val playback = HashMap<String, PlaybackSnapshot>()

    var startedVideoKey by mutableStateOf<String?>(null)
        private set

    var muted by mutableStateOf(false)
        private set

    fun savePlayback(key: String, positionMs: Long, playing: Boolean) {
        playback[key] = PlaybackSnapshot(positionMs, playing)
    }

    fun playbackOf(key: String): PlaybackSnapshot? = playback[key]

    fun start(key: String, positionMs: Long?, play: Boolean) {
        val position = positionMs ?: playback[key]?.positionMs ?: 0L
        playback[key] = PlaybackSnapshot(position, play)
        startedVideoKey = key
    }

    /** Seitenwechsel: das vorige Video kehrt zum Standbild zurück. */
    fun onPageChanged(key: String?) {
        if (startedVideoKey != null && startedVideoKey != key) startedVideoKey = null
    }

    fun toggleMuted() {
        muted = !muted
    }
}

/**
 * Bildquellen der Einzelansicht (Coil-Modelle). Standard sind die Medien ([MediaImageSources]); der Bereich „Dateien“
 * setzt über [LocalViewerImageSources] eigene Quellen (Vorschauen der Dateien).
 */
interface ViewerImageSources {
    /** Vorschau (Seite, Filmstreifen, Standbild eines Videos); null = keine. */
    fun thumb(item: GalleryItem): Any?

    /** Vollbild der normalen Ansicht; null = nur die Vorschau. */
    fun full(item: GalleryItem): Any?

    /** Bild für die 360°-Ansicht (Projektion passend zu [ViewerPlaybackHost.panoSpec]). */
    fun panoImage(item: GalleryItem): Any?
}

/** Medien: Rastervorschau über den ThumbFetcher, Vollbild über den FullImageFetcher (lokal → große Vorschau → Original). */
object MediaImageSources : ViewerImageSources {
    override fun thumb(item: GalleryItem): Any = item.thumbRequest()
    override fun full(item: GalleryItem): Any = item.fullImageRequest()
    override fun panoImage(item: GalleryItem): Any = item.fullImageRequest()
}

val LocalViewerImageSources = staticCompositionLocalOf<ViewerImageSources> { MediaImageSources }

/** Server-URLs eines Coil-Modells der Einzelansicht (für die Ladeanzeige). */
internal fun viewerRemoteUrls(model: Any?): List<String> = when (model) {
    is FullImageRequest -> FullImageSources.candidates(model).filterIsInstance<FullImageSource.Remote>().map { it.url }
    is String -> if (model.startsWith("http")) listOf(model) else emptyList()
    else -> emptyList()
}
