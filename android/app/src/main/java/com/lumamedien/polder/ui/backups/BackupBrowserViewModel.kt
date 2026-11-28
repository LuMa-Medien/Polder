package com.lumamedien.polder.ui.backups

import android.content.Context
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.lumamedien.polder.R
import com.lumamedien.polder.data.backups.BackupBrowserRepository
import com.lumamedien.polder.data.backups.BackupDevice
import com.lumamedien.polder.data.backups.BackupEntry
import com.lumamedien.polder.data.backups.BackupFileVersion
import com.lumamedien.polder.data.backups.BackupFileVersions
import com.lumamedien.polder.data.backups.BackupVersions
import com.lumamedien.polder.data.backups.BackupLockedException
import com.lumamedien.polder.data.backups.BackupSnapshot
import com.lumamedien.polder.data.backups.BackupTreePrefetcher
import com.lumamedien.polder.data.files.FileIntents
import com.lumamedien.polder.data.files.FileMimes
import com.lumamedien.polder.data.files.SnapshotPaths
import com.lumamedien.polder.data.remote.ApiException
import com.lumamedien.polder.data.share.NotEnoughSpaceException
import com.lumamedien.polder.ui.common.UiEvent
import com.lumamedien.polder.ui.common.UiText
import com.lumamedien.polder.ui.common.toUiText
import com.lumamedien.polder.ui.files.DownloadUi
import dagger.hilt.android.lifecycle.HiltViewModel
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Job
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.currentCoroutineContext
import kotlinx.coroutines.delay
import kotlinx.coroutines.ensureActive
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import javax.inject.Inject

data class BackupBrowserUiState(
    /** Backup-Passwort wird verlangt (noch nicht eingegeben, abgelaufen oder abgelehnt). */
    val locked: Boolean = true,
    val unlocking: Boolean = false,
    val passwordError: UiText? = null,
    val device: BackupDevice? = null,
    val snapshot: BackupSnapshot? = null,
    /** Pfad im Snapshot (`/` = oberste Ebene). */
    val path: String = SnapshotPaths.ROOT,
    val devices: List<BackupDevice> = emptyList(),
    val snapshots: List<BackupSnapshot> = emptyList(),
    val entries: List<BackupEntry> = emptyList(),
    /** Datei, deren Versionen gezeigt werden (über alle Stände des Geräts); null = Ordneransicht. */
    val versionsOf: BackupEntry? = null,
    val versions: BackupFileVersions? = null,
    val loading: Boolean = false,
    val error: UiText? = null,
    val download: DownloadUi? = null,
)

/**
 * Geräte-Backups durchsuchen (nur nach Eingabe des Backup-Passworts): Geräteliste → Snapshots (Datum/Uhrzeit) →
 * Ordner durchblättern → Datei laden und öffnen/teilen/speichern, Ordner als ZIP; je Datei „Versionen“ über alle
 * Stände (laden wie eine Datei aus dem jeweiligen Stand). Das Freischalt-Token liegt nur im
 * Arbeitsspeicher ([BackupBrowserRepository]); das Passwort wird nirgends gespeichert.
 *
 * Schnelles Durchsuchen: bereits bekannte Ordner (aus `children` früherer Antworten) erscheinen sofort ohne
 * Ladeanzeige; die nächste Ebene des sichtbaren Ordners wird im Hintergrund vorausgeladen ([BackupTreePrefetcher],
 * höchstens 2 gleichzeitig, nur bei `cached: true`, abgebrochen beim Verlassen des Ordners). Der Ordnerbaum wird
 * beim Sperren, Ablauf der Freischaltung und beim Verlassen der Seite ([onCleared]) verworfen.
 */
@HiltViewModel
class BackupBrowserViewModel @Inject constructor(
    @ApplicationContext private val context: Context,
    private val repo: BackupBrowserRepository,
) : ViewModel() {

    private val _state = MutableStateFlow(BackupBrowserUiState(locked = !repo.isUnlocked))
    val state: StateFlow<BackupBrowserUiState> = _state.asStateFlow()

    private val _events = Channel<UiEvent>(Channel.BUFFERED)
    val events: Flow<UiEvent> = _events.receiveAsFlow()

    private var loadJob: Job? = null
    private var downloadJob: Job? = null

    /** Gerät und Stand, für die gerade vorausgeladen wird. */
    private var prefetchOf: Pair<String, String>? = null
    private val prefetcher = BackupTreePrefetcher(viewModelScope, repo.treeCache) { path ->
        val (deviceId, snapshotId) = prefetchOf ?: throw BackupLockedException()
        repo.listing(deviceId, snapshotId, path)
    }

    init {
        if (repo.isUnlocked) load()
        // Ablauf der Freischaltung ohne weitere Nutzung: Ordnerbaum verwerfen (isUnlocked räumt ab), Vorausladen beenden
        viewModelScope.launch {
            while (true) {
                delay(EXPIRY_CHECK_MS)
                if (!repo.isUnlocked) prefetcher.stop()
            }
        }
    }

    override fun onCleared() {
        prefetcher.stop()
        repo.forgetTree() // Backup-Bereich verlassen
        super.onCleared()
    }

    // ---- Freischalten ----

    fun unlock(password: String) {
        if (password.isEmpty() || _state.value.unlocking) return
        viewModelScope.launch {
            _state.update { it.copy(unlocking = true, passwordError = null) }
            try {
                repo.unlock(password)
                _state.update { it.copy(locked = false, unlocking = false) }
                load()
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                val text = if (e is ApiException && e.code == ApiException.BACKUP_PASSWORD_WRONG) UiText.Res(R.string.backups_password_wrong) else e.toUiText()
                _state.update { it.copy(unlocking = false, passwordError = text) }
            }
        }
    }

    /** Freischaltung verwerfen (Seite verlassen oder „Sperren“). */
    fun lock() {
        prefetcher.stop()
        repo.lock()
        _state.update { BackupBrowserUiState(locked = true) }
    }

    // ---- Navigation ----

    fun openDevice(device: BackupDevice) {
        _state.update { it.copy(device = device, snapshot = null, path = SnapshotPaths.ROOT, snapshots = emptyList(), entries = emptyList(), versionsOf = null, versions = null) }
        load()
    }

    fun openSnapshot(snapshot: BackupSnapshot) {
        _state.update { it.copy(snapshot = snapshot, path = SnapshotPaths.ROOT, entries = emptyList(), versionsOf = null, versions = null) }
        load()
    }

    fun openPath(path: String) {
        _state.update { it.copy(path = path, entries = emptyList(), versionsOf = null, versions = null) }
        load()
    }

    fun openEntry(entry: BackupEntry) {
        when {
            entry.isDirectory -> openPath(entry.path)
            entry.isSymlink -> Unit
            else -> fetch(entry, Action.OPEN)
        }
    }

    /** Versionen einer Datei zeigen (Zurück führt in den Ordner). */
    fun showVersions(entry: BackupEntry) {
        if (entry.isDirectory || entry.isSymlink) return
        _state.update { it.copy(versionsOf = entry, versions = null, error = null) }
        load()
    }

    /** Zurück-Taste: eine Ebene hinauf. false = Seite verlassen. */
    fun goBack(): Boolean {
        val s = _state.value
        when {
            s.versionsOf != null -> {
                loadJob?.cancel()
                _state.update { it.copy(versionsOf = null, versions = null, loading = false, error = null) }
                if (s.entries.isEmpty()) load()
            }
            s.snapshot != null -> {
                val parent = SnapshotPaths.parent(s.path)
                if (parent != null) {
                    openPath(parent)
                } else {
                    _state.update { it.copy(snapshot = null, path = SnapshotPaths.ROOT, entries = emptyList()) }
                    load()
                }
            }
            s.device != null -> {
                _state.update { it.copy(device = null, snapshots = emptyList()) }
                load()
            }
            else -> return false
        }
        return true
    }

    /** Brotkrume im Snapshot: [index] = Teil des Pfads, -1 = oberste Ebene. */
    fun openCrumb(index: Int) {
        val s = _state.value
        openPath(if (index < 0) SnapshotPaths.ROOT else SnapshotPaths.upTo(s.path, index))
    }

    // ---- Laden ----

    /** Neu laden („Aktualisieren“, „Erneut versuchen“): auch einen schon bekannten Ordner beim Server anfragen. */
    fun reload() = load(force = true)

    private fun load(force: Boolean = false) {
        loadJob?.cancel()
        val current = _state.value
        val dev = current.device
        val snap = current.snapshot
        val folder = if (dev != null && snap != null && current.versionsOf == null && !current.locked) dev.id to snap.id else null
        // Ordner bereits bekannt: sofort zeigen, ohne Ladeanzeige
        val known = if (folder != null && !force) repo.cachedList(folder.first, folder.second, current.path) else null
        // Wird er gerade vorausgeladen, wartet die Anzeige auf diese Anfrage (sie wird nicht abgebrochen)
        val pending = if (folder != null && !force && known == null) {
            prefetcher.claim(current.path, repo.treeScope(folder.first, folder.second))
        } else {
            null
        }
        prefetcher.cancel() // vorher sichtbaren Ordner verlassen: dessen Vorausladen endet
        if (folder == null) prefetchOf = null
        if (folder != null && known != null) {
            _state.update { it.copy(entries = known, loading = false, error = null) }
            schedulePrefetch(folder.first, folder.second, known)
            return
        }
        loadJob = viewModelScope.launch {
            val s = _state.value
            if (s.locked && !repo.isUnlocked) return@launch
            _state.update { it.copy(loading = true, error = null) }
            try {
                val device = s.device
                val snapshot = s.snapshot
                val versionsOf = s.versionsOf
                when {
                    device != null && snapshot != null && versionsOf != null -> {
                        val versions = repo.versions(device.id, versionsOf.path)
                        _state.update { it.copy(versions = versions) }
                    }
                    device == null -> {
                        val list = repo.devicesWithBackup()
                        _state.update { it.copy(devices = list) }
                    }
                    snapshot == null -> {
                        val list = repo.snapshots(device.id)
                        _state.update { it.copy(snapshots = list) }
                    }
                    else -> {
                        // Wird gerade vorausgeladen: auf diese Anfrage warten, sonst selbst laden
                        val prefetched = pending?.let { d ->
                            try {
                                d.await()
                            } catch (_: CancellationException) {
                                currentCoroutineContext().ensureActive()
                                null
                            }
                        }
                        val list = prefetched ?: repo.list(device.id, snapshot.id, s.path)
                        _state.update { it.copy(entries = list) }
                        schedulePrefetch(device.id, snapshot.id, list)
                    }
                }
                _state.update { it.copy(loading = false) }
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                if (isLocked(e)) {
                    _state.update { it.copy(loading = false, locked = true) }
                } else {
                    _state.update { it.copy(loading = false, error = e.toUiText()) }
                }
            }
        }
    }

    /** Nächste Ebene des sichtbaren Ordners vorausladen (Anzeigereihenfolge; nur bei `cached: true`). */
    private fun schedulePrefetch(deviceId: String, snapshotId: String, entries: List<BackupEntry>) {
        val scope = repo.treeScope(deviceId, snapshotId)
        prefetchOf = deviceId to snapshotId
        prefetcher.schedule(scope, repo.treeCache.prefetchTargets(entries.filter { it.isDirectory }.map { it.path }))
    }

    // ---- Dateien laden ----

    private enum class Action { OPEN, SHARE, SAVE }

    fun share(entry: BackupEntry) = fetch(entry, Action.SHARE)

    fun saveToDownloads(entry: BackupEntry) = fetch(entry, Action.SAVE)

    fun open(entry: BackupEntry) = fetch(entry, Action.OPEN)

    fun openVersion(version: BackupFileVersion) = fetchVersion(version, Action.OPEN)

    fun shareVersion(version: BackupFileVersion) = fetchVersion(version, Action.SHARE)

    fun saveVersion(version: BackupFileVersion) = fetchVersion(version, Action.SAVE)

    /** Eine Version laden: gleicher Pfad aus ihrem Stand (Cache je Stand getrennt). */
    private fun fetchVersion(version: BackupFileVersion, action: Action) {
        val entry = _state.value.versionsOf ?: return
        fetch(BackupVersions.entryFor(entry, version), action, version.snapshotId)
    }

    private fun fetch(entry: BackupEntry, action: Action, snapshotId: String? = null) {
        val s = _state.value
        val device = s.device ?: return
        val snapId = snapshotId ?: s.snapshot?.id ?: return
        downloadJob?.cancel()
        downloadJob = viewModelScope.launch {
            val name = repo.downloadName(entry)
            _state.update { it.copy(download = DownloadUi(name, 0, entry.size ?: 0L)) }
            try {
                val file = repo.fetch(device.id, snapId, entry) { done, total ->
                    _state.update { cur -> cur.copy(download = cur.download?.copy(done = done, total = total)) }
                }
                val mime = if (entry.isDirectory) "application/zip" else FileMimes.resolve(null, entry.name)
                when (action) {
                    Action.OPEN -> _events.trySend(UiEvent.StartActivity(FileIntents.view(repo.uriFor(file), mime, context.getString(R.string.files_open_with))))
                    Action.SHARE -> _events.trySend(UiEvent.StartActivity(FileIntents.send(repo.uriFor(file), mime, context.getString(R.string.share_chooser_title))))
                    Action.SAVE -> {
                        repo.saveToDownloads(file, name, mime)
                        _events.trySend(UiEvent.Message(UiText.Quantity(R.plurals.files_saved_to_downloads, 1)))
                    }
                }
            } catch (e: CancellationException) {
                _events.trySend(UiEvent.Message(UiText.Res(R.string.msg_cancelled)))
                throw e
            } catch (e: Exception) {
                if (isLocked(e)) {
                    _state.update { it.copy(locked = true) }
                } else {
                    _events.trySend(UiEvent.Message(if (e is NotEnoughSpaceException) UiText.Res(R.string.files_no_space) else e.toUiText()))
                }
            } finally {
                _state.update { it.copy(download = null) }
            }
        }
    }

    fun cancelDownload() {
        downloadJob?.cancel()
    }

    private fun isLocked(e: Throwable): Boolean =
        e is BackupLockedException || (e is ApiException && e.code == ApiException.BACKUP_LOCKED)

    private companion object {
        const val EXPIRY_CHECK_MS = 15_000L
    }
}
