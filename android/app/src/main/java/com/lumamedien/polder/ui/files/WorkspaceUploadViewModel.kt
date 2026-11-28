package com.lumamedien.polder.ui.files

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.lumamedien.polder.data.workspaces.WorkspaceUpload
import com.lumamedien.polder.data.workspaces.WorkspacesRepository
import com.lumamedien.polder.ui.common.UiText
import com.lumamedien.polder.ui.common.toUiText
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Job
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.launch
import javax.inject.Inject

/** Volltext des bestätigten Nutzungsrechts einer Datei („Text anzeigen“ in den Datei-Details). */
data class UsageTextUiState(
    val nodeId: String,
    val loading: Boolean = true,
    val upload: WorkspaceUpload? = null,
    val error: UiText? = null,
)

/**
 * Lädt für die Datei-Details den Nachweis eines Link-Uploads samt Volltext des Nutzungsrechts
 * (`GET /files/nodes/{id}/workspace-upload`). Bewusst getrennt vom [FilesViewModel]: Die Liste braucht ihn nicht.
 */
@HiltViewModel
class WorkspaceUploadViewModel @Inject constructor(private val repo: WorkspacesRepository) : ViewModel() {

    private val _text = MutableStateFlow<UsageTextUiState?>(null)

    /** null = kein Text geöffnet. */
    val text: StateFlow<UsageTextUiState?> = _text.asStateFlow()

    private var job: Job? = null

    fun showText(nodeId: String) {
        job?.cancel()
        _text.value = UsageTextUiState(nodeId)
        job = viewModelScope.launch {
            try {
                val upload = repo.uploadRecord(nodeId)
                _text.value = UsageTextUiState(nodeId, loading = false, upload = upload)
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _text.value = UsageTextUiState(nodeId, loading = false, error = e.toUiText())
            }
        }
    }

    fun closeText() {
        job?.cancel()
        _text.value = null
    }
}
