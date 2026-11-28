package com.lumamedien.polder.ui.files

import androidx.lifecycle.SavedStateHandle
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import androidx.navigation.toRoute
import com.lumamedien.polder.R
import com.lumamedien.polder.data.files.FileSortKey
import com.lumamedien.polder.data.files.FilesRepository
import com.lumamedien.polder.data.workspaces.InputProblem
import com.lumamedien.polder.data.workspaces.Workspace
import com.lumamedien.polder.data.workspaces.WorkspaceRules
import com.lumamedien.polder.data.workspaces.WorkspacesRepository
import com.lumamedien.polder.ui.common.UiEvent
import com.lumamedien.polder.ui.common.UiText
import com.lumamedien.polder.ui.common.toUiText
import com.lumamedien.polder.ui.navigation.Route
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Job
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import javax.inject.Inject

/** Dialog „Neuer Workspace“: Name und Zielordner (neu unter „/Workspaces“ oder ein vorhandener eigener Ordner). */
data class CreateWorkspaceUi(
    val name: String = "",
    val useExisting: Boolean = false,
    /** Gewählter vorhandener Ordner (nur bei [useExisting]). */
    val folderId: String? = null,
    /** „Projekte › Hochzeit“ – Anzeige des gewählten Ordners. */
    val folderLabel: String? = null,
    val error: UiText? = null,
    val saving: Boolean = false,
)

data class WorkspacesUiState(
    val items: List<Workspace> = emptyList(),
    val loading: Boolean = true,
    val error: UiText? = null,
    val busy: Boolean = false,
    val create: CreateWorkspaceUi? = null,
    /** Ordnerauswahl für „Vorhandenen Ordner wählen“ (dieselbe Auswahl wie beim Verschieben). */
    val picker: MoveUi? = null,
)

/** Liste der Workspaces: anlegen, umbenennen, löschen (docs/API.md „Workspaces“, Verwaltung). */
@HiltViewModel
class WorkspacesViewModel @Inject constructor(
    savedStateHandle: SavedStateHandle,
    private val repo: WorkspacesRepository,
    private val files: FilesRepository,
) : ViewModel() {

    private val _state = MutableStateFlow(WorkspacesUiState())
    val state: StateFlow<WorkspacesUiState> = _state.asStateFlow()

    private val _events = Channel<UiEvent>(Channel.BUFFERED)
    val events: Flow<UiEvent> = _events.receiveAsFlow()

    /** Nach dem Anlegen: Detail des neuen Workspace öffnen. */
    private val _openDetail = Channel<String>(Channel.BUFFERED)
    val openDetail: Flow<String> = _openDetail.receiveAsFlow()

    private var pickerJob: Job? = null

    init {
        // Aus dem Kontextmenü eines Ordners („Als Workspace freigeben“): Dialog mit diesem Ordner vorbelegen – einmalig
        val route = savedStateHandle.toRoute<Route.Workspaces>()
        if (route.folderId != null && savedStateHandle.get<Boolean>(PREFILL_DONE) != true) {
            savedStateHandle[PREFILL_DONE] = true
            val name = route.folderName.orEmpty().take(WorkspaceRules.MAX_NAME_LENGTH)
            _state.update {
                it.copy(create = CreateWorkspaceUi(name = name, useExisting = true, folderId = route.folderId, folderLabel = route.folderName))
            }
        }
        refresh()
    }

    fun refresh() {
        viewModelScope.launch {
            _state.update { it.copy(loading = true, error = null) }
            try {
                val list = repo.list()
                _state.update { it.copy(items = list, loading = false) }
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _state.update { it.copy(loading = false, error = e.toUiText()) }
            }
        }
    }

    // ---- Anlegen ----

    fun startCreate() = _state.update { it.copy(create = CreateWorkspaceUi()) }

    fun cancelCreate() = _state.update { it.copy(create = null, picker = null) }

    fun setCreateName(name: String) = _state.update { s -> s.copy(create = s.create?.copy(name = name, error = null)) }

    /** „Neuen Ordner anlegen“ (false) oder „Vorhandenen Ordner wählen“ (true; öffnet die Auswahl, falls noch keiner gewählt ist). */
    fun setUseExisting(useExisting: Boolean) {
        val create = _state.value.create ?: return
        _state.update { it.copy(create = create.copy(useExisting = useExisting, error = null)) }
        if (useExisting && create.folderId == null) openPicker()
    }

    fun create() {
        val create = _state.value.create ?: return
        if (create.saving) return
        val problem = WorkspaceRules.checkName(create.name)
        if (problem != null) {
            _state.update { it.copy(create = create.copy(error = nameProblemText(problem))) }
            return
        }
        if (create.useExisting && create.folderId == null) {
            _state.update { it.copy(create = create.copy(error = UiText.Res(R.string.workspaces_pick_folder_first))) }
            return
        }
        viewModelScope.launch {
            _state.update { it.copy(create = create.copy(saving = true, error = null)) }
            try {
                val ws = repo.create(create.name, if (create.useExisting) create.folderId else null)
                _state.update { s -> s.copy(create = null, items = listOf(ws) + s.items.filter { it.id != ws.id }) }
                _events.trySend(UiEvent.Message(UiText.Res(R.string.workspaces_created, listOf(ws.name))))
                _openDetail.trySend(ws.id)
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _state.update { s -> s.copy(create = s.create?.copy(saving = false, error = e.toUiText())) }
            }
        }
    }

    // ---- Ordnerauswahl ----

    fun openPicker() {
        _state.update { it.copy(picker = MoveUi(items = emptyList())) }
        browse(null)
    }

    /** In [folderId] wechseln (null = „Meine Dateien“). Nur eigene Ordner – Freigaben anderer sind hier nicht sichtbar. */
    fun browse(folderId: String?) {
        val picker = _state.value.picker ?: return
        pickerJob?.cancel()
        _state.update { it.copy(picker = picker.copy(folderId = folderId, loading = true, error = null)) }
        pickerJob = viewModelScope.launch {
            try {
                val page = files.folder(folderId, FileSortKey.NAME, false)
                val folders = page.items.filter { it.isFolder && it.role == OWNER }
                _state.update { s -> s.copy(picker = s.picker?.copy(folderId = folderId, crumbs = page.crumbs, folders = folders, loading = false)) }
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _state.update { s -> s.copy(picker = s.picker?.copy(loading = false, error = e.toUiText())) }
            }
        }
    }

    fun pickerUp() {
        val picker = _state.value.picker ?: return
        browse(picker.crumbs.getOrNull(picker.crumbs.size - 2)?.id)
    }

    /** Den gerade geöffneten Ordner übernehmen (die Wurzel selbst ist kein gültiger Zielordner). */
    fun pickHere() {
        val picker = _state.value.picker ?: return
        val folderId = picker.folderId ?: return
        val label = picker.crumbs.joinToString(" › ") { it.name }
        val lastName = picker.crumbs.lastOrNull()?.name.orEmpty()
        _state.update { s ->
            val create = s.create ?: CreateWorkspaceUi()
            s.copy(
                picker = null,
                create = create.copy(
                    useExisting = true,
                    folderId = folderId,
                    folderLabel = label,
                    // Leerer Name → Ordnernamen vorschlagen
                    name = create.name.ifBlank { lastName.take(WorkspaceRules.MAX_NAME_LENGTH) },
                    error = null,
                ),
            )
        }
    }

    fun cancelPicker() {
        pickerJob?.cancel()
        _state.update { s ->
            // Ohne gewählten Ordner zurück zu „Neuen Ordner anlegen“
            val create = s.create
            s.copy(picker = null, create = if (create != null && create.folderId == null) create.copy(useExisting = false) else create)
        }
    }

    // ---- Umbenennen, Löschen ----

    fun rename(workspace: Workspace, name: String) {
        if (name.trim() == workspace.name) return
        val problem = WorkspaceRules.checkName(name)
        if (problem != null) {
            _events.trySend(UiEvent.Message(nameProblemText(problem)))
            return
        }
        mutate { val ws = repo.rename(workspace.id, name); replace(ws) }
    }

    fun delete(workspace: Workspace) = mutate {
        repo.delete(workspace.id)
        _state.update { s -> s.copy(items = s.items.filter { it.id != workspace.id }) }
        _events.trySend(UiEvent.Message(UiText.Res(R.string.workspaces_deleted, listOf(workspace.name))))
    }

    private fun replace(ws: Workspace) = _state.update { s -> s.copy(items = s.items.map { if (it.id == ws.id) ws else it }) }

    private fun mutate(block: suspend () -> Unit) {
        viewModelScope.launch {
            _state.update { it.copy(busy = true) }
            try {
                block()
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _events.trySend(UiEvent.Message(e.toUiText()))
                refresh()
            } finally {
                _state.update { it.copy(busy = false) }
            }
        }
    }

    private companion object {
        const val PREFILL_DONE = "workspaces_prefill_done"
        const val OWNER = "owner"
    }
}

/** Eingabeproblem eines Namens bzw. einer Bezeichnung → Text. */
internal fun nameProblemText(problem: InputProblem): UiText = when (problem) {
    InputProblem.EMPTY -> UiText.Res(R.string.workspaces_name_empty)
    InputProblem.TOO_LONG, InputProblem.TOO_SHORT -> UiText.Res(R.string.workspaces_name_too_long, listOf(WorkspaceRules.MAX_NAME_LENGTH))
    InputProblem.CONTROL_CHARS -> UiText.Res(R.string.workspaces_name_invalid)
}

/** Eingabeproblem eines Passworts → Text. */
internal fun passwordProblemText(problem: InputProblem): UiText = when (problem) {
    InputProblem.EMPTY, InputProblem.TOO_SHORT -> UiText.Res(R.string.workspaces_password_too_short, listOf(WorkspaceRules.MIN_PASSWORD_LENGTH))
    InputProblem.TOO_LONG -> UiText.Res(R.string.workspaces_password_too_long, listOf(WorkspaceRules.MAX_PASSWORD_LENGTH))
    InputProblem.CONTROL_CHARS -> UiText.Res(R.string.workspaces_name_invalid)
}
