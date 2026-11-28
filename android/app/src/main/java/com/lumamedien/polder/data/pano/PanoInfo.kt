package com.lumamedien.polder.data.pano

import com.lumamedien.polder.data.remote.dto.MediaDto
import com.lumamedien.polder.data.remote.dto.PlaybackDto
import com.lumamedien.polder.data.remote.dto.ProjectionParamsDto
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.Json

/** Projektionen laut docs/API.md. */
object Projections {
    const val EQUIRECTANGULAR = "equirectangular"
    const val DUAL_FISHEYE = "dual_fisheye"
    const val LAYOUT_SIDE_BY_SIDE = "side_by_side"
    const val LAYOUT_TWO_TRACKS = "two_tracks"

    fun isKnown(projection: String?): Boolean = projection == EQUIRECTANGULAR || projection == DUAL_FISHEYE
}

/**
 * 360°-Angaben eines Cloud-Mediums, als JSON in `cloud_media.pano_json` gespeichert (Projektionsparameter und
 * Abspielversionen: Proxy-Video der Kamera, vom PC erzeugt). Die Projektion selbst steht in `cloud_media.projection`
 * (für Raster-Kennzeichen und Viewer-Wahl).
 */
@Serializable
data class PanoInfo(
    val params: ProjectionParamsDto? = null,
    val playback: List<PlaybackDto> = emptyList(),
)

/** (De-)Serialisierung von [PanoInfo] (rein, unit-getestet). */
object PanoJson {
    private val json = Json {
        ignoreUnknownKeys = true
        explicitNulls = false
        encodeDefaults = false
    }

    /** Spalte pano_json aus dem Media-Objekt; null für normale Medien. */
    fun encode(dto: MediaDto): String? {
        if (!Projections.isKnown(dto.projection)) return null
        val playback = PanoSources.validMediaPlayback(dto.playback)
        return json.encodeToString(PanoInfo.serializer(), PanoInfo(dto.projectionParams, playback))
    }

    fun decode(value: String?): PanoInfo? {
        if (value.isNullOrEmpty()) return null
        return try {
            json.decodeFromString(PanoInfo.serializer(), value)
        } catch (_: Exception) {
            null
        }
    }
}

/** Alles, was die 360°-Ansicht über ein Cloud-Medium braucht (aus cloud_media, MediaRepository.panoSpec). */
data class PanoSpec(
    val cloudId: String,
    val projection: String,
    val params: ProjectionParamsDto?,
    val videoCodec: String?,
    val width: Int?,
    val height: Int?,
    val localUri: String?,
    val playback: List<PlaybackDto>,
    /** lokale Kopien der Proxy-Medien (falls auf dem Gerät) */
    val proxyLocalUris: Map<String, String> = emptyMap(),
) {
    fun candidates(): List<PanoSource> = PanoSources.candidates(
        cloudId = cloudId,
        localUri = localUri,
        projection = projection,
        params = params,
        codec = videoCodec,
        width = width,
        height = height,
        playback = playback,
        proxyLocalUri = { proxyLocalUris[it] },
    )
}
