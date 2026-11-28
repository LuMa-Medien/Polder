package com.lumamedien.polder.data.sync

import android.content.Context
import androidx.hilt.work.HiltWorker
import androidx.work.CoroutineWorker
import androidx.work.WorkerParameters
import com.lumamedien.polder.data.backup.FailurePolicy
import com.lumamedien.polder.data.db.PolderDatabase
import com.lumamedien.polder.data.remote.ApiException
import com.lumamedien.polder.data.remote.TokenProvider
import com.lumamedien.polder.data.work.WorkScheduler
import dagger.assisted.Assisted
import dagger.assisted.AssistedInject
import java.io.IOException

/** Synchronisiert Metadaten (App-Start, periodisch 1 h, nach Uploads). Stößt danach ggf. den Paket-Download an. */
@HiltWorker
class SyncWorker @AssistedInject constructor(
    @Assisted appContext: Context,
    @Assisted params: WorkerParameters,
    private val sync: SyncRepository,
    private val scheduler: WorkScheduler,
    private val tokens: TokenProvider,
    private val db: PolderDatabase,
) : CoroutineWorker(appContext, params) {

    override suspend fun doWork(): Result {
        if (tokens.currentToken() == null) return Result.success()
        return try {
            val result = sync.sync()
            if (result.initial || result.changedMedia > 0) scheduler.packsNow()
            followUpWhileVerifying()
            Result.success()
        } catch (e: ApiException) {
            val after = FailurePolicy.retryAfterSeconds(e)
            when {
                e.httpStatus == 401 || e.httpStatus == 403 -> Result.failure()
                after != null -> {
                    // Retry-After des Servers einhalten
                    scheduler.syncAfter(after)
                    Result.success()
                }
                else -> Result.retry()
            }
        } catch (e: IOException) {
            Result.retry()
        }
    }

    /**
     * Solange Uploads noch geprüft werden, erneut synchronisieren (sonst bliebe „Gesichert: X von Y“ bis zur
     * stündlichen Synchronisierung stehen). Ohne Fortschritt wird die Pause länger; nach [MAX_STALLED] Runden
     * übernimmt wieder nur die periodische Synchronisierung.
     */
    private suspend fun followUpWhileVerifying() {
        val open = db.cloudMediaDao().unverifiedCount()
        if (open == 0) return
        val previous = inputData.getInt(KEY_PREVIOUS, -1)
        val stalled = if (previous in 0..open) inputData.getInt(KEY_STALLED, 0) + 1 else 0
        if (stalled < MAX_STALLED) scheduler.syncFollowUp(open, stalled)
    }

    companion object {
        const val KEY_PREVIOUS = "previous_unverified"
        const val KEY_STALLED = "stalled_rounds"
        const val MAX_STALLED = 10
    }
}
