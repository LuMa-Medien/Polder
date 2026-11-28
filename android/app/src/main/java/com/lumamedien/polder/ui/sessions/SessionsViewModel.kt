package com.lumamedien.polder.ui.sessions

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.lumamedien.polder.data.remote.dto.SessionDto
import com.lumamedien.polder.data.sessions.SessionsRepository
import com.lumamedien.polder.ui.common.UiText
import com.lumamedien.polder.ui.common.toUiText
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import javax.inject.Inject

data class SessionsUiState(
    val sessions: List<SessionDto> = emptyList(),
    val loading: Boolean = false,
    val error: UiText? = null,
    /** Gerade widerrufene Sitzung (Fortschritt je Zeile). */
    val revoking: String? = null,
)

/** Geräte/Sitzungen verwalten (Liste, einzelne widerrufen). */
@HiltViewModel
class SessionsViewModel @Inject constructor(private val repo: SessionsRepository) : ViewModel() {

    private val _state = MutableStateFlow(SessionsUiState())
    val state: StateFlow<SessionsUiState> = _state.asStateFlow()

    init {
        refresh()
    }

    fun refresh() {
        viewModelScope.launch {
            _state.update { it.copy(loading = true, error = null) }
            try {
                val list = repo.list().sortedWith(compareByDescending<SessionDto> { it.current }.thenByDescending { it.lastUsedAt ?: "" })
                _state.update { it.copy(sessions = list, loading = false) }
            } catch (e: Exception) {
                _state.update { it.copy(loading = false, error = e.toUiText()) }
            }
        }
    }

    /** Sitzung eines anderen Geräts widerrufen (die eigene: über Abmelden). */
    fun revoke(id: String) {
        viewModelScope.launch {
            _state.update { it.copy(revoking = id, error = null) }
            try {
                repo.revoke(id)
                _state.update { s -> s.copy(sessions = s.sessions.filterNot { it.id == id }, revoking = null) }
            } catch (e: Exception) {
                _state.update { it.copy(revoking = null, error = e.toUiText()) }
            }
        }
    }
}
