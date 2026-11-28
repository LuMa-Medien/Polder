package com.lumamedien.polder.data.folders

import android.content.Context
import android.net.Uri
import android.os.ParcelFileDescriptor
import androidx.room.withTransaction
import com.lumamedien.polder.data.auth.DeviceInfo
import com.lumamedien.polder.data.backup.BackupOutcome
import com.lumamedien.polder.data.backup.FailureAction
import com.lumamedien.polder.data.backup.FailurePolicy
import com.lumamedien.polder.data.backup.Sha256
import com.lumamedien.polder.data.backup.UploadPlanner
import com.lumamedien.polder.data.db.BackupFileEntity
import com.lumamedien.polder.data.db.BackupFolderEntity
import com.lumamedien.polder.data.db.FolderFileState
import com.lumamedien.polder.data.db.PolderDatabase
import com.lumamedien.polder.data.files.ChunkedTransfer
import com.lumamedien.polder.data.files.CloudPaths
import com.lumamedien.polder.data.files.FileMimes
import com.lumamedien.polder.data.files.FolderBackupRules
import com.lumamedien.polder.data.files.FolderSource
import com.lumamedien.polder.data.files.FolderSources
import com.lumamedien.polder.data.files.FolderSyncPlanner
import com.lumamedien.polder.data.files.KnownFile
import com.lumamedien.polder.data.files.TransferFailure
import com.lumamedien.polder.data.remote.ApiClient
import com.lumamedien.polder.data.remote.TokenProvider
import com.lumamedien.polder.data.remote.dto.EnsureFolderRequest
import com.lumamedien.polder.data.remote.dto.FileNodeDto
import com.lumamedien.polder.data.remote.dto.FileUploadRequest
import com.lumamedien.polder.data.settings.SettingsRepository
import com.lumamedien.polder.util.MediaTime
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.NonCancellable
import kotlinx.coroutines.ensureActive
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.withContext
import java.io.File
import java.io.FileInputStream
import java.io.FileNotFoundException
import java.io.InputStream
import javax.inject.Inject
import javax.inject.Singleton
import kotlin.coroutines.coroutineContext

/** Rückmeldungen an den Worker (Vordergrund-Benachrichtigung bei größerem Rückstand). */
interface FolderBackupCallbacks {
    /** [pending] Dateien sind jetzt hochzuladen. */
    suspend fun onBacklog(pending: Int)

    /** Schon ab der ersten offenen Datei Vordergrund versuchen (App von der Akku-Optimierung ausgenommen). */
    val foregroundForAnyBacklog: Boolean get() = false
}

/**
 * Einseitige Sicherung der vom Nutzer gewählten Ordner in die Cloud (`Geräte/<Gerät>/<Ordner>/<relativer Pfad>`):
 * 1. Scan jedes Ordners → Abgleich mit der Tabelle `folder_file` ([FolderSyncPlanner]): Neues und Geändertes wird
 *    vorgemerkt, lokal Gelöschtes bleibt in der Cloud (nur die Zeile entfällt),
 * 2. je fälliger Datei (Archive/Programme erst ab Mindestalter, [FolderBackupRules]): SHA-256 streamend über den
 *    `ContentResolver` bzw. bei Ordnern per Dateipfad ([FolderSource.LocalPath]) direkt aus der Datei, Zielordner per
 *    `POST /files/folders/ensure`, `POST /files/uploads` mit `onConflict: version` (geänderte Datei = neue Version),
 *    dann die fortsetzbare Übertragung ([ChunkedTransfer]).
 * Fehler nach [FailurePolicy]: ein Fehler einer Datei blockiert nie die übrigen. Löscht oder ändert nie lokale Dateien.
 * Fehlt der Zugriff auf einen Ordner (SAF-Berechtigung zurückgegeben, „Zugriff auf alle Dateien“ entzogen, Speicher
 * nicht eingebunden), bleibt er samt seinen Zeilen unangetastet: kein Abgleich, kein Upload, nur die Meldung am Ordner.
 */
@Singleton
class FolderBackupEngine @Inject constructor(
    @ApplicationContext private val context: Context,
    private val db: PolderDatabase,
    private val apiClient: ApiClient,
    private val tokens: TokenProvider,
    private val settings: SettingsRepository,
    private val scanner: FolderScanner,
    private val storage: LocalStorage,
    private val transfer: ChunkedTransfer,
    private val progress: FolderBackupProgressTracker,
) {
    private val dao get() = db.folderBackupDao()

    /** Verhindert parallele Läufe (periodisch, „Jetzt sichern“, nach Hinzufügen eines Ordners). */
    private val runMutex = Mutex()

    val isRunning: Boolean get() = runMutex.isLocked

    private var runError: String? = null

    /** Retry-After (Sekunden) des Servers beim letzten RETRY-Ergebnis (503/507/429), sonst null. */
    @Volatile
    var lastRetryAfterSeconds: Long? = null
        private set

    /** Hat der letzte Lauf mindestens eine Datei erledigt oder als fehlgeschlagen markiert? */
    @Volatile
    var lastRunProgressed: Boolean = false
        private set

    /** Nach dem letzten Lauf: noch *jetzt* fällige Dateien (ohne Backoff) → Folgelauf. */
    @Volatile
    var lastRunReadyRemaining: Boolean = false
        private set

    /** Fällige Dateien (ohne Wartezeit, ohne zu junge Archive) – für die Fortsetzung nach einem Stopp. */
    suspend fun readyCount(): Int {
        val now = System.currentTimeMillis()
        val minAge = FolderBackupRules.normalizeAgeDays(settings.current().folderBackupMinAgeDays)
        return dao.readyCount(now, FolderBackupRules.ageCutoff(now, minAge))
    }

    /**
     * Ein Lauf. Läuft schon einer, kehrt der Aufruf sofort mit DONE zurück (der laufende erledigt die Arbeit).
     * [manual] = vom Nutzer angestoßen: Wartezeiten nach Fehlern werden aufgehoben.
     */
    suspend fun run(callbacks: FolderBackupCallbacks, manual: Boolean = false): BackupOutcome {
        if (!runMutex.tryLock()) return BackupOutcome.DONE
        return try {
            runLocked(callbacks, manual)
        } finally {
            runMutex.unlock()
        }
    }

    private suspend fun runLocked(callbacks: FolderBackupCallbacks, manual: Boolean): BackupOutcome = withContext(Dispatchers.IO) {
        if (tokens.currentToken() == null) return@withContext BackupOutcome.STOP
        val folders = dao.folders()
        if (folders.isEmpty()) return@withContext BackupOutcome.DONE
        val minAge = FolderBackupRules.normalizeAgeDays(settings.current().folderBackupMinAgeDays)
        if (manual) dao.clearBackoff()
        progress.start()
        runError = null
        lastRetryAfterSeconds = null
        lastRunProgressed = false
        lastRunReadyRemaining = false
        val folderErrors = HashMap<Long, String?>()
        val readable = ArrayList<BackupFolderEntity>(folders.size)
        var cancelled = false
        try {
            progress.phase(FolderBackupPhase.SCANNING)
            for (folder in folders) {
                coroutineContext.ensureActive()
                val scan = scanFolder(folder)
                folderErrors[folder.id] = scan.error
                if (scan.accessible) readable.add(folder)
            }
            val now = System.currentTimeMillis()
            val ready = dao.readyCount(now, FolderBackupRules.ageCutoff(now, minAge))
            progress.addTotal(ready)
            if (ready >= FOREGROUND_THRESHOLD || (ready > 0 && callbacks.foregroundForAnyBacklog)) callbacks.onBacklog(ready)
            val outcome = uploadAll(readable, minAge)
            val p = progress.state.value
            lastRunProgressed = p.done + p.failed > 0
            val after = System.currentTimeMillis()
            lastRunReadyRemaining = dao.readyCount(after, FolderBackupRules.ageCutoff(after, minAge)) > 0
            outcome
        } catch (e: CancellationException) {
            // Lauf vom System gestoppt: der Server setzt offene Uploads per Hash fort
            cancelled = true
            throw e
        } catch (e: Exception) {
            runError = FailurePolicy.message(e)
            lastRetryAfterSeconds = FailurePolicy.retryAfterSeconds(e)
            when (FailurePolicy.classify(e)) {
                FailureAction.STOP -> BackupOutcome.STOP
                else -> BackupOutcome.RETRY
            }
        } finally {
            val error = if (cancelled) null else runError
            withContext(NonCancellable) {
                if (!cancelled) {
                    val at = System.currentTimeMillis()
                    for (folder in folders) dao.setFolderRun(folder.id, at, folderErrors[folder.id])
                }
                progress.finish(error)
            }
        }
    }

    // ---- Scan ----

    /** Ergebnis von [scanFolder]: Meldung am Ordner (null = alles gelesen) und ob er lesbar war (sonst kein Upload). */
    private class FolderScan(val error: String?, val accessible: Boolean)

    /** Zugriff vorhanden? null = ja, sonst die Meldung am Ordner. */
    private fun accessProblem(source: FolderSource): String? = when (source) {
        is FolderSource.Tree -> {
            val tree = Uri.parse(source.uri)
            val granted = context.contentResolver.persistedUriPermissions.any { it.uri == tree && it.isReadPermission }
            if (!granted) "Folder access was revoked" else null
        }
        is FolderSource.LocalPath -> if (!storage.hasAllFilesAccess()) ACCESS_MISSING_ALL_FILES else null
    }

    /** Scannt einen Ordner und gleicht ihn mit der Datenbank ab. Liefert eine Meldung, falls etwas nicht lesbar war. */
    private suspend fun scanFolder(folder: BackupFolderEntity): FolderScan {
        val source = FolderSources.parse(folder.treeUri)
        progress.phase(FolderBackupPhase.SCANNING, folder.displayName)
        accessProblem(source)?.let { return FolderScan(it, accessible = false) }
        if (!scanner.isReachable(source)) return FolderScan("Folder not reachable", accessible = false)
        val result = scanner.scan(source)
        // Während des Scans entzogen: ohne Berechtigung sähe die App nur einen Teil der Dateien → nichts übernehmen
        accessProblem(source)?.let { return FolderScan(it, accessible = false) }
        val known = dao.files(folder.id).associateBy { it.relativePath }
        val plan = FolderSyncPlanner.plan(
            known = known.mapValues { (_, f) -> KnownFile(f.relativePath, f.size, f.lastModified, f.state) },
            scanned = result.files,
            scanComplete = result.complete,
        )
        val writes = ArrayList<BackupFileEntity>(plan.added.size + plan.changed.size)
        for (f in plan.added) {
            writes.add(
                BackupFileEntity(
                    folderId = folder.id,
                    relativePath = f.relativePath,
                    uri = f.uri,
                    size = f.size,
                    lastModified = f.lastModified,
                    mimeType = f.mimeType,
                    deferredExt = isDeferred(f.relativePath),
                ),
            )
        }
        for (f in plan.changed) {
            val old = known.getValue(f.relativePath)
            // Geändert → Hash verwerfen, neue Version hochladen; Zähler und Wartezeit zurücksetzen
            writes.add(
                old.copy(
                    uri = f.uri,
                    size = f.size,
                    lastModified = f.lastModified,
                    mimeType = f.mimeType,
                    deferredExt = isDeferred(f.relativePath),
                    sha256 = null,
                    hashedSize = null,
                    hashedModified = null,
                    contentLength = null,
                    state = FolderFileState.PENDING,
                    attempts = 0,
                    nextAttemptAt = 0,
                    lastError = null,
                ),
            )
        }
        for (f in plan.unchanged) {
            val old = known.getValue(f.relativePath)
            if (old.uri != f.uri) writes.add(old.copy(uri = f.uri))
        }
        val removedIds = plan.removed.mapNotNull { known[it]?.id }
        if (writes.isNotEmpty() || removedIds.isNotEmpty()) {
            db.withTransaction {
                if (writes.isNotEmpty()) dao.upsertFiles(writes)
                if (removedIds.isNotEmpty()) dao.deleteFileIds(removedIds)
            }
        }
        return FolderScan(if (result.complete) null else "Not all subfolders were readable", accessible = true)
    }

    private fun isDeferred(relativePath: String): Boolean = FolderBackupRules.isDeferredType(CloudPaths.splitRelative(relativePath).second)

    // ---- Hochladen ----

    private suspend fun uploadAll(folders: List<BackupFolderEntity>, minAge: Int): BackupOutcome {
        val deviceName = DeviceInfo.deviceName(context)
        val handled = HashSet<Long>()
        // Zielordner dieses Laufs (Pfad → Knoten-ID), damit `ensure` je Ordner nur einmal gerufen wird
        val dirIds = HashMap<String, String>()
        for (folder in folders) {
            while (true) {
                coroutineContext.ensureActive()
                val now = System.currentTimeMillis()
                val batch = dao.candidates(folder.id, now, FolderBackupRules.ageCutoff(now, minAge), BATCH)
                    .filter { it.id !in handled }
                if (batch.isEmpty()) break
                handled.addAll(batch.map { it.id })
                progress.phase(FolderBackupPhase.UPLOADING, folder.displayName)
                for (file in batch) {
                    coroutineContext.ensureActive()
                    val result = uploadOne(folder, file, deviceName, dirIds)
                    if (result != BackupOutcome.DONE) return result
                }
            }
        }
        return BackupOutcome.DONE
    }

    /** Lädt eine Datei hoch. DONE = weiter mit der nächsten (auch wenn diese fehlgeschlagen ist). */
    private suspend fun uploadOne(
        folder: BackupFolderEntity,
        queued: BackupFileEntity,
        deviceName: String,
        dirIds: MutableMap<String, String>,
    ): BackupOutcome {
        progress.current(queued.relativePath.substringAfterLast('/'), queued.size)
        return try {
            val file = hashIfNeeded(queued)
            val sha = file.sha256 ?: throw TransferFailure("Checksum missing")
            val length = file.contentLength ?: file.size
            val target = CloudPaths.targetFor(deviceName, folder.displayName, file.relativePath)
            val parentId = dirIds.getOrPut(target.dirPath) {
                apiClient.call { ensureFolder(EnsureFolderRequest(parentId = null, path = target.dirPath)) }.id
            }
            val node = uploadFile(file, sha, length, parentId, target.fileName, deviceName)
            dao.markUploaded(file.id, node.id, System.currentTimeMillis())
            progress.fileDone()
            BackupOutcome.DONE
        } catch (e: CancellationException) {
            throw e
        } catch (e: Exception) {
            when (FailurePolicy.classify(e)) {
                FailureAction.STOP -> BackupOutcome.STOP
                FailureAction.RETRY_RUN -> {
                    runError = FailurePolicy.message(e)
                    lastRetryAfterSeconds = FailurePolicy.retryAfterSeconds(e)
                    BackupOutcome.RETRY
                }
                FailureAction.DEFER_ITEM_RETRY_RUN -> {
                    runError = FailurePolicy.message(e)
                    dao.defer(queued.id, System.currentTimeMillis() + FailurePolicy.DEFER_MILLIS)
                    BackupOutcome.RETRY
                }
                FailureAction.FAIL_ITEM -> {
                    fail(queued, FailurePolicy.message(e))
                    BackupOutcome.DONE
                }
            }
        }
    }

    /** SHA-256 über den Strom des `ContentResolver` (Bytes gezählt = Upload-Größe), nur wenn nötig. */
    private suspend fun hashIfNeeded(file: BackupFileEntity): BackupFileEntity {
        if (!FolderSyncPlanner.needsHash(file.sha256, file.hashedSize, file.hashedModified, file.size, file.lastModified)) return file
        progress.phase(FolderBackupPhase.HASHING)
        progress.current(file.relativePath.substringAfterLast('/'), file.size)
        var length = 0L
        val sha = openInput(file.uri).use { input ->
            Sha256.hex(input) { n ->
                length += n
                progress.bytes(n)
            }
        }
        dao.setHash(file.id, sha, file.size, file.lastModified, length)
        progress.current(file.relativePath.substringAfterLast('/'), length)
        progress.phase(FolderBackupPhase.UPLOADING)
        return file.copy(sha256 = sha, hashedSize = file.size, hashedModified = file.lastModified, contentLength = length)
    }

    private suspend fun uploadFile(
        file: BackupFileEntity,
        sha: String,
        length: Long,
        parentId: String,
        name: String,
        deviceName: String,
    ): FileNodeDto {
        val request = FileUploadRequest(
            sha256 = sha,
            size = length,
            parentId = parentId,
            name = name,
            modifiedAt = file.lastModified.takeIf { it > 0 }?.let { MediaTime.formatIso(it) },
            mimeType = FileMimes.resolve(file.mimeType, name).takeIf { it != FileMimes.FALLBACK },
            onConflict = FolderSyncPlanner.ON_CONFLICT,
            origin = FolderSyncPlanner.ORIGIN,
            deviceName = deviceName,
        )
        var restarts = 0
        while (true) {
            coroutineContext.ensureActive()
            val created = apiClient.call { createFileUpload(request) }
            if (created.exists) return created.file ?: throw TransferFailure("Response without file")
            val uploadId = created.uploadId ?: throw TransferFailure("Response without upload ID")
            val node = transfer.run(
                uploadId = uploadId,
                size = length,
                startOffset = created.offset,
                chunkSize = UploadPlanner.effectiveChunkSize(created.chunkSize),
                openStream = { openStream(file.uri) },
                onBytes = { progress.bytes(it) },
                onPosition = { progress.setBytes(it) },
                onHashMismatch = { dao.resetHash(file.id) },
                complete = { apiClient.call { completeFileUpload(uploadId) }.file },
            )
            if (node != null) return node
            restarts++
            if (restarts > MAX_RESTARTS) throw TransferFailure("Upload aborted repeatedly")
        }
    }

    private fun openInput(uri: String): InputStream {
        FolderSources.pathFromFileUri(uri)?.let { return openLocal(it) }
        return context.contentResolver.openInputStream(Uri.parse(uri)) ?: throw FileNotFoundException("File not readable")
    }

    private fun openStream(uri: String): FileInputStream {
        FolderSources.pathFromFileUri(uri)?.let { return openLocal(it) }
        val pfd = context.contentResolver.openFileDescriptor(Uri.parse(uri), "r") ?: throw FileNotFoundException("File not readable")
        return ParcelFileDescriptor.AutoCloseInputStream(pfd)
    }

    /** Datei eines Ordners per Dateipfad – nur eine echte Datei, keinem symbolischen Link folgen. */
    private fun openLocal(path: String): FileInputStream {
        if (!storage.hasAllFilesAccess()) throw SecurityException(ACCESS_MISSING_ALL_FILES)
        val file = File(path)
        if (!LocalFolderWalker.isRealFile(file)) throw FileNotFoundException("File no longer exists")
        return FileInputStream(file)
    }

    private suspend fun fail(file: BackupFileEntity, message: String) {
        val attempts = file.attempts + 1
        dao.markFailed(file.id, message, attempts, System.currentTimeMillis() + UploadPlanner.backoffMillis(attempts))
        progress.fileFailed()
    }

    companion object {
        private const val BATCH = 100
        private const val MAX_RESTARTS = 2

        /** Ab so vielen fälligen Dateien läuft die Ordnersicherung als Vordergrund-Dienst. */
        const val FOREGROUND_THRESHOLD = 20

        /** Meldung an Ordnern per Dateipfad, wenn „Zugriff auf alle Dateien“ fehlt (die Oberfläche zeigt dann „Zugriff fehlt“). */
        const val ACCESS_MISSING_ALL_FILES = "Access to all files missing"
    }
}
