package com.lumamedien.polder.data.auth

import com.lumamedien.polder.R
import com.lumamedien.polder.ui.common.UiText
import android.content.Context
import androidx.credentials.CredentialManager
import androidx.credentials.CustomCredential
import androidx.credentials.GetCredentialRequest
import androidx.credentials.exceptions.GetCredentialCancellationException
import androidx.credentials.exceptions.GetCredentialException
import androidx.credentials.exceptions.NoCredentialException
import com.google.android.libraries.identity.googleid.GetGoogleIdOption
import com.google.android.libraries.identity.googleid.GetSignInWithGoogleOption
import com.google.android.libraries.identity.googleid.GoogleIdTokenCredential
import com.google.android.libraries.identity.googleid.GoogleIdTokenParsingException
import javax.inject.Inject
import javax.inject.Singleton

/** Ergebnis der Google-Anmeldung auf dem Gerät. */
sealed interface GoogleSignInResult {
    data class Success(val idToken: String, val email: String) : GoogleSignInResult
    data object Cancelled : GoogleSignInResult
    data class Error(val text: UiText) : GoogleSignInResult
}

/**
 * Google-Login über Credential Manager.
 * Erst GetGoogleIdOption (serverClientId = Web-Client-ID), bei fehlenden Konten
 * GetSignInWithGoogleOption („Sign in with Google“-Dialog) als Fallback.
 */
@Singleton
class GoogleSignIn @Inject constructor() {

    /** [activityContext] muss ein Activity-Kontext sein (Credential Manager zeigt UI). */
    /** [clientId] = Web-Client-ID des Servers (GET /auth/config), nie fest in der App. */
    suspend fun signIn(activityContext: Context, clientId: String): GoogleSignInResult {
        if (clientId.isBlank()) return GoogleSignInResult.Error(UiText.Res(R.string.error_google_not_configured))
        val manager = CredentialManager.create(activityContext)
        val idOption = GetGoogleIdOption.Builder()
            .setServerClientId(clientId)
            .setFilterByAuthorizedAccounts(false)
            .setAutoSelectEnabled(false)
            .build()
        return try {
            val response = manager.getCredential(
                context = activityContext,
                request = GetCredentialRequest.Builder().addCredentialOption(idOption).build(),
            )
            parse(response.credential)
        } catch (_: NoCredentialException) {
            signInWithButtonFlow(manager, activityContext, clientId)
        } catch (e: GetCredentialCancellationException) {
            cancelled(e)
        } catch (e: GetCredentialException) {
            // Manche Geräte melden fehlende Konten anders → Fallback versuchen
            signInWithButtonFlow(manager, activityContext, clientId, e)
        }
    }

    private suspend fun signInWithButtonFlow(
        manager: CredentialManager,
        activityContext: Context,
        clientId: String,
        previous: Exception? = null,
    ): GoogleSignInResult = try {
        val option = GetSignInWithGoogleOption.Builder(clientId).build()
        val response = manager.getCredential(
            context = activityContext,
            request = GetCredentialRequest.Builder().addCredentialOption(option).build(),
        )
        parse(response.credential)
    } catch (e: GetCredentialCancellationException) {
        cancelled(e)
    } catch (e: GetCredentialException) {
        (e.message ?: previous?.message)?.let { GoogleSignInResult.Error(UiText.Plain(it)) }
            ?: GoogleSignInResult.Error(UiText.Res(R.string.error_signin_failed))
    }

    /**
     * Google meldet eine falsche Einrichtung (SHA-1/Paketname des Android-Clients, Testnutzer) oft als
     * „Abbruch“ – z. B. „[16] Account reauth failed“ direkt nach der Kontoauswahl. Nur ein echter
     * Abbruch durch den Nutzer bleibt still, sonst wird der Grund angezeigt.
     */
    private fun cancelled(e: GetCredentialCancellationException): GoogleSignInResult {
        val msg = e.message.orEmpty()
        return if (msg.isBlank() || msg.contains("cancelled by the user", ignoreCase = true)) {
            GoogleSignInResult.Cancelled
        } else {
            GoogleSignInResult.Error(UiText.Res(R.string.error_google_failed, listOf(msg)))
        }
    }

    private fun parse(credential: androidx.credentials.Credential): GoogleSignInResult {
        if (credential is CustomCredential && credential.type == GoogleIdTokenCredential.TYPE_GOOGLE_ID_TOKEN_CREDENTIAL) {
            return try {
                val google = GoogleIdTokenCredential.createFrom(credential.data)
                GoogleSignInResult.Success(google.idToken, google.id)
            } catch (e: GoogleIdTokenParsingException) {
                GoogleSignInResult.Error(e.message?.let { UiText.Plain(it) } ?: UiText.Res(R.string.error_invalid_google_response))
            }
        }
        return GoogleSignInResult.Error(UiText.Res(R.string.error_unexpected_signin))
    }
}
