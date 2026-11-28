package com.lumamedien.polder.data.preview.coil

import android.content.Context
import android.net.Uri
import coil3.ImageLoader
import coil3.decode.DataSource
import coil3.decode.ImageSource
import coil3.disk.DiskCache
import coil3.fetch.FetchResult
import coil3.fetch.Fetcher
import coil3.fetch.SourceFetchResult
import coil3.key.Keyer
import coil3.network.okhttp.OkHttpNetworkFetcherFactory
import coil3.request.Options
import com.lumamedien.polder.data.model.GalleryItem
import com.lumamedien.polder.data.preview.PreviewStore
import com.lumamedien.polder.data.preview.ThumbnailGenerator
import com.lumamedien.polder.data.remote.ApiUrls
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import okhttp3.OkHttpClient
import okhttp3.Request
import okio.FileSystem
import okio.Path.Companion.toOkioPath
import java.io.File
import java.io.IOException

/** Speicher-Cache-Schlüssel für Rastervorschauen. */
class ThumbKeyer : Keyer<ThumbRequest> {
    override fun key(data: ThumbRequest, options: Options): String = "thumb:${data.key}"
}

/**
 * Lädt Rastervorschauen:
 * 1. Cloud-Thumb aus dem dauerhaften PreviewStore,
 * 2. fehlt es: GET /media/{id}/previews/thumb und DAUERHAFT speichern,
 * 3. lokal: filesDir/thumbs-local bzw. MediaStore-Thumbnail (wird dort gespeichert).
 * Schreibt bewusst NICHT in Room (sonst Neuabfrage der Zeitleiste bei jedem Thumb);
 * local_thumb_path gleicht der PackDownloadWorker ab.
 */
class ThumbFetcher(
    private val data: ThumbRequest,
    private val context: Context,
    private val previewStore: PreviewStore,
    private val client: OkHttpClient,
    private val generator: ThumbnailGenerator,
) : Fetcher {

    override suspend fun fetch(): FetchResult = withContext(Dispatchers.IO) {
        val cloudId = GalleryItem.cloudIdOf(data.key)
        if (cloudId != null) {
            val stored = previewStore.thumbFile(cloudId)
            if (stored.isFile) return@withContext fileResult(stored)
            val downloaded = download(cloudId)
            if (downloaded != null) return@withContext fileResult(downloaded)
        }
        val uri = data.contentUri
        if (uri != null) {
            val localId = GalleryItem.localIdOf(data.key)
            val cached = localId?.let { previewStore.localThumbFile(it) }
            if (cached != null && cached.isFile) return@withContext fileResult(cached)
            val bitmap = generator.thumbBitmap(Uri.parse(uri), data.mimeType, null, data.isVideo)
                ?: throw IOException("No preview for $uri")
            val encoded = ThumbnailGenerator.encode(bitmap, ThumbnailGenerator.THUMB_SIZE, ThumbnailGenerator.THUMB_QUALITY)
                ?: throw IOException("Preview cannot be encoded")
            val file = if (localId != null) {
                previewStore.writeLocalThumb(localId, encoded.bytes)
            } else {
                // Cloud-Medium ohne Server-Thumb: lokal erzeugte Vorschau dauerhaft als Cloud-Thumb ablegen
                previewStore.writeThumb(cloudId ?: throw IOException("Invalid key"), encoded.bytes)
            }
            return@withContext fileResult(file)
        }
        throw IOException("No preview available: ${data.key}")
    }

    private fun download(cloudId: String): File? {
        val request = Request.Builder().url(ApiUrls.preview(cloudId, "thumb")).get().build()
        return try {
            client.newCall(request).execute().use { response ->
                val body = response.body
                if (!response.isSuccessful || body == null) null else previewStore.writeThumb(cloudId, body.byteStream())
            }
        } catch (_: IOException) {
            null
        }
    }

    private fun fileResult(file: File): FetchResult = SourceFetchResult(
        source = ImageSource(file = file.toOkioPath(), fileSystem = FileSystem.SYSTEM),
        mimeType = null,
        dataSource = DataSource.DISK,
    )

    class Factory(
        private val context: Context,
        private val previewStore: PreviewStore,
        private val client: OkHttpClient,
        private val generator: ThumbnailGenerator,
    ) : Fetcher.Factory<ThumbRequest> {
        override fun create(data: ThumbRequest, options: Options, imageLoader: ImageLoader): Fetcher =
            ThumbFetcher(data, context, previewStore, client, generator)
    }
}

/** Speicher-Cache-Schlüssel der Vollansicht. */
class FullImageKeyer : Keyer<FullImageRequest> {
    override fun key(data: FullImageRequest, options: Options): String =
        "full:${data.cloudId.orEmpty()}:${data.contentUri.orEmpty()}:${data.preferLargePreview}"
}

/**
 * Vollbild mit Rückfall (M8): Quellen in der Reihenfolge von [FullImageSources] – lokal (content-URI), große
 * Vorschau, Original. Scheitert das Öffnen einer Quelle (lokale Datei gelöscht, Teilzugriff entzogen, 404),
 * wird die nächste versucht. Jede Quelle läuft über Coils eigene Fetcher (Content-URI bzw. OkHttp mit
 * Authorization per Interceptor und Disk-Cache je URL).
 */
class FullImageFetcher(
    private val data: FullImageRequest,
    private val options: Options,
    private val imageLoader: ImageLoader,
) : Fetcher {
    override suspend fun fetch(): FetchResult? {
        var last: Exception? = null
        for (source in FullImageSources.candidates(data)) {
            val raw: Any = when (source) {
                is FullImageSource.Local -> Uri.parse(source.contentUri)
                is FullImageSource.Remote -> source.url
            }
            val mapped = imageLoader.components.map(raw, options)
            val fetcher = imageLoader.components.newFetcher(mapped, options, imageLoader)?.first ?: continue
            try {
                return fetcher.fetch()
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                last = e
            }
        }
        throw last ?: IOException("No image source")
    }

    class Factory : Fetcher.Factory<FullImageRequest> {
        override fun create(data: FullImageRequest, options: Options, imageLoader: ImageLoader): Fetcher =
            FullImageFetcher(data, options, imageLoader)
    }
}

/** Baut den App-weiten Coil-ImageLoader (Hilt-Singleton, siehe ImageModule). */
object PolderImageLoaderFactory {
    fun create(
        context: Context,
        client: OkHttpClient,
        previewStore: PreviewStore,
        generator: ThumbnailGenerator,
        /** Wird lazy (beim ersten Disk-Cache-Zugriff, nicht auf dem Main-Thread) ausgewertet. */
        diskCacheBytes: () -> Long,
    ): ImageLoader = ImageLoader.Builder(context)
        .components {
            add(ThumbKeyer())
            add(ThumbFetcher.Factory(context, previewStore, client, generator))
            add(FullImageKeyer())
            add(FullImageFetcher.Factory())
            add(OkHttpNetworkFetcherFactory(callFactory = { client }))
        }
        .diskCache {
            DiskCache.Builder()
                .directory(File(context.cacheDir, "image_cache").toOkioPath())
                .maxSizeBytes(diskCacheBytes())
                .build()
        }
        .build()
}
