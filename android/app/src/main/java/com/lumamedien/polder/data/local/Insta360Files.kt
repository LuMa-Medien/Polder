package com.lumamedien.polder.data.local

import com.lumamedien.polder.util.MediaTypes

/**
 * Originaldateien der Insta360-Kameras (docs/KONZEPT-360.md, rein und unit-getestet).
 *
 * `.insv` (Video), `.insp` (Foto) und `.lrv` (Proxy-Video der Kamera) kennt der MediaStore nicht als Bild/Video
 * (MEDIA_TYPE_NONE). Sichtbar sind sie anderen Apps nur mit „Zugriff auf alle Dateien“ (MANAGE_EXTERNAL_STORAGE,
 * optional, auch fürs Zurückspielen genutzt) – dann nimmt die Sicherung sie mit. Ein LRV wird nur gesichert, wenn
 * das zugehörige Original (gleicher Ordner, gleicher Aufnahme-Schlüssel) ebenfalls auf dem Gerät liegt.
 *
 * Namen: <Präfix>_<YYYYMMDD>_<HHMMSS>_<Linse/Proxy>_<NNN>.<Endung>, z. B. VID_20250301_101500_00_008.insv und
 * LRV_20250301_101500_01_008.lrv.
 */
object Insta360Files {

    private val KEY = Regex("(\\d{8})_(\\d{6})_\\d{2}_(\\d{3})")

    fun isCamera360(name: String?): Boolean = MediaTypes.ext(name) in MediaTypes.CAMERA_360_EXT

    fun isVideo(name: String?): Boolean = MediaTypes.ext(name).let { it == "insv" || it == "lrv" }

    fun isProxy(name: String?): Boolean = MediaTypes.ext(name) == "lrv"

    /** MIME wie der Server (MP4- bzw. JPEG-Container). */
    fun mimeType(name: String?): String = if (isVideo(name)) "video/mp4" else "image/jpeg"

    /** Aufnahme-Schlüssel „YYYYMMDD_HHMMSS_NNN“ (ohne Linsen-/Proxy-Ziffern) oder null. */
    fun captureKey(name: String?): String? {
        val m = KEY.find(name ?: return null) ?: return null
        return "${m.groupValues[1]}_${m.groupValues[2]}_${m.groupValues[3]}"
    }

    /**
     * LIKE-Muster (ESCAPE '\') für das Original eines Proxy-Videos: VID_…_<Zeit>_??_<NNN>.insv. null, wenn der Name
     * keinem Kamera-Namen entspricht (dann wird das LRV nicht gesichert).
     */
    fun originalPatternFor(lrvName: String?): String? {
        if (!isProxy(lrvName)) return null
        val m = KEY.find(lrvName ?: return null) ?: return null
        return "%${m.groupValues[1]}\\_${m.groupValues[2]}\\_%\\_${m.groupValues[3]}.insv"
    }

    /**
     * SQL-Bedingung für MediaStore.Files: Insta360-Dateien, die der MediaStore nicht als Bild/Video führt (nur mit
     * Zugriff auf alle Dateien sichtbar). Als Bild/Video erkannte erfasst der normale Abgleich ohnehin.
     */
    fun selection(mediaTypeColumn: String, nameColumn: String, imageType: Int, videoType: Int): String =
        "($mediaTypeColumn NOT IN ($imageType, $videoType) AND (" +
            MediaTypes.CAMERA_360_EXT.joinToString(" OR ") { "lower($nameColumn) LIKE '%.$it'" } + "))"
}
