package com.lumamedien.polder.data.push

import android.content.Context
import android.util.Log
import com.google.firebase.FirebaseApp
import com.google.firebase.FirebaseOptions
import com.google.firebase.messaging.FirebaseMessaging
import com.lumamedien.polder.data.remote.dto.FcmConfigDto
import com.lumamedien.polder.core.ApplicationScope
import com.lumamedien.polder.data.remote.ApiClient
import com.lumamedien.polder.data.remote.TokenProvider
import com.lumamedien.polder.data.remote.dto.FcmTokenRequest
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.launch
import kotlinx.coroutines.suspendCancellableCoroutine
import javax.inject.Inject
import javax.inject.Singleton
import kotlin.coroutines.resume

/**
 * Firebase Cloud Messaging – nur aktiv, wenn der Server öffentliche Firebase-Werte liefert (GET /auth/config,
 * manuelle Initialisierung ohne google-services.json). Sonst bleibt FCM aus, ohne Absturz.
 */
@Singleton
class FcmManager @Inject constructor(
    @ApplicationContext private val context: Context,
    private val apiClient: ApiClient,
    private val tokens: TokenProvider,
    @ApplicationScope private val scope: CoroutineScope,
) {
    val isEnabled: Boolean
        get() = try {
            FirebaseApp.getApps(context).isNotEmpty()
        } catch (_: Exception) {
            false
        }

    /** Nach Login/App-Start: aktuelles FCM-Token an den Server melden. */
    suspend fun registerCurrentToken() {
        if (!isEnabled || tokens.currentToken() == null) return
        val token = fetchToken() ?: return
        upload(token)
    }

    /** Aus dem Messaging-Service (neues Token). */
    fun onNewToken(token: String) {
        scope.launch {
            if (tokens.currentToken() != null) upload(token)
        }
    }

    private suspend fun upload(token: String) {
        try {
            apiClient.callUnit { putFcmToken(FcmTokenRequest(token)) }
        } catch (e: Exception) {
            Log.w(TAG, "FCM-Token konnte nicht gesendet werden: ${e.message}")
        }
    }

    private suspend fun fetchToken(): String? = suspendCancellableCoroutine { cont ->
        try {
            FirebaseMessaging.getInstance().token.addOnCompleteListener { task ->
                if (cont.isActive) cont.resume(if (task.isSuccessful) task.result else null)
            }
        } catch (e: Exception) {
            if (cont.isActive) cont.resume(null)
        }
    }

    companion object {
        private const val TAG = "FcmManager"

        private const val PREFS = "polder_push"

        /**
         * Öffentliche Firebase-Werte des Servers (GET /auth/config → push.fcm) speichern; null löscht sie. Jede
         * Installation nutzt ihr eigenes Firebase-Projekt – in der App ist keines eingebaut.
         */
        fun saveOptions(context: Context, fcm: FcmConfigDto?) {
            val e = context.getSharedPreferences(PREFS, Context.MODE_PRIVATE).edit()
            if (fcm == null) e.clear() else e.putString("projectId", fcm.projectId).putString("applicationId", fcm.applicationId)
                .putString("apiKey", fcm.apiKey).putString("senderId", fcm.senderId)
            e.apply()
        }

        /** In Application.onCreate und nach dem Laden der Server-Werte aufrufen. true = FCM verfügbar. */
        fun initialize(context: Context): Boolean {
            val p = context.getSharedPreferences(PREFS, Context.MODE_PRIVATE)
            val appId = p.getString("applicationId", null)
            val apiKey = p.getString("apiKey", null)
            val projectId = p.getString("projectId", null)
            val senderId = p.getString("senderId", null)
            if (appId.isNullOrBlank() || apiKey.isNullOrBlank() || projectId.isNullOrBlank() || senderId.isNullOrBlank()) return false
            return try {
                if (FirebaseApp.getApps(context).isEmpty()) {
                    val options = FirebaseOptions.Builder()
                        .setApplicationId(appId)
                        .setApiKey(apiKey)
                        .setProjectId(projectId)
                        .setGcmSenderId(senderId)
                        .build()
                    FirebaseApp.initializeApp(context, options)
                }
                true
            } catch (e: Exception) {
                Log.w(TAG, "Firebase-Initialisierung fehlgeschlagen: ${e.message}")
                false
            }
        }
    }
}
