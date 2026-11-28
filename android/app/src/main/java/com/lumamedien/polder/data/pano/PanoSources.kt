package com.lumamedien.polder.data.pano

import com.lumamedien.polder.data.remote.dto.PlaybackDto
import com.lumamedien.polder.data.remote.dto.ProjectionParamsDto

/** Kann das Gerät eine Quelle dekodieren? */
enum class DecodeSupport { SMOOTH, SUPPORTED, NONE }

/** Abspielbare Quelle eines 360°-Videos. */
data class PanoSource(
    val kind: Kind,
    /**
     * Cloud-ID für den Range-Stream: Original bzw. Proxy-Medium (Mediathek); mit [playbackId] die ID des Originals
     * (Abruf über `…/playback/{playbackId}`). null = nur lokal.
     */
    val mediaId: String?,
    /** lokale Kopie (content://), wird bevorzugt */
    val localUri: String?,
    val codec: String?,
    val width: Int?,
    val height: Int?,
    val projection: String,
    val params: ProjectionParamsDto?,
    /** Abspielversion (LRV einer Datei, vom PC erzeugt); null = [mediaId] selbst wird gestreamt. */
    val playbackId: String? = null,
    /** Größe in Byte (Cache-Schlüssel der Abspielversionen); 0 = unbekannt */
    val size: Long = 0,
) {
    enum class Kind {
        /** die Aufnahme selbst */
        ORIGINAL,

        /** Proxy-Video der Kamera (LRV): verknüpftes Medium bzw. LRV-Datei im selben Ordner */
        PROXY,

        /** vom PC (polder-agent/Desktop-App) erzeugte Abspielversion */
        GENERATED,
    }

    /** Decoder-MIME für MediaCodecList (null = unbekannt → als „vielleicht“ behandeln). */
    val decoderMime: String? get() = PanoSources.decoderMime(codec)
}

/**
 * Quellenwahl für 360°-Videos (rein, unit-getestet): das Original (Range-Stream bzw. lokale Kopie), außer bei
 * getrennten Linsenspuren (ein Player liefert nur eine Videospur); danach die Proxy-Videos der Kamera (LRV) und zuletzt
 * die vom PC erzeugten Abspielversionen (docs/API.md „360°-Abspielversionen“). Der Server wandelt nichts um – passt
 * keine Quelle, zeigt der Viewer eine Meldung mit „Auf Gerät speichern“.
 */
object PanoSources {
    const val SOURCE_PROXY = "proxy"
    const val SOURCE_LRV = "lrv"
    const val SOURCE_GENERATED = "generated"

    fun decoderMime(codec: String?): String? = when (codec?.lowercase()) {
        "h264", "avc", "avc1" -> "video/avc"
        "hevc", "h265", "hvc1", "hev1" -> "video/hevc"
        "av1", "av01" -> "video/av01"
        "vp9" -> "video/x-vnd.on2.vp9"
        "vp8" -> "video/x-vnd.on2.vp8"
        else -> null
    }

    /** Einsetzbar als eigenständige Videospur: bekannte Projektion, nicht in getrennten Spuren. */
    private fun playable(p: PlaybackDto): Boolean =
        Projections.isKnown(p.projection) && p.projectionParams?.layout != Projections.LAYOUT_TWO_TRACKS

    /** Gültige Einträge aus `FileNode.preview.playback` (`lrv` | `generated` mit `id`). */
    fun validFilePlayback(list: List<PlaybackDto>): List<PlaybackDto> =
        list.filter { (it.source == SOURCE_LRV || it.source == SOURCE_GENERATED) && !it.id.isNullOrEmpty() && playable(it) }

    /** Gültige Einträge aus `Media.playback` (`proxy` mit `mediaId`, `generated` mit `id`) – für cloud_media.pano_json. */
    fun validMediaPlayback(list: List<PlaybackDto>): List<PlaybackDto> = list.filter {
        when (it.source) {
            SOURCE_PROXY -> !it.mediaId.isNullOrEmpty() && playable(it)
            SOURCE_GENERATED -> !it.id.isNullOrEmpty() && playable(it)
            else -> false
        }
    }

    fun candidates(
        cloudId: String?,
        localUri: String?,
        projection: String,
        params: ProjectionParamsDto?,
        codec: String?,
        width: Int?,
        height: Int?,
        playback: List<PlaybackDto>,
        proxyLocalUri: (String) -> String? = { null },
    ): List<PanoSource> {
        val out = ArrayList<PanoSource>()
        if (params?.layout != Projections.LAYOUT_TWO_TRACKS && (cloudId != null || localUri != null)) {
            out.add(PanoSource(PanoSource.Kind.ORIGINAL, cloudId, localUri, codec, width, height, projection, params))
        }
        val extra = playback.mapNotNull { p -> playbackSource(p, cloudId, proxyLocalUri) }
        // LRV der Kamera vor der erzeugten Version (Reihenfolge innerhalb einer Art wie vom Server)
        out.addAll(extra.filter { it.kind == PanoSource.Kind.PROXY })
        out.addAll(extra.filter { it.kind == PanoSource.Kind.GENERATED })
        return out
    }

    private fun playbackSource(p: PlaybackDto, cloudId: String?, proxyLocalUri: (String) -> String?): PanoSource? {
        if (!playable(p)) return null
        val proj = p.projection ?: return null
        fun make(kind: PanoSource.Kind, mediaId: String, playbackId: String?, local: String?) =
            PanoSource(kind, mediaId, local, p.videoCodec, p.width, p.height, proj, p.projectionParams, playbackId, p.size)
        return when (p.source) {
            // Mediathek: verknüpftes Proxy-Medium, eigener Original-Stream (auch lokal vorhanden)
            SOURCE_PROXY -> p.mediaId?.let { make(PanoSource.Kind.PROXY, it, null, proxyLocalUri(it)) }
            // Dateien: LRV im selben Ordner, über /files/nodes/{id}/playback/{lrvId}
            SOURCE_LRV -> {
                val id = p.id ?: return null
                make(PanoSource.Kind.PROXY, cloudId ?: return null, id, null)
            }
            // Mediathek (mediaId = Original) und Dateien: vom PC erzeugt
            SOURCE_GENERATED -> {
                val id = p.id ?: return null
                make(PanoSource.Kind.GENERATED, p.mediaId ?: cloudId ?: return null, id, null)
            }
            else -> null
        }
    }

    data class Pick(val source: PanoSource, val smooth: Boolean)

    /**
     * Erste flüssig dekodierbare Quelle, sonst die erste überhaupt unterstützte. Größer als [maxSize] (Textur-/Decoder-
     * grenze) wird übersprungen; [exclude] = schon gescheiterte Quellen.
     */
    fun pick(
        candidates: List<PanoSource>,
        maxSize: Int,
        exclude: Set<PanoSource> = emptySet(),
        check: (PanoSource) -> DecodeSupport,
    ): Pick? {
        var fallback: Pick? = null
        for (c in candidates) {
            if (c in exclude) continue
            val w = c.width
            val h = c.height
            if (w != null && h != null && maxOf(w, h) > maxSize) continue
            when (check(c)) {
                DecodeSupport.SMOOTH -> return Pick(c, true)
                DecodeSupport.SUPPORTED -> if (fallback == null) fallback = Pick(c, false)
                DecodeSupport.NONE -> Unit
            }
        }
        return fallback
    }

    /** Größte Kantenlänge laut Metadaten, für die Meldung „8K-Original“ (gerundet auf K). */
    fun kLabel(width: Int?, height: Int?): String? {
        val m = maxOf(width ?: 0, height ?: 0)
        return if (m >= 1000) "${(m + 500) / 1000}K" else null
    }
}
