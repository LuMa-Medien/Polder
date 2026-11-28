package com.lumamedien.polder.data.preview.coil

import com.lumamedien.polder.data.model.GalleryItem
import com.lumamedien.polder.data.model.MediaKind
import com.lumamedien.polder.data.remote.ApiUrls
import com.lumamedien.polder.util.MediaTypes

/**
 * Coil-Modell für eine Rastervorschau.
 * [key] = "c:<uuid>" | "l:<mediastoreId>"; [contentUri] = lokale Datei (Fallback / nur-lokal).
 * Verwendung: AsyncImage(model = ThumbRequest(item.key, item.contentUri, item.isVideo), …)
 */
data class ThumbRequest(
    val key: String,
    val contentUri: String? = null,
    val isVideo: Boolean = false,
    val mimeType: String? = null,
)

/**
 * Coil-Modell für die Vollbildanzeige:
 * lokal vorhanden → contentUri; RAW/HEIC → /previews/large; sonst /original (Coil-Disk-Cache).
 */
data class FullImageRequest(
    val cloudId: String?,
    val contentUri: String?,
    val mimeType: String?,
    val isRaw: Boolean,
    /** RAW, das lokal nicht decodierbar ist (kein DNG) → lieber große Vorschau vom Server. */
    val preferLargePreview: Boolean,
)

/** Eine Bildquelle der Vollansicht. */
sealed interface FullImageSource {
    /** Lokale Datei (content-URI). */
    data class Local(val contentUri: String) : FullImageSource

    /** Server-URL (Authorization setzt der gemeinsame OkHttp-Client). */
    data class Remote(val url: String) : FullImageSource
}

/**
 * Reihenfolge der Quellen für die Vollansicht (rein, unit-getestet, M8): Scheitert eine (lokale Datei gelöscht,
 * Teilzugriff entzogen, Vorschau 404), lädt der Fetcher die nächste.
 * - RAW (kein DNG) / HEIC ohne lokale Kopie: große Vorschau → lokal → (nicht bei RAW) Original,
 * - sonst: lokal → Original.
 */
object FullImageSources {
    fun candidates(r: FullImageRequest): List<FullImageSource> {
        val out = ArrayList<FullImageSource>(3)
        val local = r.contentUri?.let { FullImageSource.Local(it) }
        val id = r.cloudId
        val rawUndecodable = r.isRaw && !MediaTypes.isDng(null, r.mimeType)
        if (r.preferLargePreview && id != null) {
            out.add(FullImageSource.Remote(ApiUrls.preview(id, "large")))
            local?.let { out.add(it) }
            if (!rawUndecodable) out.add(FullImageSource.Remote(ApiUrls.original(id)))
        } else {
            local?.let { out.add(it) }
            if (id != null) out.add(FullImageSource.Remote(ApiUrls.original(id)))
        }
        return out
    }
}

fun GalleryItem.thumbRequest(): ThumbRequest = ThumbRequest(key, contentUri, mediaType == MediaKind.VIDEO, mimeType)

fun GalleryItem.fullImageRequest(): FullImageRequest {
    val heif = mimeType.equals("image/heic", true) || mimeType.equals("image/heif", true)
    val dng = mimeType.equals("image/x-adobe-dng", true) || mimeType.equals("image/dng", true)
    return FullImageRequest(
        cloudId = cloudId,
        contentUri = contentUri,
        mimeType = mimeType,
        isRaw = isRaw,
        preferLargePreview = (isRaw && !dng) || (heif && contentUri == null),
    )
}
