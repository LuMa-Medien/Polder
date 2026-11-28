package com.lumamedien.polder.data.backup

import android.content.Context
import android.content.pm.ServiceInfo
import androidx.hilt.work.HiltWorker
import androidx.work.CoroutineWorker
import androidx.work.ForegroundInfo
import androidx.work.WorkInfo
import androidx.work.WorkerParameters
import android.os.Build
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.NonCancellable
import kotlinx.coroutines.coroutineScope
import kotlinx.coroutines.delay
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import com.lumamedien.polder.data.permission.MediaManageAccess
import com.lumamedien.polder.data.push.NotificationChannels
import com.lumamedien.polder.data.work.WorkScheduler
import dagger.assisted.Assisted
import dagger.assisted.AssistedInject

/**
 * Sicherung als CoroutineWorker (periodisch, Anstöße aus dem Hintergrund, „beim Laden“).
 * Bei großem Rückstand Vordergrund-Dienst (Typ dataSync) – aus dem Hintergrund verbietet Android 12+ das; dann
 * läuft der Worker ohne Vordergrund weiter. Unter Android 15 ist dataSync auf 6 h/Tag begrenzt (WorkManager
 * stoppt den Worker; der Server setzt per Hash fort). Vom Nutzer gestartete Läufe nutzen ab Android 14
 * stattdessen [BackupJobService] (User-Initiated Data Transfer).
 */
@HiltWorker
class BackupWorker @AssistedInject constructor(
    @Assisted appContext: Context,
    @Assisted params: WorkerParameters,
    private val engine: BackupEngine,
    private val scheduler: WorkScheduler,
    private val tracker: BackupProgressTracker,
    private val manageMedia: MediaManageAccess,
) : CoroutineWorker(appContext, params) {

    private var foreground = false

    override suspend fun doWork(): Result {
        // „Medien verwalten“ fehlt (nachträglich entzogen): pausieren, Hinweis (höchstens 1× pro Tag), später erneut
        if (!manageMedia.ensureOrRemind()) return Result.retry()
        // Von der Akku-Optimierung ausgenommen → Vordergrund schon ab der ersten Datei (sonst endet der Lauf nach Minuten)
        val anyBacklog = BatteryOptimization.isIgnoring(applicationContext)
        val outcome = try {
            coroutineScope {
                // Im Vordergrund: Benachrichtigung mit dem Fortschritt der aktuellen Datei, etwa einmal je Sekunde
                val ticker = launch {
                    while (isActive) {
                        delay(BackupNotifications.UPDATE_INTERVAL_MS)
                        if (foreground && tracker.state.value.running) promote()
                    }
                }
                try {
                    engine.run(object : BackupCallbacks {
                        override suspend fun onLargeBacklog(pending: Int) {
                            promote()
                        }

                        override suspend fun onProgress(done: Int, total: Int, currentName: String?) = Unit

                        override val foregroundForAnyBacklog: Boolean = anyBacklog
                    }, manual = inputData.getBoolean(KEY_MANUAL, false))
                } finally {
                    ticker.cancel()
                }
            }
        } catch (e: CancellationException) {
            // Vom System gestoppt (Zeitlimit, Akkuverwaltung, Bedingungen): Fortsetzung sicherstellen, auch wenn
            // WorkManager die Arbeit nicht selbst neu einplant. Vom App-Code abgebrochen (Abmelden/aus) → nicht.
            withContext(NonCancellable) { continueAfterStop() }
            throw e
        }
        if (isStopped) {
            continueAfterStop()
            return Result.success()
        }
        val followUp = ContinuationPolicy.after(
            outcome = outcome,
            stopped = false,
            cancelledByApp = false,
            pendingRemaining = 0,
            readyRemaining = engine.lastRunReadyRemaining,
            progressed = engine.lastRunProgressed,
        )
        if (followUp != FollowUp.NONE) scheduler.backupContinue(ContinuationPolicy.delaySeconds(followUp))
        return when (outcome) {
            BackupOutcome.DONE -> {
                // Neue Medien in der Cloud → Metadaten aktualisieren
                scheduler.syncNow()
                // Videos zurückgestellt (nicht am Laden) → Lauf einplanen, sobald das Gerät lädt (H5)
                if (engine.lastRunDeferredVideos) scheduler.backupWhenCharging()
                Result.success()
            }
            BackupOutcome.RETRY -> {
                // Server nennt Retry-After (503/507/429) → genau dann erneut, statt WorkManager-Backoff
                val after = engine.lastRetryAfterSeconds
                if (after != null) {
                    scheduler.backupAfter(after)
                    Result.success()
                } else {
                    Result.retry()
                }
            }
            BackupOutcome.STOP -> Result.failure()
        }
    }

    private suspend fun continueAfterStop() {
        val cancelledByApp = Build.VERSION.SDK_INT >= Build.VERSION_CODES.S && stopReason == WorkInfo.STOP_REASON_CANCELLED_BY_APP
        val pending = runCatching { engine.pendingCount() }.getOrDefault(0)
        val followUp = ContinuationPolicy.after(
            outcome = null,
            stopped = true,
            cancelledByApp = cancelledByApp,
            pendingRemaining = pending,
            readyRemaining = false,
            progressed = false,
        )
        if (followUp != FollowUp.NONE) runCatching { scheduler.backupContinue(ContinuationPolicy.delaySeconds(followUp)) }
    }

    override suspend fun getForegroundInfo(): ForegroundInfo = foregroundInfo()

    private suspend fun promote() {
        try {
            setForeground(foregroundInfo())
            foreground = true
        } catch (_: IllegalStateException) {
            // Start im Hintergrund nicht erlaubt (Android 12+) bzw. dataSync-Kontingent erschöpft – ohne Vordergrund weiter
        } catch (_: SecurityException) {
            // Fehlende Berechtigung – ohne Vordergrund weiter
        }
    }

    private fun foregroundInfo(): ForegroundInfo =
        ForegroundInfo(
            NotificationChannels.ID_BACKUP,
            BackupNotifications.build(applicationContext, tracker.state.value),
            ServiceInfo.FOREGROUND_SERVICE_TYPE_DATA_SYNC,
        )

    companion object {
        /** Eingabe: vom Nutzer angestoßen („Jetzt sichern“ ohne UIDT-Job) → [BackupEngine.run] mit manual. */
        const val KEY_MANUAL = "manual"
    }
}
