package com.lumamedien.polder.ui.start

import android.content.Context
import android.os.Build
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.lumamedien.polder.R
import com.lumamedien.polder.data.auth.AuthRepository
import com.lumamedien.polder.data.auth.AuthState
import com.lumamedien.polder.data.auth.LocalizedIOException
import com.lumamedien.polder.data.auth.SignInOutcome
import com.lumamedien.polder.data.local.MediaStoreObserver
import com.lumamedien.polder.data.permission.MediaManageAccess
import com.lumamedien.polder.data.permission.MediaManageGate
import com.lumamedien.polder.data.remote.dto.UserDto
import com.lumamedien.polder.data.settings.SettingsRepository
import com.lumamedien.polder.data.work.WorkScheduler
import com.lumamedien.polder.ui.common.UiText
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.flow.MutableStateFlow
import com.lumamedien.polder.data.remote.ServerAddress
import com.lumamedien.polder.data.remote.dto.AuthConfigDto
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.launch
import javax.inject.Inject

/** Wohin die App beim Start/bei Zustandswechsel führt. */
enum class StartDestination {
    LOADING, LOGIN, PENDING, BLOCKED, PERMISSIONS,

    /** Android 12+: „Medien verwalten“ fehlt – blockierender Bildschirm, nur Abmelden möglich. */
    MANAGE_MEDIA_REQUIRED,
    MAIN,
}

data class StartUiState(
    val destination: StartDestination = StartDestination.LOADING,
    val user: UserDto? = null,
    /** E-Mail bei wartendem/gesperrtem Konto. */
    val email: String? = null,
    /** Anmeldung/Prüfung läuft. */
    val busy: Boolean = false,
    val error: UiText? = null,
    /** Hinweis nach „Erneut prüfen“: weiterhin wartend. */
    val stillPending: Boolean = false,
    /** Eingetragener Server (Anzeige) und dessen Anmeldewege; config null = Server noch nicht verbunden. */
    val serverUrl: String? = null,
    val config: AuthConfigDto? = null,
)

/**
 * Start/Routing: Login → Warten auf Freischaltung / Gesperrt → Berechtigungen (erster Start) → „Medien verwalten“
 * (Android 12+, immer erforderlich, bei jedem Start/onResume geprüft) → Hauptbereich.
 * Aktionen brauchen einen Activity-Kontext (Credential Manager zeigt UI).
 */
@HiltViewModel
class StartViewModel @Inject constructor(
    private val auth: AuthRepository,
    private val settings: SettingsRepository,
    private val observer: MediaStoreObserver,
    private val scheduler: WorkScheduler,
    private val manageMedia: MediaManageAccess,
) : ViewModel() {

    private val busy = MutableStateFlow(false)
    private val error = MutableStateFlow<UiText?>(null)
    private val stillPending = MutableStateFlow(false)

    /** „Medien verwalten“ erteilt? Wird in [refreshManageMedia] (onResume) aktualisiert. */
    private val manageMediaGranted = MutableStateFlow(manageMedia.isGranted())

    private data class Flags(val busy: Boolean, val error: UiText?, val stillPending: Boolean)

    private val flags = combine(busy, error, stillPending) { b, e, sp -> Flags(b, e, sp) }

    val state: StateFlow<StartUiState> = combine(auth.state, settings.settings, manageMediaGranted, flags, auth.serverConfig) { a, s, granted, f, cfg ->
        val destination = when (a) {
            AuthState.Loading -> StartDestination.LOADING
            AuthState.SignedOut -> StartDestination.LOGIN
            is AuthState.Pending -> StartDestination.PENDING
            is AuthState.Blocked -> StartDestination.BLOCKED
            is AuthState.SignedIn -> StartRouting.signedInDestination(
                permissionsAsked = s.permissionsAsked,
                manageMediaBlocks = MediaManageGate.blocks(signedIn = true, sdkInt = Build.VERSION.SDK_INT, granted = granted),
            )
        }
        StartUiState(
            destination = destination,
            user = (a as? AuthState.SignedIn)?.user,
            email = (a as? AuthState.Pending)?.email ?: (a as? AuthState.Blocked)?.email,
            busy = f.busy,
            error = f.error,
            stillPending = f.stillPending,
            serverUrl = ServerAddress.serverUrl(),
            config = cfg,
        )
    }.stateIn(viewModelScope, SharingStarted.Eagerly, StartUiState())

    init {
        // Eingetragener Server: Anmeldewege laden (ohne Server zeigt der Login zuerst die Adresseingabe)
        if (ServerAddress.isConfigured()) viewModelScope.launch { auth.loadServerConfig() }
    }

    /** Server-Adresse übernehmen und verbinden. */
    fun connect(server: String) {
        if (busy.value) return
        viewModelScope.launch {
            busy.value = true
            error.value = null
            auth.connect(server).onFailure {
                error.value = (it as? LocalizedIOException)?.text ?: it.message?.let { m -> UiText.Plain(m) } ?: UiText.Res(R.string.error_connect_failed)
            }
            busy.value = false
        }
    }

    /** Anderen Server eintragen (zurück zur Adresseingabe). */
    fun changeServer() {
        auth.forgetServerConfig()
    }

    fun signInWithPassword(email: String, password: String) = runSignIn {
        if (email.isBlank() || password.isEmpty()) SignInOutcome.Error(UiText.Res(R.string.error_enter_credentials)) else auth.signInWithPassword(email, password)
    }

    fun register(email: String, password: String, name: String) = runSignIn {
        if (email.isBlank() || password.length < 10) SignInOutcome.Error(UiText.Res(R.string.error_enter_register))
        else auth.register(email, password, name)
    }

    private fun runSignIn(block: suspend () -> SignInOutcome) {
        if (busy.value) return
        viewModelScope.launch {
            busy.value = true
            error.value = null
            when (val outcome = block()) {
                is SignInOutcome.Error -> error.value = outcome.text
                else -> Unit
            }
            busy.value = false
        }
    }

    /** Google-Anmeldung starten. */
    fun signIn(activityContext: Context) {
        if (busy.value) return
        viewModelScope.launch {
            busy.value = true
            error.value = null
            stillPending.value = false
            val wasPending = state.value.destination == StartDestination.PENDING
            when (val outcome = auth.signIn(activityContext)) {
                SignInOutcome.Success -> Unit
                SignInOutcome.Pending -> if (wasPending) stillPending.value = true
                SignInOutcome.Blocked -> Unit
                SignInOutcome.Cancelled -> Unit
                is SignInOutcome.Error -> error.value = outcome.text
            }
            busy.value = false
        }
    }

    /** „Erneut prüfen“ auf dem Warte-Bildschirm (erneute Google-Anmeldung). */
    fun recheck(activityContext: Context) = signIn(activityContext)

    /** Vom Warte-/Sperrbildschirm zurück zum Login (anderes Konto). */
    fun backToLogin() {
        viewModelScope.launch { auth.resetAccountStatus() }
    }

    fun logout(keepLocalData: Boolean) {
        viewModelScope.launch {
            busy.value = true
            auth.logout(keepLocalData)
            busy.value = false
        }
    }

    /**
     * Berechtigungsabfrage abgeschlossen (egal ob erteilt) → Scan + Sicherung anstoßen – außer „Medien verwalten“
     * fehlt noch; dann folgt der blockierende Bildschirm und der Anstoß erst nach der Erteilung ([refreshManageMedia]).
     */
    fun onPermissionsHandled() {
        viewModelScope.launch {
            settings.setPermissionsAsked(true)
            val blocked = MediaManageGate.blocks(signedIn = true, sdkInt = Build.VERSION.SDK_INT, granted = manageMedia.isGranted())
            if (!blocked) startBackup()
        }
    }

    /**
     * onResume: „Medien verwalten“ neu prüfen (Nutzer kommt aus den Einstellungen zurück bzw. hat es dort entzogen).
     * Wird sie jetzt erteilt, geht es normal weiter und die zurückgestellte Sicherung startet.
     */
    fun refreshManageMedia() {
        val granted = manageMedia.isGranted()
        val before = manageMediaGranted.value
        manageMediaGranted.value = granted
        if (!granted) return
        manageMedia.cancelReminder()
        if (!before && MediaManageGate.applies(Build.VERSION.SDK_INT)) {
            viewModelScope.launch {
                if (settings.current().permissionsAsked) startBackup()
            }
        }
    }

    private suspend fun startBackup() {
        observer.poke()
        // Vom Nutzer im Vordergrund ausgelöst → ab Android 14 als nutzerinitiierter Job (UIDT)
        scheduler.userBackupNow()
    }

    fun dismissError() {
        error.value = null
    }

    /** Für Fehlermeldungen ohne Server-Text. */
    fun genericError() {
        error.value = UiText.Res(R.string.error_generic)
    }
}
