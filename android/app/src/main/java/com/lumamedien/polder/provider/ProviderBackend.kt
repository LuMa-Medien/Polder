package com.lumamedien.polder.provider

import android.content.Context
import android.content.res.AssetFileDescriptor
import android.graphics.Bitmap
import android.net.Uri
import android.os.CancellationSignal
import android.os.Handler
import android.os.HandlerThread
import android.os.Looper
import android.os.OperationCanceledException
import android.os.ParcelFileDescriptor
import android.os.ProxyFileDescriptorCallback
import android.os.storage.StorageManager
import android.system.ErrnoException
import android.system.OsConstants
import android.util.Size
import androidx.media3.common.MediaItem
import androidx.media3.exoplayer.ExoPlayer
import androidx.room.InvalidationTracker
import coil3.BitmapImage
import coil3.ImageLoader
import coil3.request.CachePolicy
import coil3.request.ImageRequest
import coil3.request.SuccessResult
import coil3.request.allowHardware
import coil3.size.Precision
import coil3.size.Scale
import coil3.toBitmap
import com.lumamedien.polder.R
import com.lumamedien.polder.data.auth.TokenStore
import com.lumamedien.polder.data.db.PolderDatabase
import com.lumamedien.polder.data.db.ProviderAlbumRow
import com.lumamedien.polder.data.db.ProviderCategoryRow
import com.lumamedien.polder.data.db.ProviderMediaRow
import com.lumamedien.polder.data.db.ProviderQueries
import com.lumamedien.polder.data.db.SqlQuery
import com.lumamedien.polder.data.db.toSupport
import com.lumamedien.polder.data.local.MediaOpener
import com.lumamedien.polder.data.player.PlayerFactory
import com.lumamedien.polder.data.preview.PreviewStore
import com.lumamedien.polder.data.preview.coil.FullImageRequest
import com.lumamedien.polder.data.remote.ApiClient
import com.lumamedien.polder.data.remote.ApiUrls
import com.lumamedien.polder.data.remote.toApiException
import com.lumamedien.polder.util.FileNames
import com.lumamedien.polder.util.runCancellable
import dagger.Lazy
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.FlowPreview
import kotlinx.coroutines.Job
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.TimeoutCancellationException
import kotlinx.coroutines.channels.awaitClose
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.callbackFlow
import kotlinx.coroutines.flow.conflate
import kotlinx.coroutines.flow.debounce
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.job
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.withTimeout
import java.io.File
import java.io.FileNotFoundException
import java.io.IOException
import java.util.concurrent.Executor
import java.util.concurrent.LinkedBlockingQueue
import java.util.concurrent.Semaphore
import java.util.concurrent.ThreadPoolExecutor
import java.util.concurrent.TimeUnit
import javax.inject.Inject
import javax.inject.Singleton
import kotlin.coroutines.EmptyCoroutineContext

/** Eintrag eines Ordners für den DocumentsProvider. */
sealed interface TreeEntry {
    data class Folder(val id: DocId.Dir, val name: String) : TreeEntry
    data class MediaFile(val row: ProviderMediaRow, val name: String) : TreeEntry
}

/**
 * Gemeinsamer Datenzugriff von DocumentsProvider und CloudMediaProvider (Hilt-Singleton, per EntryPoint
 * erreichbar). Alle Methoden blockieren und dürfen NIE auf dem Main-Thread laufen (Provider-/Binder-Threads).
 *
 * Netzaufrufe haben eine Zeitgrenze und lassen sich über ein [CancellationSignal] (bzw. beim Schließen eines
 * Proxy-Deskriptors) sofort abbrechen; Thumbnail-Downloads sind pro Medium einmalig ([SingleFlight]) und
 * gleichzeitig auf [MAX_PARALLEL_THUMBS] begrenzt, damit sie nicht alle Binder-Threads belegen.
 */
@Singleton
class ProviderBackend @Inject constructor(
    @ApplicationContext private val context: Context,
    val db: PolderDatabase,
    private val previews: PreviewStore,
    private val apiClient: ApiClient,
    private val opener: MediaOpener,
    private val tokens: TokenStore,
    /** App-weiter Coil-ImageLoader (erst bei der ersten großen Vorschau erzeugt). */
    private val imageLoader: Lazy<ImageLoader>,
    private val playerFactory: Lazy<PlayerFactory>,
) {
    private val dao get() = db.providerDao()

    private val thumbFlights = SingleFlight<String>()
    private val thumbPermits = Semaphore(MAX_PARALLEL_THUMBS)

    /** Große Vorschauen: höchstens so viele gleichzeitig dekodieren (je bis ~26 MB Bitmap). */
    private val fullPermits = Semaphore(MAX_PARALLEL_FULL)

    /** Vorausladen der Proxy-Deskriptoren (gemeinsam, klein; Threads laufen nach 30 s Leerlauf aus). */
    private val prefetchExecutor: Executor = ThreadPoolExecutor(
        PREFETCH_THREADS, PREFETCH_THREADS, 30, TimeUnit.SECONDS, LinkedBlockingQueue(),
    ) { r -> Thread(r, "polder-prefetch").apply { isDaemon = true } }.apply { allowCoreThreadTimeOut(true) }

    // ---- Konto ----

    /** Angemeldet (Token vorhanden)? Beim ersten Aufruf blockierend (Keystore) – nicht auf dem Main-Thread. */
    fun isSignedIn(): Boolean = tokens.currentToken() != null

    /** Alle Zugriffe auf Dokumente/Medien setzen eine Anmeldung voraus (auch mit noch gültigen URI-Berechtigungen). */
    @Throws(SecurityException::class)
    fun requireSignedIn() {
        if (!isSignedIn()) throw SecurityException("Not signed in")
    }

    /** Wechsel zwischen angemeldet/abgemeldet (erste Ausgabe = aktueller Zustand). */
    fun signedInChanges(): Flow<Boolean> = tokens.snapshot.map { it.hasToken }.distinctUntilChanged()

    /** E-Mail des Kontos (für Anzeige/Konto-Kennung) oder null. */
    fun accountEmail(): String? = blocking {
        val s = tokens.snapshot.first()
        s.user?.email ?: s.email
    }

    /** Numerische Konto-ID des Servers oder null. */
    fun accountId(): Long? = blocking { tokens.snapshot.first().user?.id }

    // ---- Änderungen ----

    /**
     * Meldet (entprellt) jede Änderung an Medien, Alben oder Personen in der lokalen Datenbank – z. B. nach einer
     * Synchronisierung. Der DocumentsProvider benachrichtigt damit offene Ordnerlisten, der CloudMediaProvider
     * den Systemauswähler.
     */
    @OptIn(FlowPreview::class)
    fun contentChanges(): Flow<Unit> = callbackFlow {
        val observer = object : InvalidationTracker.Observer("cloud_media", "album", "person", "album_media", "person_media") {
            override fun onInvalidated(tables: Set<String>) {
                trySend(Unit)
            }
        }
        db.invalidationTracker.addObserver(observer)
        awaitClose { db.invalidationTracker.removeObserver(observer) }
    }.conflate().debounce(CHANGE_DEBOUNCE_MS)

    // ---- Abfragen ----

    fun mediaRows(query: SqlQuery): List<ProviderMediaRow> = blocking { dao.mediaRows(query.toSupport()) }

    fun media(id: String): ProviderMediaRow? = mediaRows(ProviderQueries.mediaById(id)).firstOrNull()

    fun count(query: SqlQuery): Int = blocking { dao.count(query.toSupport()) }

    fun longValue(query: SqlQuery): Long = blocking { dao.longValue(query.toSupport()) }

    fun ids(query: SqlQuery): List<String> = blocking { dao.ids(query.toSupport()) }

    fun categories(): List<ProviderCategoryRow> = categories(null)

    /** Herkunfts-Kategorien, optional nur mit Medien, die [filter] erfüllen (z. B. MIME-Filter der Bildauswahl). */
    fun categories(filter: SqlQuery?): List<ProviderCategoryRow> =
        blocking { dao.categoryRows(ProviderQueries.categories(filter).toSupport()) }

    /** Nutzer-Alben mit Anzahl, Cover und Datum (siehe [ProviderQueries.userAlbums]). */
    fun userAlbums(mimeTypes: List<String>?): List<ProviderAlbumRow> =
        blocking { dao.albumRows(ProviderQueries.userAlbums(mimeTypes).toSupport()) }

    fun displayName(row: ProviderMediaRow): String =
        FileNames.forMedia(row.displayName, row.id, row.fileExt, row.mimeType)

    /** Namen für eine Liste von Medien eines Ordners; gleiche Namen werden mit kurzem ID-Anhang unterscheidbar. */
    fun mediaEntries(rows: List<ProviderMediaRow>): List<TreeEntry.MediaFile> {
        val names = FileNames.disambiguate(rows.map { displayName(it) }, rows.map { it.id })
        return rows.mapIndexed { i, r -> TreeEntry.MediaFile(r, names[i]) }
    }

    /** Konkreter MIME-Typ: gespeicherter, sonst aus der Endung, sonst nach Medienart (image/Stern bzw. video/Stern). */
    fun mimeOf(row: ProviderMediaRow): String =
        FileNames.resolveMime(row.mimeType, row.displayName, row.fileExt, row.mediaType == "video")

    /** Name der Wurzel in der Dateiauswahl. */
    fun rootTitle(): String = context.getString(R.string.app_name)

    /** Anzeigename eines Ordners; null, wenn es ihn nicht gibt (z. B. Album gelöscht). */
    fun folderName(dir: DocId.Dir): String? = when (dir) {
        is DocId.Album -> blocking { dao.album(dir.id)?.title }
        is DocId.Person -> blocking { dao.person(dir.id)?.name }
        is DocId.Category -> when {
            dir.label.isNotEmpty() -> dir.label
            dir.key == DocId.OTHER_KEY -> dir.key
            // IDs tragen die Bezeichnung nur bei "other"; sonst aktuelle Bezeichnung aus der Datenbank
            else -> ids(ProviderQueries.categoryLabel(dir.key)).firstOrNull()?.ifBlank { dir.key }
        }
        else -> dir.staticName()
    }

    /** Beschreibung eines Dokuments für queryDocument; null = unbekannt. */
    fun describe(id: DocId): TreeEntry? = when (id) {
        DocId.Root -> null
        is DocId.Media -> media(id.mediaId)?.let { TreeEntry.MediaFile(it, displayName(it)) }
        is DocId.Dir -> folderName(id)?.let { TreeEntry.Folder(id, it) }
    }

    /**
     * Inhalt eines Ordners (Unterordner oder Medien). Medienlisten sind auf [limit] Einträge ab [offset] begrenzt
     * (0 = [MAX_LISTING]).
     */
    fun children(parent: DocId, limit: Int = 0, offset: Int = 0): List<TreeEntry> = when (parent) {
        DocId.Root -> DocId.TOP_LEVEL.mapNotNull { dir -> dir.staticName()?.let { TreeEntry.Folder(dir, it) } }
        is DocId.Media -> emptyList()
        DocId.Timeline -> blocking { dao.bucketRows(ProviderQueries.years().toSupport()) }.mapNotNull { r ->
            r.bucket.toIntOrNull()?.let { y -> DocId.Year(y).let { TreeEntry.Folder(it, it.staticName() ?: r.bucket) } }
        }
        is DocId.Year -> blocking { dao.bucketRows(ProviderQueries.months(parent.year).toSupport()) }.mapNotNull { r ->
            r.bucket.toIntOrNull()?.takeIf { it in 1..12 }?.let { m ->
                DocId.Month(parent.year, m).let { TreeEntry.Folder(it, it.staticName() ?: r.bucket) }
            }
        }
        DocId.Albums -> {
            val cats = blocking { dao.categoryRows(ProviderQueries.categories().toSupport()) }
                .map { r ->
                    val name = r.categoryLabel.ifBlank { r.categoryKey }
                    TreeEntry.Folder(DocId.Category(r.categoryKey, r.categoryLabel).canonical(), name)
                }
            val albums = blocking { dao.albums() }.map { a -> TreeEntry.Folder(DocId.Album(a.id), a.title) }
            cats + albums
        }
        DocId.People -> blocking { dao.people() }.map { p -> TreeEntry.Folder(DocId.Person(p.id), p.name) }
        is DocId.Month, is DocId.Category, is DocId.Album, is DocId.Person, DocId.Favorites -> {
            val effectiveLimit = if (limit > 0) minOf(limit, MAX_LISTING) else MAX_LISTING
            val query = ProviderQueries.mediaIn(parent as DocId.Dir, effectiveLimit, maxOf(offset, 0))
            if (query == null) emptyList() else mediaEntries(mediaRows(query))
        }
    }

    /** Ist [child] Nachfahre von [parent] (Kind, Enkel …)? Für isChildDocument und Baum-Berechtigungen. */
    fun isDescendant(parent: DocId, child: DocId): Boolean {
        if (parent == child) return false
        return when (child) {
            DocId.Root -> false
            is DocId.Dir -> ancestorsOf(child).contains(parent)
            // Sichtbarkeit je Ordner wie beim Auflisten: nur was dort auch erscheint, gehört auch dazu
            is DocId.Media -> when (parent) {
                DocId.Root -> media(child.mediaId) != null
                is DocId.Media -> false
                DocId.Timeline -> count(ProviderQueries.visibleById(child.mediaId)) > 0
                DocId.Albums -> count(ProviderQueries.inAnyAlbumFolder(child.mediaId)) > 0
                is DocId.Year -> count(ProviderQueries.inYear(parent.year, child.mediaId)) > 0
                DocId.People -> count(ProviderQueries.inAnyPerson(child.mediaId)) > 0
                is DocId.Month, is DocId.Category, is DocId.Album, is DocId.Person, DocId.Favorites -> {
                    val q = ProviderQueries.contains(parent as DocId.Dir, child.mediaId)
                    q != null && count(q) > 0
                }
            }
        }
    }

    private fun ancestorsOf(id: DocId): List<DocId> {
        val out = ArrayList<DocId>(3)
        var p = id.parent()
        while (p != null) {
            out.add(p)
            p = p.parent()
        }
        return out
    }

    // ---- Vorschau ----

    /**
     * Thumb-Datei aus dem dauerhaften Speicher; fehlt sie, wird sie vom Server geladen und gespeichert
     * (höchstens einmal je Medium gleichzeitig, höchstens [MAX_PARALLEL_THUMBS] Downloads, [THUMB_TIMEOUT_MS] je
     * Download, abbrechbar über [signal]). null = nicht verfügbar (offline, Fehler, Zeitüberschreitung).
     */
    fun thumbFile(row: ProviderMediaRow, signal: CancellationSignal? = null): File? {
        val local = previews.thumbFile(row.id)
        if (local.isFile) return local
        if (!row.hasThumb) return null
        signal?.throwIfCanceled()
        return thumbFlights.run(row.id) {
            if (local.isFile) return@run local // ein anderer Aufrufer war schneller
            if (!thumbPermits.tryAcquire(THUMB_TIMEOUT_MS, TimeUnit.MILLISECONDS)) return@run null
            try {
                signal?.throwIfCanceled()
                val file = blocking(THUMB_TIMEOUT_MS, signal) {
                    val response = apiClient.call { getPreview(row.id, "thumb") }
                    if (!response.isSuccessful) throw response.toApiException()
                    val body = response.body() ?: throw IOException("Empty response")
                    body.runCancellable { previews.writeThumb(row.id, body.byteStream()) }
                }
                blocking { db.cloudMediaDao().setThumbPath(row.id, file.absolutePath) }
                file
            } catch (e: OperationCanceledException) {
                throw e
            } catch (_: Exception) {
                null
            } finally {
                thumbPermits.release()
            }
        }
    }

    @Throws(FileNotFoundException::class)
    fun openThumb(mediaId: String, signal: CancellationSignal? = null): AssetFileDescriptor {
        val row = media(mediaId) ?: throw FileNotFoundException("Unknown media item")
        val file = thumbFile(row, signal) ?: throw FileNotFoundException("No preview")
        val pfd = ParcelFileDescriptor.open(file, ParcelFileDescriptor.MODE_READ_ONLY)
        return AssetFileDescriptor(pfd, 0L, file.length())
    }

    /**
     * Große Vorschau als Bitmap über den App-ImageLoader – dieselben Quellen und derselbe Disk-Cache wie die
     * Vollansicht ([FullImageRequest]: lokale Kopie, große Server-Vorschau bei RAW/HEIC, sonst Original). Coil
     * dekodiert speicherschonend direkt auf höchstens [maxEdge] (inSampleSize bzw. Zielgröße) und beachtet die
     * EXIF-Drehung. Videos: nur die große Server-Vorschau (falls vorhanden). null = nicht verfügbar.
     * Abbruch über [signal] (OperationCanceledException), Zeitgrenze [FULL_TIMEOUT_MS].
     */
    fun loadFullBitmap(row: ProviderMediaRow, maxEdge: Int, signal: CancellationSignal?): Bitmap? {
        val data: Any = if (row.mediaType == "video") {
            if (!row.hasLarge) return null
            ApiUrls.preview(row.id, "large")
        } else {
            FullImageRequest(
                cloudId = row.id,
                contentUri = row.localUri,
                mimeType = row.mimeType,
                isRaw = row.isRaw,
                preferLargePreview = PreviewMath.preferLargePreview(
                    row.hasLarge, row.isRaw, row.fileExt, row.mimeType, row.localUri != null,
                ),
            )
        }
        signal?.throwIfCanceled()
        if (!fullPermits.tryAcquire(FULL_TIMEOUT_MS, TimeUnit.MILLISECONDS)) return null
        try {
            val request = ImageRequest.Builder(context)
                .data(data)
                .size(maxEdge, maxEdge)
                .scale(Scale.FIT)
                // nie vergrößern; verkleinert wird trotzdem auf die Zielgröße
                .precision(Precision.INEXACT)
                // Software-Bitmap (wird als JPEG gespeichert); große Bitmaps nicht im gemeinsamen Speicher-Cache halten
                .allowHardware(false)
                .memoryCachePolicy(CachePolicy.DISABLED)
                .build()
            val result = blocking(FULL_TIMEOUT_MS, signal) { imageLoader.get().execute(request) }
            val image = (result as? SuccessResult)?.image ?: return null
            return (image as? BitmapImage)?.bitmap ?: image.toBitmap()
        } catch (e: OperationCanceledException) {
            throw e
        } catch (_: Exception) {
            return null
        } finally {
            fullPermits.release()
        }
    }

    /**
     * Standbild eines Videos aus der lokalen Kopie (MediaStore-Thumbnail in passender Größe), sonst null.
     * Schnell und ohne Netz; die Bildauswahl zeigt es, bis die Wiedergabe startet.
     */
    fun loadLocalVideoFrame(row: ProviderMediaRow, maxEdge: Int, signal: CancellationSignal?): Bitmap? {
        val uri = row.localUri ?: return null
        signal?.throwIfCanceled()
        return try {
            context.contentResolver.loadThumbnail(Uri.parse(uri), Size(maxEdge, maxEdge), signal)
        } catch (e: OperationCanceledException) {
            throw e
        } catch (_: Exception) {
            null // Kopie nicht (mehr) lesbar oder kein Zugriff
        }
    }

    // ---- Video-Vorschau der Bildauswahl ----

    /** ExoPlayer für die Video-Vorschau auf [looper] (gleiche authentifizierte Datenquelle wie der Viewer). */
    fun createPreviewPlayer(looper: Looper): ExoPlayer = playerFactory.get().create(looper = looper, manageAudio = false)

    /** Quelle eines Videos: lokale Kopie ([preferLocal]) oder Original vom Server (Range-Anfragen, Video-Cache). */
    fun videoMediaItem(row: ProviderMediaRow, preferLocal: Boolean): MediaItem {
        val local = row.localUri
        if (preferLocal && local != null) return MediaItem.Builder().setUri(Uri.parse(local)).setMediaId(row.id).build()
        return MediaItem.Builder().setUri(ApiUrls.original(row.id)).setMediaId(row.id).build()
    }

    // ---- Original ----

    /**
     * Original schreibgeschützt öffnen: lokale Kopie (MediaStore) bevorzugt, sonst Proxy-Dateideskriptor
     * mit Range-Anfragen an den Server. Das Medium muss existieren und darf nicht im Papierkorb liegen.
     */
    @Throws(FileNotFoundException::class)
    fun openOriginal(mediaId: String): ParcelFileDescriptor {
        requireSignedIn()
        val row = media(mediaId) ?: throw FileNotFoundException("Unknown media item")
        openLocalCopy(mediaId)?.let { return it }
        return openProxy(row)
    }

    private fun openLocalCopy(mediaId: String): ParcelFileDescriptor? {
        val locals = try {
            blocking { db.localMediaDao().byCloudId(mediaId) }
        } catch (_: Exception) {
            return null
        }
        for (local in locals) {
            try {
                return opener.openFileDescriptor(Uri.parse(local.contentUri))
            } catch (_: Exception) {
                // Kopie nicht (mehr) lesbar → nächste bzw. Server
            }
        }
        return null
    }

    private fun openProxy(row: ProviderMediaRow): ParcelFileDescriptor {
        val storage = context.getSystemService(StorageManager::class.java)
            ?: throw FileNotFoundException("No StorageManager")
        val thread = HandlerThread("polder-proxy-" + row.id.take(8))
        thread.start()
        // Wird beim Schließen des Deskriptors abgebrochen: laufende Netzaufrufe enden sofort, der Thread wird frei
        val closed: Job = SupervisorJob()
        val etag = EtagGuard()
        val reader = BlockReader(
            row.size,
            { start, end -> fetchRange(row.id, start, end, closed, etag) },
            prefetchExecutor = prefetchExecutor,
        )
        val callback = object : ProxyFileDescriptorCallback() {
            override fun onGetSize(): Long = row.size

            override fun onRead(offset: Long, size: Int, data: ByteArray): Int = try {
                reader.read(offset, size, data)
            } catch (_: Exception) {
                throw ErrnoException("onRead", OsConstants.EIO)
            }

            override fun onRelease() {
                closed.cancel()
                reader.close()
                thread.quitSafely()
            }
        }
        return try {
            storage.openProxyFileDescriptor(ParcelFileDescriptor.MODE_READ_ONLY, callback, Handler(thread.looper))
        } catch (t: Throwable) {
            closed.cancel()
            reader.close()
            thread.quitSafely()
            if (t is IOException) throw FileNotFoundException(t.message ?: "Proxy file descriptor unavailable")
            throw t
        }
    }

    /**
     * Bytes [start, endInclusive] des Originals per Range-Anfrage; bei einem Netzfehler einmal wiederholen.
     * Antwort 200 statt 206 wird nur bei kleinem Start akzeptiert ([ByteRanges.readRange]), 416 ist ein Fehler.
     */
    private fun fetchRange(mediaId: String, start: Long, endInclusive: Long, closed: Job, etag: EtagGuard): ByteArray {
        val length = ByteRanges.checkedLength(start, endInclusive) // vor dem Netzaufruf: keine Verbindung bleibt offen
        var attempt = 0
        while (true) {
            try {
                return blocking(RANGE_TIMEOUT_MS, null, closed) {
                    val response = apiClient.call { original(mediaId, ByteRanges.header(start, endInclusive)) }
                    if (!response.isSuccessful) throw response.toApiException()
                    val body = response.body() ?: throw IOException("Empty response")
                    etag.check(response.headers()["ETag"])
                    val contentRange = response.headers()["Content-Range"]
                    val code = response.code()
                    body.runCancellable { ByteRanges.readRange(code, contentRange, start, length, body.byteStream()) }
                }
            } catch (e: IOException) {
                val timedOut = e.cause is TimeoutCancellationException
                if (e is ByteRanges.RangeNotHonoredException || timedOut || attempt >= 1 || closed.isCancelled) throw e
                attempt++
            }
        }
    }

    /**
     * Führt [block] blockierend aus. Verboten auf dem Main-Thread. Optional mit Zeitgrenze [timeoutMs] (dann
     * [IOException]), Abbruch durch [signal] (dann [OperationCanceledException]) oder durch Abbruch von [parent].
     */
    private fun <T> blocking(
        timeoutMs: Long = 0L,
        signal: CancellationSignal? = null,
        parent: Job? = null,
        block: suspend () -> T,
    ): T {
        check(Looper.myLooper() != Looper.getMainLooper()) { "Provider-Zugriff nicht auf dem Main-Thread" }
        signal?.throwIfCanceled()
        try {
            return runBlocking(parent ?: EmptyCoroutineContext) {
                val job = coroutineContext.job
                signal?.setOnCancelListener { job.cancel() }
                try {
                    if (timeoutMs > 0) withTimeout(timeoutMs) { block() } else block()
                } finally {
                    signal?.setOnCancelListener(null)
                }
            }
        } catch (e: TimeoutCancellationException) {
            throw IOException("Timeout", e)
        } catch (e: CancellationException) {
            signal?.throwIfCanceled()
            throw IOException("Abgebrochen", e)
        }
    }

    companion object {
        /** Gleichzeitige Thumbnail-Downloads (sonst belegen sie alle Binder-Threads). */
        const val MAX_PARALLEL_THUMBS = 4

        /** Zeitgrenze eines Thumbnail-Downloads (inkl. Warten auf einen freien Platz). */
        const val THUMB_TIMEOUT_MS = 10_000L

        /** Zeitgrenze einer Bereichsanfrage (höchstens ein paar MiB). */
        const val RANGE_TIMEOUT_MS = 90_000L

        /** Gleichzeitig dekodierte große Vorschauen. */
        const val MAX_PARALLEL_FULL = 2

        /** Zeitgrenze einer großen Vorschau (inkl. Warten und Laden des Originals). */
        const val FULL_TIMEOUT_MS = 45_000L

        /** Höchstzahl Medien je Ordnerliste ohne Seitenangabe. */
        const val MAX_LISTING = 10_000

        private const val PREFETCH_THREADS = 2
        private const val CHANGE_DEBOUNCE_MS = 1_500L
    }
}
