package com.lumamedien.polder.data.backup

import android.content.Context
import androidx.hilt.work.HiltWorker
import androidx.work.CoroutineWorker
import androidx.work.WorkerParameters
import com.lumamedien.polder.data.local.MediaStoreScanner
import com.lumamedien.polder.data.remote.TokenProvider
import com.lumamedien.polder.data.work.WorkScheduler
import dagger.assisted.Assisted
import dagger.assisted.AssistedInject
import kotlinx.coroutines.CancellationException

/**
 * Neue Fotos/Videos auch bei beendetem App-Prozess erkennen: WorkManager-Einmalarbeit mit Content-URI-Trigger
 * (MediaStore Bilder + Videos, siehe [WorkScheduler.scheduleMediaTrigger]). Das System startet sie nach einer
 * Änderung (kurz entprellt) – dann Scan und Sicherungs-Anstoß. Content-Trigger sind einmalig: der Worker plant
 * sich selbst neu ein. Solange der Prozess läuft, übernimmt zusätzlich der MediaStoreObserver.
 */
@HiltWorker
class MediaTriggerWorker @AssistedInject constructor(
    @Assisted appContext: Context,
    @Assisted params: WorkerParameters,
    private val scanner: MediaStoreScanner,
    private val scheduler: WorkScheduler,
    private val tokens: TokenProvider,
) : CoroutineWorker(appContext, params) {

    override suspend fun doWork(): Result {
        if (tokens.currentToken() == null) return Result.success()
        try {
            scanner.scan(full = false)
        } catch (e: CancellationException) {
            throw e
        } catch (_: Exception) {
            // Scan-Fehler (z. B. Berechtigung entzogen): die Sicherung scannt selbst noch einmal
        }
        scheduler.backupNow()
        // Nächste Änderung abwarten (hinter diesen Lauf gehängt)
        scheduler.scheduleMediaTrigger(afterCurrent = true)
        return Result.success()
    }
}
