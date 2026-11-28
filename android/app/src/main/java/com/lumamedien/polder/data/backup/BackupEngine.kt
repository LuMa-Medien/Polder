package com.lumamedien.polder.data.backup

import android.content.Context
import android.net.Uri
import android.os.BatteryManager
import android.util.Log
import com.lumamedien.polder.data.auth.DeviceInfo
import com.lumamedien.polder.data.db.KvKeys
import com.lumamedien.polder.data.db.KvStore
import com.lumamedien.polder.data.db.LocalMediaEntity
import com.lumamedien.polder.data.db.PolderDatabase
import com.lumamedien.polder.data.local.Insta360Files
import com.lumamedien.polder.data.local.LocalMetadataReader
import com.lumamedien.polder.data.local.MediaOpener
import com.lumamedien.polder.data.local.MediaStoreScanner
import com.lumamedien.polder.data.local.OriginalUnavailableException
import com.lumamedien.polder.data.local.UploadMetaSanitizer
import com.lumamedien.polder.data.media.MediaWriter
import com.lumamedien.polder.data.preview.PreviewStore
import com.lumamedien.polder.data.preview.ThumbnailGenerator
import com.lumamedien.polder.data.remote.ApiClient
import com.lumamedien.polder.data.remote.ApiException
import com.lumamedien.polder.data.preview.coil.ThumbRequest
import com.lumamedien.polder.data.model.GalleryItem
import com.lumamedien.polder.data.remote.FileRangeRequestBody
import com.lumamedien.polder.data.remote.TokenProvider
import com.lumamedien.polder.data.remote.dto.CreateUploadRequest
import com.lumamedien.polder.data.remote.dto.MediaCheckRequest
import com.lumamedien.polder.data.remote.dto.MediaDto
import com.lumamedien.polder.data.remote.dto.UploadSourceDto
import com.lumamedien.polder.data.remote.toApiException
import com.lumamedien.polder.data.settings.SettingsRepository
import com.lumamedien.polder.util.MediaTypes
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.delay
import kotlinx.coroutines.ensureActive
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.withContext
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.RequestBody.Companion.toRequestBody
import javax.inject.Inject
import javax.inject.Singleton
import kotlin.coroutines.coroutineContext

/** Ergebnis eines Sicherungslaufs → Worker-/Job-Result. */
enum class BackupOutcome {
    /** Alles erledigt (oder nichts zu tun). */
    DONE,

    /** Später erneut (Netz, 503/507/429). */
    RETRY,

    /** Abbrechen (abgemeldet/gesperrt). */
    STOP,
}

/** Rückmeldungen an Worker/Job (Vordergrund-Benachrichtigung). */
interface BackupCallbacks {
    /** Großer Rückstand → Vordergrund-Dienst starten. */
    suspend fun onLargeBacklog(pending: Int)

    /**
     * Schon ab der ersten offenen Datei Vordergrund versuchen (statt erst ab [BackupEngine.FOREGROUND_THRESHOLD]) –
     * sinnvoll, wenn die App von der Akku-Optimierung ausgenommen ist (dann erlaubt Android den Start aus dem
     * Hintergrund) und der Lauf sonst nach wenigen Minuten beendet würde.
     */
    val foregroundForAnyBacklog: Boolean get() = false

    /** Fortschritt für die Benachrichtigung. */
    suspend fun onProgress(done: Int, total: Int, currentName: String?)
}

/** Fehler einer einzelnen Datei (→ FAILED + Grund, nächster Lauf mit Backoff). */
private class ItemFailure(message: String) : Exception(message)

/** Ergebnis für eine Datei. */
private sealed interface Uploaded {
    val media: MediaDto

    /** Verknüpft (gesichert bzw. wird auf dem Server geprüft). */
    data class Linked(override val media: MediaDto) : Uploaded

    /** Gleiche Datei liegt in der Cloud im Papierkorb → nicht verknüpft, lokal SKIPPED (H1). */
    data class TrashedInCloud(override val media: MediaDto) : Uploaded
}

/**
 * Ablauf der Sicherung (neueste zuerst):
 * Scan → SHA-256 (Original-Stream, Bytes gezählt) → POST /media/check (Batches à 500) → je Datei POST /uploads
 * (exists → verknüpfen, außer im Papierkorb; sonst PATCH-Stücke à 8 MiB mit Fortsetzung) → complete → Vorschauen.
 * Fehlerbehandlung über [FailurePolicy]: Fehler einer Datei blockieren nie die übrigen.
 * Schreibt pro Datei nur Hash und Ergebnis in local_media (keine Offsets/Zwischenzustände → keine Dauer-
 * Invalidierung der Oberfläche); der Server setzt offene Uploads per Hash fort. Löscht nie lokale Originale.
 */
@Singleton
class BackupEngine @Inject constructor(
    @ApplicationContext private val context: Context,
    private val db: PolderDatabase,
    private val kv: KvStore,
    private val apiClient: ApiClient,
    private val tokens: TokenProvider,
    private val settings: SettingsRepository,
    private val scanner: MediaStoreScanner,
    private val opener: MediaOpener,
    private val metadata: LocalMetadataReader,
    private val thumbnails: ThumbnailGenerator,
    private val previewStore: PreviewStore,
    private val writer: MediaWriter,
    private val progress: BackupProgressTracker,
) {
    private val dao get() = db.localMediaDao()

    fun isCharging(): Boolean =
        context.getSystemService(BatteryManager::class.java)?.isCharging ?: false

    /** Verhindert parallele Läufe (WorkManager-Worker und UIDT-Job). */
    private val runMutex = Mutex()

    /** Hat der letzte Lauf Videos zurückgestellt (nicht am Laden)? → Lauf „beim Laden“ einplanen. */
    @Volatile
    var lastRunDeferredVideos: Boolean = false
        private set

    /** Läuft gerade ein Lauf? */
    val isRunning: Boolean get() = runMutex.isLocked

    /** Nach dem letzten Lauf: noch *jetzt* fällige Dateien (ohne Backoff-Wartende) → Folgelauf (ContinuationPolicy). */
    @Volatile
    var lastRunReadyRemaining: Boolean = false
        private set

    /** Hat der letzte Lauf mindestens eine Datei erledigt, übersprungen oder als fehlgeschlagen markiert? */
    @Volatile
    var lastRunProgressed: Boolean = false
        private set

    /** Offene Dateien (für Fortsetzung nach einem Stopp). */
    suspend fun pendingCount(): Int = withContext(Dispatchers.IO) {
        val includeVideos = !settings.current().videosOnlyWhileCharging || isCharging()
        dao.pendingCountFor(includeVideos)
    }

    private var runError: String? = null

    /** Retry-After (Sekunden) des Servers beim letzten RETRY-Ergebnis (503/507/429), sonst null. */
    @Volatile
    var lastRetryAfterSeconds: Long? = null
        private set

    /**
     * Ein Lauf. Läuft schon einer: [waitForRunning] = false → sofort DONE (der laufende erledigt die Arbeit),
     * true → warten und danach selbst laufen (vom Nutzer gestarteter Job übernimmt den Rest).
     */
    /**
     * [manual] = vom Nutzer angestoßen („Jetzt sichern“): Wartezeiten (Backoff/Zurückstellung) werden aufgehoben und
     * Videos trotz „Videos nur beim Laden“ mitgesichert – sonst fände der Lauf bei lauter wartenden Dateien nichts.
     */
    suspend fun run(callbacks: BackupCallbacks, waitForRunning: Boolean = false, manual: Boolean = false): BackupOutcome {
        if (waitForRunning) runMutex.lock() else if (!runMutex.tryLock()) return BackupOutcome.DONE
        return try {
            runLocked(callbacks, manual)
        } finally {
            runMutex.unlock()
        }
    }

    private suspend fun runLocked(callbacks: BackupCallbacks, manual: Boolean): BackupOutcome = withContext(Dispatchers.IO) {
        if (tokens.currentToken() == null) return@withContext BackupOutcome.STOP
        val s = settings.current()
        if (!s.backupEnabled) return@withContext BackupOutcome.DONE
        if (!opener.hasMediaPermission()) return@withContext BackupOutcome.DONE

        val includeVideos = manual || !s.videosOnlyWhileCharging || isCharging()
        if (manual) dao.clearBackoff()
        progress.start(total = 0, videosDeferred = !includeVideos)
        runError = null
        lastRetryAfterSeconds = null
        lastRunReadyRemaining = false
        lastRunProgressed = false
        var cancelled = false
        try {
            progress.phase(BackupPhase.SCANNING)
            scanner.scan(full = scanner.isFullScanDue())
            val pending = dao.pendingCountFor(includeVideos)
            progress.total(pending)
            if (pending >= FOREGROUND_THRESHOLD || (pending > 0 && callbacks.foregroundForAnyBacklog)) callbacks.onLargeBacklog(pending)
            val outcome = loop(includeVideos, callbacks)
            lastRunDeferredVideos = !includeVideos && dao.pendingVideoCount() > 0
            val p = progress.state.value
            lastRunProgressed = p.done + p.failed > 0
            lastRunReadyRemaining = dao.backupCandidates(System.currentTimeMillis(), includeVideos, 1).isNotEmpty()
            outcome
        } catch (e: CancellationException) {
            // z. B. Android-15-Zeitlimit für dataSync / Job gestoppt: der Server setzt per Hash fort
            cancelled = true
            throw e
        } catch (e: Exception) {
            runError = FailurePolicy.message(e)
            lastRetryAfterSeconds = FailurePolicy.retryAfterSeconds(e)
            when (FailurePolicy.classify(e)) {
                FailureAction.STOP -> BackupOutcome.STOP
                FailureAction.FAIL_ITEM -> BackupOutcome.RETRY // Fehler außerhalb einer Datei (Scan, Check)
                else -> BackupOutcome.RETRY
            }
        } finally {
            val error = if (cancelled) null else runError
            withContext(kotlinx.coroutines.NonCancellable) {
                kv.putLong(KvKeys.BACKUP_LAST_RUN_AT, System.currentTimeMillis())
                if (error != null) kv.put(KvKeys.BACKUP_LAST_ERROR, error) else kv.delete(KvKeys.BACKUP_LAST_ERROR)
            }
            progress.finish(error)
        }
    }

    private suspend fun loop(includeVideos: Boolean, callbacks: BackupCallbacks): BackupOutcome {
        val deviceName = DeviceInfo.deviceName(context)
        val handled = HashSet<Long>()
        while (true) {
            coroutineContext.ensureActive()
            val candidates = dao.backupCandidates(System.currentTimeMillis(), includeVideos, BATCH)
                .filter { it.mediastoreId !in handled }
            if (candidates.isEmpty()) return BackupOutcome.DONE
            handled.addAll(candidates.map { it.mediastoreId })

            // 1. Hashen
            progress.phase(BackupPhase.HASHING)
            val hashFailed = HashSet<Long>()
            for (item in candidates) {
                coroutineContext.ensureActive()
                if (!needsHash(item)) continue
                try {
                    hash(item)
                } catch (e: CancellationException) {
                    throw e
                } catch (e: Exception) {
                    // Lesefehler beim Hashen betreffen immer nur diese Datei
                    hashFailed.add(item.mediastoreId)
                    fail(item, FailurePolicy.message(e))
                }
            }

            // 2. Vorhandene Hashes prüfen
            progress.phase(BackupPhase.CHECKING)
            val hashed = dao.getMany(candidates.map { it.mediastoreId })
                .filter { it.sha256 != null && it.mediastoreId !in hashFailed && it.cloudMediaId == null && it.trashedCloudId == null }
                .sortedWith(compareByDescending<LocalMediaEntity> { it.localSortMillis }.thenByDescending { it.mediastoreId })
            val existing = HashMap<String, String>()
            for (chunk in hashed.mapNotNull { it.sha256 }.distinct().chunked(CHECK_BATCH)) {
                existing.putAll(apiClient.call { checkMedia(MediaCheckRequest(chunk)) }.existing)
            }

            // 3. Je Datei POST /uploads (ergänzt bei „exists“ die Herkunft serverseitig). Kein vorzeitiges
            //    Verknüpfen: erst die Antwort sagt, ob das Medium im Papierkorb liegt (H1).
            progress.phase(BackupPhase.UPLOADING)
            for (item in hashed) {
                coroutineContext.ensureActive()
                val sha = item.sha256 ?: continue
                val result = uploadOne(item, sha, existing.containsKey(sha), deviceName)
                if (result != BackupOutcome.DONE) return result
                val p = progress.state.value
                callbacks.onProgress(p.done, p.total, p.currentName)
            }
        }
    }

    private fun needsHash(item: LocalMediaEntity): Boolean =
        item.sha256 == null || item.hashedSize != item.size || item.hashedDateModified != item.dateModified

    private fun thumbOf(item: LocalMediaEntity): ThumbRequest =
        ThumbRequest(GalleryItem.localKey(item.mediastoreId), item.contentUri, item.mediaType == "video", item.mimeType)

    private suspend fun hash(item: LocalMediaEntity) {
        progress.current(item.displayName, item.size, thumbOf(item))
        val opened = opener.openForHash(Uri.parse(item.contentUri))
        var length = 0L
        val sha = opened.stream.use { input ->
            Sha256.hex(input) { n ->
                length += n
                progress.bytes(n)
            }
        }
        dao.setHash(item.mediastoreId, sha, item.size, item.dateModified, length, redacted = !opened.original)
    }

    /** Lädt eine Datei hoch. DONE = weiter mit nächster Datei (auch wenn diese fehlgeschlagen ist). */
    private suspend fun uploadOne(item: LocalMediaEntity, sha: String, knownExisting: Boolean, deviceName: String): BackupOutcome {
        progress.current(item.displayName, item.contentLength ?: item.size, thumbOf(item))
        return try {
            when (val r = upload(item, sha, knownExisting, deviceName)) {
                is Uploaded.Linked -> {
                    // MediaWriter hat per Hash verknüpft; zur Sicherheit diese Zeile (nur bei unverändertem Hash)
                    dao.linkCloud(item.mediastoreId, sha, r.media.id)
                    progress.fileDone()
                    if (!knownExisting) uploadPreviews(item, r.media)
                }
                is Uploaded.TrashedInCloud -> progress.fileSkipped()
            }
            BackupOutcome.DONE
        } catch (e: CancellationException) {
            throw e
        } catch (e: ItemFailure) {
            fail(item, e.message ?: "Fehler")
            BackupOutcome.DONE
        } catch (e: Exception) {
            if (e is OriginalUnavailableException || e.cause is OriginalUnavailableException) {
                // Beim Hashen war das Original lesbar, jetzt nicht mehr → neu (geschwärzt) hashen
                dao.resetHash(item.mediastoreId)
                fail(item, "Original access missing – file will be read again")
                return BackupOutcome.DONE
            }
            when (FailurePolicy.classify(e)) {
                FailureAction.STOP -> BackupOutcome.STOP
                FailureAction.RETRY_RUN -> {
                    runError = FailurePolicy.message(e)
                    lastRetryAfterSeconds = FailurePolicy.retryAfterSeconds(e)
                    BackupOutcome.RETRY
                }
                FailureAction.DEFER_ITEM_RETRY_RUN -> {
                    runError = FailurePolicy.message(e)
                    dao.defer(item.mediastoreId, System.currentTimeMillis() + FailurePolicy.DEFER_MILLIS)
                    BackupOutcome.RETRY
                }
                FailureAction.FAIL_ITEM -> {
                    fail(item, FailurePolicy.message(e))
                    BackupOutcome.DONE
                }
            }
        }
    }

    private suspend fun upload(item: LocalMediaEntity, sha: String, knownExisting: Boolean, deviceName: String): Uploaded {
        val meta = if (knownExisting) metadata.minimal(item) else metadata.read(item)
        // Tatsächlich gehashte Länge (N2); MediaStore-SIZE nur als Rückfall
        val size = item.contentLength ?: item.size
        var request = CreateUploadRequest(
            sha256 = sha,
            size = size,
            source = UploadSourceDto(
                originalFilename = item.displayName,
                relativePath = item.relativePath,
                bucketDisplayName = item.bucketDisplayName,
                ownerPackageName = item.ownerPackageName,
                mediastoreId = item.mediastoreId,
                dateAdded = item.dateAdded,
                dateModified = item.dateModified,
                deviceName = deviceName,
            ),
            meta = meta,
        )
        var restarts = 0
        var minimalMetaTried = false
        while (true) {
            coroutineContext.ensureActive()
            val req = request
            val created = try {
                apiClient.call { createUpload(req) }
            } catch (e: ApiException) {
                // Metadaten abgelehnt → einmal nur mit Pflichtfeldern + Aufnahmezeit, statt endlos zu scheitern
                if (e.code != ApiException.VALIDATION_FAILED || minimalMetaTried) throw e
                minimalMetaTried = true
                Log.w(TAG, "Metadaten abgelehnt (${e.fieldErrors.keys}) – erneut mit minimalen Metadaten")
                request = req.copy(meta = UploadMetaSanitizer.minimal(req.meta))
                continue
            }
            val media = if (created.exists) {
                created.media ?: throw ItemFailure("Response without media item")
            } else {
                val uploadId = created.uploadId ?: throw ItemFailure("Response without upload ID")
                val chunkSize = UploadPlanner.effectiveChunkSize(created.chunkSize)
                transfer(item, size, uploadId, created.offset, chunkSize)
            }
            if (media == null) {
                restarts++
                if (restarts > MAX_RESTARTS) throw ItemFailure("Upload aborted repeatedly")
                continue
            }
            // Speichert das Medium; verknüpft lokale Kopien nur, wenn es NICHT im Papierkorb liegt
            writer.saveMedia(media)
            return if (media.trashedAt != null) Uploaded.TrashedInCloud(media) else Uploaded.Linked(media)
        }
    }

    /** Überträgt ab [startOffset] und schließt ab. null = Upload verschwunden → neu beginnen. */
    private suspend fun transfer(item: LocalMediaEntity, size: Long, uploadId: String, startOffset: Long, chunkSize: Long): MediaDto? {
        val uri = Uri.parse(item.contentUri)
        val redacted = item.hashedRedacted
        var offset = startOffset
        var completeAttempts = 0
        var busy = 0
        val api = apiClient.api
        while (true) {
            // Stücke senden (Offset nur im Speicher; nach Abbruch liefert POST /uploads den Server-Stand)
            while (true) {
                coroutineContext.ensureActive()
                val plan = UploadPlanner.nextChunk(offset, size, chunkSize) ?: break
                progress.setBytes(plan.offset)
                val body = FileRangeRequestBody({ opener.openStream(uri, redacted) }, plan.offset, plan.length) { n -> progress.bytes(n) }
                val response = api.patchUpload(uploadId, plan.offset, body)
                val err = if (response.isSuccessful) null else response.toApiException()
                val decision = UploadPlanner.afterPatch(
                    sent = plan,
                    size = size,
                    status = response.code(),
                    headerOffset = response.headers()["Upload-Offset"]?.trim()?.toLongOrNull(),
                    errorCode = err?.code,
                    bodyOffset = err?.serverOffset,
                )
                if (decision is PatchDecision.Busy) {
                    if (++busy > UploadPlanner.MAX_BUSY) throw ItemFailure("Upload is still being written on the server by another connection")
                    delay(UploadPlanner.busyDelayMillis(busy - 1))
                    continue
                }
                busy = 0
                offset = when (decision) {
                    is PatchDecision.Busy -> offset
                    is PatchDecision.Advance -> decision.offset
                    is PatchDecision.Resync -> decision.offset
                    PatchDecision.QueryStatus -> statusOffset(uploadId) ?: return null
                    PatchDecision.Restart -> return null
                    PatchDecision.Fail -> throw (err ?: ApiException(ApiException.INTERNAL, response.code(), "Upload failed"))
                }
            }
            // Abschließen
            try {
                return apiClient.call { completeUpload(uploadId) }.media
            } catch (e: ApiException) {
                when (e.code) {
                    ApiException.UPLOAD_INCOMPLETE -> {
                        completeAttempts++
                        if (completeAttempts > 3) {
                            // Stand nicht in Einklang zu bringen → Upload verwerfen und neu beginnen (statt FAILED)
                            discardUpload(uploadId)
                            return null
                        }
                        offset = statusOffset(uploadId) ?: return null
                    }
                    ApiException.HASH_MISMATCH -> {
                        // Server hat den Upload verworfen → Datei neu lesen
                        dao.resetHash(item.mediastoreId)
                        throw ItemFailure("Checksum mismatch – file will be read again")
                    }
                    ApiException.NOT_FOUND -> return null
                    else -> throw e
                }
            }
        }
    }

    /** Offenen Upload serverseitig verwerfen (best effort), damit POST /uploads wirklich neu beginnt. */
    private suspend fun discardUpload(uploadId: String) {
        try {
            apiClient.callUnit { deleteUpload(uploadId) }
        } catch (e: CancellationException) {
            throw e
        } catch (_: Exception) {
            // Upload verfällt sonst nach 7 Tagen
        }
    }

    /** Server-Stand eines Uploads; null = Upload existiert nicht mehr. */
    private suspend fun statusOffset(uploadId: String): Long? = try {
        apiClient.call { uploadStatus(uploadId) }.offset
    } catch (e: ApiException) {
        if (e.httpStatus == 404 || e.httpStatus == 410) null else throw e
    }

    /** Vorschauen erzeugen und hochladen; Fehler sind unkritisch (Server erzeugt fehlende nach 30 Min). */
    private suspend fun uploadPreviews(item: LocalMediaEntity, media: MediaDto) {
        // Insta360-Originale (Dual-Fisheye): die Vorschau rechnet der Server equirektangular um (KONZEPT-360.md)
        if (Insta360Files.isCamera360(item.displayName)) return
        progress.phase(BackupPhase.PREVIEWS)
        val uri = Uri.parse(item.contentUri)
        val webp = "image/webp".toMediaType()
        try {
            if (!media.previews.thumb || !previewStore.hasThumb(media.id)) {
                val thumb = thumbnails.thumb(uri, item.mimeType, item.displayName, item.mediaType == "video")
                if (thumb != null) {
                    val file = previewStore.writeThumb(media.id, thumb.bytes)
                    db.cloudMediaDao().setThumbPath(media.id, file.absolutePath)
                    if (!media.previews.thumb) {
                        apiClient.callUnit { putPreview(media.id, "thumb", thumb.width, thumb.height, thumb.bytes.toRequestBody(webp)) }
                    }
                }
            }
            val ext = MediaTypes.ext(item.displayName)
            if (item.mediaType != "video" && MediaTypes.needsLargePreview(ext, item.mimeType) && !media.previews.large) {
                val large = thumbnails.large(uri, item.mimeType, item.displayName)
                if (large != null) {
                    apiClient.callUnit { putPreview(media.id, "large", large.width, large.height, large.bytes.toRequestBody(webp)) }
                }
            }
        } catch (e: CancellationException) {
            throw e
        } catch (e: Exception) {
            Log.w(TAG, "Vorschau-Upload fehlgeschlagen: ${e.javaClass.simpleName}")
        } finally {
            progress.phase(BackupPhase.UPLOADING)
        }
    }

    private suspend fun fail(item: LocalMediaEntity, message: String) {
        val attempts = item.attempts + 1
        dao.markFailed(item.mediastoreId, message, attempts, System.currentTimeMillis() + UploadPlanner.backoffMillis(attempts))
        progress.fileFailed()
    }

    companion object {
        private const val TAG = "BackupEngine"
        private const val BATCH = 100
        private const val CHECK_BATCH = 500
        private const val MAX_RESTARTS = 2

        /** Ab so vielen offenen Dateien läuft die Sicherung als Vordergrund-Dienst. */
        const val FOREGROUND_THRESHOLD = 20
    }
}
