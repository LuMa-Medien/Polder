package com.lumamedien.polder.provider

import android.content.ContentResolver
import android.content.Context
import android.content.Intent
import android.content.res.AssetFileDescriptor
import android.database.Cursor
import android.database.MatrixCursor
import android.graphics.Point
import android.os.Build
import android.os.Bundle
import android.os.CancellationSignal
import android.os.ParcelFileDescriptor
import android.provider.CloudMediaProvider
import android.provider.CloudMediaProviderContract
import android.provider.CloudMediaProviderContract.AlbumColumns
import android.provider.CloudMediaProviderContract.MediaCollectionInfo
import android.provider.CloudMediaProviderContract.MediaColumns
import android.provider.MediaStore
import androidx.annotation.RequiresApi
import com.lumamedien.polder.data.db.ProviderMediaRow
import com.lumamedien.polder.data.db.ProviderQueries
import com.lumamedien.polder.data.db.SqlQuery
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.delay
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch
import java.io.FileNotFoundException
import java.util.concurrent.atomic.AtomicBoolean

/**
 * EXPERIMENTELL (docs/KONZEPT.md 9.3, Aktivierung per adb siehe CLOUD_PICKER.md), in Debug und Release: Cloud-Medien in der
 * System-Bildauswahl (Android 13+).
 *
 * - Sammlungs-Kennung = Konto-Hash (mit Fassung, [CloudPickerLogic.COLLECTION_VERSION]), Synchronisierungsstand =
 *   größter Stand aller Cloud-Medien ([ProviderQueries.GENERATION]: updated_at bzw. Änderung der lokalen Verknüpfung).
 * - MEDIA_STORE_URI = erste lokale Kopie ([CloudPickerLogic.mediaStoreUri]): Die Bildauswahl blendet den Cloud-Eintrag
 *   aus, solange sie das lokale Medium selbst zeigt (keine Doppelung), und zeigt ihn wieder, wenn es verschwindet.
 * - Medien-ID = Cloud-UUID. Alben („Sammlungen“): Nutzer-Alben (Takeout/Server) und Herkunfts-Kategorien
 *   (IDs = [DocId]-Kodierung). Favoriten und Videos zeigt die Bildauswahl selbst als zusammengeführte Alben
 *   (aus IS_FAVORITE bzw. dem MIME-Typ), deshalb liefert der Provider dafür keine eigenen.
 * - Hauptabfrage und Alben liefern dieselbe Menge (in der Zeitleiste sichtbar: kein Papierkorb, kein Archiv, nicht
 *   verknüpft-ausgeblendet); [onQueryDeletedMedia] meldet alles, was aus dieser Menge verschwunden ist.
 * - Jeder Cursor meldet in EXTRA_HONORED_ARGS, welche Argumente er berücksichtigt hat (die Bildauswahl verwirft
 *   inkrementelle und Album-Synchronisierungen sonst).
 * - Vorschau: Raster-Thumb oder große Vorschau in der angefragten Größe ([PickerPreviews]); Videos spielt
 *   [PickerSurfaceController] direkt ab. Original wie im DocumentsProvider.
 * - Ohne Anmeldung liefert nichts etwas; Öffnen scheitert mit SecurityException.
 * - Änderungen in der Datenbank (nach einer Synchronisierung) meldet der Provider mit
 *   [MediaStore.notifyCloudMediaChangedEvent] an die Bildauswahl.
 */
@RequiresApi(Build.VERSION_CODES.TIRAMISU)
class PolderMediaProvider : CloudMediaProvider() {

    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.Default)
    private val watching = AtomicBoolean(false)

    @Volatile
    private var pickerPreviews: PickerPreviews? = null

    private fun ctx(): Context = context ?: throw IllegalStateException("Kein Kontext")

    private fun backend(): ProviderBackend {
        val b = providerBackend(ctx())
        startWatching()
        return b
    }

    private fun previews(backend: ProviderBackend): PickerPreviews =
        pickerPreviews ?: synchronized(this) { pickerPreviews ?: PickerPreviews(ctx(), backend).also { pickerPreviews = it } }

    private fun authority(): String = ctx().packageName + ".cloudpicker"

    override fun onCreate(): Boolean = true

    /** Beim ersten Zugriff: Änderungen der Datenbank an die Bildauswahl melden (Fehler → später erneut versuchen). */
    private fun startWatching() {
        if (!watching.compareAndSet(false, true)) return
        scope.launch {
            while (isActive) {
                try {
                    val backend = providerBackend(ctx())
                    backend.contentChanges().collect {
                        if (backend.isSignedIn()) {
                            MediaStore.notifyCloudMediaChangedEvent(ctx().contentResolver, authority(), collectionId(backend))
                        }
                    }
                } catch (e: CancellationException) {
                    throw e
                } catch (_: Exception) {
                    // nicht bereit / Provider nicht aktiv (SecurityException) – später erneut versuchen
                }
                delay(WATCH_RETRY_MS)
            }
        }
    }

    private inline fun <T> guarded(block: () -> T): T = try {
        block()
    } catch (e: Exception) {
        throw ProviderErrors.sanitize(e)
    }

    private inline fun <T> guardedFile(block: () -> T): T = try {
        block()
    } catch (e: Exception) {
        throw ProviderErrors.sanitizeForFile(e)
    }

    private fun collectionId(backend: ProviderBackend): String =
        if (backend.isSignedIn()) CloudPickerLogic.collectionId(backend.accountId(), backend.accountEmail()) else ""

    override fun onGetMediaCollectionInfo(extras: Bundle): Bundle = guarded {
        val backend = backend()
        val info = Bundle()
        info.putString(MediaCollectionInfo.MEDIA_COLLECTION_ID, collectionId(backend))
        info.putLong(
            MediaCollectionInfo.LAST_MEDIA_SYNC_GENERATION,
            if (backend.isSignedIn()) backend.longValue(ProviderQueries.maxGeneration()) else 0L,
        )
        backend.accountEmail()?.let { info.putString(MediaCollectionInfo.ACCOUNT_NAME, it) }
        // Einstellungen der Bildauswahl: Tippen auf das Konto öffnet die App (z. B. zum Anmelden)
        ctx().packageManager.getLaunchIntentForPackage(ctx().packageName)?.let { launch ->
            info.putParcelable(MediaCollectionInfo.ACCOUNT_CONFIGURATION_INTENT, launch.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
        }
        info
    }

    override fun onQueryMedia(extras: Bundle): Cursor = guarded {
        val backend = backend()
        val cursor = MatrixCursor(MEDIA_COLUMNS)
        val collection = collectionId(backend)
        val albumId = extras.getString(CloudMediaProviderContract.EXTRA_ALBUM_ID)
        val honored = CloudPickerLogic.honoredForMedia(
            hasAlbumId = albumId != null,
            hasSyncGeneration = extras.containsKey(CloudMediaProviderContract.EXTRA_SYNC_GENERATION),
            hasPageSize = extras.containsKey(CloudMediaProviderContract.EXTRA_PAGE_SIZE),
            hasPageToken = extras.containsKey(CloudMediaProviderContract.EXTRA_PAGE_TOKEN),
        )
        if (!backend.isSignedIn()) return@guarded cursor.withExtras(collection, null, honored)

        val pageSize = CloudPickerLogic.pageSize(extras.getInt(CloudMediaProviderContract.EXTRA_PAGE_SIZE, 0))
        val offset = CloudPickerLogic.pageOffset(extras.getString(CloudMediaProviderContract.EXTRA_PAGE_TOKEN))
        val generation = extras.getLong(CloudMediaProviderContract.EXTRA_SYNC_GENERATION, 0L)

        val query = if (albumId != null) {
            // Alben nur mit Medien, die auch die Hauptabfrage liefert (kein Archiv); immer vollständig (ohne Stand)
            CloudPickerLogic.albumDir(albumId)?.let { ProviderQueries.mediaIn(it, pageSize, offset, timelineVisibleOnly = true) }
        } else {
            ProviderQueries.changedSince(generation, pageSize, offset)
        }
        val rows = if (query == null) emptyList() else backend.mediaRows(query)
        for (row in rows) cursor.addRow(mediaRow(backend, row))
        cursor.withExtras(collection, CloudPickerLogic.nextPageToken(offset, rows.size, pageSize), honored)
    }

    /**
     * Eine Zeile in der Reihenfolge von [MEDIA_COLUMNS]. Breite/Höhe sind die Anzeigemaße (der Server dreht sie
     * bereits um die EXIF-Orientierung), daher Orientierung 0 – genauso liefern die Vorschauen bereits gedrehte Bilder.
     */
    private fun mediaRow(backend: ProviderBackend, row: ProviderMediaRow): Array<Any?> = arrayOf(
        row.id,
        // Lokale Kopie: Die Bildauswahl zeigt dann nur das lokale Medium (solange es dort sichtbar ist), sonst doppelt
        CloudPickerLogic.mediaStoreUri(row.localId, row.localUri),
        row.takenAt,
        row.generationMillis,
        row.size,
        backend.mimeOf(row), // immer ein konkreter Haupt-/Untertyp, nie leer oder octet-stream
        CloudPickerLogic.standardMimeExtension(row.mimeType),
        if (row.mediaType == "video") row.durationMs ?: 0L else 0L,
        if (row.isFavorite) 1 else 0,
        row.width ?: 0,
        row.height ?: 0,
        0,
    )

    override fun onQueryDeletedMedia(extras: Bundle): Cursor = guarded {
        val backend = backend()
        val cursor = MatrixCursor(arrayOf(MediaColumns.ID))
        if (backend.isSignedIn()) {
            val generation = extras.getLong(CloudMediaProviderContract.EXTRA_SYNC_GENERATION, 0L)
            for (id in backend.ids(ProviderQueries.removedSince(generation))) cursor.addRow(arrayOf<Any?>(id))
        }
        // Liefert alles auf einmal (keine Seiten), berücksichtigt aber immer den Synchronisierungsstand
        cursor.withExtras(collectionId(backend), null, CloudPickerLogic.Honored(false, true, false, false))
    }

    override fun onQueryAlbums(extras: Bundle): Cursor = guarded {
        val backend = backend()
        val cursor = MatrixCursor(ALBUM_COLUMNS)
        if (backend.isSignedIn()) {
            // Die Bildauswahl schränkt Alben auf die angefragten Medientypen ein (z. B. nur Bilder)
            val mimeTypes = extras.getStringArray(Intent.EXTRA_MIME_TYPES)?.toList()
            val filter = ProviderQueries.mimeFilter(mimeTypes)
            for (album in backend.userAlbums(mimeTypes)) {
                cursor.addRow(
                    arrayOf<Any?>(
                        DocId.Album(album.albumId).encode(),
                        CloudPickerLogic.albumTitle(album.title, ALBUM_FALLBACK_TITLE),
                        album.newestTakenAt,
                        CloudPickerLogic.albumCover(album.coverMediaId, album.coverVisible, album.newestId),
                        album.itemCount.toLong(),
                    ),
                )
            }
            for (category in backend.categories(filter)) {
                val dir = DocId.Category(category.categoryKey, category.categoryLabel).canonical()
                val title = category.categoryLabel.ifBlank { category.categoryKey }
                addCategoryAlbum(cursor, backend, dir, title, category.itemCount, filter)
            }
        }
        cursor.withExtras(collectionId(backend), null, null)
    }

    private fun addCategoryAlbum(
        cursor: MatrixCursor,
        backend: ProviderBackend,
        dir: DocId.Category,
        title: String,
        count: Int,
        filter: SqlQuery?,
    ) {
        if (count <= 0) return
        val cover: ProviderMediaRow? = ProviderQueries.mediaIn(dir, 1, 0, timelineVisibleOnly = true, extra = filter)
            ?.let { backend.mediaRows(it).firstOrNull() }
        cursor.addRow(arrayOf<Any?>(dir.encode(), title, cover?.takenAt ?: 0L, cover?.id, count.toLong()))
    }

    @Throws(FileNotFoundException::class)
    override fun onOpenPreview(mediaId: String, size: Point, extras: Bundle?, signal: CancellationSignal?): AssetFileDescriptor =
        guardedFile {
            val backend = backend()
            backend.requireSignedIn()
            val row = backend.media(mediaId) ?: throw FileNotFoundException("Unknown media item")
            val thumbnail = extras?.getBoolean(CloudMediaProviderContract.EXTRA_PREVIEW_THUMBNAIL, false) ?: false
            previews(backend).open(row, PreviewMath.kind(thumbnail, size.x, size.y), size, signal)
        }

    @Throws(FileNotFoundException::class)
    override fun onOpenMedia(mediaId: String, extras: Bundle?, signal: CancellationSignal?): ParcelFileDescriptor =
        guardedFile {
            signal?.throwIfCanceled()
            backend().openOriginal(mediaId) // prüft Anmeldung, Existenz und Papierkorb
        }

    /**
     * Video-Vorschau der Bildauswahl: Wiedergabe direkt in die Surface der Bildauswahl (ExoPlayer mit derselben
     * authentifizierten Datenquelle wie der Viewer). Ohne diesen Controller spielt die Bildauswahl das Video über
     * [onOpenMedia] selbst ab.
     */
    override fun onCreateCloudMediaSurfaceController(
        config: Bundle,
        callback: CloudMediaProvider.CloudMediaSurfaceStateChangedCallback,
    ): CloudMediaProvider.CloudMediaSurfaceController? = try {
        PickerSurfaceController(
            backend = backend(),
            looping = config.getBoolean(CloudMediaProviderContract.EXTRA_LOOPING_PLAYBACK_ENABLED, false),
            muted = config.getBoolean(CloudMediaProviderContract.EXTRA_SURFACE_CONTROLLER_AUDIO_MUTE_ENABLED, false),
            callback = callback,
        )
    } catch (_: Exception) {
        null // z. B. Hilt noch nicht bereit → Bildauswahl nutzt ihre eigene Wiedergabe
    }

    private fun MatrixCursor.withExtras(collectionId: String, nextPageToken: String?, honored: CloudPickerLogic.Honored?): MatrixCursor {
        val bundle = Bundle()
        bundle.putString(CloudMediaProviderContract.EXTRA_MEDIA_COLLECTION_ID, collectionId)
        if (nextPageToken != null) bundle.putString(CloudMediaProviderContract.EXTRA_PAGE_TOKEN, nextPageToken)
        if (honored != null) {
            val args = ArrayList<String>(4)
            if (honored.albumId) args.add(CloudMediaProviderContract.EXTRA_ALBUM_ID)
            if (honored.syncGeneration) args.add(CloudMediaProviderContract.EXTRA_SYNC_GENERATION)
            if (honored.pageSize) args.add(CloudMediaProviderContract.EXTRA_PAGE_SIZE)
            if (honored.pageToken) args.add(CloudMediaProviderContract.EXTRA_PAGE_TOKEN)
            bundle.putStringArrayList(ContentResolver.EXTRA_HONORED_ARGS, args)
        }
        setExtras(bundle)
        return this
    }

    private companion object {
        const val WATCH_RETRY_MS = 5_000L

        const val ALBUM_FALLBACK_TITLE = "Album"

        /**
         * Spalten der Medien. WIDTH/HEIGHT/ORIENTATION heißen in MediaColumns (ab API 34) genauso; als Text
         * angegeben, damit sie auch auf Android 13 ohne API-Prüfung im Cursor stehen (ältere Bildauswahl ignoriert
         * unbekannte Spalten, neuere über Mainline-Updates nutzt sie).
         */
        val MEDIA_COLUMNS = arrayOf(
            MediaColumns.ID,
            MediaColumns.MEDIA_STORE_URI,
            MediaColumns.DATE_TAKEN_MILLIS,
            MediaColumns.SYNC_GENERATION,
            MediaColumns.SIZE_BYTES,
            MediaColumns.MIME_TYPE,
            MediaColumns.STANDARD_MIME_TYPE_EXTENSION,
            MediaColumns.DURATION_MILLIS,
            MediaColumns.IS_FAVORITE,
            "width",
            "height",
            "orientation",
        )

        val ALBUM_COLUMNS = arrayOf(
            AlbumColumns.ID,
            AlbumColumns.DISPLAY_NAME,
            AlbumColumns.DATE_TAKEN_MILLIS,
            AlbumColumns.MEDIA_COVER_ID,
            AlbumColumns.MEDIA_COUNT,
        )
    }
}
