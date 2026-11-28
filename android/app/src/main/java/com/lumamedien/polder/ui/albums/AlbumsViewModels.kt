package com.lumamedien.polder.ui.albums

import androidx.lifecycle.SavedStateHandle
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import androidx.paging.PagingData
import androidx.paging.cachedIn
import com.lumamedien.polder.data.media.MediaRepository
import com.lumamedien.polder.data.model.AlbumOverview
import com.lumamedien.polder.data.model.GalleryFilter
import com.lumamedien.polder.data.model.GalleryItem
import com.lumamedien.polder.data.settings.AppSettings
import com.lumamedien.polder.data.settings.SettingsRepository
import com.lumamedien.polder.ui.common.MediaActionController
import com.lumamedien.polder.ui.common.SelectionState
import com.lumamedien.polder.ui.common.UiEvent
import com.lumamedien.polder.ui.common.rateLimit
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.launch
import javax.inject.Inject

/**
 * Alben-Übersicht: Kategorien (Herkunft: Kamera, WhatsApp …), Google-Alben, Personen,
 * Favoriten, Videos, Archiv, Papierkorb – jeweils mit Anzahl und Cover (ThumbRequest).
 */
@HiltViewModel
class AlbumsViewModel @Inject constructor(
    media: MediaRepository,
    private val settings: SettingsRepository,
) : ViewModel() {
    val state: StateFlow<AlbumOverview> = media.observeAlbumOverview().rateLimit(2_000)
        .stateIn(viewModelScope, SharingStarted.WhileSubscribed(5_000), AlbumOverview())

    /** Spalten der Übersicht (2 oder 3, gespeichert). */
    val columns: StateFlow<Int> = settings.settings.map { it.albumColumns }
        .stateIn(viewModelScope, SharingStarted.WhileSubscribed(5_000), AppSettings.DEFAULT_ALBUM_COLUMNS)

    fun setColumns(value: Int) {
        viewModelScope.launch { settings.setAlbumColumns(value) }
    }
}

data class AlbumDetailUiState(
    val filter: GalleryFilter = GalleryFilter.Timeline,
    /** Album-/Personenname bzw. Kategorie; Sonderalben null (UI-Text nach filter). */
    val title: String? = null,
    val count: Int = 0,
    val selection: SelectionState = SelectionState(),
    val busy: Boolean = false,
    val isShareAvailable: Boolean = false,
    /** Auswahlmodus aktiv (auch ohne ausgewählte Elemente). */
    val selectMode: Boolean = false,
)

/** Inhalt eines Albums/einer Kategorie/Person/Favoriten/Videos/Archivs mit Mehrfachauswahl. */
@HiltViewModel
class AlbumDetailViewModel @Inject constructor(
    savedStateHandle: SavedStateHandle,
    private val media: MediaRepository,
    val actions: MediaActionController,
) : ViewModel() {

    // Argument „filter“: Route.AlbumDetail sowie die Hauptziele Route.Videos / Route.Favorites (gleicher Schlüssel)
    val filter: GalleryFilter = GalleryFilter.decode(savedStateHandle.get<String>("filter") ?: GalleryFilter.Timeline.encode())

    init {
        actions.attach(viewModelScope)
    }

    val events: Flow<UiEvent> = actions.events

    val items: Flow<PagingData<GalleryItem>> = media.pager(filter).cachedIn(viewModelScope)

    private val selection = MutableStateFlow(SelectionState())
    private val selecting = MutableStateFlow(false)

    val state: StateFlow<AlbumDetailUiState> = combine(
        combine(media.observeTitle(filter), media.observeCount(filter).rateLimit(1_500)) { title, count -> title to count },
        selection,
        selecting,
        actions.busy,
    ) { tc, sel, mode, busy ->
        AlbumDetailUiState(filter, tc.first, tc.second, sel, busy, actions.isShareAvailable, selectMode = mode || sel.active)
    }.stateIn(viewModelScope, SharingStarted.WhileSubscribed(5_000), AlbumDetailUiState(filter = filter))

    fun toggleSelection(item: GalleryItem) {
        selecting.value = true
        selection.value = selection.value.toggle(item)
    }

    /** Mehrere auf einmal (Ziehen über Kacheln). */
    fun select(items: List<GalleryItem>, selected: Boolean) {
        selecting.value = true
        selection.value = if (selected) selection.value.add(items) else selection.value.remove(items)
    }

    /** Position eines Mediums im Album (Rückkehr aus der Einzelansicht). */
    suspend fun positionOf(key: String): Int = media.positionOf(filter, key)

    /** Auswahlmodus ohne Auswahl starten („Auswählen“ im Menü). */
    fun startSelection() {
        selecting.value = true
    }

    /** Alle Elemente des Albums auswählen. */
    fun selectAll() {
        selecting.value = true
        viewModelScope.launch {
            val all = media.allItems(filter)
            selection.value = SelectionState(all.associateBy { it.key })
        }
    }

    /** Alle abwählen, der Auswahlmodus bleibt aktiv („Alle“-Häkchen). */
    fun deselectAll() {
        selection.value = SelectionState()
    }

    fun clearSelection() {
        selecting.value = false
        selection.value = SelectionState()
    }

    private val selected: List<GalleryItem> get() = selection.value.items.values.toList()

    fun favoriteSelected(favorite: Boolean) {
        actions.setFavorite(selected, favorite)
        clearSelection()
    }

    /** Im Archiv: wieder herausholen; sonst archivieren. */
    fun archiveSelected() {
        actions.setArchived(selected, filter != GalleryFilter.Archive)
        clearSelection()
    }

    fun trashSelected() = actions.trash(selected) { clearSelection() }

    fun shareSelected() = actions.share(selected)

    fun saveSelectedToDevice() {
        actions.saveToDevice(selected)
        clearSelection()
    }

    fun onSystemRequestResult(ok: Boolean) = actions.onSystemRequestResult(ok)
}
