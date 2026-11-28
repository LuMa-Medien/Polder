package com.lumamedien.polder.data.restore

import android.content.Context
import android.content.pm.ServiceInfo
import androidx.core.app.NotificationCompat
import androidx.hilt.work.HiltWorker
import androidx.work.CoroutineWorker
import androidx.work.ForegroundInfo
import androidx.work.WorkerParameters
import com.lumamedien.polder.MainActivity
import com.lumamedien.polder.R
import com.lumamedien.polder.data.backup.FailurePolicy
import com.lumamedien.polder.data.db.PolderDatabase
import com.lumamedien.polder.data.push.NotificationChannels
import com.lumamedien.polder.data.remote.ApiException
import com.lumamedien.polder.data.remote.TokenProvider
import com.lumamedien.polder.data.work.WorkScheduler
import dagger.assisted.Assisted
import dagger.assisted.AssistedInject
import kotlinx.coroutines.CancellationException
import java.io.IOException

/** Arbeitet die Warteschlange „Auf Gerät speichern“ ab (Mehrfachauswahl / „alles“). */
@HiltWorker
class RestoreWorker @AssistedInject constructor(
    @Assisted appContext: Context,
    @Assisted params: WorkerParameters,
    private val restore: RestoreRepository,
    private val db: PolderDatabase,
    private val tokens: TokenProvider,
    private val scheduler: WorkScheduler,
) : CoroutineWorker(appContext, params) {

    override suspend fun doWork(): Result {
        if (tokens.currentToken() == null) return Result.success()
        val dao = db.restoreDao()
        var done = 0
        val total = dao.pendingCount()
        if (total > 3) promote(0, total)
        while (!isStopped) {
            val batch = dao.nextPending(10)
            if (batch.isEmpty()) break
            for (item in batch) {
                if (isStopped) return Result.retry()
                try {
                    when (val r = restore.restoreOne(item.mediaId)) {
                        is RestoreResult.Saved -> dao.setState(item.mediaId, RestoreRepository.STATE_DONE, null)
                        RestoreResult.AlreadyOnDevice -> dao.setState(item.mediaId, RestoreRepository.STATE_SKIPPED, null)
                        is RestoreResult.Failed -> dao.setState(item.mediaId, RestoreRepository.STATE_FAILED, r.message)
                    }
                } catch (e: CancellationException) {
                    throw e
                } catch (e: ApiException) {
                    if (e.httpStatus == 401 || e.httpStatus == 403) return Result.failure()
                    val after = FailurePolicy.retryAfterSeconds(e)
                    if (after != null) {
                        // Storage Box o. Ä. kurz weg: Retry-After des Servers einhalten
                        scheduler.restoreAfter(after)
                        return Result.success()
                    }
                    if (e.isTransient) return Result.retry()
                    dao.setState(item.mediaId, RestoreRepository.STATE_FAILED, e.message)
                } catch (e: IOException) {
                    return Result.retry()
                } catch (e: Exception) {
                    dao.setState(item.mediaId, RestoreRepository.STATE_FAILED, e.message ?: e.javaClass.simpleName)
                }
                done++
                if (total > 3) promote(done, maxOf(total, done))
            }
        }
        return Result.success()
    }

    override suspend fun getForegroundInfo(): ForegroundInfo = info(0, 0)

    private suspend fun promote(done: Int, total: Int) {
        try {
            setForeground(info(done, total))
        } catch (_: IllegalStateException) {
            // Hintergrundstart nicht erlaubt – ohne Vordergrund weiter
        } catch (_: SecurityException) {
            // ignorieren
        }
    }

    private fun info(done: Int, total: Int): ForegroundInfo {
        val ctx = applicationContext
        val notification = NotificationCompat.Builder(ctx, NotificationChannels.RESTORE)
            .setSmallIcon(R.drawable.ic_stat_polder)
            .setContentTitle(ctx.getString(R.string.restore_notification_title))
            .setContentText(ctx.getString(R.string.restore_notification_progress, done, total))
            .setOngoing(true)
            .setSilent(true)
            .setProgress(total, done, total == 0)
            // Wiederherstellung erscheint auf der Sicherungsseite
            .setContentIntent(MainActivity.backupStatusPendingIntent(ctx))
            .build()
        return ForegroundInfo(NotificationChannels.ID_RESTORE, notification, ServiceInfo.FOREGROUND_SERVICE_TYPE_DATA_SYNC)
    }
}
