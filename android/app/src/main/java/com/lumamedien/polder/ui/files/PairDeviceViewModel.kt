package com.lumamedien.polder.ui.files

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.lumamedien.polder.R
import com.lumamedien.polder.data.backups.BackupBrowserRepository
import com.lumamedien.polder.data.backups.BackupLockedException
import com.lumamedien.polder.data.files.DevicePairingRepository
import com.lumamedien.polder.data.files.PairCode
import com.lumamedien.polder.data.remote.ApiException
import com.lumamedien.polder.data.remote.dto.PairInfoDto
import com.lumamedien.polder.ui.common.UiText
import com.lumamedien.polder.ui.common.toUiText
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import javax.inject.Inject

data class PairUiState(
    /** Eingabe, immer als `XXXX-XXXX` (bzw. Teil davon) formatiert. */
    val input: String = "",
    /** Gerätedaten zum geprüften Code; gesetzt = Bestätigungsschritt. */
    val info: PairInfoDto? = null,
    val busy: Boolean = false,
    val error: UiText? = null,
    /** Name des gekoppelten Geräts nach erfolgreicher Bestätigung. */
    val pairedName: String? = null,
    /** Server verlangt die Freischaltung (`403 backup_locked`) → Passwortdialog. */
    val unlockRequired: Boolean = false,
    val unlocking: Boolean = false,
    val passwordError: UiText? = null,
) {
    val canLookup: Boolean get() = PairCode.isComplete(input) && !busy
}

/**
 * Gerät koppeln: Code eingeben (`XXXX-XXXX`) → Gerätedaten anzeigen → bestätigen (docs/API.md „Kopplung“). Ist das
 * Backup-Passwort festgelegt, verlangt das Bestätigen die Freischaltung: Passwort abfragen (`POST /backup/unlock`, wie
 * beim Durchsuchen der Backups), dann erneut bestätigen.
 */
@HiltViewModel
class PairDeviceViewModel @Inject constructor(
    private val repo: DevicePairingRepository,
    private val backups: BackupBrowserRepository,
) : ViewModel() {

    private val _state = MutableStateFlow(PairUiState())
    val state: StateFlow<PairUiState> = _state.asStateFlow()

    fun onInput(text: String) {
        _state.update { it.copy(input = PairCode.normalize(text), info = null, error = null, pairedName = null) }
    }

    /** Code prüfen und die Gerätedaten holen. */
    fun lookup() {
        val s = _state.value
        if (!s.canLookup) return
        viewModelScope.launch {
            _state.update { it.copy(busy = true, error = null) }
            try {
                val info = repo.lookup(s.input)
                _state.update { it.copy(info = info, busy = false) }
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _state.update { it.copy(busy = false, error = errorText(e)) }
            }
        }
    }

    /** Code bestätigen: das Gerät erhält danach sein eigenes Token. */
    fun approve() {
        val s = _state.value
        if (s.info == null || s.busy) return
        viewModelScope.launch {
            _state.update { it.copy(busy = true, error = null) }
            try {
                val device = repo.approve(s.input)
                _state.update { it.copy(busy = false, info = null, input = "", pairedName = device.name.ifBlank { s.info.name }) }
            } catch (e: CancellationException) {
                throw e
            } catch (e: BackupLockedException) {
                _state.update { it.copy(busy = false, unlockRequired = true, passwordError = null) }
            } catch (e: Exception) {
                _state.update { it.copy(busy = false, error = errorText(e)) }
            }
        }
    }

    /** Backup-Passwort prüfen lassen und danach die Kopplung erneut bestätigen. Falsch → Meldung im Dialog. */
    fun unlock(password: String) {
        if (password.isEmpty() || _state.value.unlocking) return
        viewModelScope.launch {
            _state.update { it.copy(unlocking = true, passwordError = null) }
            try {
                backups.unlock(password)
                _state.update { it.copy(unlockRequired = false, unlocking = false) }
                approve()
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                val text = if (e is ApiException && e.code == ApiException.BACKUP_PASSWORD_WRONG) UiText.Res(R.string.backups_password_wrong) else e.toUiText()
                _state.update { it.copy(unlocking = false, passwordError = text) }
            }
        }
    }

    /** Passwortdialog abbrechen: zurück zur Bestätigung, nichts wird gekoppelt. */
    fun cancelUnlock() {
        _state.update { it.copy(unlockRequired = false, unlocking = false, passwordError = null) }
    }

    /** Zurück zur Eingabe (anderer Code). */
    fun cancelConfirmation() {
        _state.update { it.copy(info = null, error = null) }
    }

    private fun errorText(e: Throwable): UiText =
        if (e is ApiException && (e.httpStatus == 404 || e.httpStatus == 410)) UiText.Res(R.string.pair_code_invalid) else e.toUiText()
}
