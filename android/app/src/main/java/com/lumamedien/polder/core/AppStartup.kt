package com.lumamedien.polder.core

import androidx.lifecycle.DefaultLifecycleObserver
import androidx.lifecycle.LifecycleOwner
import androidx.lifecycle.ProcessLifecycleOwner
import com.lumamedien.polder.data.auth.AuthRepository
import com.lumamedien.polder.data.local.MediaStoreObserver
import com.lumamedien.polder.data.local.MediaStoreScanner
import com.lumamedien.polder.data.push.FcmManager
import com.lumamedien.polder.data.remote.TokenProvider
import com.lumamedien.polder.data.work.WorkScheduler
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.launch
import javax.inject.Inject
import javax.inject.Singleton

/**
 * Start-Logik: MediaStore-Beobachtung, periodische Arbeiten, und bei jedem Wechsel in den Vordergrund
 * Sync + Scan + Sicherungs-Anstoß.
 */
@Singleton
class AppStartup @Inject constructor(
    private val tokens: TokenProvider,
    /** Früh erzeugen: abonniert die Sitzungsereignisse (401/403) auch bei Start durch WorkManager. */
    private val auth: AuthRepository,
    private val scheduler: WorkScheduler,
    private val observer: MediaStoreObserver,
    private val scanner: MediaStoreScanner,
    private val fcm: FcmManager,
    @ApplicationScope private val scope: CoroutineScope,
) {
    /** Aus Application.onCreate (Main-Thread). */
    fun onAppCreate() {
        observer.start()
        ProcessLifecycleOwner.get().lifecycle.addObserver(object : DefaultLifecycleObserver {
            override fun onStart(owner: LifecycleOwner) {
                onForeground()
            }
        })
        scope.launch {
            if (tokens.currentToken() != null) {
                scheduler.schedulePeriodic()
                fcm.registerCurrentToken()
            }
        }
    }

    private fun onForeground() {
        scope.launch {
            if (tokens.currentToken() == null) return@launch
            // Module des Servers (Verwaltung → Module): Änderung bei Fotos/Drive wirkt auf die Hintergrundarbeiten
            try {
                if (auth.refreshModules()) scheduler.schedulePeriodic()
            } catch (_: Exception) {
                // offline: letzte bekannte Auswahl gilt
            }
            scheduler.syncNow()
            try {
                scanner.scan(full = scanner.isFullScanDue(FOREGROUND_FULL_SCAN_AGE))
            } catch (_: Exception) {
                // Scan-Fehler (z. B. Berechtigung entzogen) sind hier unkritisch
            }
            scheduler.backupNow()
        }
    }

    private companion object {
        const val FOREGROUND_FULL_SCAN_AGE = 6L * 60 * 60 * 1000
    }
}
