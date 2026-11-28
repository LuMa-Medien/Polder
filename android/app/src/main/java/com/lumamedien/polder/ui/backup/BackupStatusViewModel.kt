package com.lumamedien.polder.ui.backup

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.lumamedien.polder.data.backup.BackupProgress
import com.lumamedien.polder.data.backup.BackupProgressTracker
import com.lumamedien.polder.data.db.BackupCountsRow
import com.lumamedien.polder.data.db.KvKeys
import com.lumamedien.polder.data.db.KvStore
import com.lumamedien.polder.data.db.PolderDatabase
import com.lumamedien.polder.data.local.MediaOpener
import com.lumamedien.polder.data.media.MediaActionsRepository
import com.lumamedien.polder.data.model.GalleryItem
import com.lumamedien.polder.data.model.LocalBackupState
import com.lumamedien.polder.data.restore.RestoreRepository
import com.lumamedien.polder.data.settings.AppSettings
import com.lumamedien.polder.data.settings.SettingsRepository
import com.lumamedien.polder.data.work.WorkScheduler
import com.lumamedien.polder.ui.common.rateLimit
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.collectLatest
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.launch
import javax.inject.Inject

/** Fehlgeschlagene Datei. */
data class FailedItem(val key: String, val name: String, val error: String?, val attempts: Int, val nextAttemptAt: Long)

data class BackupStatusUiState(
    /** Live-Fortschritt (aktuelle Datei, Bytes, erledigt/gesamt). */
    val progress: BackupProgress = BackupProgress(),
    /** Anzahl je Zustand (NEW, QUEUED, HASHING, UPLOADING, UPLOADED, FAILED, SKIPPED). */
    val counts: Map<LocalBackupState, Int> = emptyMap(),
    val failed: List<FailedItem> = emptyList(),
    val settings: AppSettings = AppSettings(),
    val lastRunAt: Long? = null,
    val lastError: String? = null,
    val restorePending: Int = 0,
    val hasMediaPermission: Boolean = true,
    val partialAccess: Boolean = false,
    /**
     * Zähler mit Cloud-Zustand (H2): `verified` = gesichert (auf der Storage Box geprüft, nicht im Papierkorb),
     * `onServer` = angekommen, wird geprüft; `trashedInCloud` = gleiche Datei liegt im Cloud-Papierkorb.
     */
    val cloudCounts: BackupCountsRow? = null,
    /** Lokale Dateien, deren Cloud-Kopie im Papierkorb liegt (Aktion [BackupStatusViewModel.resecureTrashedInCloud]). */
    val trashedInCloud: List<TrashedInCloudItem> = emptyList(),
) {
    val pending: Int
        get() = cloudCounts?.let { it.pending + it.failed }
            ?: listOf(LocalBackupState.NEW, LocalBackupState.QUEUED, LocalBackupState.HASHING, LocalBackupState.UPLOADING, LocalBackupState.FAILED)
                .sumOf { counts[it] ?: 0 }

    /** Gesichert = verified (nicht nur hochgeladen). */
    val backedUp: Int get() = cloudCounts?.verified ?: 0

    /** Auf dem Server, aber noch nicht auf der Storage Box geprüft. */
    val onServer: Int get() = cloudCounts?.onServer ?: (counts[LocalBackupState.UPLOADED] ?: 0)
    val total: Int get() = cloudCounts?.total ?: counts.values.sum()

    /** Alles, was in Polder angekommen ist (geprüft + noch in Prüfung) – zählt live mit jedem Upload. */
    val inCloud: Int get() = backedUp + onServer
}

/** Lokale Datei, deren Cloud-Kopie im Papierkorb liegt. [key] = "l:<mediastoreId>". */
data class TrashedInCloudItem(val key: String, val mediastoreId: Long, val name: String, val cloudId: String?)

/** Sicherungsstatus: Fortschritt, Zähler, Fehlerliste, „Jetzt sichern“, Fehler erneut versuchen. */
@HiltViewModel
class BackupStatusViewModel @Inject constructor(
    progress: BackupProgressTracker,
    private val db: PolderDatabase,
    kv: KvStore,
    private val settings: SettingsRepository,
    restore: RestoreRepository,
    private val opener: MediaOpener,
    private val scheduler: WorkScheduler,
    private val actions: MediaActionsRepository,
) : ViewModel() {

    private val counts = db.localMediaDao().observeStateCounts().rateLimit(1_000).map { rows -> rows.associate { it.backupState to it.itemCount } }
    private val failed = db.localMediaDao().observeFailed(200).rateLimit(1_000).map { list ->
        list.map { FailedItem(GalleryItem.localKey(it.mediastoreId), it.displayName, it.lastError, it.attempts, it.nextAttemptAt) }
    }

    /** Zähler inkl. Cloud-Zustand (gesichert = verified, H2). */
    private val cloudCounts = db.localMediaDao().observeBackupCounts().rateLimit(1_000)

    init {
        // Bei geöffnetem Sicherungsstatus „Gesichert“ zeitnah aktualisieren, solange der Server noch prüft
        viewModelScope.launch {
            cloudCounts.map { it.onServer > 0 }.distinctUntilChanged().collectLatest { verifying ->
                while (verifying) {
                    scheduler.syncNow()
                    delay(VERIFY_POLL_MILLIS)
                }
            }
        }
    }

    /** Liste „In der Cloud im Papierkorb“ (H1). */
    val trashedInCloud = db.localMediaDao().observeTrashedInCloud(200).rateLimit(1_000).map { list ->
        list.map { TrashedInCloudItem(GalleryItem.localKey(it.mediastoreId), it.mediastoreId, it.displayName, it.trashedCloudId) }
    }

    private val failedAndCloud = combine(failed, cloudCounts, trashedInCloud) { f, c, t -> Triple(f, c, t) }
    /** Zähler, der das erneute Lesen der Berechtigungen anstößt (bei Rückkehr aus den Einstellungen). */
    private val permissionTick = MutableStateFlow(0)

    fun refreshPermissions() {
        permissionTick.value++
    }

    private val lastRun = combine(kv.observe(KvKeys.BACKUP_LAST_RUN_AT), kv.observe(KvKeys.BACKUP_LAST_ERROR)) { at, err ->
        at?.toLongOrNull() to err
    }

    val state: StateFlow<BackupStatusUiState> = combine(
        progress.state,
        counts,
        failedAndCloud,
        combine(settings.settings, restore.pendingCount) { s, r -> s to r },
        combine(lastRun, permissionTick) { lr, _ -> lr },
    ) { p, c, fc, sr, lr ->
        BackupStatusUiState(
            progress = p,
            counts = c,
            failed = fc.first,
            cloudCounts = fc.second,
            trashedInCloud = fc.third,
            settings = sr.first,
            lastRunAt = lr.first,
            lastError = lr.second,
            restorePending = sr.second,
            hasMediaPermission = opener.hasMediaPermission(),
            partialAccess = opener.hasOnlyPartialAccess(),
        )
    }.stateIn(viewModelScope, SharingStarted.WhileSubscribed(5_000), BackupStatusUiState())

    /** „Jetzt sichern“: ab Android 14 als nutzerinitiierter Job (UIDT), sonst WorkManager. */
    fun backupNow() {
        viewModelScope.launch { scheduler.userBackupNow() }
    }

    private val _resecuring = MutableStateFlow(false)

    /** Läuft „Wieder sichern“ gerade? */
    val resecuring: StateFlow<Boolean> = _resecuring

    /** Letzter Fehler von „Wieder sichern“ (null = ok). */
    private val _resecureError = MutableStateFlow<String?>(null)
    val resecureError: StateFlow<String?> = _resecureError

    /**
     * „Wieder sichern“ (H1): Cloud-Kopien der gewählten lokalen Dateien aus dem Papierkorb holen
     * (POST /media/{id}/restore) und verknüpfen. [mediastoreIds] leer = alle der Liste.
     */
    fun resecureTrashedInCloud(mediastoreIds: List<Long> = emptyList()) {
        if (_resecuring.value) return
        viewModelScope.launch {
            _resecuring.value = true
            _resecureError.value = null
            try {
                actions.resecureTrashedInCloud(mediastoreIds)
            } catch (e: Exception) {
                _resecureError.value = e.message ?: e.javaClass.simpleName
            } finally {
                _resecuring.value = false
            }
        }
    }

    /** Fehlgeschlagene sofort erneut versuchen. */
    fun retryFailed() {
        viewModelScope.launch {
            db.localMediaDao().retryFailed()
            scheduler.backupNow(replace = !state.value.progress.running)
        }
    }

    fun setBackupEnabled(value: Boolean) = updateAndReschedule { settings.setBackupEnabled(value) }

    fun setWifiOnly(value: Boolean) = updateAndReschedule { settings.setWifiOnly(value) }

    fun setVideosOnlyWhileCharging(value: Boolean) = updateAndReschedule { settings.setVideosOnlyWhileCharging(value) }

    private fun updateAndReschedule(block: suspend () -> Unit) {
        viewModelScope.launch {
            block()
            scheduler.schedulePeriodic()
            scheduler.backupNow(replace = true)
        }
    }

    /** Auch übersprungene (z. B. in der Cloud gelöschte) erneut sichern. */
    fun retryAll() {
        viewModelScope.launch {
            db.localMediaDao().retryFailedAndSkipped()
            scheduler.backupNow(replace = !state.value.progress.running)
        }
    }

    private companion object {
        const val VERIFY_POLL_MILLIS = 30_000L
    }
}
