package com.lumamedien.polder.data.files

import android.content.ContentValues
import android.content.Context
import android.net.Uri
import android.os.Environment
import android.provider.MediaStore
import androidx.core.content.FileProvider
import androidx.work.ExistingWorkPolicy
import androidx.work.OneTimeWorkRequest
import androidx.work.WorkManager
import com.lumamedien.polder.data.remote.toApiException
import com.lumamedien.polder.data.share.NotEnoughSpaceException
import com.lumamedien.polder.data.share.ShareCache
import com.lumamedien.polder.data.share.ShareCleanupWorker
import com.lumamedien.polder.data.share.SharePolicy
import com.lumamedien.polder.util.FileNames
import com.lumamedien.polder.util.runCancellable
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import okhttp3.ResponseBody
import retrofit2.Response
import java.io.File
import java.io.IOException
import java.util.concurrent.TimeUnit
import javax.inject.Inject
import javax.inject.Singleton

/**
 * Geladene Dateien (Dateien der Cloud, Ordner-ZIPs, Dateien aus Geräte-Backups) im App-Cache: `cacheDir/files/<Schlüssel>/<Name>`.
 * Dieselbe Ablage wie beim Teilen von Fotos ([ShareCache]): erst `<Name>.part`, dann umbenannt (eine Datei ohne `.part`
 * ist vollständig), Aufräumen nach 24 h und nach Größe (2 GiB). Freigabe an andere Apps über den FileProvider
 * (Authority `<Paketname>.share`, `res/xml/share_paths.xml`); „Herunterladen“ kopiert nach `Downloads` (MediaStore).
 */
@Singleton
class CacheDownloads @Inject constructor(@ApplicationContext private val context: Context) {

    private val cache = ShareCache(File(context.cacheDir, DIR))

    fun targetFor(key: String, name: String): File = cache.fileFor(key, name)

    /** Bereits vollständig geladene Datei (bekommt einen neuen Zeitstempel) oder null. */
    fun existing(target: File, expectedSize: Long): File? = cache.existing(target, expectedSize)

    /** Vor dem Laden: Cache aufräumen und prüfen, ob [neededBytes] Platz haben ([NotEnoughSpaceException]). */
    fun prepare(neededBytes: Long) {
        cache.cleanup()
        cache.trim((SharePolicy.MAX_CACHE_BYTES - neededBytes.coerceAtLeast(0L)).coerceAtLeast(0L))
        val usable = context.cacheDir.usableSpace
        if (neededBytes > 0L && neededBytes + SharePolicy.SPACE_RESERVE > usable) throw NotEnoughSpaceException(neededBytes, usable)
    }

    /**
     * Schreibt den Antwortstrom nach [target] (erst `.part`, dann umbenannt). [expectedSize] > 0 wird geprüft, 0 = unbekannt
     * (z. B. ZIP). Abbrechbar: bei Abbruch der Coroutine wird der Strom sofort geschlossen und die Teildatei gelöscht.
     */
    suspend fun write(
        response: Response<ResponseBody>,
        target: File,
        expectedSize: Long,
        onProgress: (done: Long, total: Long) -> Unit,
    ): File {
        if (!response.isSuccessful) throw response.toApiException()
        val body = response.body() ?: throw IOException("Empty response from server")
        val wanted = if (expectedSize > 0L) expectedSize else maxOf(body.contentLength(), 0L)
        target.parentFile?.mkdirs()
        val part = cache.partFor(target)
        var finished = false
        try {
            withContext(Dispatchers.IO) {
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
                                    onProgress(done, wanted)
                                }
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
        onProgress(wanted, wanted)
        scheduleCleanup()
        return target
    }

    /** `content://`-URI für andere Apps (Öffnen, Teilen). */
    fun uriFor(file: File): Uri = FileProvider.getUriForFile(context, context.packageName + ".share", file)

    /** Kopiert die Datei nach `Downloads` (MediaStore.Downloads; bei gleichem Namen vergibt Android „Name (1)“). */
    fun saveToDownloads(source: File, displayName: String, mime: String): Uri {
        val resolver = context.contentResolver
        val values = ContentValues().apply {
            put(MediaStore.Downloads.DISPLAY_NAME, FileNames.safe(displayName))
            put(MediaStore.Downloads.MIME_TYPE, mime)
            put(MediaStore.Downloads.RELATIVE_PATH, Environment.DIRECTORY_DOWNLOADS)
            put(MediaStore.Downloads.IS_PENDING, 1)
        }
        val uri = resolver.insert(MediaStore.Downloads.EXTERNAL_CONTENT_URI, values)
            ?: throw IOException("Download could not be created")
        try {
            val out = resolver.openOutputStream(uri) ?: throw IOException("Download could not be written")
            out.use { output -> source.inputStream().use { input -> input.copyTo(output) } }
            val done = ContentValues().apply { put(MediaStore.Downloads.IS_PENDING, 0) }
            resolver.update(uri, done, null, null)
            return uri
        } catch (e: Exception) {
            runCatching { resolver.delete(uri, null, null) }
            throw e
        }
    }

    /** Aufräumen auch ohne weiteren Download: einmal nach Ablauf der Aufbewahrung (der letzte Auftrag ersetzt den alten). */
    private fun scheduleCleanup() {
        try {
            val request = OneTimeWorkRequest.Builder(ShareCleanupWorker::class.java)
                .setInitialDelay(ShareCache.MAX_AGE_MILLIS + TimeUnit.MINUTES.toMillis(5), TimeUnit.MILLISECONDS)
                .build()
            WorkManager.getInstance(context).enqueueUniqueWork(ShareCleanupWorker.UNIQUE_NAME, ExistingWorkPolicy.REPLACE, request)
        } catch (_: Exception) {
            // Aufräumen passiert spätestens beim nächsten Download
        }
    }

    companion object {
        /** Unterordner von `cacheDir` (siehe `res/xml/share_paths.xml`). */
        const val DIR = "files"
        private const val BUFFER_SIZE = 64 * 1024
        private const val REPORT_STEP = 256L * 1024
    }
}
