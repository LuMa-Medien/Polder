package com.lumamedien.polder.ui.files

import android.content.Context
import android.net.Uri
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.lumamedien.polder.R
import com.lumamedien.polder.data.files.FileCredits
import com.lumamedien.polder.data.files.FileDownloader
import com.lumamedien.polder.data.files.FilePreviewRules
import com.lumamedien.polder.data.files.FileItem
import com.lumamedien.polder.data.files.FileSortKey
import com.lumamedien.polder.data.files.FileSorting
import com.lumamedien.polder.data.files.FileUploadManager
import com.lumamedien.polder.data.files.FileUploadState
import com.lumamedien.polder.data.files.FileViewerContext
import com.lumamedien.polder.data.files.FilesRepository
import com.lumamedien.polder.data.files.PathEntry
import com.lumamedien.polder.data.remote.ApiException
import com.lumamedien.polder.data.settings.SettingsRepository
import com.lumamedien.polder.data.share.NotEnoughSpaceException
import com.lumamedien.polder.ui.common.UiEvent
import com.lumamedien.polder.ui.common.UiText
import com.lumamedien.polder.ui.common.toUiText
import com.lumamedien.polder.ui.navigation.Route
import dagger.hilt.android.lifecycle.HiltViewModel
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Job
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.delay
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

/** Reiter des Bereichs „Dateien“. */
enum class FilesTab { MINE, SHARED, TRASH }

/** Fortschritt eines laufenden Downloads (für den Dialog). */
data class DownloadUi(val name: String, val done: Long, val total: Long, val index: Int = 1, val count: Int = 1)

/** Zielordner-Auswahl beim Verschieben. */
data class MoveUi(
    val items: List<FileItem>,
    /** Ordner, dessen Unterordner gezeigt werden (null = Wurzel). */
    val folderId: String? = null,
    val crumbs: List<PathEntry> = emptyList(),
    val folders: List<FileItem> = emptyList(),
    val loading: Boolean = true,
    val error: UiText? = null,
)

data class FilesUiState(
    val tab: FilesTab = FilesTab.MINE,
    /** Geöffneter Ordner; null = eigene Wurzel (Reiter „Meine Dateien“) bzw. Liste der Freigaben. */
    val folderId: String? = null,
    val folder: FileItem? = null,
    val crumbs: List<PathEntry> = emptyList(),
    val items: List<FileItem> = emptyList(),
    val loading: Boolean = false,
    val error: UiText? = null,
    val sortKey: FileSortKey = FileSortKey.NAME,
    val descending: Boolean = false,
    val searching: Boolean = false,
    val query: String = "",
    val selection: Set<String> = emptySet(),
    val selectMode: Boolean = false,
    /** Eine Änderung (Löschen, Verschieben …) läuft. */
    val busy: Boolean = false,
    val download: DownloadUi? = null,
    val move: MoveUi? = null,
    val upload: FileUploadState = FileUploadState(),
    /** Raster mit Vorschaubildern statt Liste. */
    val grid: Boolean = false,
    /** Filter „Nur mit Urhebernennung“ (Dateien mit Pflicht zur Nennung aus Workspace-Link-Uploads). */
    val creditOnly: Boolean = false,
) {
    /** Angezeigte Einträge: mit Filter nur Dateien mit Pflicht zur Urhebernennung (Ordner fallen weg). */
    val shownItems: List<FileItem> get() = if (creditOnly) FileCredits.filterRequired(items) else items

    /** Schnellwahl „Nur mit Urhebernennung“ anbieten: aktiv oder es gibt hier mindestens eine solche Datei. */
    val showCreditFilter: Boolean get() = tab != FilesTab.TRASH && (creditOnly || FileCredits.anyRequired(items))

    /** Darf hier ein neuer Ordner angelegt bzw. hochgeladen werden? */
    val canCreateHere: Boolean
        get() = when (tab) {
            FilesTab.MINE -> folderId == null || folder?.canEdit == true
            FilesTab.SHARED -> folderId != null && folder?.canEdit == true
            FilesTab.TRASH -> false
        } && !searching

    val selectedItems: List<FileItem> get() = shownItems.filter { it.id in selection }
}

/** Dateien durchblättern, öffnen, teilen, herunterladen, hochladen und verwalten (docs/API.md „Dateien“). */
@HiltViewModel
class FilesViewModel @Inject constructor(
    @ApplicationContext private val context: Context,
    private val repo: FilesRepository,
    private val downloader: FileDownloader,
    private val uploads: FileUploadManager,
    private val viewerContext: FileViewerContext,
    private val settings: SettingsRepository,
) : ViewModel() {

    private val _ui = MutableStateFlow(FilesUiState(loading = true))

    private val _events = Channel<UiEvent>(Channel.BUFFERED)
    val events: Flow<UiEvent> = _events.receiveAsFlow()

    private val fetcher = FileFetchRunner(context, downloader, viewModelScope, _events, ::errorText)

    val state: StateFlow<FilesUiState> = combine(_ui, uploads.state, fetcher.download, settings.filesGrid) { ui, up, dl, grid ->
        ui.copy(upload = up, download = dl, grid = grid)
    }
        .stateIn(viewModelScope, SharingStarted.WhileSubscribed(5_000), FilesUiState(loading = true))

    private var loadJob: Job? = null
    private var searchJob: Job? = null
    private var moveJob: Job? = null

    init {
        refresh()
        // Nach jedem hochgeladenen Objekt die Liste des betroffenen Ordners neu laden
        viewModelScope.launch {
            uploads.uploaded.collect { parent ->
                val s = _ui.value
                if (s.tab != FilesTab.TRASH && !s.searching && parent == s.folderId) refresh()
            }
        }
        // Zusammenfassung, sobald eine Upload-Runde zu Ende ist
        viewModelScope.launch {
            var wasActive = false
            uploads.state.collect { st ->
                if (wasActive && !st.active) {
                    if (st.failed > 0) {
                        _events.trySend(UiEvent.Message(UiText.Res(R.string.files_upload_failed, listOf(st.failed, st.lastError.orEmpty()))))
                    } else if (st.done > 0) {
                        _events.trySend(UiEvent.Message(UiText.Quantity(R.plurals.files_upload_done, st.done)))
                    }
                }
                wasActive = st.active
            }
        }
    }

    // ---- Laden ----

    fun refresh() {
        loadJob?.cancel()
        loadJob = viewModelScope.launch { load() }
    }

    private suspend fun load() {
        val s = _ui.value
        _ui.update { it.copy(loading = true, error = null) }
        try {
            var folder: FileItem? = null
            var crumbs: List<PathEntry> = emptyList()
            val items: List<FileItem>
            when {
                s.searching -> items = if (s.query.isBlank()) emptyList() else repo.search(s.query)
                s.tab == FilesTab.TRASH -> items = FileSorting.sort(repo.trash(), s.sortKey, s.descending)
                s.tab == FilesTab.SHARED && s.folderId == null -> items = FileSorting.sort(repo.shared(), s.sortKey, s.descending)
                else -> {
                    val page = repo.folder(s.folderId, s.sortKey, s.descending)
                    folder = page.folder
                    crumbs = page.crumbs
                    items = page.items
                }
            }
            _ui.update { cur ->
                val ids = items.mapTo(HashSet()) { it.id }
                val keep = cur.selection.filterTo(HashSet()) { it in ids }
                cur.copy(
                    folder = folder, crumbs = crumbs, items = items, loading = false, error = null,
                    selection = keep,
                )
            }
        } catch (e: CancellationException) {
            throw e
        } catch (e: Exception) {
            _ui.update { it.copy(loading = false, error = errorText(e)) }
        }
    }

    // ---- Navigation ----

    fun setTab(tab: FilesTab) {
        if (_ui.value.tab == tab && !_ui.value.searching) return
        searchJob?.cancel()
        _ui.update {
            it.copy(tab = tab, folderId = null, folder = null, crumbs = emptyList(), items = emptyList(), selection = emptySet(),
                selectMode = false, searching = false, query = "", loading = true, error = null, creditOnly = false)
        }
        refresh()
    }

    fun openFolder(item: FileItem) {
        searchJob?.cancel()
        // Aus Suchergebnissen heraus: im Reiter „Meine Dateien“ öffnen (die Treffer gibt es auch in Freigaben)
        _ui.update {
            it.copy(folderId = item.id, folder = item, crumbs = emptyList(), items = emptyList(), selection = emptySet(),
                selectMode = false, searching = false, query = "", loading = true, error = null, creditOnly = false)
        }
        refresh()
    }

    /** Brotkrume angetippt: [index] = Eintrag in `crumbs`; -1 = Wurzel (bzw. Liste der Freigaben). */
    fun openCrumb(index: Int) {
        val s = _ui.value
        val target = if (index < 0) null else s.crumbs.getOrNull(index)?.id
        navigateTo(target)
    }

    private fun navigateTo(folderId: String?) {
        _ui.update {
            it.copy(folderId = folderId, folder = null, crumbs = emptyList(), items = emptyList(), selection = emptySet(),
                selectMode = false, loading = true, error = null, creditOnly = false)
        }
        refresh()
    }

    /** Zurück-Taste: Auswahl beenden, Suche beenden, eine Ordnerebene hinauf. false = Bereich verlassen. */
    fun goBack(): Boolean {
        val s = _ui.value
        when {
            s.move != null -> cancelMove()
            s.selectMode -> clearSelection()
            s.searching -> stopSearch()
            s.tab != FilesTab.TRASH && s.folderId != null -> {
                val parent = s.crumbs.getOrNull(s.crumbs.size - 2)?.id
                // In „Für mich freigegeben“ führt die oberste Ebene zurück zur Liste der Freigaben
                navigateTo(parent)
            }
            else -> return false
        }
        return true
    }

    // ---- Ansicht, Sortierung und Suche ----

    fun setGrid(grid: Boolean) {
        viewModelScope.launch { settings.setFilesGrid(grid) }
    }

    /** Filter „Nur mit Urhebernennung“ ein/aus (die Auswahl gilt danach nur für angezeigte Einträge). */
    fun setCreditOnly(on: Boolean) = _ui.update { cur ->
        val next = cur.copy(creditOnly = on)
        val ids = next.shownItems.mapTo(HashSet()) { it.id }
        next.copy(selection = cur.selection.filterTo(HashSet()) { it in ids })
    }

    fun setSort(key: FileSortKey, descending: Boolean) {
        _ui.update { it.copy(sortKey = key, descending = descending) }
        refresh()
    }

    fun startSearch() {
        _ui.update { it.copy(searching = true, query = "", items = emptyList(), selection = emptySet(), selectMode = false, error = null, loading = false, creditOnly = false) }
    }

    fun setQuery(query: String) {
        _ui.update { it.copy(query = query) }
        searchJob?.cancel()
        searchJob = viewModelScope.launch {
            delay(SEARCH_DEBOUNCE_MS)
            refresh()
        }
    }

    fun stopSearch() {
        searchJob?.cancel()
        _ui.update { it.copy(searching = false, query = "", items = emptyList(), loading = true, creditOnly = false) }
        refresh()
    }

    // ---- Auswahl ----

    fun startSelection() = _ui.update { it.copy(selectMode = true) }

    fun toggleSelection(item: FileItem) = _ui.update {
        val next = if (item.id in it.selection) it.selection - item.id else it.selection + item.id
        it.copy(selection = next, selectMode = true)
    }

    fun selectAll() = _ui.update { it.copy(selection = it.shownItems.mapTo(HashSet()) { item -> item.id }, selectMode = true) }

    fun deselectAll() = _ui.update { it.copy(selection = emptySet()) }

    fun clearSelection() = _ui.update { it.copy(selection = emptySet(), selectMode = false) }

    // ---- Datei öffnen, teilen, herunterladen ----

    /** Datei antippen ohne Einzelansicht: laden und mit einer App öffnen. */
    fun open(item: FileItem) = fetcher.run(listOf(item), FetchAction.OPEN)

    fun share(item: FileItem) = fetcher.run(listOf(item), FetchAction.SHARE)

    fun saveToDownloads(items: List<FileItem>) {
        fetcher.run(items, FetchAction.SAVE)
        clearSelection()
    }

    fun cancelDownload() = fetcher.cancel()

    /**
     * Datei antippen: mit Vorschau in der Einzelansicht (Blättern durch die Dateien mit Vorschau desselben Ordners),
     * sonst laden und mit einer App öffnen. Liefert die Route bzw. null.
     */
    fun viewerRouteFor(item: FileItem): Route.FileViewer? {
        if (FilePreviewRules.viewKind(item) == null) return null
        val s = _ui.value
        // In Suchergebnissen nur die Treffer desselben Ordners (wie beim Öffnen des Ordners); mit Filter nur die angezeigten
        val siblings = s.shownItems.filter { !it.isFolder && it.parentId == item.parentId }
        viewerContext.put(item.id, siblings.filter { FilePreviewRules.viewKind(it) != null })
        return Route.FileViewer(nodeId = item.id, folderId = item.parentId, sort = s.sortKey.api, descending = s.descending)
    }

    // ---- Hochladen ----

    fun upload(uris: List<Uri>) {
        val s = _ui.value
        if (uris.isEmpty() || !s.canCreateHere) return
        uploads.enqueue(s.folderId, uris)
    }

    fun cancelUpload() = uploads.cancel()

    // ---- Ändern ----

    fun createFolder(name: String) = mutate(R.string.files_folder_created) { repo.createFolder(_ui.value.folderId, name.trim()) }

    fun rename(item: FileItem, name: String) {
        if (name.isBlank() || name.trim() == item.name) return
        mutate(null) { repo.rename(item.id, name.trim()) }
    }

    /** In den Papierkorb (30 Tage wiederherstellbar). */
    fun trash(items: List<FileItem>) {
        clearSelection()
        mutate(null, UiText.Quantity(R.plurals.files_trashed, items.size)) { items.forEach { repo.trash(it.id) } }
    }

    fun restore(items: List<FileItem>) {
        clearSelection()
        mutate(null, UiText.Quantity(R.plurals.files_restored, items.size)) { items.forEach { repo.restore(it.id) } }
    }

    fun purge(items: List<FileItem>) {
        clearSelection()
        mutate(null, UiText.Quantity(R.plurals.files_purged, items.size)) { items.forEach { repo.purge(it.id) } }
    }

    fun emptyTrash() = mutate(R.string.msg_trash_emptied) { repo.emptyTrash() }

    private fun mutate(@androidx.annotation.StringRes done: Int?, doneText: UiText? = null, block: suspend () -> Unit) {
        viewModelScope.launch {
            _ui.update { it.copy(busy = true) }
            try {
                block()
                (doneText ?: done?.let { UiText.Res(it) })?.let { _events.trySend(UiEvent.Message(it)) }
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _events.trySend(UiEvent.Message(errorText(e)))
            } finally {
                _ui.update { it.copy(busy = false) }
            }
            refresh()
        }
    }

    // ---- Verschieben ----

    fun startMove(items: List<FileItem>) {
        if (items.isEmpty()) return
        clearSelection()
        _ui.update { it.copy(move = MoveUi(items)) }
        browseMove(null)
    }

    /** Im Zielordner-Dialog in [folderId] wechseln (null = Wurzel). */
    fun browseMove(folderId: String?) {
        val move = _ui.value.move ?: return
        moveJob?.cancel()
        _ui.update { it.copy(move = move.copy(folderId = folderId, loading = true, error = null)) }
        moveJob = viewModelScope.launch {
            try {
                val page = repo.folder(folderId, FileSortKey.NAME, false)
                val movingIds = move.items.mapTo(HashSet()) { it.id }
                val folders = page.items.filter { it.isFolder && it.id !in movingIds }
                _ui.update { cur ->
                    cur.copy(move = cur.move?.copy(folderId = folderId, crumbs = page.crumbs, folders = folders, loading = false))
                }
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _ui.update { cur -> cur.copy(move = cur.move?.copy(loading = false, error = errorText(e))) }
            }
        }
    }

    /** Im Zielordner-Dialog eine Ebene hinauf. */
    fun moveUp() {
        val move = _ui.value.move ?: return
        browseMove(move.crumbs.getOrNull(move.crumbs.size - 2)?.id)
    }

    fun moveHere() {
        val move = _ui.value.move ?: return
        val target = move.folderId
        _ui.update { it.copy(move = null) }
        mutate(null, UiText.Quantity(R.plurals.files_moved, move.items.size)) { move.items.forEach { repo.move(it.id, target) } }
    }

    fun cancelMove() {
        moveJob?.cancel()
        _ui.update { it.copy(move = null) }
    }

    private fun errorText(e: Throwable): UiText = when {
        e is NotEnoughSpaceException -> UiText.Res(R.string.files_no_space)
        e is ApiException && e.code == ApiException.NAME_EXISTS -> UiText.Res(R.string.files_name_exists)
        else -> e.toUiText()
    }

    private companion object {
        const val SEARCH_DEBOUNCE_MS = 350L
    }
}
