package com.lumamedien.polder.data.files

import com.lumamedien.polder.data.backup.PatchDecision
import com.lumamedien.polder.data.backup.UploadPlanner
import com.lumamedien.polder.data.remote.ApiClient
import com.lumamedien.polder.data.remote.ApiException
import com.lumamedien.polder.data.remote.FileRangeRequestBody
import com.lumamedien.polder.data.remote.toApiException
import kotlinx.coroutines.delay
import kotlinx.coroutines.ensureActive
import java.io.FileInputStream
import javax.inject.Inject
import javax.inject.Singleton
import kotlin.coroutines.coroutineContext

/** Fehler dieser einen Datei (kein Netz-/Serverproblem) → Datei als fehlgeschlagen markieren, mit der nächsten weitermachen. */
class TransferFailure(message: String) : Exception(message)

/**
 * Fortsetzbare Übertragung eines angelegten Uploads (`PATCH /uploads/{id}` in Stücken, danach `complete`) –
 * verallgemeinerte Fassung der Übertragung der Fotosicherung ([com.lumamedien.polder.data.backup.BackupEngine]) für
 * beliebige Quellen. Offset-, Busy- und Neustart-Entscheidungen kommen unverändert aus [UploadPlanner].
 */
@Singleton
class ChunkedTransfer @Inject constructor(private val apiClient: ApiClient) {

    /**
     * Überträgt ab [startOffset] und schließt mit [complete] ab; liefert dessen Ergebnis. `null` = der Upload ist auf
     * dem Server verschwunden → mit einer neuen Upload-Anfrage von vorn beginnen.
     *
     * @param openStream öffnet die Quelle neu (seekbar über `channel.position`)
     * @param onBytes gesendete Bytes (Fortschritt)
     * @param onPosition absoluter Stand (z. B. nach Fortsetzung ab Server-Offset)
     * @param onHashMismatch Server hat den Upload verworfen, weil die Daten nicht zum SHA-256 passen (Datei während des
     *   Hochladens verändert) → Aufrufer verwirft den gemerkten Hash; die Datei gilt als fehlgeschlagen
     */
    suspend fun <T> run(
        uploadId: String,
        size: Long,
        startOffset: Long,
        chunkSize: Long,
        openStream: () -> FileInputStream,
        onBytes: (Long) -> Unit,
        onPosition: (Long) -> Unit,
        onHashMismatch: suspend () -> Unit,
        complete: suspend () -> T,
    ): T? {
        var offset = startOffset
        var completeAttempts = 0
        var busy = 0
        val api = apiClient.api
        while (true) {
            // Stücke senden (Offset nur im Speicher; nach Abbruch liefert POST /files/uploads den Server-Stand)
            while (true) {
                coroutineContext.ensureActive()
                val plan = UploadPlanner.nextChunk(offset, size, chunkSize) ?: break
                onPosition(plan.offset)
                val body = FileRangeRequestBody(openStream, plan.offset, plan.length) { n -> onBytes(n) }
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
                    if (++busy > UploadPlanner.MAX_BUSY) {
                        throw TransferFailure("Upload is still being written on the server by another connection")
                    }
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
                return complete()
            } catch (e: ApiException) {
                when (e.code) {
                    ApiException.UPLOAD_INCOMPLETE -> {
                        completeAttempts++
                        if (completeAttempts > MAX_COMPLETE_ATTEMPTS) {
                            // Stand nicht in Einklang zu bringen → Upload verwerfen und neu beginnen
                            discardUpload(uploadId)
                            return null
                        }
                        offset = statusOffset(uploadId) ?: return null
                    }
                    ApiException.HASH_MISMATCH -> {
                        onHashMismatch()
                        throw TransferFailure("Checksum mismatch – file will be read again")
                    }
                    ApiException.NOT_FOUND -> return null
                    else -> throw e
                }
            }
        }
    }

    /** Offenen Upload serverseitig verwerfen (best effort), damit die nächste Anfrage wirklich neu beginnt. */
    private suspend fun discardUpload(uploadId: String) {
        try {
            apiClient.callUnit { deleteUpload(uploadId) }
        } catch (e: kotlinx.coroutines.CancellationException) {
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

    private companion object {
        const val MAX_COMPLETE_ATTEMPTS = 3
    }
}
