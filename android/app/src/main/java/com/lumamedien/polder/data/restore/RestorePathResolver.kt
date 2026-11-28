package com.lumamedien.polder.data.restore

import com.lumamedien.polder.util.FileNames

/** MediaStore-Collection für das Anlegen. */
enum class TargetCollection { IMAGES, VIDEO, DOWNLOADS, FILES }

/** Wohin eine Datei zurückgespielt wird. */
sealed interface RestoreTarget {
    val relativePath: String

    /** Über MediaStore.insert (RELATIVE_PATH, IS_PENDING). */
    data class MediaStoreTarget(val collection: TargetCollection, override val relativePath: String) : RestoreTarget

    /** Direkt per File (nur mit „Zugriff auf alle Dateien“), relativ zum externen Speicher. */
    data class DirectFile(override val relativePath: String) : RestoreTarget
}

data class RestorePlan(val target: RestoreTarget, val displayName: String)

/** Herkunftsangaben, soweit fürs Zurückspielen nötig. */
data class RestoreSource(
    val origin: String,
    val relativePath: String?,
    val bucketDisplayName: String?,
    val originalFilename: String?,
    val takeoutAlbum: String?,
    val isPrimary: Boolean,
)

data class RestoreInput(
    val mediaId: String,
    val isVideo: Boolean,
    val fileExt: String?,
    val sources: List<RestoreSource>,
    /** Titel eines Google-Albums des Mediums (für Ersatzordner). */
    val albumTitle: String?,
    /** Jahr der Aufnahme (Ortszeit) für Takeout ohne Album. */
    val takenYear: Int,
    val isExternalStorageManager: Boolean,
)

/**
 * Reine Pfadlogik fürs Zurückspielen (unit-getestet), Entscheidungen F-4/F-9:
 * - nur in den zuerst gesicherten Ordner (isPrimary),
 * - Standardordner (DCIM/, Pictures/, Movies/, Download/, Documents/) über MediaStore,
 * - Android/media/<paket>/… und andere Ordner nur mit „Zugriff auf alle Dateien“ direkt,
 *   sonst Ersatzordner Pictures/<Ordnername oder Album>/,
 * - Takeout ohne Gerätepfad → Pictures/Google-Import/<Album oder Jahr>/.
 */
object RestorePathResolver {
    const val GOOGLE_IMPORT_DIR = "Google-Import"

    private val IMAGE_DIRS = setOf("DCIM", "Pictures", "Download", "Documents")
    private val VIDEO_DIRS = setOf("DCIM", "Movies", "Pictures", "Download", "Documents")

    fun plan(input: RestoreInput): RestorePlan {
        val primary = input.sources.firstOrNull { it.isPrimary }
            ?: input.sources.firstOrNull { it.origin == "device" && !it.relativePath.isNullOrBlank() }
            ?: input.sources.firstOrNull()
        val displayName = sanitizeFileName(
            primary?.originalFilename?.takeIf { it.isNotBlank() }
                ?: input.sources.firstNotNullOfOrNull { it.originalFilename?.takeIf { n -> n.isNotBlank() } }
                ?: (input.mediaId + (input.fileExt?.let { ".$it" } ?: "")),
        )
        val path = normalizePath(primary?.relativePath)
        val fallbackFolder = sanitizeFolder(
            primary?.bucketDisplayName?.takeIf { it.isNotBlank() }
                ?: input.albumTitle?.takeIf { it.isNotBlank() }
                ?: "Polder",
        )
        val fallback = RestoreTarget.MediaStoreTarget(
            if (input.isVideo) TargetCollection.VIDEO else TargetCollection.IMAGES,
            "Pictures/$fallbackFolder/",
        )

        if (primary == null || path == null || primary.origin != "device") {
            // Takeout bzw. ohne Gerätepfad
            val folder = sanitizeFolder(
                primary?.takeoutAlbum?.takeIf { it.isNotBlank() }
                    ?: input.albumTitle?.takeIf { it.isNotBlank() }
                    ?: input.takenYear.toString(),
            )
            return RestorePlan(
                RestoreTarget.MediaStoreTarget(
                    if (input.isVideo) TargetCollection.VIDEO else TargetCollection.IMAGES,
                    "Pictures/$GOOGLE_IMPORT_DIR/$folder/",
                ),
                displayName,
            )
        }

        if (path.startsWith("Android/", ignoreCase = true)) {
            return RestorePlan(if (input.isExternalStorageManager) RestoreTarget.DirectFile(path) else fallback, displayName)
        }

        val top = path.substringBefore('/')
        val allowed = if (input.isVideo) VIDEO_DIRS else IMAGE_DIRS
        val canonicalTop = allowed.firstOrNull { it.equals(top, ignoreCase = true) }
        if (canonicalTop != null) {
            val rel = canonicalTop + path.substring(top.length)
            val collection = when (canonicalTop) {
                "Download" -> TargetCollection.DOWNLOADS
                "Documents" -> TargetCollection.FILES
                else -> if (input.isVideo) TargetCollection.VIDEO else TargetCollection.IMAGES
            }
            return RestorePlan(RestoreTarget.MediaStoreTarget(collection, rel), displayName)
        }
        // Nicht-Standard-Ordner (z. B. „Telegram/“): nur direkt, sonst Ersatzordner
        return RestorePlan(if (input.isExternalStorageManager) RestoreTarget.DirectFile(path) else fallback, displayName)
    }

    /** "DCIM/Camera" → "DCIM/Camera/"; leer → null; keine führenden Schrägstriche oder "..". */
    fun normalizePath(path: String?): String? {
        if (path.isNullOrBlank()) return null
        val parts = path.replace('\\', '/').split('/').map { it.trim() }.filter { it.isNotEmpty() && it != "." && it != ".." }
        if (parts.isEmpty()) return null
        return parts.joinToString("/", postfix = "/")
    }

    fun sanitizeFileName(name: String): String {
        // Täuschende Unicode-Zeichen (Bidi-Umkehr der Endung, Nullbreite) entfernen; Länge in UTF-8-Bytes begrenzen
        // (255-Byte-Grenze der Dateisysteme, sonst scheitert das Anlegen), die Endung bleibt erhalten
        val cleaned = name.filterNot { FileNames.isDeceptive(it) }
            .replace(Regex("""[/\\:*?"<>|\u0000-\u001f]"""), "_").trim().trimStart('.')
        return FileNames.limitBytes(cleaned.ifEmpty { "Datei" }, FileNames.MAX_BYTES)
    }

    fun sanitizeFolder(name: String): String = sanitizeFileName(name).take(100)

    /** "IMG.jpg" → "IMG (1).jpg", "IMG (2).jpg" … bis [exists] false liefert. */
    fun uniqueName(name: String, exists: (String) -> Boolean): String {
        if (!exists(name)) return name
        val dot = name.lastIndexOf('.')
        val base = if (dot > 0) name.substring(0, dot) else name
        val ext = if (dot > 0) name.substring(dot) else ""
        var i = 1
        while (true) {
            val candidate = "$base ($i)$ext"
            if (!exists(candidate)) return candidate
            i++
        }
    }
}
