package com.lumamedien.polder.data.share

import android.content.ClipData
import android.content.Context
import android.content.Intent
import android.net.Uri
import android.util.Log
import androidx.core.content.FileProvider
import androidx.work.ExistingWorkPolicy
import androidx.work.OneTimeWorkRequest
import androidx.work.WorkManager
import com.lumamedien.polder.BuildConfig
import com.lumamedien.polder.R
import com.lumamedien.polder.data.db.PolderDatabase
import com.lumamedien.polder.data.model.GalleryItem
import com.lumamedien.polder.data.remote.ApiClient
import com.lumamedien.polder.data.remote.toApiException
import com.lumamedien.polder.util.FileNames
import com.lumamedien.polder.util.runCancellable
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.currentCoroutineContext
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.isActive
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.withContext
import java.io.File
import java.io.IOException
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicReference
import javax.inject.Inject
import javax.inject.Singleton

/**
 * Teilen mit anderen Apps (docs/KONZEPT.md 9.1):
 * - lokale Kopie vorhanden UND lesbar → deren content-URI direkt teilen,
 * - sonst Original streamen nach cacheDir/share/<mediaId>/<Originalname> (vollständige Datei wird wiederverwendet)
 *   und über den FileProvider (Authority "<Paketname>.share") freigeben.
 * Vorab prüft [checkShare] Obergrenze, freien Platz und ob eine Rückfrage nötig ist ([SharePolicy]). Der Cache
 * ist auf [SharePolicy.MAX_CACHE_BYTES] begrenzt (älteste zuerst), Dateien über 24 h werden vor jedem Teilen und
 * zusätzlich von einem späteren Hintergrundjob ([ShareCleanupWorker]) gelöscht. Das Laden ist abbrechbar
 * ([cancel] oder Abbruch der Coroutine); dabei wird auch ein blockierendes Lesen sofort beendet.
 */
@Singleton
class FileProviderShareLauncher @Inject constructor(
    @ApplicationContext private val context: Context,
    private val apiClient: ApiClient,
    private val db: PolderDatabase,
) : ShareLauncher {

    override val isAvailable: Boolean = true

    private val _progress = MutableStateFlow<ShareProgress?>(null)
    override val progress: StateFlow<ShareProgress?> = _progress.asStateFlow()

    private val cache = ShareCache(File(context.cacheDir, "share"))

    /** Ein Download nach dem anderen – verhindert doppelte Schreibzugriffe auf dieselbe Datei. */
    private val downloadLock = Mutex()

    /** Der laufende Vorbereitungs-Job (für [cancel]). */
    private val active = AtomicReference<Job?>(null)

    /** Zielpfad und erwartete Größe eines Cloud-Originals im Cache. */
    private class Plan(val mediaId: String, val target: File, val expectedSize: Long)

    private sealed interface Source {
        val mime: String?
        val isVideo: Boolean

        class Local(val uri: Uri, override val mime: String?, override val isVideo: Boolean) : Source
        class Cloud(val plan: Plan, override val mime: String?, override val isVideo: Boolean) : Source
    }

    override fun cancel() {
        active.get()?.cancel()
    }

    // ---- Vorabprüfung ----

    override suspend fun checkShare(items: List<GalleryItem>): ShareCheck {
        if (items.size > SharePolicy.MAX_ITEMS) return ShareCheck.TooMany(items.size, SharePolicy.MAX_ITEMS)
        return try {
            withContext(Dispatchers.IO) {
                val sources = resolve(items).first
                val missing = sources.filterIsInstance<Source.Cloud>()
                    .distinctBy { it.plan.mediaId }
                    .filter { !cache.isComplete(it.plan.target, it.plan.expectedSize) }
                SharePolicy.decide(
                    totalItems = items.size,
                    downloadSizes = missing.map { it.plan.expectedSize },
                    anyVideoDownload = missing.any { it.isVideo },
                    usableBytes = context.cacheDir.usableSpace,
                    shareable = sources.size,
                )
            }
        } catch (e: CancellationException) {
            throw e
        } catch (e: Exception) {
            if (BuildConfig.DEBUG) Log.w(TAG, "Vorabprüfung fehlgeschlagen", e)
            ShareCheck.Ok(0, 0L)
        }
    }

    // ---- Vorbereiten ----

    override suspend fun prepareShare(items: List<GalleryItem>): ShareResult {
        if (items.isEmpty()) return ShareResult.Failed(ShareFailure.NOTHING_TO_SHARE)
        if (items.size > SharePolicy.MAX_ITEMS) return ShareResult.Failed(ShareFailure.TOO_MANY)
        val caller = currentCoroutineContext()
        // Eigener Job unterhalb des Aufrufers: cancel() beendet nur das Vorbereiten, nicht den Aufrufer
        val job = Job(caller[Job])
        active.set(job)
        return try {
            withContext(Dispatchers.IO + job) { prepare(items) }
        } catch (e: CancellationException) {
            if (caller.isActive) ShareResult.Cancelled else throw e
        } catch (e: Exception) {
            if (BuildConfig.DEBUG) Log.w(TAG, "Teilen fehlgeschlagen", e)
            val needed = (e as? NotEnoughSpaceException)?.neededBytes ?: 0L
            ShareResult.Failed(SharePolicy.classify(e), e, needed)
        } finally {
            active.compareAndSet(job, null)
            job.cancel()
            _progress.value = null
        }
    }

    private suspend fun prepare(items: List<GalleryItem>): ShareResult {
        cache.cleanup()
        val (sources, skipped) = resolve(items)
        if (sources.isEmpty()) return ShareResult.Failed(ShareFailure.NOTHING_TO_SHARE)

        val clouds = sources.filterIsInstance<Source.Cloud>().distinctBy { it.plan.mediaId }
        val missing = clouds.filter { !cache.isComplete(it.plan.target, it.plan.expectedSize) }
        val needed = missing.sumOf { it.plan.expectedSize.coerceAtLeast(0L) }
        if (clouds.isNotEmpty()) {
            // Platz schaffen: Cache unter die Obergrenze (die für dieses Teilen nötigen Dateien bleiben) und prüfen
            cache.trim((SharePolicy.MAX_CACHE_BYTES - needed).coerceAtLeast(0L), clouds.map { it.plan.target }.toSet())
            val usable = context.cacheDir.usableSpace
            if (needed > 0L && needed + SharePolicy.SPACE_RESERVE > usable) throw NotEnoughSpaceException(needed, usable)
        }

        val uris = ArrayList<Uri>(sources.size)
        val types = ArrayList<Pair<String?, Boolean>>(sources.size)
        var index = 0
        for (source in sources) {
            when (source) {
                is Source.Local -> uris.add(source.uri)
                is Source.Cloud -> {
                    val plan = source.plan
                    val file = cache.existing(plan.target, plan.expectedSize) ?: run {
                        index++
                        ensureDownloaded(plan, index, missing.size.coerceAtLeast(index))
                    }
                    uris.add(FileProvider.getUriForFile(context, authority(), file))
                }
            }
            types.add(source.mime to source.isVideo)
        }
        val intent = buildIntent(uris, ShareMime.commonOf(types))
        if (clouds.isNotEmpty()) scheduleCleanup()
        return ShareResult.Ready(intent, uris.size, skipped)
    }

    /**
     * Wählt je Element die Quelle: lokale URI, wenn lesbar; sonst Cloud-Original (Download); sonst übersprungen.
     * Liefert die Quellen in Eingabereihenfolge und die Zahl übersprungener Elemente.
     */
    private suspend fun resolve(items: List<GalleryItem>): Pair<List<Source>, Int> {
        val sources = ArrayList<Source>(items.size)
        var skipped = 0
        for (item in items) {
            val local = item.contentUri
            val cloudId = item.cloudId
            when {
                local != null && isReadable(local) -> sources.add(Source.Local(Uri.parse(local), item.mimeType, item.isVideo))
                cloudId != null -> sources.add(Source.Cloud(planFor(cloudId), item.mimeType, item.isVideo))
                else -> skipped++ // lokal nicht (mehr) lesbar und nicht in der Cloud
            }
        }
        return sources to skipped
    }

    /** Lässt sich die lokale URI wirklich öffnen? (gelöscht, im Papierkorb, Berechtigung weg → nein) */
    private fun isReadable(uriString: String): Boolean {
        val uri = try {
            Uri.parse(uriString)
        } catch (_: Exception) {
            return false
        }
        // Nur content://: file:// würde beim Weitergeben eine FileUriExposedException auslösen
        if (!ShareUris.isShareableScheme(uri.scheme)) return false
        return try {
            context.contentResolver.openAssetFileDescriptor(uri, "r")?.use { true } ?: false
        } catch (_: Exception) {
            false
        }
    }

    private suspend fun planFor(mediaId: String): Plan {
        val dao = db.cloudMediaDao()
        val entity = dao.get(mediaId)
        val sources = dao.sourcesOf(mediaId)
        val primary = sources.firstOrNull { it.isPrimary } ?: sources.firstOrNull()
        val name = FileNames.forMedia(primary?.originalFilename, mediaId, entity?.fileExt, entity?.mimeType)
        return Plan(mediaId, cache.fileFor(mediaId, name), entity?.size ?: 0L)
    }

    /** Authority wie im Manifest: "${applicationId}.share" (Debug-Build mit Suffix). */
    private fun authority(): String = context.packageName + ".share"

    private suspend fun ensureDownloaded(plan: Plan, index: Int, total: Int): File {
        cache.existing(plan.target, plan.expectedSize)?.let { return it }
        return downloadLock.withLock {
            val again = cache.existing(plan.target, plan.expectedSize)
            again ?: download(plan, index, total)
        }
    }

    private suspend fun download(plan: Plan, index: Int, total: Int): File {
        val target = plan.target
        val expectedSize = plan.expectedSize
        _progress.value = ShareProgress(index, total, 0L, expectedSize)
        val response = apiClient.call { original(plan.mediaId) }
        if (!response.isSuccessful) throw response.toApiException()
        val body = response.body() ?: throw IOException("Empty response from server")
        val declared = body.contentLength() // -1 = unbekannt
        // Soll-Größe: die gespeicherte, sonst die vom Server angekündigte
        val wanted = if (expectedSize > 0L) expectedSize else maxOf(declared, 0L)
        target.parentFile?.mkdirs()
        val part = cache.partFor(target)
        var finished = false
        try {
            body.runCancellable {
                body.byteStream().use { input ->
                    part.outputStream().use { output ->
                        val buffer = ByteArray(BUFFER_SIZE)
                        var done = 0L
                        var reported = 0L
                        while (true) {
                            val n = input.read(buffer)
                            if (n < 0) break
                            output.write(buffer, 0, n)
                            done += n
                            if (done - reported >= REPORT_STEP) {
                                reported = done
                                _progress.value = ShareProgress(index, total, done, wanted)
                            }
                        }
                    }
                }
            }
            if (wanted > 0L && part.length() != wanted) {
                throw IOException("Download incomplete (${part.length()} of $wanted bytes)")
            }
            if (target.exists() && !target.delete()) throw IOException("Target file cannot be replaced")
            if (!part.renameTo(target)) throw IOException("File could not be stored")
            finished = true
        } finally {
            if (!finished) part.delete()
        }
        _progress.value = ShareProgress(index, total, wanted, wanted)
        return target
    }

    private fun buildIntent(uris: List<Uri>, mime: String): Intent {
        val send = if (uris.size == 1) {
            Intent(Intent.ACTION_SEND).putExtra(Intent.EXTRA_STREAM, uris[0])
        } else {
            Intent(Intent.ACTION_SEND_MULTIPLE).putParcelableArrayListExtra(Intent.EXTRA_STREAM, ArrayList(uris))
        }
        send.type = mime
        // ClipData mit echten MIME-Typen (Vorschau im Teilen-Dialog); die Berechtigungen laufen über die ClipData-URIs
        val clip = try {
            ClipData.newUri(context.contentResolver, CLIP_LABEL, uris[0])
        } catch (_: Exception) {
            ClipData.newRawUri(CLIP_LABEL, uris[0])
        }
        for (i in 1 until uris.size) clip.addItem(ClipData.Item(uris[i]))
        send.clipData = clip
        send.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
        val chooser = Intent.createChooser(send, context.getString(R.string.share_chooser_title))
        chooser.clipData = clip
        chooser.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
        return chooser
    }

    /** Aufräumen auch ohne weiteres Teilen: einmal nach Ablauf der Aufbewahrung (der letzte Auftrag ersetzt den alten). */
    private fun scheduleCleanup() {
        try {
            val request = OneTimeWorkRequest.Builder(ShareCleanupWorker::class.java)
                .setInitialDelay(ShareCache.MAX_AGE_MILLIS + TimeUnit.MINUTES.toMillis(5), TimeUnit.MILLISECONDS)
                .build()
            WorkManager.getInstance(context).enqueueUniqueWork(ShareCleanupWorker.UNIQUE_NAME, ExistingWorkPolicy.REPLACE, request)
        } catch (e: Exception) {
            if (BuildConfig.DEBUG) Log.w(TAG, "Aufräum-Job nicht geplant", e)
        }
    }

    private companion object {
        const val TAG = "PolderShare"
        const val CLIP_LABEL = "Polder"
        const val BUFFER_SIZE = 64 * 1024
        const val REPORT_STEP = 256L * 1024
    }
}
