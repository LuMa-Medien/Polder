package com.lumamedien.polder.ui.settings

import android.content.Intent
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.lumamedien.polder.R
import com.lumamedien.polder.data.auth.AuthRepository
import com.lumamedien.polder.data.auth.AuthState
import com.lumamedien.polder.data.auth.LocalDataCleaner
import com.lumamedien.polder.data.player.VideoCache
import com.lumamedien.polder.data.preview.PreviewStore
import com.lumamedien.polder.data.push.FcmManager
import com.lumamedien.polder.data.remote.dto.UserDto
import com.lumamedien.polder.data.restore.RestoreRepository
import com.lumamedien.polder.data.settings.AppSettings
import com.lumamedien.polder.data.settings.SettingsRepository
import com.lumamedien.polder.data.work.WorkScheduler
import com.lumamedien.polder.ui.common.UiEvent
import com.lumamedien.polder.ui.common.UiText
import com.lumamedien.polder.ui.common.toUiText
import coil3.ImageLoader
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import com.lumamedien.polder.data.db.FreeUpStats
import com.lumamedien.polder.data.freeup.FreeUpManager
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import javax.inject.Inject

/** Speicherbelegung (Bytes). */
data class StorageUsage(val thumbsBytes: Long = 0, val imageCacheBytes: Long = 0, val videoCacheBytes: Long = 0)

data class SettingsUiState(
    val settings: AppSettings = AppSettings(),
    val user: UserDto? = null,
    val usage: StorageUsage = StorageUsage(),
    /** „Zugriff auf alle Dateien“ erteilt (Zurückspielen nach Android/media/…, automatisches „Speicher freigeben“). */
    val allFilesAccess: Boolean = false,
    val pushEnabled: Boolean = false,
    val busy: Boolean = false,
)

/** Einstellungen: Sicherung, WLAN, Videos nur beim Laden, Cache-Größe, Speicher freigeben; Cache leeren; alles zurückspielen. */
@HiltViewModel
class SettingsViewModel @Inject constructor(
    private val settings: SettingsRepository,
    private val scheduler: WorkScheduler,
    private val auth: AuthRepository,
    private val restore: RestoreRepository,
    private val cleaner: LocalDataCleaner,
    private val previewStore: PreviewStore,
    private val imageLoader: ImageLoader,
    private val videoCache: VideoCache,
    private val fcm: FcmManager,
    private val freeUp: FreeUpManager,
) : ViewModel() {

    private val _freeUpStats = MutableStateFlow<FreeUpStats?>(null)

    /** Was „Speicher freigeben“ jetzt entfernen könnte (null = aus). */
    val freeUpStats: StateFlow<FreeUpStats?> = _freeUpStats

    private val _manageMedia = MutableStateFlow(freeUp.canManageMedia())

    /** „Medienverwaltung“ erteilt (Löschen ohne Rückfrage). */
    val manageMedia: StateFlow<Boolean> = _manageMedia

    private val usage = MutableStateFlow(StorageUsage())
    private val allFiles = MutableStateFlow(restore.isExternalStorageManager())
    private val busy = MutableStateFlow(false)
    private val _events = Channel<UiEvent>(Channel.BUFFERED)
    val events: Flow<UiEvent> = _events.receiveAsFlow()

    val state: StateFlow<SettingsUiState> = combine(settings.settings, auth.state, usage, allFiles, busy) { s, a, u, af, b ->
        SettingsUiState(s, (a as? AuthState.SignedIn)?.user, u, af, fcm.isEnabled, b)
    }.stateIn(viewModelScope, SharingStarted.WhileSubscribed(5_000), SettingsUiState())

    init {
        refreshUsage()
        refreshFreeUp()
    }

    private fun refreshFreeUp() {
        _manageMedia.value = freeUp.canManageMedia()
        viewModelScope.launch {
            _freeUpStats.value = runCatching { freeUp.stats() }.getOrNull()
        }
    }

    private val _freeUpLevelStats = MutableStateFlow<Map<Int, FreeUpStats>>(emptyMap())

    /** Je Stufe (Tage): was jetzt freigegeben würde – für den Auswahldialog. */
    val freeUpLevelStats: StateFlow<Map<Int, FreeUpStats>> = _freeUpLevelStats

    /** Beim Öffnen des Auswahldialogs: Größen je Stufe berechnen (mit der aktuellen Favoriten-Einstellung). */
    fun loadFreeUpLevelStats() {
        viewModelScope.launch {
            val favorites = settings.current().freeUpFavorites
            _freeUpLevelStats.value = runCatching { freeUp.statsPerLevel(AppSettings.FREE_UP_LEVELS, favorites) }
                .getOrDefault(emptyMap())
        }
    }

    /** „Speicher freigeben“: Frist ändern; bei einer aktiven Stufe gleich anbieten, was schon entfernt werden kann. */
    fun setFreeUpAfterDays(days: Int) {
        viewModelScope.launch {
            settings.setFreeUpAfterDays(days)
            scheduler.schedulePeriodic()
            val stats = runCatching { freeUp.stats() }.getOrNull()
            _freeUpStats.value = stats
            if (stats != null && stats.itemCount > 0) freeUp.requestNow()
        }
    }

    fun setFreeUpFavorites(value: Boolean) {
        viewModelScope.launch {
            settings.setFreeUpFavorites(value)
            _freeUpStats.value = runCatching { freeUp.stats() }.getOrNull()
        }
    }

    /** „Speicher freigeben“: endgültig löschen (Standard) oder in den System-Papierkorb. */
    fun setFreeUpPermanent(value: Boolean) {
        viewModelScope.launch { settings.setFreeUpPermanent(value) }
    }

    /** „Löschen“: lokale Kopien mit geprüfter Cloud-Kopie endgültig entfernen statt in den System-Papierkorb. */
    fun setDeleteLocalPermanent(value: Boolean) {
        viewModelScope.launch { settings.setDeleteLocalPermanent(value) }
    }

    /** Jetzt freigeben (Schaltfläche in den Einstellungen). */
    fun freeUpNow() = freeUp.requestNow()

    /** Beim Zurückkehren auf den Bildschirm aufrufen (Berechtigungen/Belegung neu lesen). */
    fun refresh() {
        allFiles.value = restore.isExternalStorageManager()
        refreshUsage()
        refreshFreeUp()
    }

    private fun refreshUsage() {
        viewModelScope.launch {
            usage.value = withContext(Dispatchers.IO) {
                StorageUsage(
                    thumbsBytes = previewStore.sizeBytes(),
                    imageCacheBytes = imageLoader.diskCache?.size ?: 0L,
                    videoCacheBytes = try {
                        videoCache.sizeBytes()
                    } catch (_: Exception) {
                        0L
                    },
                )
            }
        }
    }

    fun setBackupEnabled(value: Boolean) = updateAndReschedule { settings.setBackupEnabled(value) }

    fun setWifiOnly(value: Boolean) = updateAndReschedule { settings.setWifiOnly(value) }

    fun setVideosOnlyWhileCharging(value: Boolean) = updateAndReschedule { settings.setVideosOnlyWhileCharging(value) }

    /** Wirksam ab nächstem App-Start. */
    fun setCacheSizeMb(value: Int) {
        viewModelScope.launch {
            settings.setCacheSizeMb(value)
            _events.trySend(UiEvent.Message(UiText.Res(R.string.msg_cache_size_restart)))
        }
    }

    private fun updateAndReschedule(block: suspend () -> Unit) {
        viewModelScope.launch {
            block()
            scheduler.schedulePeriodic()
            scheduler.backupNow(replace = true)
        }
    }

    fun clearCache() {
        viewModelScope.launch {
            withContext(Dispatchers.IO) { cleaner.clearCaches() }
            refreshUsage()
            _events.trySend(UiEvent.Message(UiText.Res(R.string.msg_cache_cleared)))
        }
    }

    /** Alle nur in der Cloud liegenden Medien aufs Gerät speichern. */
    fun restoreAll() {
        viewModelScope.launch {
            busy.value = true
            try {
                val n = restore.enqueueAllMissing()
                _events.trySend(UiEvent.Message(UiText.Quantity(R.plurals.msg_restore_queued, n)))
            } catch (e: Exception) {
                _events.trySend(UiEvent.Message(e.toUiText()))
            } finally {
                busy.value = false
            }
        }
    }

    /** Einstellungsseite „Zugriff auf alle Dateien“ öffnen. */
    fun requestAllFilesAccess() {
        val intent: Intent = restore.manageAllFilesIntent()
        _events.trySend(UiEvent.StartActivity(intent))
    }

    fun logout(keepLocalData: Boolean) {
        viewModelScope.launch {
            busy.value = true
            auth.logout(keepLocalData)
            busy.value = false
        }
    }
}
