package com.lumamedien.polder.ui.files

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.lumamedien.polder.R
import com.lumamedien.polder.data.auth.ServerModules
import com.lumamedien.polder.data.auth.ServerModulesStore
import com.lumamedien.polder.data.files.Invitation
import com.lumamedien.polder.data.files.InvitationsRepository
import com.lumamedien.polder.data.files.InviteToken
import com.lumamedien.polder.data.remote.ApiException
import com.lumamedien.polder.ui.common.UiEvent
import com.lumamedien.polder.ui.common.UiText
import com.lumamedien.polder.ui.common.toUiText
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import javax.inject.Inject

data class InvitationsUiState(
    val items: List<Invitation> = emptyList(),
    val loading: Boolean = true,
    val error: UiText? = null,
    /** Einladung, die gerade angenommen/abgelehnt wird. */
    val busyId: String? = null,
    /** Ein eingefügter Link wird eingelöst. */
    val redeeming: Boolean = false,
)

/** Offene Einladungen zu freigegebenen Ordnern: Liste, annehmen, ablehnen, Link aus der Mail einlösen. */
@HiltViewModel
class InvitationsViewModel @Inject constructor(
    private val repo: InvitationsRepository,
) : ViewModel() {

    private val _state = MutableStateFlow(InvitationsUiState())
    val state: StateFlow<InvitationsUiState> = _state.asStateFlow()

    private val _events = Channel<UiEvent>(Channel.BUFFERED)
    val events: Flow<UiEvent> = _events.receiveAsFlow()

    init {
        refresh()
    }

    fun refresh() {
        viewModelScope.launch {
            _state.update { it.copy(loading = true, error = null) }
            try {
                val list = repo.refresh()
                _state.update { it.copy(items = list, loading = false) }
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _state.update { it.copy(loading = false, error = e.toUiText()) }
            }
        }
    }

    fun accept(invitation: Invitation) {
        viewModelScope.launch {
            _state.update { it.copy(busyId = invitation.id) }
            try {
                repo.accept(invitation.id)
                _state.update { s -> s.copy(items = s.items.filter { it.id != invitation.id }) }
                _events.trySend(UiEvent.Message(UiText.Res(R.string.invitations_accepted, listOf(invitation.folderName))))
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _events.trySend(UiEvent.Message(errorText(e)))
                // Abgelaufen oder zurückgezogen → Liste neu laden
                if (e is ApiException && e.httpStatus == 404) refresh()
            } finally {
                _state.update { it.copy(busyId = null) }
            }
        }
    }

    fun decline(invitation: Invitation) {
        viewModelScope.launch {
            _state.update { it.copy(busyId = invitation.id) }
            try {
                repo.decline(invitation.id)
                _state.update { s -> s.copy(items = s.items.filter { it.id != invitation.id }) }
                _events.trySend(UiEvent.Message(UiText.Res(R.string.invitations_declined)))
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _events.trySend(UiEvent.Message(errorText(e)))
            } finally {
                _state.update { it.copy(busyId = null) }
            }
        }
    }

    /** Link (`…/#/einladung/<token>`) oder Token aus der Mail einlösen. */
    fun redeem(input: String) {
        val token = InviteToken.extract(input)
        if (token == null) {
            _events.trySend(UiEvent.Message(UiText.Res(R.string.invitations_link_invalid)))
            return
        }
        viewModelScope.launch {
            _state.update { it.copy(redeeming = true) }
            try {
                val folder = repo.acceptToken(token)
                _events.trySend(UiEvent.Message(UiText.Res(R.string.invitations_accepted, listOf(folder.name))))
                refresh()
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _events.trySend(UiEvent.Message(if (e is ApiException && e.httpStatus == 404) UiText.Res(R.string.invitations_link_invalid) else errorText(e)))
            } finally {
                _state.update { it.copy(redeeming = false) }
            }
        }
    }

    private fun errorText(e: Throwable): UiText = e.toUiText()
}

/** Zähler offener Einladungen für das Menü. */
@HiltViewModel
class MenuBadgeViewModel @Inject constructor(
    private val invitations: InvitationsRepository,
    modulesStore: ServerModulesStore,
) : ViewModel() {

    /** Aktive Module des Servers: blenden Tabs und Menüeinträge nicht aktivierter Bereiche aus. */
    val modules: StateFlow<ServerModules> = modulesStore.modules

    val invitationCount: StateFlow<Int> = invitations.invitations
        .map { it.size }
        .stateIn(viewModelScope, SharingStarted.Eagerly, 0)

    /** Nach dem Öffnen des Menüs (und beim Start) neu laden; Fehler (offline) sind hier unkritisch. */
    fun refresh() {
        viewModelScope.launch {
            try {
                invitations.refresh()
            } catch (e: CancellationException) {
                throw e
            } catch (_: Exception) {
                // Zähler bleibt auf dem letzten Stand
            }
        }
    }
}
