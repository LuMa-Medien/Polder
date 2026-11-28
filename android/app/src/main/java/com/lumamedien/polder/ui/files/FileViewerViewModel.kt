package com.lumamedien.polder.ui.files

import android.content.ClipData
import android.content.ClipboardManager
import android.content.Context
import android.os.Build
import androidx.lifecycle.SavedStateHandle
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import androidx.media3.common.MediaItem
import androidx.media3.exoplayer.ExoPlayer
import androidx.navigation.toRoute
import com.lumamedien.polder.data.files.FileDownloader
import com.lumamedien.polder.data.files.FileSortKey
import com.lumamedien.polder.data.files.FileViewerContext
import com.lumamedien.polder.data.files.FilesRepository
import com.lumamedien.polder.data.model.GalleryItem
import com.lumamedien.polder.data.pano.DecodeSupport
import com.lumamedien.polder.data.pano.PanoDisplay
import com.lumamedien.polder.data.pano.PanoSource
import com.lumamedien.polder.data.pano.PanoSpec
import com.lumamedien.polder.data.player.CodecSupport
import com.lumamedien.polder.data.player.PlayerFactory
import com.lumamedien.polder.data.settings.SettingsRepository
import com.lumamedien.polder.data.share.NotEnoughSpaceException
import com.lumamedien.polder.data.transfer.TransferMonitor
import com.lumamedien.polder.R
import com.lumamedien.polder.ui.common.UiEvent
import com.lumamedien.polder.ui.common.UiText
import com.lumamedien.polder.ui.common.toUiText
import com.lumamedien.polder.ui.navigation.Route
import com.lumamedien.polder.ui.viewer.PanoDisplayPreference
import com.lumamedien.polder.ui.viewer.PlaybackSnapshot
import com.lumamedien.polder.ui.viewer.VideoPlaybackState
import com.lumamedien.polder.ui.viewer.ViewerPlaybackHost
import dagger.hilt.android.lifecycle.HiltViewModel
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import javax.inject.Inject

data class FileViewerUiState(
    /** Dateien mit Vorschau des Ordners; null = wird geladen. */
    val entries: List<FileViewerEntry>? = null,
    val initialIndex: Int = 0,
    val currentKey: String = "",
    val error: UiText? = null,
    /** Leisten ein-/ausgeblendet (Tippen aufs Bild). */
    val chromeVisible: Boolean = true,
    /** Element, dessen 360°-Ansicht gerade aktiv ist (Ziehen dreht die Ansicht, Blättern ist gesperrt). */
    val panoActiveKey: String? = null,
    val download: DownloadUi? = null,
) {
    val current: FileViewerEntry? get() = entries?.firstOrNull { it.key == currentKey }
}

/**
 * Einzelansicht im Bereich „Dateien“ (Stil der Samsung Galerie, gleiche Seiten wie die Medien-Einzelansicht): Bilder
 * über die große Vorschau, Videos als Range-Stream des Inhalts, 360° über die Rundumsicht; Blättern durch die Dateien
 * mit Vorschau desselben Ordners. Aktionen wie im Dateien-Bereich: Teilen, Herunterladen, Öffnen mit …
 */
@HiltViewModel
class FileViewerViewModel @Inject constructor(
    savedStateHandle: SavedStateHandle,
    @ApplicationContext private val context: Context,
    private val repo: FilesRepository,
    downloader: FileDownloader,
    viewerContext: FileViewerContext,
    private val playerFactory: PlayerFactory,
    override val transfers: TransferMonitor,
    settings: SettingsRepository,
) : ViewModel(), ViewerPlaybackHost {

    private val route = savedStateHandle.toRoute<Route.FileViewer>()

    private val _events = Channel<UiEvent>(Channel.BUFFERED)
    val events: Flow<UiEvent> = _events.receiveAsFlow()

    private val fetcher = FileFetchRunner(context, downloader, viewModelScope, _events, ::errorText)

    private val _ui = MutableStateFlow(FileViewerUiState(currentKey = FileViewerEntry.keyOf(route.nodeId)))

    val state: StateFlow<FileViewerUiState> = combine(_ui, fetcher.download) { ui, dl -> ui.copy(download = dl) }
        .stateIn(viewModelScope, SharingStarted.WhileSubscribed(5_000), _ui.value)

    init {
        val handed = viewerContext.take(route.nodeId)
        if (handed != null) show(FileViewerEntry.fromFiles(handed)) else load()
        // Video-Cache nicht erst auf dem Main-Thread beim ersten Abspielen anlegen
        viewModelScope.launch(Dispatchers.IO) { playerFactory.warmUp() }
    }

    /** Ordner neu laden (Start ohne übergebene Liste oder nach einem Fehler). */
    fun load() {
        _ui.update { it.copy(error = null) }
        viewModelScope.launch {
            try {
                val sort = FileSortKey.entries.firstOrNull { it.api == route.sort } ?: FileSortKey.NAME
                val page = repo.folder(route.folderId, sort, route.descending)
                show(FileViewerEntry.fromFiles(page.items.filter { !it.isFolder }))
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _ui.update { it.copy(error = errorText(e)) }
            }
        }
    }

    private fun show(entries: List<FileViewerEntry>) {
        val key = FileViewerEntry.keyOf(route.nodeId)
        val index = entries.indexOfFirst { it.key == key }
        if (index < 0) {
            // Datei gibt es nicht (mehr) bzw. ohne Vorschau → schließen
            _events.trySend(UiEvent.Close)
            return
        }
        _ui.update { it.copy(entries = entries, initialIndex = index, currentKey = key, error = null) }
    }

    private fun entryOf(key: String): FileViewerEntry? = _ui.value.entries?.firstOrNull { it.key == key }

    /** Pager hat die Seite gewechselt. */
    fun onPageChanged(key: String?) {
        if (key == null) return
        _ui.update { it.copy(currentKey = key, panoActiveKey = it.panoActiveKey?.takeIf { active -> active == key }) }
        video.onPageChanged(key)
    }

    fun toggleChrome() = _ui.update { it.copy(chromeVisible = !it.chromeVisible) }

    override fun setChromeVisible(visible: Boolean) = _ui.update { it.copy(chromeVisible = visible) }

    // ---- Aktionen wie im Dateien-Bereich ----

    fun share() {
        val entry = _ui.value.current ?: return
        fetcher.run(listOf(entry.file), FetchAction.SHARE)
    }

    /** Nach `Downloads` speichern. */
    override fun saveToDevice() {
        val entry = _ui.value.current ?: return
        fetcher.run(listOf(entry.file), FetchAction.SAVE)
    }

    /** „Öffnen mit …“ (andere App). */
    fun openWith() {
        val entry = _ui.value.current ?: return
        fetcher.run(listOf(entry.file), FetchAction.OPEN)
    }

    fun cancelDownload() = fetcher.cancel()

    /** „Credit kopieren“ (Urhebernennung): Text in die Zwischenablage; ab Android 13 bestätigt das System selbst. */
    fun copyCredit(text: String) {
        val clipboard = context.getSystemService(ClipboardManager::class.java) ?: return
        clipboard.setPrimaryClip(ClipData.newPlainText(context.getString(R.string.files_credit_copy), text))
        if (Build.VERSION.SDK_INT < 33) _events.trySend(UiEvent.Message(UiText.Res(R.string.files_credit_copied)))
    }

    // ---- 360° ----

    override fun setPanoActive(key: String?) = _ui.update { it.copy(panoActiveKey = key) }

    override suspend fun panoSpec(item: GalleryItem): PanoSpec? = entryOf(item.key)?.panoSpec()

    override fun decodeSupport(source: PanoSource): DecodeSupport = CodecSupport.check(source)

    private val panoDisplayPref = PanoDisplayPreference(settings, viewModelScope)

    override val panoDisplay: StateFlow<PanoDisplay> get() = panoDisplayPref.display

    override fun setPanoDisplay(display: PanoDisplay) = panoDisplayPref.set(display)

    override fun mediaItemFor(source: PanoSource): MediaItem? = entryFor(source)?.mediaItemFor(source)

    override fun streamUrlFor(source: PanoSource): String? = entryFor(source)?.streamUrlFor(source)

    private fun entryFor(source: PanoSource): FileViewerEntry? = source.mediaId?.let { entryOf(FileViewerEntry.keyOf(it)) }

    // ---- Video ----

    private val video = VideoPlaybackState()

    override val startedVideoKey: String? get() = video.startedVideoKey

    override val videoMuted: Boolean get() = video.muted

    override fun playbackOf(key: String): PlaybackSnapshot? = video.playbackOf(key)

    override fun savePlayback(key: String, positionMs: Long, playing: Boolean) = video.savePlayback(key, positionMs, playing)

    override fun startVideo(key: String, positionMs: Long?, play: Boolean) = video.start(key, positionMs, play)

    override fun toggleVideoMuted() = video.toggleMuted()

    override fun createPlayer(): ExoPlayer = playerFactory.create()

    override fun mediaItemFor(item: GalleryItem): MediaItem? = entryOf(item.key)?.mediaItem()

    override fun streamUrlFor(item: GalleryItem): String? = entryOf(item.key)?.streamUrl

    private fun errorText(e: Throwable): UiText = when (e) {
        is NotEnoughSpaceException -> UiText.Res(R.string.files_no_space)
        else -> e.toUiText()
    }
}
