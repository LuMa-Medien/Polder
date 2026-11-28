package com.lumamedien.polder.data.work

import android.content.Context
import android.os.Build
import android.provider.MediaStore
import androidx.work.BackoffPolicy
import androidx.work.Constraints
import androidx.work.ExistingPeriodicWorkPolicy
import androidx.work.ExistingWorkPolicy
import androidx.work.NetworkType
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.PeriodicWorkRequestBuilder
import androidx.work.WorkInfo
import androidx.work.WorkManager
import androidx.work.workDataOf
import com.lumamedien.polder.data.auth.ServerModulesStore
import com.lumamedien.polder.data.backup.BackupJobService
import com.lumamedien.polder.data.backup.FailurePolicy
import com.lumamedien.polder.data.backup.BackupWorker
import com.lumamedien.polder.data.backup.MediaTriggerWorker
import com.lumamedien.polder.data.db.PolderDatabase
import com.lumamedien.polder.data.folders.FolderBackupWorker
import com.lumamedien.polder.data.freeup.FreeUpWorker
import com.lumamedien.polder.data.preview.PackDownloadWorker
import com.lumamedien.polder.data.restore.RestoreWorker
import com.lumamedien.polder.data.settings.AppSettings
import com.lumamedien.polder.data.settings.SettingsRepository
import com.lumamedien.polder.data.sync.SyncWorker
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.map
import java.util.concurrent.TimeUnit
import javax.inject.Inject
import javax.inject.Singleton

/**
 * Zentrale Planung aller Hintergrundarbeiten (WorkManager, eindeutige Namen).
 */
@Singleton
class WorkScheduler @Inject constructor(
    @ApplicationContext private val context: Context,
    private val settings: SettingsRepository,
    private val db: PolderDatabase,
    /** Aktive Module des Servers: Foto-Arbeiten nur mit „photos“, Ordnersicherung nur mit „drive“, Wiederherstellung nur mit „backup“. */
    private val modules: ServerModulesStore,
) {
    private val wm: WorkManager get() = WorkManager.getInstance(context)

    private fun backupConstraints(s: AppSettings): Constraints = Constraints.Builder()
        .setRequiredNetworkType(if (s.wifiOnly) NetworkType.UNMETERED else NetworkType.CONNECTED)
        .build()

    private val connected: Constraints
        get() = Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build()

    /** Periodische Arbeiten (beim App-Start und nach Änderung der Einstellungen). */
    suspend fun schedulePeriodic() {
        val s = settings.current()
        val m = modules.current
        if (s.backupEnabled && m.photos) {
            val backup = PeriodicWorkRequestBuilder<BackupWorker>(6, TimeUnit.HOURS)
                .setConstraints(backupConstraints(s))
                .setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 5, TimeUnit.MINUTES)
                .build()
            wm.enqueueUniquePeriodicWork(BACKUP_PERIODIC, ExistingPeriodicWorkPolicy.UPDATE, backup)
            // Neue Medien auch bei beendetem Prozess erkennen (Content-URI-Trigger)
            scheduleMediaTrigger(afterCurrent = false)
        } else {
            wm.cancelUniqueWork(BACKUP_PERIODIC)
            wm.cancelUniqueWork(BACKUP_NOW)
            wm.cancelUniqueWork(BACKUP_CHARGING)
            wm.cancelUniqueWork(BACKUP_CONTINUE)
            wm.cancelUniqueWork(MEDIA_TRIGGER)
            BackupJobService.cancel(context)
        }
        scheduleFolderBackup()
        if (m.photos) {
            scheduleFreeUp(s)
            val sync = PeriodicWorkRequestBuilder<SyncWorker>(1, TimeUnit.HOURS)
                .setConstraints(connected)
                .build()
            wm.enqueueUniquePeriodicWork(SYNC_PERIODIC, ExistingPeriodicWorkPolicy.UPDATE, sync)
        } else {
            // Modul „Fotos“ abgeschaltet: keine Abfragen der Medienliste und keine „Speicher freigeben“-Läufe
            wm.cancelUniqueWork(FREE_UP)
            wm.cancelUniqueWork(SYNC_PERIODIC)
        }
    }

    /** Sicherung sofort anstoßen (Bedingungen aus den Einstellungen) – für Anstöße aus dem Hintergrund. */
    suspend fun backupNow(replace: Boolean = false, manual: Boolean = false) {
        val s = settings.current()
        if (!s.backupEnabled || !modules.current.photos) return
        val request = OneTimeWorkRequestBuilder<BackupWorker>()
            .setConstraints(backupConstraints(s))
            .setInputData(workDataOf(BackupWorker.KEY_MANUAL to manual))
            .setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 1, TimeUnit.MINUTES)
            .build()
        wm.enqueueUniqueWork(BACKUP_NOW, if (replace) ExistingWorkPolicy.REPLACE else ExistingWorkPolicy.KEEP, request)
    }

    /**
     * Vom Nutzer gestartete Sicherung („Jetzt sichern“, nach Anmeldung/Berechtigung) – NUR aus dem Vordergrund aufrufen.
     * Android 14+: „User-Initiated Data Transfer“-Job ([BackupJobService]; ohne 6-h-dataSync-Grenze, vom System
     * fortgesetzt), sonst bzw. falls nicht möglich WorkManager (Vordergrund-Dienst ab großem Rückstand).
     */
    suspend fun userBackupNow() {
        val s = settings.current()
        if (!s.backupEnabled || !modules.current.photos) return
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.UPSIDE_DOWN_CAKE && BackupJobService.schedule(context, s.wifiOnly)) return
        backupNow(replace = true, manual = true)
    }

    /**
     * Videos wurden zurückgestellt („Videos nur beim Laden“) → eigener Lauf, sobald das Gerät lädt (H5).
     * Dieselbe [BackupWorker]-Klasse; die Engine nimmt Videos mit, weil dann geladen wird.
     */
    suspend fun backupWhenCharging() {
        val s = settings.current()
        if (!s.backupEnabled || !modules.current.photos) return
        val constraints = Constraints.Builder()
            .setRequiredNetworkType(if (s.wifiOnly) NetworkType.UNMETERED else NetworkType.CONNECTED)
            .setRequiresCharging(true)
            .build()
        val request = OneTimeWorkRequestBuilder<BackupWorker>()
            .setConstraints(constraints)
            .setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 5, TimeUnit.MINUTES)
            .build()
        wm.enqueueUniqueWork(BACKUP_CHARGING, ExistingWorkPolicy.KEEP, request)
    }

    // ---- Ordnersicherung (eigener Worker, gleiche Netzwerkbedingung wie die Fotosicherung) ----

    /** Periodische Ordnersicherung (alle 6 h), solange Ordner gewählt sind; ohne Ordner wird sie abgebrochen. */
    suspend fun scheduleFolderBackup() {
        if (!modules.current.drive || db.folderBackupDao().folderCount() == 0) {
            wm.cancelUniqueWork(FOLDER_BACKUP_PERIODIC)
            return
        }
        val s = settings.current()
        val request = PeriodicWorkRequestBuilder<FolderBackupWorker>(6, TimeUnit.HOURS)
            .setConstraints(backupConstraints(s))
            .setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 5, TimeUnit.MINUTES)
            .build()
        wm.enqueueUniquePeriodicWork(FOLDER_BACKUP_PERIODIC, ExistingPeriodicWorkPolicy.UPDATE, request)
    }

    /** Ordnersicherung jetzt ([manual] = vom Nutzer: Wartezeiten nach Fehlern aufheben). */
    suspend fun folderBackupNow(manual: Boolean = false) {
        if (!modules.current.drive) return
        val s = settings.current()
        val request = OneTimeWorkRequestBuilder<FolderBackupWorker>()
            .setConstraints(backupConstraints(s))
            .setInputData(workDataOf(FolderBackupWorker.KEY_MANUAL to manual))
            .setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 1, TimeUnit.MINUTES)
            .build()
        wm.enqueueUniqueWork(FOLDER_BACKUP_NOW, if (manual) ExistingWorkPolicy.REPLACE else ExistingWorkPolicy.KEEP, request)
    }

    /** Folgelauf der Ordnersicherung nach einem gestoppten oder vorzeitig beendeten Lauf. */
    suspend fun folderBackupContinue(delaySeconds: Long) {
        if (!modules.current.drive) return
        val s = settings.current()
        val request = OneTimeWorkRequestBuilder<FolderBackupWorker>()
            .setConstraints(backupConstraints(s))
            .setInitialDelay(delaySeconds.coerceAtLeast(0L), TimeUnit.SECONDS)
            .setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 1, TimeUnit.MINUTES)
            .build()
        wm.enqueueUniqueWork(FOLDER_BACKUP_CONTINUE, ExistingWorkPolicy.APPEND_OR_REPLACE, request)
    }

    /** Ordnersicherung nach [seconds] (Retry-After, begrenzt 30 s … 6 h) erneut. */
    suspend fun folderBackupAfter(seconds: Long) {
        if (!modules.current.drive) return
        val s = settings.current()
        val request = OneTimeWorkRequestBuilder<FolderBackupWorker>()
            .setConstraints(backupConstraints(s))
            .setInitialDelay(FailurePolicy.clampDelaySeconds(seconds), TimeUnit.SECONDS)
            .setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 5, TimeUnit.MINUTES)
            .build()
        wm.enqueueUniqueWork(FOLDER_BACKUP_RETRY, ExistingWorkPolicy.REPLACE, request)
    }

    fun syncNow() {
        if (!modules.current.photos) return
        val request = OneTimeWorkRequestBuilder<SyncWorker>()
            .setConstraints(connected)
            .setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 30, TimeUnit.SECONDS)
            .build()
        wm.enqueueUniqueWork(SYNC_NOW, ExistingWorkPolicy.KEEP, request)
    }

    fun packsNow() {
        if (!modules.current.photos) return
        val request = OneTimeWorkRequestBuilder<PackDownloadWorker>()
            .setConstraints(connected)
            .setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 1, TimeUnit.MINUTES)
            .build()
        wm.enqueueUniqueWork(PACKS, ExistingWorkPolicy.KEEP, request)
    }

    fun restoreNow() {
        if (!modules.current.backup) return
        val request = OneTimeWorkRequestBuilder<RestoreWorker>()
            .setConstraints(connected)
            .setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 1, TimeUnit.MINUTES)
            .build()
        wm.enqueueUniqueWork(RESTORE, ExistingWorkPolicy.APPEND_OR_REPLACE, request)
    }

    /** „Speicher freigeben“: täglicher Prüflauf, solange die Einstellung nicht „Nie“ ist. */
    private fun scheduleFreeUp(s: AppSettings) {
        if (s.freeUpAfterDays < 0) {
            wm.cancelUniqueWork(FREE_UP)
            return
        }
        val request = PeriodicWorkRequestBuilder<FreeUpWorker>(1, TimeUnit.DAYS).build()
        wm.enqueueUniquePeriodicWork(FREE_UP, ExistingPeriodicWorkPolicy.UPDATE, request)
    }

    /**
     * Einmalarbeit mit Content-URI-Trigger auf MediaStore Bilder und Videos (Android startet sie auch bei beendetem
     * Prozess, entprellt ≈ 5 s, spätestens nach 60 s). Content-Trigger sind einmalig: [MediaTriggerWorker] plant sich
     * nach dem Auslösen selbst neu ein ([afterCurrent] = hinter den laufenden Worker hängen). Beim App-Start bleibt
     * eine schon wartende Einplanung erhalten.
     */
    suspend fun scheduleMediaTrigger(afterCurrent: Boolean) {
        val s = settings.current()
        if (!s.backupEnabled) {
            wm.cancelUniqueWork(MEDIA_TRIGGER)
            return
        }
        val constraints = Constraints.Builder()
            .addContentUriTrigger(MediaStore.Images.Media.EXTERNAL_CONTENT_URI, true)
            .addContentUriTrigger(MediaStore.Video.Media.EXTERNAL_CONTENT_URI, true)
            .setTriggerContentUpdateDelay(5, TimeUnit.SECONDS)
            .setTriggerContentMaxDelay(60, TimeUnit.SECONDS)
            .build()
        val request = OneTimeWorkRequestBuilder<MediaTriggerWorker>()
            .setConstraints(constraints)
            .build()
        wm.enqueueUniqueWork(
            MEDIA_TRIGGER,
            if (afterCurrent) ExistingWorkPolicy.APPEND_OR_REPLACE else ExistingWorkPolicy.KEEP,
            request,
        )
    }

    /**
     * Folgelauf nach einem gestoppten oder vorzeitig beendeten Lauf ([ContinuationPolicy]): nach [delaySeconds],
     * mit den Bedingungen aus den Einstellungen. Hinter einen laufenden Folgelauf gehängt statt ihn zu ersetzen.
     */
    suspend fun backupContinue(delaySeconds: Long) {
        val s = settings.current()
        if (!s.backupEnabled) return
        val request = OneTimeWorkRequestBuilder<BackupWorker>()
            .setConstraints(backupConstraints(s))
            .setInitialDelay(delaySeconds.coerceAtLeast(0L), TimeUnit.SECONDS)
            .setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 1, TimeUnit.MINUTES)
            .build()
        wm.enqueueUniqueWork(BACKUP_CONTINUE, ExistingWorkPolicy.APPEND_OR_REPLACE, request)
    }

    // ---- Erneuter Versuch nach Retry-After (503/507/429): verzögerte Einmal-Arbeit statt WorkManager-Backoff ----

    /** Sicherung nach [seconds] (Retry-After, begrenzt 30 s … 6 h) erneut. */
    suspend fun backupAfter(seconds: Long) {
        val s = settings.current()
        if (!s.backupEnabled) return
        val request = OneTimeWorkRequestBuilder<BackupWorker>()
            .setConstraints(backupConstraints(s))
            .setInitialDelay(FailurePolicy.clampDelaySeconds(seconds), TimeUnit.SECONDS)
            .setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 5, TimeUnit.MINUTES)
            .build()
        wm.enqueueUniqueWork(BACKUP_RETRY, ExistingWorkPolicy.REPLACE, request)
    }

    /** Synchronisierung nach [seconds] (Retry-After) erneut. */
    fun syncAfter(seconds: Long) {
        val request = OneTimeWorkRequestBuilder<SyncWorker>()
            .setConstraints(connected)
            .setInitialDelay(FailurePolicy.clampDelaySeconds(seconds), TimeUnit.SECONDS)
            .setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 30, TimeUnit.SECONDS)
            .build()
        wm.enqueueUniqueWork(SYNC_RETRY, ExistingWorkPolicy.REPLACE, request)
    }

    /**
     * Nachfass-Synchronisierung, solange Uploads auf dem Server noch geprüft werden: Der Server meldet
     * „verified“ erst kurz nach dem Upload, die periodische Synchronisierung läuft nur stündlich.
     * [stalled] = Runden ohne Fortschritt (verlängert die Wartezeit), [previous] = offene Anzahl der letzten Runde.
     */
    fun syncFollowUp(previous: Int, stalled: Int) {
        val delay = (60L * (1 + stalled)).coerceAtMost(10L * 60)
        val request = OneTimeWorkRequestBuilder<SyncWorker>()
            .setConstraints(connected)
            .setInitialDelay(delay, TimeUnit.SECONDS)
            .setInputData(workDataOf(SyncWorker.KEY_PREVIOUS to previous, SyncWorker.KEY_STALLED to stalled))
            .setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 30, TimeUnit.SECONDS)
            .build()
        wm.enqueueUniqueWork(SYNC_FOLLOWUP, ExistingWorkPolicy.REPLACE, request)
    }

    /** „Auf Gerät speichern“ nach [seconds] (Retry-After) fortsetzen – hinter den laufenden Worker gehängt. */
    fun restoreAfter(seconds: Long) {
        val request = OneTimeWorkRequestBuilder<RestoreWorker>()
            .setConstraints(connected)
            .setInitialDelay(FailurePolicy.clampDelaySeconds(seconds), TimeUnit.SECONDS)
            .setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 1, TimeUnit.MINUTES)
            .build()
        wm.enqueueUniqueWork(RESTORE, ExistingWorkPolicy.APPEND_OR_REPLACE, request)
    }

    /** Läuft gerade eine Sicherung? */
    fun observeBackupRunning(): Flow<Boolean> =
        wm.getWorkInfosForUniqueWorkFlow(BACKUP_NOW).map { infos -> infos.any { it.state == WorkInfo.State.RUNNING } }

    fun observeRestoreRunning(): Flow<Boolean> =
        wm.getWorkInfosForUniqueWorkFlow(RESTORE).map { infos -> infos.any { it.state == WorkInfo.State.RUNNING } }

    /** Beim Abmelden. */
    fun cancelAll() {
        listOf(
            BACKUP_NOW, BACKUP_PERIODIC, BACKUP_CHARGING, BACKUP_RETRY, BACKUP_CONTINUE, MEDIA_TRIGGER, FREE_UP,
            SYNC_NOW, SYNC_PERIODIC, SYNC_RETRY, PACKS, RESTORE,
            FOLDER_BACKUP_PERIODIC, FOLDER_BACKUP_NOW, FOLDER_BACKUP_CONTINUE, FOLDER_BACKUP_RETRY,
        )
            .forEach { wm.cancelUniqueWork(it) }
        BackupJobService.cancel(context)
    }

    companion object {
        const val BACKUP_NOW = "backup-now"
        const val BACKUP_CHARGING = "backup-charging"
        const val BACKUP_RETRY = "backup-retry"
        const val BACKUP_CONTINUE = "backup-continue"
        const val MEDIA_TRIGGER = "media-trigger"
        const val FREE_UP = "free-up"
        const val SYNC_RETRY = "sync-retry"
        const val SYNC_FOLLOWUP = "sync-followup"
        const val BACKUP_PERIODIC = "backup-periodic"
        const val SYNC_NOW = "sync-now"
        const val SYNC_PERIODIC = "sync-periodic"
        const val PACKS = "packs"
        const val RESTORE = "restore"
        const val FOLDER_BACKUP_PERIODIC = "folder-backup-periodic"
        const val FOLDER_BACKUP_NOW = "folder-backup-now"
        const val FOLDER_BACKUP_CONTINUE = "folder-backup-continue"
        const val FOLDER_BACKUP_RETRY = "folder-backup-retry"
    }
}
