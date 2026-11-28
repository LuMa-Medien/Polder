package com.lumamedien.polder.ui.folders

import android.net.Uri
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.lumamedien.polder.R
import com.lumamedien.polder.data.files.FolderBackupRules
import com.lumamedien.polder.data.files.PathCheck
import com.lumamedien.polder.data.files.StoragePathRules
import com.lumamedien.polder.data.folders.AddFolderResult
import com.lumamedien.polder.data.folders.FolderBackupManager
import com.lumamedien.polder.data.folders.FolderBackupProgress
import com.lumamedien.polder.data.folders.FolderOverview
import com.lumamedien.polder.data.folders.LocalStorage
import com.lumamedien.polder.data.folders.StorageRoot
import com.lumamedien.polder.data.settings.SettingsRepository
import com.lumamedien.polder.ui.common.UiEvent
import com.lumamedien.polder.ui.common.UiText
import com.lumamedien.polder.ui.common.rateLimit
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import javax.inject.Inject

data class FolderBackupUiState(
    val folders: List<FolderOverview> = emptyList(),
    val progress: FolderBackupProgress = FolderBackupProgress(),
    /** Archive und Programme erst sichern, wenn sie so viele Tage alt sind. */
    val minAgeDays: Int = FolderBackupRules.DEFAULT_MIN_AGE_DAYS,
    /** „Zugriff auf alle Dateien“ erteilt → eigener Ordner-Wähler (auch Download & Co.). */
    val allFilesAccess: Boolean = false,
) {
    val totalFiles: Int get() = folders.sumOf { it.fileCount }
    val uploaded: Int get() = folders.sumOf { it.uploaded }
    val pending: Int get() = folders.sumOf { it.pending }
    val failed: Int get() = folders.sumOf { it.failed }

    /** Ordner per Dateipfad, dem „Zugriff auf alle Dateien“ inzwischen fehlt (nichts wird gelöscht, nur pausiert). */
    fun accessMissing(folder: FolderOverview): Boolean = folder.isLocalPath && !allFilesAccess
}

/** Unterordner im eigenen Ordner-Wähler; [blocked] = von Android gesperrt (`Android/data`, `Android/obb`). */
data class LocalPickerEntry(val name: String, val path: String, val blocked: Boolean)

/** Zustand des eigenen Ordner-Wählers (Dateipfade, nur mit „Zugriff auf alle Dateien“). */
data class LocalPickerUi(
    val roots: List<StorageRoot>,
    /** Aktueller Speicher; null = Auswahl zwischen mehreren Speichern. */
    val root: StorageRoot? = null,
    /** Aktueller Ordner; null = Speicherliste. */
    val path: String? = null,
    val entries: List<LocalPickerEntry> = emptyList(),
    val loading: Boolean = false,
    /** Ordner ließ sich nicht lesen. */
    val unreadable: Boolean = false,
) {
    val check: PathCheck? get() = path?.let { StoragePathRules.check(it, roots.map { r -> r.path }) }
    val canChoose: Boolean get() = check == PathCheck.OK
    val atStorageRoot: Boolean get() = check == PathCheck.STORAGE_ROOT
    val canGoUp: Boolean get() = path != null && (path != root?.path || roots.size > 1)
    val crumbs: List<String> get() {
        val r = root ?: return emptyList()
        val p = path ?: return emptyList()
        return listOf(r.label) + StoragePathRules.crumbs(p, r.path)
    }
}

/** „Ordner sichern“: Einstellungen (Ordner hinzufügen/entfernen, Mindestalter) und Karte auf der Sicherungsstatus-Seite. */
@HiltViewModel
class FolderBackupViewModel @Inject constructor(
    private val manager: FolderBackupManager,
    private val settings: SettingsRepository,
    private val storage: LocalStorage,
) : ViewModel() {

    private val allFilesAccess = MutableStateFlow(storage.hasAllFilesAccess())

    val state: StateFlow<FolderBackupUiState> = combine(
        manager.overview,
        manager.progressState.rateLimit(500),
        settings.settings.map { it.folderBackupMinAgeDays },
        allFilesAccess,
    ) { folders, progress, age, access -> FolderBackupUiState(folders, progress, age, access) }
        .stateIn(viewModelScope, SharingStarted.WhileSubscribed(5_000), FolderBackupUiState(allFilesAccess = allFilesAccess.value))

    private val _picker = MutableStateFlow<LocalPickerUi?>(null)

    /** Eigener Ordner-Wähler; null = geschlossen. */
    val picker: StateFlow<LocalPickerUi?> = _picker.asStateFlow()

    private var listJob: Job? = null

    private val _events = Channel<UiEvent>(Channel.BUFFERED)
    val events: Flow<UiEvent> = _events.receiveAsFlow()

    /**
     * Beim Zurückkehren auf den Bildschirm (z. B. aus der Systemseite „Zugriff auf alle Dateien“): Berechtigung neu
     * lesen. Gerade erteilt und es gibt Ordner per Dateipfad → gleich sichern, was während der Pause liegen blieb.
     */
    fun refreshAccess() {
        val now = storage.hasAllFilesAccess()
        val before = allFilesAccess.value
        allFilesAccess.value = now
        if (now && !before) {
            viewModelScope.launch { if (manager.hasLocalPathFolders()) manager.backupNow() }
        }
    }

    /** Ergebnis von `ACTION_OPEN_DOCUMENT_TREE` ([uri] null = abgebrochen). */
    fun addFolder(uri: Uri?) {
        if (uri == null) return
        viewModelScope.launch { report(manager.addFolder(uri)) }
    }

    // ---- Eigener Ordner-Wähler ----

    /** Öffnet den eigenen Wähler; false = ohne „Zugriff auf alle Dateien“ (dann wie bisher die SAF-Auswahl). */
    fun openLocalPicker(): Boolean {
        val access = storage.hasAllFilesAccess()
        allFilesAccess.value = access
        if (!access) return false
        val roots = storage.roots()
        if (roots.isEmpty()) return false
        _picker.value = LocalPickerUi(roots)
        if (roots.size == 1) navigate(roots[0], roots[0].path)
        return true
    }

    fun pickerOpenRoot(root: StorageRoot) = navigate(root, root.path)

    fun pickerOpen(entry: LocalPickerEntry) {
        val root = _picker.value?.root ?: return
        if (!entry.blocked) navigate(root, entry.path)
    }

    fun pickerUp() {
        val p = _picker.value ?: return
        val root = p.root ?: return
        val path = p.path ?: return
        val parent = StoragePathRules.parentWithin(path, root.path)
        when {
            parent != null -> navigate(root, parent)
            p.roots.size > 1 -> {
                listJob?.cancel()
                _picker.value = LocalPickerUi(p.roots)
            }
        }
    }

    /** „Hier sichern“: aktuellen Ordner aufnehmen (nicht die Speicherwurzel, nicht gesperrte Ordner). */
    fun pickerChoose() {
        val p = _picker.value ?: return
        val path = p.path ?: return
        if (!p.canChoose) return
        closePicker()
        viewModelScope.launch { report(manager.addLocalFolder(path)) }
    }

    fun closePicker() {
        listJob?.cancel()
        _picker.value = null
    }

    private fun navigate(root: StorageRoot, path: String) {
        val current = _picker.value ?: return
        listJob?.cancel()
        _picker.value = current.copy(root = root, path = path, entries = emptyList(), loading = true, unreadable = false)
        listJob = viewModelScope.launch {
            val rootPaths = current.roots.map { it.path }
            val dirs = withContext(Dispatchers.IO) { storage.listDirectories(path) }
            val entries = dirs.orEmpty().map { LocalPickerEntry(it.name, it.path, StoragePathRules.isRestricted(it.path, rootPaths)) }
            _picker.value = _picker.value?.let { if (it.path == path) it.copy(entries = entries, loading = false, unreadable = dirs == null) else it }
        }
    }

    private fun report(result: AddFolderResult) {
        val message = when (result) {
            is AddFolderResult.Added -> UiText.Res(R.string.folders_added, listOf(result.name))
            AddFolderResult.AlreadyAdded -> UiText.Res(R.string.folders_already_added)
            AddFolderResult.Failed -> UiText.Res(R.string.folders_add_failed)
        }
        _events.trySend(UiEvent.Message(message))
    }

    fun removeFolder(id: Long) {
        viewModelScope.launch { manager.removeFolder(id) }
    }

    fun backupNow() {
        viewModelScope.launch { manager.backupNow() }
    }

    fun setMinAgeDays(days: Int) {
        viewModelScope.launch { settings.setFolderBackupMinAgeDays(days) }
    }
}
