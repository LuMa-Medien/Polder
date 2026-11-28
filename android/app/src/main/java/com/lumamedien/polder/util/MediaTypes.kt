package com.lumamedien.polder.util

import java.util.Locale

/** Dateitypen wie auf dem Server (server/src/Media/MediaTypes.php). */
object MediaTypes {
    val RAW_EXT: Set<String> = setOf(
        "dng", "cr2", "cr3", "crw", "nef", "nrw", "arw", "srf", "sr2", "orf", "rw2", "raf",
        "pef", "srw", "raw", "3fr", "erf", "kdc", "mrw", "x3f", "iiq", "rwl",
    )

    /** Insta360-Originale (Dual-Fisheye) und deren Proxy-Video; Vorschau erzeugt der Server (equirektangular). */
    val CAMERA_360_EXT: Set<String> = setOf("insv", "insp", "lrv")

    private val HEIF_EXT = setOf("heic", "heif")
    private val HEIF_MIME = setOf("image/heic", "image/heif", "image/heic-sequence", "image/heif-sequence")

    fun ext(filename: String?): String {
        if (filename.isNullOrEmpty()) return ""
        val dot = filename.lastIndexOf('.')
        return if (dot < 0 || dot == filename.length - 1) "" else filename.substring(dot + 1).lowercase(Locale.ROOT)
    }

    fun isRaw(ext: String?): Boolean = ext != null && ext.lowercase(Locale.ROOT) in RAW_EXT

    fun isRawMime(mime: String?): Boolean {
        if (mime == null) return false
        val m = mime.lowercase(Locale.ROOT)
        return m == "image/x-adobe-dng" || m == "image/dng" || m.startsWith("image/x-") && RAW_EXT.any { m.endsWith(it) }
    }

    fun isHeif(ext: String?, mime: String?): Boolean =
        (ext != null && ext.lowercase(Locale.ROOT) in HEIF_EXT) || (mime != null && mime.lowercase(Locale.ROOT) in HEIF_MIME)

    /** RAW und HEIC bekommen zusätzlich die große Vorschau (2048 px). */
    fun needsLargePreview(ext: String?, mime: String?): Boolean = isRaw(ext) || isRawMime(mime) || isHeif(ext, mime)

    fun isDng(ext: String?, mime: String?): Boolean =
        ext.equals("dng", ignoreCase = true) || mime.equals("image/x-adobe-dng", ignoreCase = true) || mime.equals("image/dng", ignoreCase = true)
}
