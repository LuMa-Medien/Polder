package com.lumamedien.polder.ui.viewer

import androidx.lifecycle.SavedStateHandle
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import androidx.media3.common.MediaItem
import androidx.media3.exoplayer.ExoPlayer
import androidx.navigation.toRoute
import androidx.paging.PagingData
import androidx.paging.cachedIn
import com.lumamedien.polder.data.media.MediaRepository
import com.lumamedien.polder.data.model.GalleryFilter
import com.lumamedien.polder.data.model.GalleryItem
import com.lumamedien.polder.data.model.MediaDetails
import com.lumamedien.polder.data.pano.DecodeSupport
import com.lumamedien.polder.data.pano.PanoDisplay
import com.lumamedien.polder.data.pano.PanoSource
import com.lumamedien.polder.data.pano.PanoSpec
import com.lumamedien.polder.data.player.CodecSupport
import com.lumamedien.polder.data.player.PlayerFactory
import com.lumamedien.polder.data.remote.ApiUrls
import com.lumamedien.polder.data.settings.SettingsRepository
import com.lumamedien.polder.data.transfer.TransferMonitor
import com.lumamedien.polder.ui.common.MediaActionController
import com.lumamedien.polder.ui.common.UiEvent
import com.lumamedien.polder.ui.navigation.Route
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.filterNotNull
import kotlinx.coroutines.flow.flatMapLatest
import kotlinx.coroutines.flow.flowOf
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.launch
import javax.inject.Inject

data class ViewerUiState(
    /** Startseite im Pager (null = wird noch ermittelt). */
    val initialIndex: Int? = null,
    val currentKey: String = "",
    val currentItem: GalleryItem? = null,
    val details: MediaDetails? = null,
    /** Detailbereich (Hochwischen) sichtbar. */
    val showDetails: Boolean = false,
    /** Leisten ein-/ausgeblendet (Tippen aufs Bild). */
    val chromeVisible: Boolean = true,
    val busy: Boolean = false,
    val isShareAvailable: Boolean = false,
    val isTrashContext: Boolean = false,
    /** Element, dessen 360°-Ansicht gerade aktiv ist (Ziehen dreht die Ansicht, Blättern ist gesperrt). */
    val panoActiveKey: String? = null,
)

/**
 * Einzelansicht: Liste des Kontexts (Zeitleiste/Album/Kategorie/Favoriten/Papierkorb …) als Paging für
 * HorizontalPager, aktuelles Element mit Details und Aktionen (Favorit, Archiv, Beschreibung, Löschen,
 * Wiederherstellen, endgültig löschen, Teilen, Auf Gerät speichern, Original anzeigen, RAW-Paar).
 */
@HiltViewModel
class ViewerViewModel @Inject constructor(
    savedStateHandle: SavedStateHandle,
    private val media: MediaRepository,
    private val playerFactory: PlayerFactory,
    val actions: MediaActionController,
    /** Zählt die geladenen Bytes für die Ladeanzeige (Bild: Original/große Vorschau, Video: Stream). */
    override val transfers: TransferMonitor,
    settings: SettingsRepository,
) : ViewModel(), ViewerPlaybackHost {

    private val route = savedStateHandle.toRoute<Route.Viewer>()
    val filter: GalleryFilter = GalleryFilter.decode(route.filter)

    init {
        actions.attach(viewModelScope)
    }

    val events: Flow<UiEvent> = actions.events

    private val initialIndex = MutableStateFlow<Int?>(route.index.takeIf { it >= 0 })
    private val currentKey = MutableStateFlow(route.key)
    private val showDetails = MutableStateFlow(false)
    private val chromeVisible = MutableStateFlow(true)
    private val panoActive = MutableStateFlow<String?>(null)

    init {
        viewModelScope.launch {
            // Mit Positionshinweis aus dem Raster startet die Ansicht sofort; die Zählung läuft zur Kontrolle nach
            val position = media.positionOf(filter, route.key)
            val hint = initialIndex.value
            if (hint == null) {
                initialIndex.value = position.coerceAtLeast(0)
            } else if (position >= 0 && position != hint) {
                initialIndex.value = position
            }
        }
        // Video-Cache nicht erst auf dem Main-Thread beim ersten Abspielen anlegen
        viewModelScope.launch(Dispatchers.IO) { playerFactory.warmUp() }
    }

    /** Elemente des Kontexts; Start bei [ViewerUiState.initialIndex]. */
    val items: Flow<PagingData<GalleryItem>> = initialIndex.filterNotNull()
        .flatMapLatest { index -> media.pager(filter, index) }
        .cachedIn(viewModelScope)

    private val currentItem = currentKey.flatMapLatest { media.observeItem(it) }
    private val details = currentKey.flatMapLatest { key -> if (key.isEmpty()) flowOf(null) else media.observeDetails(key) }

    val state: StateFlow<ViewerUiState> = combine(
        combine(initialIndex, currentKey) { i, k -> i to k },
        currentItem,
        details,
        combine(showDetails, chromeVisible, panoActive) { s, c, p -> Triple(s, c, p) },
        actions.busy,
    ) { ik, item, det, sc, busy ->
        ViewerUiState(
            initialIndex = ik.first,
            currentKey = ik.second,
            currentItem = item,
            details = det,
            showDetails = sc.first,
            chromeVisible = sc.second,
            busy = busy,
            isShareAvailable = actions.isShareAvailable,
            isTrashContext = filter == GalleryFilter.Trash,
            panoActiveKey = sc.third,
        )
    }.stateIn(viewModelScope, SharingStarted.WhileSubscribed(5_000), ViewerUiState(currentKey = route.key))

    /** Pager hat die Seite gewechselt. */
    fun onPageChanged(item: GalleryItem?) {
        if (item != null && item.key != currentKey.value) currentKey.value = item.key
        if (panoActive.value != null && panoActive.value != item?.key) panoActive.value = null
        // Seitenwechsel: das vorige Video kehrt zum Standbild zurück (Drehen behält die Wiedergabe)
        video.onPageChanged(item?.key)
    }

    fun setShowDetails(show: Boolean) {
        showDetails.value = show
        // Details und 360°-Ansicht schließen sich aus (die GL-Fläche folgt der Verkleinerung nicht)
        if (show) panoActive.value = null
    }

    // ---- 360° ----

    /** 360°-Ansicht für [key] aktivieren bzw. mit null beenden. */
    override fun setPanoActive(key: String?) {
        panoActive.value = key
        if (key != null) showDetails.value = false
    }

    /** Projektion, Parameter und Quellen eines 360°-Mediums (nur Cloud-Medien). */
    override suspend fun panoSpec(item: GalleryItem): PanoSpec? {
        val id = item.cloudId ?: return null
        // ohne gespeicherte Parameter (z. B. Zeile gerade neu geschrieben): Standardwerte, Quelle = Original
        val spec = media.panoSpec(id) ?: PanoSpec(
            cloudId = id,
            projection = item.projection ?: return null,
            params = null,
            videoCodec = null,
            width = item.width,
            height = item.height,
            localUri = item.contentUri,
            playback = emptyList(),
        )
        // lokale Kopie aus der Zeitleiste hat Vorrang (gleiche Datei, kein Netz)
        return if (item.contentUri != null) spec.copy(localUri = item.contentUri) else spec
    }

    override fun mediaItemFor(source: PanoSource): MediaItem? = playerFactory.mediaItemFor(source)

    override fun streamUrlFor(source: PanoSource): String? =
        if (source.localUri == null) PlayerFactory.mediaStreamUrl(source) else null

    override fun decodeSupport(source: PanoSource): DecodeSupport = CodecSupport.check(source)

    private val panoDisplayPref = PanoDisplayPreference(settings, viewModelScope)

    override val panoDisplay: StateFlow<PanoDisplay> get() = panoDisplayPref.display

    override fun setPanoDisplay(display: PanoDisplay) = panoDisplayPref.set(display)

    fun toggleChrome() {
        chromeVisible.value = !chromeVisible.value
    }

    /** Leisten gezielt ein-/ausblenden (Video: automatisches Ausblenden während der Wiedergabe). */
    override fun setChromeVisible(visible: Boolean) {
        chromeVisible.value = visible
    }

    private fun current(): List<GalleryItem> = listOfNotNull(state.value.currentItem)

    fun toggleFavorite() {
        val item = state.value.currentItem ?: return
        actions.setFavorite(listOf(item), !item.isFavorite)
    }

    fun setArchived(archived: Boolean) = actions.setArchived(current(), archived)

    fun setDescription(text: String?) {
        val id = state.value.details?.cloudId ?: return
        actions.setDescription(id, text)
    }

    /** In den Papierkorb; bei lokaler Kopie folgt ein System-Dialog (UiEvent.LaunchIntentSender). */
    fun trash() = actions.trash(current())

    fun restoreFromTrash() = actions.restoreFromTrash(current())

    fun purge() = actions.purge(current())

    fun share() = actions.share(current())

    override fun saveToDevice() = actions.saveToDevice(current())

    /** „Original anzeigen“ bei bearbeiteten Fotos. */
    fun showOriginal() {
        val key = state.value.details?.editedOriginalKey ?: return
        actions.emit(UiEvent.OpenViewer(key))
    }

    /** RAW ↔ JPEG desselben Paares öffnen. */
    fun showRawPair() {
        val key = state.value.details?.rawPairKey ?: return
        actions.emit(UiEvent.OpenViewer(key))
    }

    fun onSystemRequestResult(ok: Boolean) = actions.onSystemRequestResult(ok)

    // ---- Video ----

    private val video = VideoPlaybackState()

    override fun savePlayback(key: String, positionMs: Long, playing: Boolean) = video.savePlayback(key, positionMs, playing)

    override fun playbackOf(key: String): PlaybackSnapshot? = video.playbackOf(key)

    /** Video, dessen Player läuft (null = alle Videos zeigen ihr Standbild). Überlebt das Drehen des Geräts. */
    override val startedVideoKey: String? get() = video.startedVideoKey

    /** Ton aus – gilt für alle Videos dieser Ansicht (wie in der Samsung Galerie). */
    override val videoMuted: Boolean get() = video.muted

    /**
     * Player für [key] starten: an [positionMs] (sonst am gemerkten Stand) und abspielend oder – beim Spulen
     * vor dem ersten Abspielen – angehalten.
     */
    override fun startVideo(key: String, positionMs: Long?, play: Boolean) = video.start(key, positionMs, play)

    override fun toggleVideoMuted() = video.toggleMuted()

    /** Neuer ExoPlayer (Aufrufer gibt ihn mit release() frei). */
    override fun createPlayer(): ExoPlayer = playerFactory.create()

    override fun mediaItemFor(item: GalleryItem): MediaItem? = playerFactory.mediaItemFor(item)

    override fun streamUrlFor(item: GalleryItem): String? =
        if (item.contentUri == null) item.cloudId?.let { ApiUrls.original(it) } else null
}
