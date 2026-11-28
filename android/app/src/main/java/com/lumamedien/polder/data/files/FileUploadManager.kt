package com.lumamedien.polder.data.files

import android.content.Context
import android.net.Uri
import android.os.ParcelFileDescriptor
import android.provider.DocumentsContract
import android.provider.OpenableColumns
import com.lumamedien.polder.core.ApplicationScope
import com.lumamedien.polder.data.auth.DeviceInfo
import com.lumamedien.polder.data.backup.FailureAction
import com.lumamedien.polder.data.backup.FailurePolicy
import com.lumamedien.polder.data.backup.Sha256
import com.lumamedien.polder.data.backup.UploadPlanner
import com.lumamedien.polder.data.remote.ApiClient
import com.lumamedien.polder.data.remote.dto.FileNodeDto
import com.lumamedien.polder.data.remote.dto.FileUploadRequest
import com.lumamedien.polder.util.MediaTime
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.ensureActive
import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharedFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asSharedFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import java.io.FileInputStream
import java.io.FileNotFoundException
import javax.inject.Inject
import javax.inject.Singleton
import kotlin.coroutines.coroutineContext

/** Stand der Uploads aus der Dateiauswahl (Bereich „Dateien“). */
data class FileUploadState(
    val active: Boolean = false,
    /** Dateien in der aktuellen Runde (wächst, wenn während des Hochladens weitere ausgewählt werden). */
    val total: Int = 0,
    val done: Int = 0,
    val failed: Int = 0,
    val currentName: String? = null,
    val currentBytes: Long = 0,
    val currentSize: Long = 0,
    /** Letzter Fehler (lesbarer Text) oder null. */
    val lastError: String? = null,
    /** 401/403: Anmeldung ungültig. */
    val stopped: Boolean = false,
)

/**
 * Hochladen von Dateien, die der Nutzer per `ACTION_OPEN_DOCUMENT` ausgewählt hat, in einen Ordner der Cloud:
 * SHA-256 streamend, `POST /files/uploads` (gleicher Name im Ordner → „Name (2).ext“, nichts wird überschrieben),
 * dann dieselbe fortsetzbare Übertragung wie bei der Sicherung ([ChunkedTransfer]). Läuft im App-Scope, also auch
 * nach dem Verlassen der Seite – nicht aber, wenn Android den App-Prozess beendet.
 */
@Singleton
class FileUploadManager @Inject constructor(
    @ApplicationContext private val context: Context,
    private val apiClient: ApiClient,
    private val transfer: ChunkedTransfer,
    @ApplicationScope private val scope: CoroutineScope,
) {
    private class Request(val parentId: String?, val uri: Uri)

    private val _state = MutableStateFlow(FileUploadState())
    val state: StateFlow<FileUploadState> = _state.asStateFlow()

    private val _uploaded = MutableSharedFlow<String?>(extraBufferCapacity = 16)

    /** Meldet nach jeder hochgeladenen Datei den Zielordner (`null` = Wurzel) – die Dateiliste lädt dann neu. */
    val uploaded: SharedFlow<String?> = _uploaded.asSharedFlow()

    private val lock = Any()
    private val queue = ArrayDeque<Request>()
    private var worker: Job? = null

    fun enqueue(parentId: String?, uris: List<Uri>) {
        if (uris.isEmpty()) return
        synchronized(lock) {
            uris.forEach { queue.addLast(Request(parentId, it)) }
            _state.update { cur ->
                // Neue Runde, wenn nichts mehr lief (Zähler der letzten Runde entfallen)
                if (cur.active) cur.copy(total = cur.total + uris.size) else FileUploadState(active = true, total = uris.size)
            }
            if (worker?.isActive != true) worker = scope.launch(Dispatchers.IO) { process() }
        }
    }

    /** Bricht das Hochladen ab (die laufende Datei wird beim nächsten Versuch fortgesetzt). */
    fun cancel() {
        synchronized(lock) {
            queue.clear()
            worker?.cancel()
            worker = null
        }
        _state.value = FileUploadState()
    }

    private fun next(): Request? = synchronized(lock) { if (queue.isEmpty()) null else queue.removeFirst() }

    private suspend fun process() {
        try {
            while (true) {
                coroutineContext.ensureActive()
                val request = next() ?: break
                val ok = try {
                    uploadOne(request)
                } catch (e: CancellationException) {
                    throw e
                } catch (e: Exception) {
                    handleFailure(e)
                }
                if (ok) _uploaded.tryEmit(request.parentId)
                if (_state.value.stopped) {
                    synchronized(lock) { queue.clear() }
                    break
                }
            }
        } finally {
            synchronized(lock) {
                if (queue.isEmpty()) {
                    // Ergebnis (done/failed/lastError) bleibt stehen, bis die nächste Runde beginnt
                    _state.update { it.copy(active = false, currentName = null, currentBytes = 0, currentSize = 0) }
                    worker = null
                } else if (coroutineContext[Job]?.isCancelled != true) {
                    // Während des Aufräumens kam noch etwas dazu → weiter
                    worker = scope.launch(Dispatchers.IO) { process() }
                }
            }
        }
    }

    private fun handleFailure(e: Exception): Boolean {
        val message = FailurePolicy.message(e)
        _state.update {
            it.copy(
                failed = it.failed + 1,
                lastError = message,
                stopped = FailurePolicy.classify(e) == FailureAction.STOP,
            )
        }
        return false
    }

    /** Eine Datei hochladen. Liefert true bei Erfolg. */
    private suspend fun uploadOne(request: Request): Boolean {
        val meta = readMeta(request.uri)
        _state.update { it.copy(currentName = meta.name, currentBytes = 0, currentSize = meta.size.coerceAtLeast(0L)) }
        var length = 0L
        val sha = (context.contentResolver.openInputStream(request.uri) ?: throw FileNotFoundException("File not readable")).use { input ->
            Sha256.hex(input) { n -> length += n }
        }
        _state.update { it.copy(currentSize = length, currentBytes = 0) }
        val body = FileUploadRequest(
            sha256 = sha,
            size = length,
            parentId = request.parentId,
            name = CloudPaths.sanitizeName(meta.name, "Datei"),
            modifiedAt = meta.lastModified?.takeIf { it > 0 }?.let { MediaTime.formatIso(it) },
            mimeType = FileMimes.resolve(meta.mime, meta.name).takeIf { it != FileMimes.FALLBACK },
            onConflict = ON_CONFLICT,
            origin = "upload",
            deviceName = DeviceInfo.deviceName(context),
        )
        var restarts = 0
        while (true) {
            coroutineContext.ensureActive()
            val created = apiClient.call { createFileUpload(body) }
            val node: FileNodeDto? = if (created.exists) {
                created.file
            } else {
                val uploadId = created.uploadId ?: throw TransferFailure("Response without upload ID")
                transfer.run(
                    uploadId = uploadId,
                    size = length,
                    startOffset = created.offset,
                    chunkSize = UploadPlanner.effectiveChunkSize(created.chunkSize),
                    openStream = { openStream(request.uri) },
                    onBytes = { n -> _state.update { it.copy(currentBytes = it.currentBytes + n) } },
                    onPosition = { pos -> _state.update { it.copy(currentBytes = pos) } },
                    onHashMismatch = {},
                    complete = { apiClient.call { completeFileUpload(uploadId) }.file },
                )
            }
            if (node != null) {
                _state.update { it.copy(done = it.done + 1) }
                return true
            }
            if (created.exists) throw TransferFailure("Response without file")
            restarts++
            if (restarts > MAX_RESTARTS) throw TransferFailure("Upload aborted repeatedly")
        }
    }

    private class Meta(val name: String, val size: Long, val lastModified: Long?, val mime: String?)

    private fun readMeta(uri: Uri): Meta {
        var name: String? = null
        var size = -1L
        try {
            context.contentResolver.query(uri, arrayOf(OpenableColumns.DISPLAY_NAME, OpenableColumns.SIZE), null, null, null)?.use { c ->
                if (c.moveToFirst()) {
                    if (!c.isNull(0)) name = c.getString(0)
                    if (!c.isNull(1)) size = c.getLong(1)
                }
            }
        } catch (_: Exception) {
            // Anbieter ohne OpenableColumns
        }
        var modified: Long? = null
        try {
            context.contentResolver.query(uri, arrayOf(DocumentsContract.Document.COLUMN_LAST_MODIFIED), null, null, null)?.use { c ->
                if (c.moveToFirst() && !c.isNull(0)) modified = c.getLong(0)
            }
        } catch (_: Exception) {
            // kein Dokumenten-Anbieter
        }
        val fallbackName = uri.lastPathSegment?.substringAfterLast('/')?.takeIf { it.isNotBlank() } ?: "Datei"
        return Meta(name?.takeIf { it.isNotBlank() } ?: fallbackName, size, modified, context.contentResolver.getType(uri))
    }

    private fun openStream(uri: Uri): FileInputStream {
        val pfd = context.contentResolver.openFileDescriptor(uri, "r") ?: throw FileNotFoundException("File not readable")
        return ParcelFileDescriptor.AutoCloseInputStream(pfd)
    }

    private companion object {
        /** Gleicher Name im Ordner → „Name (2).ext“ statt einer neuen Version (nichts wird unbemerkt überschrieben). */
        const val ON_CONFLICT = "rename"
        const val MAX_RESTARTS = 2
    }
}
