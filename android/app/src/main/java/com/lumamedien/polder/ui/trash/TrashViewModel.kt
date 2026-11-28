package com.lumamedien.polder.ui.trash

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import androidx.paging.PagingData
import androidx.paging.cachedIn
import com.lumamedien.polder.data.media.MediaRepository
import com.lumamedien.polder.data.model.GalleryFilter
import com.lumamedien.polder.data.model.GalleryItem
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
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.launch
import javax.inject.Inject

data class TrashUiState(
    val count: Int = 0,
    val selection: SelectionState = SelectionState(),
    val busy: Boolean = false,
    /** Auswahlmodus aktiv (auch ohne ausgewählte Elemente). */
    val selectMode: Boolean = false,
)

/** Papierkorb (Elemente mit purgeAtMillis), Wiederherstellen / endgültig löschen / leeren. */
@HiltViewModel
class TrashViewModel @Inject constructor(
    private val media: MediaRepository,
    val actions: MediaActionController,
) : ViewModel() {

    init {
        actions.attach(viewModelScope)
    }

    val events: Flow<UiEvent> = actions.events

    val filter: GalleryFilter = GalleryFilter.Trash

    val items: Flow<PagingData<GalleryItem>> = media.pager(GalleryFilter.Trash).cachedIn(viewModelScope)

    private val selection = MutableStateFlow(SelectionState())
    private val selecting = MutableStateFlow(false)

    val state: StateFlow<TrashUiState> = combine(
        media.observeCount(GalleryFilter.Trash).rateLimit(1_500),
        selection,
        selecting,
        actions.busy,
    ) { c, s, mode, b ->
        TrashUiState(c, s, b, selectMode = mode || s.active)
    }.stateIn(viewModelScope, SharingStarted.WhileSubscribed(5_000), TrashUiState())

    fun toggleSelection(item: GalleryItem) {
        selecting.value = true
        selection.value = selection.value.toggle(item)
    }

    /** Mehrere auf einmal (Ziehen über Kacheln). */
    fun select(items: List<GalleryItem>, selected: Boolean) {
        selecting.value = true
        selection.value = if (selected) selection.value.add(items) else selection.value.remove(items)
    }

    /** Auswahlmodus ohne Auswahl starten. */
    fun startSelection() {
        selecting.value = true
    }

    /** Alle Elemente im Papierkorb auswählen. */
    fun selectAll() {
        selecting.value = true
        viewModelScope.launch {
            val all = media.allItems(GalleryFilter.Trash)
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

    fun restoreSelected() = actions.restoreFromTrash(selected) { clearSelection() }

    fun purgeSelected() = actions.purge(selected) { clearSelection() }

    fun emptyTrash() = actions.emptyTrash()

    fun onSystemRequestResult(ok: Boolean) = actions.onSystemRequestResult(ok)
}
