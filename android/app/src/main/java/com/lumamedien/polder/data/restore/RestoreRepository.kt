package com.lumamedien.polder.data.restore

import android.content.ContentUris
import android.content.ContentValues
import android.content.Context
import android.content.Intent
import android.media.MediaScannerConnection
import android.net.Uri
import android.os.Environment
import android.provider.MediaStore
import android.provider.Settings
import com.lumamedien.polder.data.backup.Sha256
import com.lumamedien.polder.data.db.CloudMediaEntity
import com.lumamedien.polder.data.db.PolderDatabase
import com.lumamedien.polder.data.db.RestoreQueueEntity
import com.lumamedien.polder.data.local.MediaStoreScanner
import com.lumamedien.polder.data.remote.ApiClient
import com.lumamedien.polder.data.remote.toApiException
import com.lumamedien.polder.data.work.WorkScheduler
import com.lumamedien.polder.util.FileNames
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.withContext
import java.io.File
import java.io.IOException
import java.security.DigestInputStream
import java.security.MessageDigest
import java.time.Instant
import java.time.ZoneOffset
import javax.inject.Inject
import javax.inject.Singleton

/** Ergebnis für ein Medium. */
sealed interface RestoreResult {
    data class Saved(val uri: Uri?) : RestoreResult

    /** Gleiche Datei (gleicher Hash) ist schon auf dem Gerät. */
    data object AlreadyOnDevice : RestoreResult
    data class Failed(val message: String) : RestoreResult
}

/**
 * „Auf Gerät speichern“: Original laden (Streaming in Datei, Hash prüfen) und an den Originalort
 * (primäre Herkunft) zurückschreiben – siehe [RestorePathResolver]. Warteschlange in restore_queue,
 * abgearbeitet vom RestoreWorker.
 */
@Singleton
class RestoreRepository @Inject constructor(
    @ApplicationContext private val context: Context,
    private val db: PolderDatabase,
    private val apiClient: ApiClient,
    private val scanner: MediaStoreScanner,
    private val scheduler: WorkScheduler,
) {
    val pendingCount: Flow<Int> = db.restoreDao().observePendingCount()
    val failed: Flow<List<RestoreQueueEntity>> = db.restoreDao().observeFailed()

    fun isExternalStorageManager(): Boolean = Environment.isExternalStorageManager()

    /** Intent für „Zugriff auf alle Dateien“ (optional, nur fürs Zurückspielen nach Android/media/…). */
    fun manageAllFilesIntent(): Intent =
        Intent(Settings.ACTION_MANAGE_APP_ALL_FILES_ACCESS_PERMISSION, Uri.parse("package:${context.packageName}"))

    suspend fun enqueue(mediaIds: List<String>) {
        if (mediaIds.isEmpty()) return
        val now = System.currentTimeMillis()
        db.restoreDao().enqueue(mediaIds.distinct().map { RestoreQueueEntity(it, STATE_PENDING, null, now) })
        scheduler.restoreNow()
    }

    /** Alle Cloud-Medien (nicht im Papierkorb), die nicht auf dem Gerät liegen. */
    suspend fun enqueueAllMissing(): Int {
        val ids = db.cloudMediaDao().idsWithoutLocalCopy()
        enqueue(ids)
        return ids.size
    }

    suspend fun clearFinished() = db.restoreDao().clearFinished()

    suspend fun restoreOne(mediaId: String): RestoreResult = withContext(Dispatchers.IO) {
        val cloudDao = db.cloudMediaDao()
        val localDao = db.localMediaDao()
        val media = cloudDao.get(mediaId) ?: return@withContext RestoreResult.Failed("Unknown media item")
        val knownLocal = (localDao.byCloudId(mediaId) + localDao.bySha(media.sha256)).distinctBy { it.mediastoreId }
        if (knownLocal.isNotEmpty()) {
            // Nur „schon auf dem Gerät“, wenn die Datei wirklich noch existiert (Zeile kann veraltet sein, M8)
            val gone = knownLocal.filter { !existsInMediaStore(Uri.parse(it.contentUri)) }
            if (gone.size < knownLocal.size) return@withContext RestoreResult.AlreadyOnDevice
            localDao.deleteIds(gone.map { it.mediastoreId })
        }
        val sources = cloudDao.sourcesOf(mediaId).map {
            RestoreSource(it.origin, it.relativePath, it.bucketDisplayName, it.originalFilename, it.takeoutAlbum, it.isPrimary)
        }
        val album = db.albumDao().albumsOf(mediaId).firstOrNull()?.title
        val year = Instant.ofEpochMilli(media.localSortMillis).atOffset(ZoneOffset.UTC).year
        val plan = RestorePathResolver.plan(
            RestoreInput(
                mediaId = mediaId,
                isVideo = media.mediaType == "video",
                fileExt = media.fileExt,
                sources = sources,
                albumTitle = album,
                takenYear = year,
                isExternalStorageManager = isExternalStorageManager(),
            ),
        )
        val tmp = download(media)
        try {
            val result = when (val target = plan.target) {
                is RestoreTarget.MediaStoreTarget -> writeViaMediaStore(media, target, plan.displayName, tmp)
                is RestoreTarget.DirectFile -> writeDirect(media, target, plan.displayName, tmp)
            }
            if (result is RestoreResult.Saved) {
                scanner.scan(full = false)
                result.uri?.let { uri ->
                    val id = try {
                        ContentUris.parseId(uri)
                    } catch (_: Exception) {
                        -1L
                    }
                    if (id >= 0) localDao.markRestored(id, media.sha256, media.id)
                }
            }
            result
        } finally {
            tmp.delete()
        }
    }

    /** Original streamend in eine temporäre Datei laden und SHA-256 prüfen. */
    private suspend fun download(media: CloudMediaEntity): File {
        val dir = File(context.cacheDir, "restore").apply { mkdirs() }
        val tmp = File(dir, FileNames.safeId(media.id) + ".part")
        val response = apiClient.api.original(media.id)
        if (!response.isSuccessful) throw response.toApiException()
        val body = response.body() ?: throw IOException("Empty response")
        val digest = MessageDigest.getInstance("SHA-256")
        body.byteStream().use { raw ->
            DigestInputStream(raw, digest).use { input ->
                tmp.outputStream().use { out -> input.copyTo(out, 256 * 1024) }
            }
        }
        val sha = Sha256.toHex(digest.digest())
        if (!sha.equals(media.sha256, ignoreCase = true)) {
            tmp.delete()
            throw IOException("Checksum of the original does not match")
        }
        return tmp
    }

    private fun collectionUri(c: TargetCollection): Uri = when (c) {
        TargetCollection.IMAGES -> MediaStore.Images.Media.getContentUri(MediaStore.VOLUME_EXTERNAL_PRIMARY)
        TargetCollection.VIDEO -> MediaStore.Video.Media.getContentUri(MediaStore.VOLUME_EXTERNAL_PRIMARY)
        TargetCollection.DOWNLOADS -> MediaStore.Downloads.getContentUri(MediaStore.VOLUME_EXTERNAL_PRIMARY)
        TargetCollection.FILES -> MediaStore.Files.getContentUri(MediaStore.VOLUME_EXTERNAL_PRIMARY)
    }

    /** Gibt es den MediaStore-Eintrag noch (nicht gelöscht/im Papierkorb)? Im Zweifel (Fehler) ja. */
    private fun existsInMediaStore(uri: Uri): Boolean = try {
        context.contentResolver.query(uri, arrayOf(MediaStore.MediaColumns._ID), null, null, null)?.use { it.moveToFirst() } ?: false
    } catch (_: SecurityException) {
        true
    } catch (_: IllegalArgumentException) {
        true // Volume (SD-Karte) gerade nicht eingebunden → Datei gilt als vorhanden
    }

    /** Existiert im Zielordner schon eine Datei dieses Namens? */
    private fun nameExists(relativePath: String, name: String): Boolean {
        val projection = arrayOf(MediaStore.MediaColumns._ID)
        val selection = "${MediaStore.MediaColumns.RELATIVE_PATH} = ? AND ${MediaStore.MediaColumns.DISPLAY_NAME} = ?"
        return context.contentResolver.query(
            MediaStore.Files.getContentUri(MediaStore.VOLUME_EXTERNAL_PRIMARY),
            projection, selection, arrayOf(relativePath, name), null,
        )?.use { it.moveToFirst() } ?: false
    }

    private suspend fun writeViaMediaStore(
        media: CloudMediaEntity,
        target: RestoreTarget.MediaStoreTarget,
        displayName: String,
        tmp: File,
    ): RestoreResult {
        return try {
            insertAndWrite(media, target, displayName, tmp)
        } catch (e: IllegalArgumentException) {
            // Ordner für diesen Typ nicht erlaubt → Ersatzordner
            val fallback = RestoreTarget.MediaStoreTarget(
                if (media.mediaType == "video") TargetCollection.VIDEO else TargetCollection.IMAGES,
                "Pictures/Polder/",
            )
            insertAndWrite(media, fallback, displayName, tmp)
        }
    }

    private suspend fun insertAndWrite(
        media: CloudMediaEntity,
        target: RestoreTarget.MediaStoreTarget,
        displayName: String,
        tmp: File,
    ): RestoreResult {
        val existingSameName = nameExists(target.relativePath, displayName)
        if (existingSameName) {
            // Gleicher Name: identischer Inhalt → überspringen, sonst „ (1)“ anhängen
            val local = db.localMediaDao().findByPathAndName(target.relativePath, displayName)
            if (local?.sha256 != null && local.sha256.equals(media.sha256, ignoreCase = true)) return RestoreResult.AlreadyOnDevice
        }
        val name = if (existingSameName) RestorePathResolver.uniqueName(displayName) { nameExists(target.relativePath, it) } else displayName
        val resolver = context.contentResolver
        val values = ContentValues().apply {
            put(MediaStore.MediaColumns.DISPLAY_NAME, name)
            put(MediaStore.MediaColumns.MIME_TYPE, media.mimeType)
            put(MediaStore.MediaColumns.RELATIVE_PATH, target.relativePath)
            put(MediaStore.MediaColumns.DATE_TAKEN, media.takenAt)
            put(MediaStore.MediaColumns.IS_PENDING, 1)
        }
        val uri = resolver.insert(collectionUri(target.collection), values)
            ?: return RestoreResult.Failed("File could not be created")
        try {
            resolver.openOutputStream(uri, "w")?.use { out ->
                tmp.inputStream().use { input -> input.copyTo(out, 256 * 1024) }
            } ?: throw IOException("No write access")
            val done = ContentValues().apply { put(MediaStore.MediaColumns.IS_PENDING, 0) }
            resolver.update(uri, done, null, null)
        } catch (e: Exception) {
            try {
                resolver.delete(uri, null, null)
            } catch (_: Exception) {
                // ignorieren
            }
            throw e
        }
        return RestoreResult.Saved(uri)
    }

    @Suppress("DEPRECATION")
    private fun writeDirect(media: CloudMediaEntity, target: RestoreTarget.DirectFile, displayName: String, tmp: File): RestoreResult {
        val root = Environment.getExternalStorageDirectory()
        val dir = File(root, target.relativePath)
        if (!dir.isDirectory && !dir.mkdirs()) return RestoreResult.Failed("Folder cannot be created: ${target.relativePath}")
        val existing = File(dir, displayName)
        if (existing.exists()) {
            val sha = try {
                existing.inputStream().use { Sha256.hex(it) }
            } catch (_: IOException) {
                null
            }
            if (sha != null && sha.equals(media.sha256, ignoreCase = true)) return RestoreResult.AlreadyOnDevice
        }
        val name = RestorePathResolver.uniqueName(displayName) { File(dir, it).exists() }
        val file = File(dir, name)
        tmp.inputStream().use { input -> file.outputStream().use { out -> input.copyTo(out, 256 * 1024) } }
        file.setLastModified(media.takenAt)
        MediaScannerConnection.scanFile(context, arrayOf(file.absolutePath), arrayOf(media.mimeType), null)
        return RestoreResult.Saved(null)
    }

    companion object {
        const val STATE_PENDING = "PENDING"
        const val STATE_DONE = "DONE"
        const val STATE_FAILED = "FAILED"
        const val STATE_SKIPPED = "SKIPPED"
    }
}
