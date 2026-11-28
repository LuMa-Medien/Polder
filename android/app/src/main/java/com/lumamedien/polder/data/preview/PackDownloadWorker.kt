package com.lumamedien.polder.data.preview

import android.content.Context
import androidx.hilt.work.HiltWorker
import androidx.work.CoroutineWorker
import androidx.work.WorkerParameters
import com.lumamedien.polder.data.db.KvKeys
import com.lumamedien.polder.data.db.KvStore
import com.lumamedien.polder.data.db.PolderDatabase
import com.lumamedien.polder.data.remote.ApiClient
import com.lumamedien.polder.data.remote.ApiException
import com.lumamedien.polder.data.remote.TokenProvider
import com.lumamedien.polder.data.remote.toApiException
import dagger.assisted.Assisted
import dagger.assisted.AssistedInject
import java.io.IOException

/**
 * Neues Handy / fehlende Thumbs: lädt LMB1-Pakete (GET /packs?variant=thumb, neueste Monate zuerst)
 * nur für Perioden mit fehlenden lokalen Thumbs, schreibt sie dauerhaft in den PreviewStore
 * und holt danach verbleibende Thumbs einzeln (begrenzt).
 */
@HiltWorker
class PackDownloadWorker @AssistedInject constructor(
    @Assisted appContext: Context,
    @Assisted params: WorkerParameters,
    private val apiClient: ApiClient,
    private val db: PolderDatabase,
    private val kv: KvStore,
    private val previewStore: PreviewStore,
    private val tokens: TokenProvider,
) : CoroutineWorker(appContext, params) {

    private val dao get() = db.cloudMediaDao()

    override suspend fun doWork(): Result {
        if (tokens.currentToken() == null) return Result.success()
        return try {
            downloadPacks()
            downloadSingles()
            Result.success()
        } catch (e: ApiException) {
            if (e.httpStatus == 401 || e.httpStatus == 403) Result.failure() else Result.retry()
        } catch (e: IOException) {
            Result.retry()
        }
    }

    /** Vorhandene Dateien mit der DB abgleichen; liefert die Anzahl noch fehlender Thumbs der Periode. */
    private suspend fun reconcile(period: String): Int {
        val ids = dao.idsWithoutThumbPath(period)
        val found = HashMap<String, String>()
        for (id in ids) previewStore.existingThumbPath(id)?.let { found[id] = it }
        if (found.isNotEmpty()) dao.setThumbPaths(found)
        return dao.missingThumbCount(period)
    }

    private suspend fun downloadPacks() {
        val packs = apiClient.call { packs("thumb") }.packs
        for (pack in packs) {
            if (isStopped) return
            val doneKey = KvKeys.PACK_DONE_PREFIX + pack.id
            if (kv.get(doneKey) != null) continue
            if (reconcile(pack.period) == 0) {
                kv.put(doneKey, "1")
                continue
            }
            val response = apiClient.api.pack(pack.id)
            if (!response.isSuccessful) {
                val err = response.toApiException()
                if (err.httpStatus == 404) continue
                throw err
            }
            val body = response.body() ?: continue
            val written = HashMap<String, String>()
            body.byteStream().buffered(256 * 1024).use { input ->
                Lmb1Reader(input).forEachEntry { entry ->
                    if (entry.isThumb && !isStopped) {
                        written[entry.mediaId] = previewStore.writeThumb(entry.mediaId, entry.data).absolutePath
                    }
                }
            }
            // Nur IDs, die es lokal gibt, werden aktualisiert (UPDATE auf unbekannte IDs ist wirkungslos)
            if (written.isNotEmpty()) dao.setThumbPaths(written)
            kv.put(doneKey, "1")
        }
    }

    private suspend fun downloadSingles() {
        val ids = dao.missingThumbIds(SINGLE_LIMIT)
        val written = HashMap<String, String>()
        for (id in ids) {
            if (isStopped) break
            val existing = previewStore.existingThumbPath(id)
            if (existing != null) {
                written[id] = existing
                continue
            }
            val response = apiClient.api.getPreview(id, "thumb")
            if (!response.isSuccessful) {
                val err = response.toApiException()
                if (err.httpStatus == 404) continue
                if (err.httpStatus == 401 || err.httpStatus == 403 || err.isTransient) throw err
                continue
            }
            val body = response.body() ?: continue
            body.byteStream().use { input -> written[id] = previewStore.writeThumb(id, input).absolutePath }
            if (written.size >= 100) {
                dao.setThumbPaths(HashMap(written))
                written.clear()
            }
        }
        if (written.isNotEmpty()) dao.setThumbPaths(written)
    }

    private companion object {
        const val SINGLE_LIMIT = 500
    }
}
