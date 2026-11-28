package com.lumamedien.polder.ui.files

import android.content.ClipData
import android.content.ClipboardManager
import android.content.Context
import android.content.Intent
import android.net.Uri
import android.os.Build
import android.os.PersistableBundle
import androidx.lifecycle.SavedStateHandle
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import androidx.navigation.toRoute
import com.lumamedien.polder.R
import com.lumamedien.polder.data.auth.AuthRepository
import com.lumamedien.polder.data.auth.AuthState
import com.lumamedien.polder.data.remote.ApiException
import com.lumamedien.polder.data.workspaces.AttributionRules
import com.lumamedien.polder.data.workspaces.NewLink
import com.lumamedien.polder.data.workspaces.Workspace
import com.lumamedien.polder.data.workspaces.WorkspaceActivity
import com.lumamedien.polder.data.workspaces.WorkspaceBodies
import com.lumamedien.polder.data.workspaces.WorkspaceLink
import com.lumamedien.polder.data.workspaces.WorkspaceRules
import com.lumamedien.polder.data.workspaces.WorkspacesRepository
import com.lumamedien.polder.ui.common.UiEvent
import com.lumamedien.polder.ui.common.UiText
import com.lumamedien.polder.ui.common.toUiText
import com.lumamedien.polder.ui.navigation.Route
import dagger.hilt.android.lifecycle.HiltViewModel
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.async
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.coroutineScope
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.serialization.json.JsonObject
import javax.inject.Inject

data class WorkspaceDetailUiState(
    val workspace: Workspace? = null,
    val links: List<WorkspaceLink> = emptyList(),
    val activity: List<WorkspaceActivity> = emptyList(),
    /** Aktivität konnte nicht geladen werden (der Rest der Seite bleibt nutzbar). */
    val activityError: UiText? = null,
    val loading: Boolean = true,
    val error: UiText? = null,
    /** Eine Änderung läuft. */
    val busy: Boolean = false,
    /** Neuer Link wird gerade angelegt (Dialog bleibt offen, bis er fertig ist). */
    val creatingLink: Boolean = false,
    val createLinkError: UiText? = null,
    /** Dialog „Neuer Link“ geöffnet. */
    val showCreateLink: Boolean = false,
) {
    val activeLinks: List<WorkspaceLink> get() = links.filter { it.editable }
    val revokedLinks: List<WorkspaceLink> get() = links.filter { !it.editable }
}

/**
 * Detail eines Workspace: Links mit ihren Einstellungen (Hochladen/Ansehen, Passwort, Ablauf, max. Dateigröße),
 * Kopieren/Teilen/Öffnen, Widerruf, Statistik und Aktivität (docs/API.md „Workspaces“, Verwaltung).
 */
@HiltViewModel
class WorkspaceDetailViewModel @Inject constructor(
    savedStateHandle: SavedStateHandle,
    @ApplicationContext private val context: Context,
    private val repo: WorkspacesRepository,
    private val auth: AuthRepository,
) : ViewModel() {

    private val workspaceId = savedStateHandle.toRoute<Route.WorkspaceDetail>().id

    private val _state = MutableStateFlow(WorkspaceDetailUiState())
    val state: StateFlow<WorkspaceDetailUiState> = _state.asStateFlow()

    private val _events = Channel<UiEvent>(Channel.BUFFERED)
    val events: Flow<UiEvent> = _events.receiveAsFlow()

    init {
        refresh()
    }

    fun refresh() {
        viewModelScope.launch {
            _state.update { it.copy(loading = true, error = null) }
            try {
                coroutineScope {
                    val activity = async { runCatching { repo.activity(workspaceId) } }
                    val detail = repo.detail(workspaceId)
                    val act = activity.await()
                    act.exceptionOrNull()?.let { if (it is CancellationException) throw it }
                    _state.update {
                        it.copy(
                            workspace = detail.workspace,
                            links = detail.links,
                            activity = act.getOrDefault(it.activity),
                            activityError = act.exceptionOrNull()?.toUiText(),
                            loading = false,
                        )
                    }
                }
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                if (e is ApiException && e.httpStatus == 404) {
                    // Gelöscht (z. B. im Web) → Seite schließen
                    _events.trySend(UiEvent.Message(UiText.Res(R.string.workspaces_not_found)))
                    _events.trySend(UiEvent.Close)
                }
                _state.update { it.copy(loading = false, error = e.toUiText()) }
            }
        }
    }

    // ---- Workspace ----

    fun rename(name: String) {
        val ws = _state.value.workspace ?: return
        if (name.trim() == ws.name) return
        val problem = WorkspaceRules.checkName(name)
        if (problem != null) {
            _events.trySend(UiEvent.Message(nameProblemText(problem)))
            return
        }
        mutate { _state.update { it.copy(workspace = repo.rename(ws.id, name)) } }
    }

    fun delete() {
        val ws = _state.value.workspace ?: return
        mutate {
            repo.delete(ws.id)
            _events.trySend(UiEvent.Message(UiText.Res(R.string.workspaces_deleted, listOf(ws.name))))
            _events.trySend(UiEvent.Close)
        }
    }

    // ---- Links anlegen ----

    fun startCreateLink() = _state.update { it.copy(showCreateLink = true, createLinkError = null) }

    fun cancelCreateLink() = _state.update { if (it.creatingLink) it else it.copy(showCreateLink = false, createLinkError = null) }

    /** Prüft die Eingaben (Fehler bleiben im Dialog sichtbar) und legt den Link an. */
    fun createLink(link: NewLink) {
        if (_state.value.creatingLink) return
        val problem = validate(link)
        if (problem != null) {
            _state.update { it.copy(createLinkError = problem) }
            return
        }
        viewModelScope.launch {
            _state.update { it.copy(creatingLink = true, createLinkError = null) }
            try {
                val created = repo.createLink(workspaceId, link)
                _state.update { s ->
                    s.copy(
                        links = s.activeLinks + created + s.revokedLinks,
                        workspace = s.workspace?.let { w -> w.copy(activeLinks = w.activeLinks + 1) },
                        showCreateLink = false,
                        creatingLink = false,
                    )
                }
                _events.trySend(UiEvent.Message(UiText.Res(R.string.workspaces_link_created)))
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _state.update { it.copy(creatingLink = false, createLinkError = e.toUiText()) }
            }
        }
    }

    /**
     * Vorgabetext des Nutzungsrechts aus docs/API.md mit dem Anzeigenamen des Kontos (ohne Anzeigename: E-Mail-Adresse,
     * ohne beides: „dem Inhaber dieses Links“).
     */
    fun defaultUsageText(): String {
        val user = (auth.state.value as? AuthState.SignedIn)?.user
        return AttributionRules.defaultText(user?.displayName, user?.email, context.getString(R.string.workspaces_usage_owner_fallback))
    }

    private fun validate(link: NewLink): UiText? {
        WorkspaceRules.checkName(link.label)?.let { return nameProblemText(it) }
        if (!WorkspaceRules.isValidAccess(link.canUpload, link.canView)) return UiText.Res(R.string.workspaces_access_required)
        link.password?.let { pw -> WorkspaceRules.checkPassword(pw)?.let { return passwordProblemText(it) } }
        link.expiresAt?.let { if (!WorkspaceRules.isValidExpiry(it, System.currentTimeMillis())) return UiText.Res(R.string.workspaces_expiry_past) }
        if (!WorkspaceRules.isValidMaxFileBytes(link.maxFileBytes)) return UiText.Res(R.string.workspaces_size_invalid)
        link.usageRightsText?.let { text -> AttributionRules.checkText(text)?.let { return usageTextProblemText(it) } }
        return null
    }

    // ---- Links ändern ----

    fun setAccess(link: WorkspaceLink, canUpload: Boolean, canView: Boolean) {
        if (!WorkspaceRules.isValidAccess(canUpload, canView)) {
            _events.trySend(UiEvent.Message(UiText.Res(R.string.workspaces_access_required)))
            return
        }
        update(link, WorkspaceBodies.linkAccess(canUpload, canView), null)
    }

    fun renameLink(link: WorkspaceLink, label: String) {
        if (label.trim() == link.label) return
        val problem = WorkspaceRules.checkName(label)
        if (problem != null) {
            _events.trySend(UiEvent.Message(nameProblemText(problem)))
            return
        }
        update(link, WorkspaceBodies.linkLabel(label), null)
    }

    /** [password] = null → Passwortschutz entfernen. Ein neues Passwort beendet offene Sitzungen der Gäste. */
    fun setPassword(link: WorkspaceLink, password: String?) {
        if (password != null) {
            val problem = WorkspaceRules.checkPassword(password)
            if (problem != null) {
                _events.trySend(UiEvent.Message(passwordProblemText(problem)))
                return
            }
        }
        update(
            link,
            WorkspaceBodies.linkPassword(password),
            UiText.Res(if (password == null) R.string.workspaces_password_removed else R.string.workspaces_password_set),
        )
    }

    /** [expiresAt] (UTC-Millis) = null → läuft nie ab. */
    fun setExpiry(link: WorkspaceLink, expiresAt: Long?) {
        if (expiresAt != null && !WorkspaceRules.isValidExpiry(expiresAt, System.currentTimeMillis())) {
            _events.trySend(UiEvent.Message(UiText.Res(R.string.workspaces_expiry_past)))
            return
        }
        update(link, WorkspaceBodies.linkExpiry(expiresAt), null)
    }

    fun setMaxFileBytes(link: WorkspaceLink, bytes: Long) {
        if (bytes == link.maxFileBytes) return
        if (!WorkspaceRules.isValidMaxFileBytes(bytes)) {
            _events.trySend(UiEvent.Message(UiText.Res(R.string.workspaces_size_invalid)))
            return
        }
        update(link, WorkspaceBodies.linkMaxFileBytes(bytes), null)
    }

    /** Upload-Seite fragt Urhebernennung und Benutzernamen ab (nur bei „Hochladen“ wirksam). */
    fun setAttribution(link: WorkspaceLink, enabled: Boolean) {
        if (enabled == link.attributionEnabled) return
        update(link, WorkspaceBodies.linkAttribution(enabled), null)
    }

    /**
     * Nutzungsrecht ein-/ausschalten bzw. Text ändern (gilt nur für künftige Uploads). Beim Ausschalten bleibt der
     * gespeicherte Text erhalten und wird beim Wiedereinschalten vorgeschlagen.
     */
    fun setUsageRights(link: WorkspaceLink, enabled: Boolean, text: String) {
        val current = link.usageRights
        if (!enabled) {
            if (!current.enabled) return
            update(link, WorkspaceBodies.linkUsageRights(false, current.text), UiText.Res(R.string.workspaces_usage_rights_disabled))
            return
        }
        val problem = AttributionRules.checkText(text)
        if (problem != null) {
            _events.trySend(UiEvent.Message(usageTextProblemText(problem)))
            return
        }
        val normalized = AttributionRules.normalizeText(text)
        if (current.enabled && current.text == normalized) return
        update(link, WorkspaceBodies.linkUsageRights(true, normalized), UiText.Res(R.string.workspaces_usage_rights_saved))
    }

    fun revoke(link: WorkspaceLink) = mutate {
        repo.revokeLink(link.id)
        _events.trySend(UiEvent.Message(UiText.Res(R.string.workspaces_link_revoked, listOf(link.label))))
        // Neu laden: Widerrufszeitpunkt und Zähler kommen vom Server
        refresh()
    }

    private fun update(link: WorkspaceLink, body: JsonObject, done: UiText?) = mutate {
        val updated = repo.updateLink(link.id, body)
        _state.update { s -> s.copy(links = s.links.map { if (it.id == updated.id) updated else it }) }
        done?.let { _events.trySend(UiEvent.Message(it)) }
    }

    private fun mutate(block: suspend () -> Unit) {
        viewModelScope.launch {
            _state.update { it.copy(busy = true) }
            try {
                block()
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _events.trySend(UiEvent.Message(e.toUiText()))
                // Stand des Servers zeigen (z. B. Link inzwischen widerrufen → 404)
                refresh()
            } finally {
                _state.update { it.copy(busy = false) }
            }
        }
    }

    // ---- Kopieren, Teilen, im Browser öffnen ----

    fun copy(link: WorkspaceLink) {
        val clipboard = context.getSystemService(ClipboardManager::class.java) ?: return
        val clip = ClipData.newPlainText(link.label, link.url)
        // Der Link ist ein Zugangsschlüssel: in der Vorschau der Zwischenablage nicht im Klartext zeigen
        clip.description.extras = PersistableBundle().apply {
            putBoolean(EXTRA_IS_SENSITIVE, true)
        }
        clipboard.setPrimaryClip(clip)
        // Ab Android 13 bestätigt das System selbst
        if (Build.VERSION.SDK_INT < 33) _events.trySend(UiEvent.Message(UiText.Res(R.string.workspaces_link_copied)))
    }

    fun share(link: WorkspaceLink) {
        val name = _state.value.workspace?.name.orEmpty()
        val send = Intent(Intent.ACTION_SEND).apply {
            type = "text/plain"
            putExtra(Intent.EXTRA_SUBJECT, name)
            putExtra(Intent.EXTRA_TEXT, link.url)
        }
        _events.trySend(UiEvent.StartActivity(Intent.createChooser(send, context.getString(R.string.workspaces_share_chooser))))
    }

    fun openInBrowser(link: WorkspaceLink) {
        val uri = Uri.parse(link.url)
        if (uri.scheme != "https" && uri.scheme != "http") {
            _events.trySend(UiEvent.Message(UiText.Res(R.string.error_generic)))
            return
        }
        _events.trySend(UiEvent.StartActivity(Intent(Intent.ACTION_VIEW, uri).addCategory(Intent.CATEGORY_BROWSABLE)))
    }

    private companion object {
        /** `ClipDescription.EXTRA_IS_SENSITIVE` (ab Android 13; ältere Tastaturen beachten denselben Schlüssel oft auch). */
        const val EXTRA_IS_SENSITIVE = "android.content.extra.IS_SENSITIVE"
    }
}
