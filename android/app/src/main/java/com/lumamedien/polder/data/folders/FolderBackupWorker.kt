package com.lumamedien.polder.data.folders

import android.app.Notification
import android.content.Context
import android.content.pm.ServiceInfo
import android.os.Build
import androidx.core.app.NotificationCompat
import androidx.hilt.work.HiltWorker
import androidx.work.CoroutineWorker
import androidx.work.ForegroundInfo
import androidx.work.WorkInfo
import androidx.work.WorkerParameters
import com.lumamedien.polder.MainActivity
import com.lumamedien.polder.R
import com.lumamedien.polder.data.backup.BackupNotifications
import com.lumamedien.polder.data.backup.BackupOutcome
import com.lumamedien.polder.data.backup.BatteryOptimization
import com.lumamedien.polder.data.backup.ContinuationPolicy
import com.lumamedien.polder.data.backup.FollowUp
import com.lumamedien.polder.data.push.NotificationChannels
import com.lumamedien.polder.data.work.WorkScheduler
import com.lumamedien.polder.ui.common.formatBytes
import dagger.assisted.Assisted
import dagger.assisted.AssistedInject
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.NonCancellable
import kotlinx.coroutines.coroutineScope
import kotlinx.coroutines.delay
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext

/** Benachrichtigung der laufenden Ordnersicherung: „Ordnersicherung · noch N“, Datei und Fortschritt. */
object FolderBackupNotifications {
    fun build(ctx: Context, p: FolderBackupProgress): Notification {
        val title = if (p.remaining > 0) {
            ctx.getString(R.string.folder_backup_notification_title_remaining, p.remaining)
        } else {
            ctx.getString(R.string.folder_backup_notification_title)
        }
        val name = p.currentName
        val text = when {
            name != null && p.currentSize > 0 -> ctx.getString(
                R.string.backup_notification_file,
                name,
                formatBytes(p.currentBytes.coerceIn(0L, p.currentSize)),
                formatBytes(p.currentSize),
            )
            name != null -> name
            else -> ctx.getString(R.string.folder_backup_notification_running)
        }
        val max = 1_000
        val value = if (p.currentSize > 0) ((p.currentBytes.coerceIn(0L, p.currentSize) * max) / p.currentSize).toInt() else 0
        return NotificationCompat.Builder(ctx, NotificationChannels.BACKUP)
            .setSmallIcon(R.drawable.ic_stat_polder)
            .setContentTitle(title)
            .setContentText(text)
            .setOngoing(true)
            .setOnlyAlertOnce(true)
            .setSilent(true)
            .setProgress(max, value, p.currentSize <= 0)
            .setContentIntent(MainActivity.backupStatusPendingIntent(ctx))
            .build()
    }
}

/**
 * Ordnersicherung als CoroutineWorker (periodisch alle 6 h, nach dem Hinzufügen eines Ordners, „Jetzt sichern“).
 * Gleiche Netzwerkbedingung wie die Fotosicherung (siehe [WorkScheduler]). Bei größerem Rückstand Vordergrund-Dienst
 * (Typ dataSync), sofern Android das aus dem Hintergrund erlaubt; sonst läuft der Worker ohne weiter. Wird er vom
 * System gestoppt, plant er sich über [ContinuationPolicy] neu ein; der Server setzt offene Uploads per Hash fort.
 */
@HiltWorker
class FolderBackupWorker @AssistedInject constructor(
    @Assisted appContext: Context,
    @Assisted params: WorkerParameters,
    private val engine: FolderBackupEngine,
    private val scheduler: WorkScheduler,
    private val tracker: FolderBackupProgressTracker,
) : CoroutineWorker(appContext, params) {

    private var foreground = false

    override suspend fun doWork(): Result {
        val anyBacklog = BatteryOptimization.isIgnoring(applicationContext)
        val outcome = try {
            coroutineScope {
                // Im Vordergrund: Benachrichtigung mit dem Fortschritt der aktuellen Datei etwa einmal je Sekunde
                val ticker = launch {
                    while (isActive) {
                        delay(BackupNotifications.UPDATE_INTERVAL_MS)
                        if (foreground && tracker.state.value.running) promote()
                    }
                }
                try {
                    engine.run(
                        object : FolderBackupCallbacks {
                            override suspend fun onBacklog(pending: Int) {
                                promote()
                            }

                            override val foregroundForAnyBacklog: Boolean = anyBacklog
                        },
                        manual = inputData.getBoolean(KEY_MANUAL, false),
                    )
                } finally {
                    ticker.cancel()
                }
            }
        } catch (e: CancellationException) {
            // Vom System gestoppt (Zeitlimit, Akkuverwaltung, Bedingungen): Fortsetzung sicherstellen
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
        if (followUp != FollowUp.NONE) scheduler.folderBackupContinue(ContinuationPolicy.delaySeconds(followUp))
        return when (outcome) {
            BackupOutcome.DONE -> Result.success()
            BackupOutcome.RETRY -> {
                // Server nennt Retry-After (503/507/429) → genau dann erneut, statt WorkManager-Backoff
                val after = engine.lastRetryAfterSeconds
                if (after != null) {
                    scheduler.folderBackupAfter(after)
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
        val pending = runCatching { engine.readyCount() }.getOrDefault(0)
        val followUp = ContinuationPolicy.after(
            outcome = null,
            stopped = true,
            cancelledByApp = cancelledByApp,
            pendingRemaining = pending,
            readyRemaining = false,
            progressed = false,
        )
        if (followUp != FollowUp.NONE) runCatching { scheduler.folderBackupContinue(ContinuationPolicy.delaySeconds(followUp)) }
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
            NotificationChannels.ID_FOLDER_BACKUP,
            FolderBackupNotifications.build(applicationContext, tracker.state.value),
            ServiceInfo.FOREGROUND_SERVICE_TYPE_DATA_SYNC,
        )

    companion object {
        /** Eingabe: vom Nutzer angestoßen („Jetzt sichern“, Ordner hinzugefügt) → Wartezeiten aufheben. */
        const val KEY_MANUAL = "manual"
    }
}
