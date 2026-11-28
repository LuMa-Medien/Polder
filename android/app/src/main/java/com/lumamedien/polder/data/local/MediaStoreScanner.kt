package com.lumamedien.polder.data.local

import android.content.ContentUris
import android.content.Context
import android.database.Cursor
import android.provider.MediaStore
import androidx.room.withTransaction
import com.lumamedien.polder.data.db.KvKeys
import com.lumamedien.polder.data.db.KvStore
import com.lumamedien.polder.data.db.PolderDatabase
import com.lumamedien.polder.data.preview.PreviewStore
import com.lumamedien.polder.data.rules.RulesRepository
import com.lumamedien.polder.data.rules.SourceRuleEngine
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.ensureActive
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.withContext
import javax.inject.Inject
import javax.inject.Singleton
import kotlin.coroutines.coroutineContext

/** Ergebnis eines Scans. */
data class ScanResult(val upserted: Int, val deleted: Int, val fullScan: Boolean)

/**
 * Liest Bilder + Videos aus MediaStore (alle externen Volumes); mit „Zugriff auf alle Dateien“ zusätzlich die
 * Insta360-Originale (.insv/.insp, LRV nur mit zugehörigem Original, [Insta360Files]).
 * - Inkrementell über GENERATION_MODIFIED (neue/geänderte Zeilen).
 * - Vollabgleich (alle 24 h bzw. 6 h im Vordergrund, nach Berechtigungs-/Volume-/MediaStore-Wechsel):
 *   liest ALLE Zeilen ohne Generationsfilter und ergänzt Übersehenes; entfernt nur Zeilen eingebundener Volumes.
 * - [checkDeleted]: zusätzlich Löschabgleich (nach Lösch-Benachrichtigungen des ContentObservers, M8).
 * In der Cloud wird dadurch NICHTS gelöscht (Entscheidung F-10). Logik: [ScanLogic].
 */
@Singleton
class MediaStoreScanner @Inject constructor(
    @ApplicationContext private val context: Context,
    private val db: PolderDatabase,
    private val kv: KvStore,
    private val rules: RulesRepository,
    private val opener: MediaOpener,
    private val previewStore: PreviewStore,
) {
    private val mutex = Mutex()

    /** Vollabgleich fällig (älter als [maxAgeMillis])? */
    suspend fun isFullScanDue(maxAgeMillis: Long = FULL_SCAN_INTERVAL): Boolean {
        val last = kv.getLong(KvKeys.MEDIASTORE_FULL_SCAN_AT) ?: 0L
        return System.currentTimeMillis() - last > maxAgeMillis
    }

    suspend fun scan(full: Boolean = false, checkDeleted: Boolean = false): ScanResult = mutex.withLock {
        withContext(Dispatchers.IO) { scanLocked(full, checkDeleted) }
    }

    private suspend fun scanLocked(requestedFull: Boolean, checkDeleted: Boolean): ScanResult {
        if (!opener.hasMediaPermission()) return ScanResult(0, 0, false)
        val version = MediaStore.getVersion(context)
        val volumes = MediaStore.getExternalVolumeNames(context)
        val access = opener.access()
        val storedVersion = kv.get(KvKeys.MEDIASTORE_VERSION)
        val storedAccess = kv.get(KvKeys.MEDIASTORE_ACCESS)
        val storedVolumes = kv.get(KvKeys.MEDIASTORE_VOLUMES)

        val full = ScanLogic.needsFullScan(requestedFull, storedVersion, version, storedAccess, access, storedVolumes, volumes)
        if (ScanLogic.resetGenerations(storedVersion, version, storedAccess, access)) {
            kv.deletePrefix(KvKeys.MEDIASTORE_GEN_PREFIX)
        }
        if (ScanLogic.locationGranted(storedAccess, access)) {
            // Original jetzt lesbar → geschwärzt gehashte, noch nicht verknüpfte Dateien neu hashen (N4)
            db.localMediaDao().resetRedactedHashes()
        }

        val selection = mediaSelection(access.allFiles)
        var deleted = 0
        if (full || checkDeleted) deleted = removeVanished(volumes, selection)
        var upserted = 0
        val engine = rules.engine()
        for (volume in volumes) {
            coroutineContext.ensureActive()
            upserted += scanVolume(volume, full, engine, selection)
        }
        // Erst nach erfolgreichem Lauf merken (Abbruch → beim nächsten Mal wieder voll)
        kv.put(KvKeys.MEDIASTORE_VERSION, version)
        kv.put(KvKeys.MEDIASTORE_ACCESS, access.signature)
        kv.put(KvKeys.MEDIASTORE_VOLUMES, ScanLogic.volumesKey(volumes))
        if (full) kv.putLong(KvKeys.MEDIASTORE_FULL_SCAN_AT, System.currentTimeMillis())
        return ScanResult(upserted, deleted, full)
    }

    /** Entfernt local_media-Zeilen eingebundener Volumes, die es im MediaStore nicht mehr gibt. */
    private suspend fun removeVanished(volumes: Set<String>, selection: String): Int {
        val present = HashSet<Long>()
        for (volume in volumes) {
            context.contentResolver.query(
                MediaStore.Files.getContentUri(volume),
                arrayOf(MediaStore.MediaColumns._ID),
                selection,
                null,
                null,
            )?.use { c ->
                val idCol = c.getColumnIndexOrThrow(MediaStore.MediaColumns._ID)
                while (c.moveToNext()) present.add(c.getLong(idCol))
            } ?: return 0 // Abfrage nicht möglich → lieber nichts löschen
        }
        val dao = db.localMediaDao()
        val known = if (volumes.isEmpty()) emptyList() else dao.idsOnVolumes(volumes.toList())
        val gone = ScanLogic.vanished(known, present)
        if (gone.isNotEmpty()) {
            dao.deleteIds(gone)
            gone.forEach { previewStore.deleteLocalThumb(it) }
        }
        return gone.size
    }

    private suspend fun scanVolume(volume: String, full: Boolean, engine: SourceRuleEngine, selectionBase: String): Int {
        val genKey = KvKeys.MEDIASTORE_GEN_PREFIX + volume
        val lastGen = kv.getLong(genKey) ?: 0L
        var maxGen = lastGen
        var count = 0
        val selection = if (full) selectionBase else "$selectionBase AND ${MediaStore.MediaColumns.GENERATION_MODIFIED} > ?"
        val args = if (full) null else arrayOf(lastGen.toString())
        val cursor = context.contentResolver.query(
            MediaStore.Files.getContentUri(volume),
            PROJECTION,
            selection,
            args,
            "${MediaStore.MediaColumns.GENERATION_MODIFIED} ASC",
        ) ?: return 0
        cursor.use { c ->
            val cols = Columns(c)
            val batch = ArrayList<MediaStoreRow>(BATCH)
            while (c.moveToNext()) {
                val row = cols.read(c, volume) ?: continue
                if (row.generation > maxGen) maxGen = row.generation
                // Proxy-Video der Kamera nur zusammen mit seinem Original sichern
                if (Insta360Files.isProxy(row.displayName) && !hasCameraOriginal(volume, row)) continue
                batch.add(row)
                if (batch.size >= BATCH) {
                    count += persist(batch, engine)
                    batch.clear()
                    // Beim Vollabgleich ist die Reihenfolge ebenfalls nach Generation → Zwischenstand gültig
                    kv.putLong(genKey, maxGen)
                    coroutineContext.ensureActive()
                }
            }
            if (batch.isNotEmpty()) count += persist(batch, engine)
        }
        kv.putLong(genKey, maxGen)
        return count
    }

    /** Liegt das Original (.insv) zu einem Proxy-Video (.lrv) im selben Ordner? */
    private fun hasCameraOriginal(volume: String, row: MediaStoreRow): Boolean {
        val pattern = Insta360Files.originalPatternFor(row.displayName) ?: return false
        val sel = StringBuilder("${MediaStore.MediaColumns.DISPLAY_NAME} LIKE ? ESCAPE '\\'")
        val args = arrayListOf(pattern)
        val path = row.relativePath
        if (path != null) {
            sel.append(" AND ${MediaStore.MediaColumns.RELATIVE_PATH} = ?")
            args.add(path)
        }
        return try {
            context.contentResolver.query(MediaStore.Files.getContentUri(volume), arrayOf(MediaStore.MediaColumns._ID), sel.toString(), args.toTypedArray(), null)
                ?.use { it.moveToFirst() } ?: false
        } catch (_: RuntimeException) {
            false
        }
    }

    /** Schreibt nur neue/geänderte Zeilen. */
    private suspend fun persist(rows: List<MediaStoreRow>, engine: SourceRuleEngine): Int {
        val dao = db.localMediaDao()
        val existing = dao.getMany(rows.map { it.id }).associateBy { it.mediastoreId }
        val now = System.currentTimeMillis()
        val entities = rows.mapNotNull { r ->
            val cat = rules.categorizeLocal(engine, r.relativePath, r.bucket, r.owner, r.displayName)
            ScanLogic.merge(existing[r.id], r, cat, now)
        }
        if (entities.isEmpty()) return 0
        db.withTransaction { dao.upsert(entities) }
        // Inhalt geändert → alte lokale Vorschau verwerfen
        entities.filter { e ->
            val old = existing[e.mediastoreId] ?: return@filter false
            (old.sha256 != null && e.sha256 == null) || old.size != e.size || old.dateModified != e.dateModified
        }.forEach { previewStore.deleteLocalThumb(it.mediastoreId) }
        return entities.size
    }

    private class Columns(c: Cursor) {
        val id = c.getColumnIndexOrThrow(MediaStore.MediaColumns._ID)
        val mediaType = c.getColumnIndexOrThrow(MediaStore.Files.FileColumns.MEDIA_TYPE)
        val volume = c.getColumnIndexOrThrow(MediaStore.MediaColumns.VOLUME_NAME)
        val relativePath = c.getColumnIndexOrThrow(MediaStore.MediaColumns.RELATIVE_PATH)
        val bucket = c.getColumnIndexOrThrow(MediaStore.MediaColumns.BUCKET_DISPLAY_NAME)
        val owner = c.getColumnIndexOrThrow(MediaStore.MediaColumns.OWNER_PACKAGE_NAME)
        val displayName = c.getColumnIndexOrThrow(MediaStore.MediaColumns.DISPLAY_NAME)
        val mime = c.getColumnIndexOrThrow(MediaStore.MediaColumns.MIME_TYPE)
        val size = c.getColumnIndexOrThrow(MediaStore.MediaColumns.SIZE)
        val dateTaken = c.getColumnIndexOrThrow(MediaStore.MediaColumns.DATE_TAKEN)
        val dateAdded = c.getColumnIndexOrThrow(MediaStore.MediaColumns.DATE_ADDED)
        val dateModified = c.getColumnIndexOrThrow(MediaStore.MediaColumns.DATE_MODIFIED)
        val generation = c.getColumnIndexOrThrow(MediaStore.MediaColumns.GENERATION_MODIFIED)
        val width = c.getColumnIndexOrThrow(MediaStore.MediaColumns.WIDTH)
        val height = c.getColumnIndexOrThrow(MediaStore.MediaColumns.HEIGHT)
        val orientation = c.getColumnIndexOrThrow(MediaStore.MediaColumns.ORIENTATION)
        val duration = c.getColumnIndexOrThrow(MediaStore.MediaColumns.DURATION)
        val favorite = c.getColumnIndexOrThrow(MediaStore.MediaColumns.IS_FAVORITE)

        fun read(c: Cursor, fallbackVolume: String): MediaStoreRow? {
            val mediaId = c.getLong(id)
            val type = c.getInt(mediaType)
            val name = c.getStringOrNull(displayName) ?: "IMG_$mediaId"
            // Insta360-Originale führt der MediaStore nicht als Bild/Video (nur mit Zugriff auf alle Dateien sichtbar)
            val camera = type != MediaStore.Files.FileColumns.MEDIA_TYPE_IMAGE &&
                type != MediaStore.Files.FileColumns.MEDIA_TYPE_VIDEO && Insta360Files.isCamera360(name)
            val isVideo = if (camera) Insta360Files.isVideo(name) else type == MediaStore.Files.FileColumns.MEDIA_TYPE_VIDEO
            if (!camera && !isVideo && type != MediaStore.Files.FileColumns.MEDIA_TYPE_IMAGE) return null
            val vol = c.getStringOrNull(volume) ?: fallbackVolume
            val base = when {
                camera -> MediaStore.Files.getContentUri(vol)
                isVideo -> MediaStore.Video.Media.getContentUri(vol)
                else -> MediaStore.Images.Media.getContentUri(vol)
            }
            return MediaStoreRow(
                id = mediaId,
                volume = vol,
                uri = ContentUris.withAppendedId(base, mediaId).toString(),
                isVideo = isVideo,
                relativePath = c.getStringOrNull(relativePath),
                bucket = c.getStringOrNull(bucket),
                owner = c.getStringOrNull(owner),
                displayName = name,
                mime = if (camera) Insta360Files.mimeType(name) else c.getStringOrNull(mime),
                size = c.getLongOrNull(size) ?: 0L,
                dateTaken = c.getLongOrNull(dateTaken)?.takeIf { it > 0 },
                dateAdded = c.getLongOrNull(dateAdded) ?: 0L,
                dateModified = c.getLongOrNull(dateModified) ?: 0L,
                generation = c.getLongOrNull(generation) ?: 0L,
                width = c.getIntOrNull(width)?.takeIf { it > 0 },
                height = c.getIntOrNull(height)?.takeIf { it > 0 },
                orientation = c.getIntOrNull(orientation),
                duration = c.getLongOrNull(duration)?.takeIf { it > 0 },
                favorite = (c.getIntOrNull(favorite) ?: 0) == 1,
            )
        }
    }

    companion object {
        private const val BATCH = 500
        const val FULL_SCAN_INTERVAL = 24L * 60 * 60 * 1000

        private val MEDIA_SELECTION =
            "(${MediaStore.Files.FileColumns.MEDIA_TYPE} = ${MediaStore.Files.FileColumns.MEDIA_TYPE_IMAGE} OR " +
                "${MediaStore.Files.FileColumns.MEDIA_TYPE} = ${MediaStore.Files.FileColumns.MEDIA_TYPE_VIDEO})"

        /** Mit „Zugriff auf alle Dateien“ zusätzlich die Insta360-Originale. */
        private fun mediaSelection(allFiles: Boolean): String = if (!allFiles) {
            MEDIA_SELECTION
        } else {
            "($MEDIA_SELECTION OR " + Insta360Files.selection(
                MediaStore.Files.FileColumns.MEDIA_TYPE,
                MediaStore.MediaColumns.DISPLAY_NAME,
                MediaStore.Files.FileColumns.MEDIA_TYPE_IMAGE,
                MediaStore.Files.FileColumns.MEDIA_TYPE_VIDEO,
            ) + ")"
        }

        private val PROJECTION = arrayOf(
            MediaStore.MediaColumns._ID,
            MediaStore.Files.FileColumns.MEDIA_TYPE,
            MediaStore.MediaColumns.VOLUME_NAME,
            MediaStore.MediaColumns.RELATIVE_PATH,
            MediaStore.MediaColumns.BUCKET_DISPLAY_NAME,
            MediaStore.MediaColumns.OWNER_PACKAGE_NAME,
            MediaStore.MediaColumns.DISPLAY_NAME,
            MediaStore.MediaColumns.MIME_TYPE,
            MediaStore.MediaColumns.SIZE,
            MediaStore.MediaColumns.DATE_TAKEN,
            MediaStore.MediaColumns.DATE_ADDED,
            MediaStore.MediaColumns.DATE_MODIFIED,
            MediaStore.MediaColumns.GENERATION_MODIFIED,
            MediaStore.MediaColumns.WIDTH,
            MediaStore.MediaColumns.HEIGHT,
            MediaStore.MediaColumns.ORIENTATION,
            MediaStore.MediaColumns.DURATION,
            MediaStore.MediaColumns.IS_FAVORITE,
        )
    }
}

internal fun Cursor.getStringOrNull(index: Int): String? = if (isNull(index)) null else getString(index)
internal fun Cursor.getLongOrNull(index: Int): Long? = if (isNull(index)) null else getLong(index)
internal fun Cursor.getIntOrNull(index: Int): Int? = if (isNull(index)) null else getInt(index)
