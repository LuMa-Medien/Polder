package com.lumamedien.polder.data.backup

import android.app.Notification
import android.app.job.JobInfo
import android.app.job.JobParameters
import android.app.job.JobScheduler
import android.app.job.JobService
import android.content.ComponentName
import android.content.Context
import android.os.Build
import android.util.Log
import androidx.core.app.NotificationCompat
import com.lumamedien.polder.MainActivity
import com.lumamedien.polder.R
import com.lumamedien.polder.data.permission.MediaManageAccess
import com.lumamedien.polder.data.push.NotificationChannels
import com.lumamedien.polder.data.work.WorkScheduler
import com.lumamedien.polder.ui.common.formatBytes
import dagger.hilt.android.AndroidEntryPoint
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.delay
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch
import javax.inject.Inject

/**
 * Benachrichtigung der laufenden Sicherung (Worker und Job): Titel „Sicherung · noch N“, Text
 * „Dateiname · 3,2 von 8,4 MB“, Fortschrittsbalken der aktuellen Datei.
 */
object BackupNotifications {
    /** Aktualisierungsabstand der Benachrichtigung während eines Laufs. */
    const val UPDATE_INTERVAL_MS = 1_000L

    fun build(ctx: Context, p: BackupProgress): Notification {
        val title = if (p.remaining > 0) {
            ctx.getString(R.string.backup_notification_title_remaining, p.remaining)
        } else {
            ctx.getString(R.string.backup_notification_title)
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
            else -> ctx.getString(R.string.backup_notification_running)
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
 * Vom Nutzer gestartete Sicherung als „User-Initiated Data Transfer“-Job (Android 14+, KONZEPT 8.3.6, M6).
 * Unterliegt nicht der 6-h-Grenze für dataSync-Vordergrunddienste (Android 15); stoppt das System den Job
 * (Netz weg, Kontingent), plant es ihn selbst neu ([onStopJob] = true). Fortsetzung: der Server setzt offene
 * Uploads per Hash fort, bereits gehashte Dateien werden nicht neu gelesen.
 * Periodische und Hintergrund-Anstöße laufen weiter über WorkManager ([BackupWorker]); beide teilen sich die
 * [BackupEngine], die nie zwei Läufe gleichzeitig zulässt (der Job wartet ggf. auf einen laufenden Worker).
 */
@AndroidEntryPoint
class BackupJobService : JobService() {

    @Inject lateinit var engine: BackupEngine

    @Inject lateinit var scheduler: WorkScheduler

    @Inject lateinit var tracker: BackupProgressTracker

    @Inject lateinit var manageMedia: MediaManageAccess

    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.Default)
    private var running: Job? = null

    override fun onStartJob(params: JobParameters): Boolean {
        // UIDT: Benachrichtigung muss sofort gesetzt werden
        notify(params)
        running = scope.launch {
            // „Medien verwalten“ fehlt (nachträglich entzogen): nichts tun, der Worker versucht es später erneut
            if (!manageMedia.ensureOrRemind()) {
                jobFinished(params, false)
                return@launch
            }
            // Benachrichtigung mit dem Fortschritt der aktuellen Datei, etwa einmal je Sekunde
            val ticker = launch {
                while (isActive) {
                    delay(BackupNotifications.UPDATE_INTERVAL_MS)
                    if (tracker.state.value.running) notify(params)
                }
            }
            val outcome = try {
                engine.run(
                    object : BackupCallbacks {
                        override suspend fun onLargeBacklog(pending: Int) = notify(params)
                        override suspend fun onProgress(done: Int, total: Int, currentName: String?) = Unit
                    },
                    waitForRunning = true,
                    // Dieser Job wird nur von „Jetzt sichern“ gestartet
                    manual = true,
                )
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                Log.w(TAG, "Sicherung abgebrochen: ${e.javaClass.simpleName}")
                BackupOutcome.RETRY
            } finally {
                ticker.cancel()
            }
            when (outcome) {
                BackupOutcome.DONE -> {
                    scheduler.syncNow()
                    if (engine.lastRunDeferredVideos) scheduler.backupWhenCharging()
                    jobFinished(params, false)
                }
                BackupOutcome.RETRY -> {
                    val after = engine.lastRetryAfterSeconds
                    if (after != null) {
                        // Retry-After des Servers einhalten (verzögerter WorkManager-Lauf)
                        scheduler.backupAfter(after)
                        jobFinished(params, false)
                    } else {
                        jobFinished(params, true)
                    }
                }
                BackupOutcome.STOP -> jobFinished(params, false)
            }
        }
        return true
    }

    override fun onStopJob(params: JobParameters): Boolean {
        running?.cancel()
        return true // neu planen, wenn die Bedingungen wieder erfüllt sind
    }

    override fun onDestroy() {
        scope.cancel()
        super.onDestroy()
    }

    private fun notify(params: JobParameters) {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.UPSIDE_DOWN_CAKE) return
        try {
            setNotification(
                params,
                NotificationChannels.ID_BACKUP_JOB,
                BackupNotifications.build(this, tracker.state.value),
                JOB_END_NOTIFICATION_POLICY_REMOVE,
            )
        } catch (e: RuntimeException) {
            Log.w(TAG, "Benachrichtigung nicht gesetzt: ${e.javaClass.simpleName}")
        }
    }

    companion object {
        private const val TAG = "BackupJobService"
        const val JOB_ID = 4711

        /** Plant den Job (nur aus dem Vordergrund möglich). false = nicht möglich → WorkManager verwenden. */
        fun schedule(context: Context, wifiOnly: Boolean): Boolean {
            if (Build.VERSION.SDK_INT < Build.VERSION_CODES.UPSIDE_DOWN_CAKE) return false
            val js = context.getSystemService(JobScheduler::class.java) ?: return false
            return try {
                val job = JobInfo.Builder(JOB_ID, ComponentName(context, BackupJobService::class.java))
                    .setUserInitiated(true)
                    .setRequiredNetworkType(if (wifiOnly) JobInfo.NETWORK_TYPE_UNMETERED else JobInfo.NETWORK_TYPE_ANY)
                    .setEstimatedNetworkBytes(JobInfo.NETWORK_BYTES_UNKNOWN.toLong(), JobInfo.NETWORK_BYTES_UNKNOWN.toLong())
                    .build()
                js.schedule(job) == JobScheduler.RESULT_SUCCESS
            } catch (e: RuntimeException) {
                // z. B. App nicht sichtbar, Berechtigung fehlt
                Log.w(TAG, "UIDT nicht planbar: ${e.javaClass.simpleName}")
                false
            }
        }

        fun cancel(context: Context) {
            if (Build.VERSION.SDK_INT < Build.VERSION_CODES.UPSIDE_DOWN_CAKE) return
            context.getSystemService(JobScheduler::class.java)?.cancel(JOB_ID)
        }
    }
}
