package com.lumamedien.polder.data.player

import android.media.MediaCodecList
import com.lumamedien.polder.data.pano.DecodeSupport
import com.lumamedien.polder.data.pano.PanoSource

/**
 * Kann das Gerät eine Videoquelle dekodieren? (MediaCodecList, Dekoder für den MIME-Typ mit passender Bildgröße.)
 * SMOOTH = Größe und 30 Bilder/s werden unterstützt (bei Hardware-Dekodern), SUPPORTED = Größe passt, NONE = nein.
 * Unbekannter Codec → SUPPORTED (ExoPlayer versucht es; scheitert es, nimmt der Viewer die nächste Quelle).
 */
object CodecSupport {

    private val decoders by lazy {
        try {
            MediaCodecList(MediaCodecList.REGULAR_CODECS).codecInfos.filter { !it.isEncoder }
        } catch (_: RuntimeException) {
            emptyList()
        }
    }

    fun check(source: PanoSource): DecodeSupport {
        val mime = source.decoderMime ?: return DecodeSupport.SUPPORTED
        val w = source.width
        val h = source.height
        var best = DecodeSupport.NONE
        for (info in decoders) {
            if (info.supportedTypes.none { it.equals(mime, ignoreCase = true) }) continue
            val caps = try {
                info.getCapabilitiesForType(mime).videoCapabilities
            } catch (_: IllegalArgumentException) {
                null
            } ?: continue
            if (w == null || h == null) return DecodeSupport.SUPPORTED
            // Hochformat-Grenzen mancher Dekoder: beide Ausrichtungen prüfen
            val sizeOk = caps.isSizeSupported(w, h) || caps.isSizeSupported(h, w)
            if (!sizeOk) continue
            val rateOk = caps.areSizeAndRateSupported(w, h, 30.0) || caps.areSizeAndRateSupported(h, w, 30.0)
            if (rateOk && info.isHardwareAccelerated) return DecodeSupport.SMOOTH
            best = DecodeSupport.SUPPORTED
        }
        return best
    }
}
