package com.lumamedien.polder.data.auth

import android.content.Context
import com.lumamedien.polder.R
import com.lumamedien.polder.ui.common.UiText
import androidx.room.withTransaction
import coil3.ImageLoader
import com.lumamedien.polder.core.ApplicationScope
import com.lumamedien.polder.data.db.KvKeys
import com.lumamedien.polder.data.db.KvStore
import com.lumamedien.polder.data.db.PolderDatabase
import com.lumamedien.polder.data.backups.BackupUnlockStore
import com.lumamedien.polder.data.db.PolderSchemaSql
import com.lumamedien.polder.data.player.VideoCache
import com.lumamedien.polder.data.preview.PreviewStore
import com.lumamedien.polder.data.push.FcmManager
import com.lumamedien.polder.data.remote.ApiClient
import com.lumamedien.polder.data.remote.ApiException
import com.lumamedien.polder.data.remote.SessionEvent
import com.lumamedien.polder.data.remote.SessionEvents
import com.lumamedien.polder.data.remote.ServerAddress
import com.lumamedien.polder.data.remote.dto.AuthConfigDto
import com.lumamedien.polder.data.remote.dto.AuthResponse
import com.lumamedien.polder.data.remote.dto.GoogleAuthRequest
import com.lumamedien.polder.data.remote.dto.PasswordAuthRequest
import com.lumamedien.polder.data.remote.dto.RegisterRequest
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.asStateFlow
import com.lumamedien.polder.data.remote.dto.UserDto
import com.lumamedien.polder.data.work.WorkScheduler
import com.lumamedien.polder.provider.ProviderAccess
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.drop
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import java.io.File
import java.io.IOException
import javax.inject.Inject
import javax.inject.Singleton

/** Anmeldezustand der App. */
sealed interface AuthState {
    data object Loading : AuthState
    data object SignedOut : AuthState
    data class SignedIn(val user: UserDto?) : AuthState

    /** Konto wartet auf Freischaltung (403 account_pending). */
    data class Pending(val email: String?) : AuthState

    /** Konto gesperrt (403 account_blocked). */
    data class Blocked(val email: String?) : AuthState
}

/** Verbindungsfehler mit übersetztem Anzeigetext; [message] bleibt die technische Meldung. */
class LocalizedIOException(val text: UiText, message: String?) : IOException(message)

/** Ergebnis eines Anmeldeversuchs. */
sealed interface SignInOutcome {
    data object Success : SignInOutcome
    data object Pending : SignInOutcome
    data object Blocked : SignInOutcome
    data object Cancelled : SignInOutcome
    data class Error(val text: UiText) : SignInOutcome
}

/** Löscht lokal gespiegelte Cloud-Daten (Kontowechsel / Abmelden ohne Behalten). */
@Singleton
class LocalDataCleaner @Inject constructor(
    @ApplicationContext private val context: Context,
    private val db: PolderDatabase,
    private val previewStore: PreviewStore,
    private val imageLoader: dagger.Lazy<ImageLoader>,
    private val videoCache: VideoCache,
    private val backupUnlock: BackupUnlockStore,
) {
    /** Freischaltung der Backups verwerfen (samt Ordnerbaum im Speicher), auch wenn die lokalen Daten bleiben. */
    fun forgetBackupUnlock() = backupUnlock.clear()

    suspend fun clearAll() {
        withContext(Dispatchers.IO) {
            // Ordnersicherung: Leseberechtigungen der gewählten Ordner zurückgeben (die Auswahl gehört zum alten Konto)
            for (folder in db.folderBackupDao().folders()) {
                try {
                    context.contentResolver.releasePersistableUriPermission(
                        android.net.Uri.parse(folder.treeUri),
                        android.content.Intent.FLAG_GRANT_READ_URI_PERMISSION,
                    )
                } catch (_: Exception) {
                    // Berechtigung war schon weg
                }
            }
            // Cloud-Daten löschen, Hashes der Gerätedateien behalten (kein Neu-Hashen der Bibliothek, N8)
            db.withTransaction {
                val sql = db.openHelper.writableDatabase
                for (statement in PolderSchemaSql.RESET_CLOUD_DATA) sql.execSQL(statement)
                // Ordnersicherung: Knoten-IDs und Ordnerauswahl gehören zum alten Konto
                for (statement in PolderSchemaSql.RESET_FOLDER_BACKUP) sql.execSQL(statement)
            }
            backupUnlock.clear()
            previewStore.clearAll()
            File(context.cacheDir, "share").deleteRecursively()
            File(context.cacheDir, "cloudpicker").deleteRecursively() // verkleinerte Vorschauen des CloudMediaProviders
            File(context.cacheDir, "restore").deleteRecursively()
            File(context.cacheDir, "files").deleteRecursively() // geladene Dateien der Cloud (CacheDownloads)
            clearCaches()
        }
    }

    /** Nur Caches (große Vorschauen, Originale, Videos) leeren. */
    fun clearCaches() {
        val loader = imageLoader.get()
        loader.memoryCache?.clear()
        loader.diskCache?.clear()
        try {
            videoCache.clear()
        } catch (_: Exception) {
            // Cache evtl. gerade in Benutzung
        }
    }
}

/**
 * Anmeldung (Google → POST /auth/google), Abmeldung und zentrale Reaktion auf
 * 401 / 403 account_pending / account_blocked.
 */
@Singleton
class AuthRepository @Inject constructor(
    @ApplicationContext private val context: Context,
    private val tokenStore: TokenStore,
    private val apiClient: ApiClient,
    private val googleSignIn: GoogleSignIn,
    private val sessionEvents: SessionEvents,
    private val scheduler: WorkScheduler,
    private val fcm: FcmManager,
    private val kv: KvStore,
    private val cleaner: LocalDataCleaner,
    private val providerAccess: ProviderAccess,
    private val modulesStore: ServerModulesStore,
    @ApplicationScope private val scope: CoroutineScope,
) {
    val state: StateFlow<AuthState> = tokenStore.snapshot
        .map { s ->
            when {
                s.hasToken -> AuthState.SignedIn(s.user)
                s.status == AccountStatus.PENDING -> AuthState.Pending(s.email)
                s.status == AccountStatus.BLOCKED -> AuthState.Blocked(s.email)
                else -> AuthState.SignedOut
            }
        }
        .stateIn(scope, SharingStarted.Eagerly, AuthState.Loading)

    val isSignedIn: Boolean get() = tokenStore.currentToken() != null

    private val _serverConfig = MutableStateFlow<AuthConfigDto?>(null)

    /** Anmeldewege und Name der Instanz des eingetragenen Servers (GET /auth/config), null = noch nicht geladen. */
    val serverConfig: StateFlow<AuthConfigDto?> = _serverConfig.asStateFlow()

    /**
     * Server-Adresse übernehmen und dessen Anmeldewege laden. Speichert die öffentlichen Firebase-Werte des Servers
     * und initialisiert Push damit (ohne Werte bleibt Push aus). Fehler: ungültige Adresse bzw. nicht erreichbar.
     */
    suspend fun connect(serverInput: String): Result<AuthConfigDto> {
        if (!ServerAddress.set(context, serverInput)) {
            return Result.failure(IllegalArgumentException("Bitte eine https-Adresse eingeben, z. B. polder.example.org"))
        }
        return loadServerConfig()
    }

    /** Zurück zur Adresseingabe (anderer Server); die Adresse bleibt als Vorschlag stehen. */
    fun forgetServerConfig() {
        _serverConfig.value = null
    }

    suspend fun loadServerConfig(): Result<AuthConfigDto> {
        if (!ServerAddress.isConfigured()) return Result.failure(IllegalStateException("No server configured"))
        return try {
            val cfg = apiClient.call { authConfig() }
            _serverConfig.value = cfg
            modulesStore.update(cfg.modules)
            FcmManager.saveOptions(context, cfg.push.fcm)
            FcmManager.initialize(context)
            Result.success(cfg)
        } catch (e: ApiException) {
            Result.failure(
                if (e.httpStatus == 404) LocalizedIOException(UiText.Res(R.string.error_no_polder_server), "No Polder server at this address")
                else LocalizedIOException(UiText.Plain(e.message), e.message),
            )
        } catch (e: IOException) {
            Result.failure(
                LocalizedIOException(
                    e.message?.let { UiText.Res(R.string.error_server_unreachable, listOf(it)) } ?: UiText.Res(R.string.error_network),
                    "Server unreachable: ${e.message ?: "no connection"}",
                ),
            )
        } catch (e: Exception) {
            Result.failure(LocalizedIOException(UiText.Res(R.string.error_no_polder_server), "No Polder server at this address"))
        }
    }

    /**
     * Modulauswahl des Servers neu laden (App im Vordergrund). Offline oder Fehler: die letzte bekannte Auswahl
     * bleibt. @return true, wenn sich die Auswahl geändert hat
     */
    suspend fun refreshModules(): Boolean {
        if (!ServerAddress.isConfigured()) return false
        val before = modulesStore.current
        loadServerConfig()
        refreshPermissions()
        return modulesStore.current != before
    }

    /**
     * Rechte des Kontos neu laden (GET /me, Rollen und Rechte): die App blendet Bereiche aus, für die das Konto kein Recht
     * hat. Offline oder Fehler: die letzte bekannte Angabe bleibt.
     */
    suspend fun refreshPermissions() {
        if (!isSignedIn) return
        try {
            modulesStore.updatePermissions(apiClient.call { me() }.permissions)
        } catch (_: Exception) {
            // letzte bekannte Rechte behalten
        }
    }

    /** Anmeldung mit E-Mail und Passwort. */
    suspend fun signInWithPassword(email: String, password: String): SignInOutcome = finishLogin(email) {
        authPassword(
            PasswordAuthRequest(
                email = email.trim(),
                password = password,
                deviceName = DeviceInfo.deviceName(context),
                deviceModel = DeviceInfo.deviceModel(),
                appVersion = DeviceInfo.appVersion(),
                installationId = DeviceInfo.installationId(context),
            ),
        )
    }

    /** Konto anlegen (je nach Einstellung der Instanz sofort aktiv oder wartend). */
    suspend fun register(email: String, password: String, name: String?): SignInOutcome = finishLogin(email) {
        authRegister(
            RegisterRequest(
                email = email.trim(),
                password = password,
                displayName = name?.trim()?.takeIf { it.isNotEmpty() },
                deviceName = DeviceInfo.deviceName(context),
                deviceModel = DeviceInfo.deviceModel(),
                appVersion = DeviceInfo.appVersion(),
                installationId = DeviceInfo.installationId(context),
            ),
        )
    }

    init {
        // Jede Sitzungsänderung (Abmelden, 401, gesperrt, Anmeldung) → Fremd-Apps verlieren ihre Berechtigungen auf
        // Dokumente der Dateiauswahl, die Dateiauswahl lädt Wurzel und Listen neu (erste Ausgabe = Ausgangszustand)
        scope.launch {
            tokenStore.snapshot.map { it.hasToken }.distinctUntilChanged().drop(1).collect { signedIn ->
                if (signedIn) providerAccess.onSessionStarted() else providerAccess.onSessionEnded()
            }
        }
        scope.launch {
            sessionEvents.events.collect { event ->
                when (event) {
                    SessionEvent.Unauthorized -> {
                        scheduler.cancelAll()
                        tokenStore.clearSession(AccountStatus.NONE)
                    }
                    SessionEvent.AccountPending -> {
                        scheduler.cancelAll()
                        tokenStore.clearSession(AccountStatus.PENDING, tokenStore.lastEmail())
                    }
                    SessionEvent.AccountBlocked -> {
                        scheduler.cancelAll()
                        tokenStore.clearSession(AccountStatus.BLOCKED, tokenStore.lastEmail())
                    }
                }
            }
        }
    }

    /** Google-Login (UI) + Server-Anmeldung. [activityContext] = Activity. Auch für „Erneut prüfen“. */
    suspend fun signIn(activityContext: Context): SignInOutcome {
        val clientId = (_serverConfig.value ?: loadServerConfig().getOrNull())?.login?.google?.webClientId
            ?: return SignInOutcome.Error(UiText.Res(R.string.error_no_google_login))
        return when (val google = googleSignIn.signIn(activityContext, clientId)) {
            GoogleSignInResult.Cancelled -> SignInOutcome.Cancelled
            is GoogleSignInResult.Error -> SignInOutcome.Error(google.text)
            is GoogleSignInResult.Success -> signInWithIdToken(google.idToken, google.email)
        }
    }

    suspend fun signInWithIdToken(idToken: String, email: String?): SignInOutcome {
        val request = GoogleAuthRequest(
            idToken = idToken,
            deviceName = DeviceInfo.deviceName(context),
            deviceModel = DeviceInfo.deviceModel(),
            appVersion = DeviceInfo.appVersion(),
            installationId = DeviceInfo.installationId(context),
        )
        return finishLogin(email) { authGoogle(request) }
    }

    /** Gemeinsamer Abschluss aller Anmeldewege: Sitzung speichern bzw. Warte-/Sperr-Zustand. */
    private suspend fun finishLogin(email: String?, login: suspend com.lumamedien.polder.data.remote.PolderApi.() -> AuthResponse): SignInOutcome {
        return try {
            val response = apiClient.call { login() }
            val previousUser = kv.get(KvKeys.DB_USER_ID)
            val userId = response.user.id.toString()
            if (previousUser != null && previousUser != userId) cleaner.clearAll()
            kv.put(KvKeys.DB_USER_ID, userId)
            tokenStore.saveSession(response.token, response.user, response.expiresAt)
            modulesStore.updatePermissions(null) // Rechte des vorigen Kontos nicht übernehmen
            refreshPermissions()
            afterLogin()
            SignInOutcome.Success
        } catch (e: ApiException) {
            when (e.code) {
                ApiException.ACCOUNT_PENDING -> {
                    tokenStore.clearSession(AccountStatus.PENDING, email)
                    SignInOutcome.Pending
                }
                ApiException.ACCOUNT_BLOCKED -> {
                    tokenStore.clearSession(AccountStatus.BLOCKED, email)
                    SignInOutcome.Blocked
                }
                "invalid_credentials" -> SignInOutcome.Error(UiText.Res(R.string.error_invalid_credentials))
                "registration_closed" -> SignInOutcome.Error(UiText.Res(R.string.error_registration_closed))
                "email_taken" -> SignInOutcome.Error(UiText.Res(R.string.error_email_taken))
                "rate_limited" -> SignInOutcome.Error(UiText.Res(R.string.error_too_many_attempts))
                else -> SignInOutcome.Error(UiText.Plain(e.message))
            }
        } catch (e: IOException) {
            SignInOutcome.Error(e.message?.let { UiText.Plain(it) } ?: UiText.Res(R.string.error_network))
        }
    }

    private fun afterLogin() {
        scope.launch {
            scheduler.schedulePeriodic()
            scheduler.syncNow()
            // Anmeldung geschieht im Vordergrund → Erstsicherung als nutzerinitiierter Job (Android 14+, M6)
            scheduler.userBackupNow()
            fcm.registerCurrentToken()
        }
    }

    /** Benutzerdaten aktualisieren (GET /me). */
    suspend fun refreshUser(): UserDto? = try {
        apiClient.call { me() }.also { tokenStore.updateUser(it) }
    } catch (_: Exception) {
        null
    }

    /**
     * Abmelden: Server-Sitzung widerrufen (best effort), Token löschen, Hintergrundarbeit stoppen.
     * [keepLocalData] = true behält Metadaten und Vorschauen (schneller bei erneuter Anmeldung desselben Kontos).
     */
    suspend fun logout(keepLocalData: Boolean) {
        try {
            apiClient.callUnit { logout() }
        } catch (_: Exception) {
            // Offline oder Token schon ungültig – lokal trotzdem abmelden
        }
        scheduler.cancelAll()
        tokenStore.clearSession(AccountStatus.NONE)
        modulesStore.clearPermissions()
        cleaner.forgetBackupUnlock() // Freischaltung und Ordnerbaum der Backups gehören zur Sitzung
        if (!keepLocalData) cleaner.clearAll()
    }

    /** Warte-/Sperrbildschirm verlassen (zurück zum Login). */
    suspend fun resetAccountStatus() {
        tokenStore.clearSession(AccountStatus.NONE)
    }
}
