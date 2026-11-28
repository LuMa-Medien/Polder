package com.lumamedien.polder.data.files

import java.util.Locale

/**
 * Kopplungscode eines Geräts (`XXXX-XXXX`, docs/API.md „Kopplung“): Eingabe normalisieren (rein, unit-getestet).
 */
object PairCode {
    const val RAW_LENGTH = 8

    /** Nur Großbuchstaben und Ziffern, höchstens 8 Zeichen, nach dem vierten ein Bindestrich („abcd2345“ → „ABCD-2345“). */
    fun normalize(input: String): String {
        val raw = raw(input)
        return if (raw.length <= 4) raw else raw.substring(0, 4) + "-" + raw.substring(4)
    }

    /** Die 8 Zeichen ohne Bindestrich (leer/kürzer, solange die Eingabe unvollständig ist). */
    fun raw(input: String): String =
        input.uppercase(Locale.ROOT).filter { it in 'A'..'Z' || it in '0'..'9' }.take(RAW_LENGTH)

    fun isComplete(input: String): Boolean = raw(input).length == RAW_LENGTH
}

/**
 * Einladungslink aus der Mail (`https://polder.example.org/#/invitation/<token>`, älter `…/#/einladung/<token>`) oder nur das Token
 * (rein, unit-getestet). Die App kann Fragment-URLs nicht als App-Link abfangen; der Nutzer fügt den Link ein.
 */
object InviteToken {
    private val MARKERS = listOf("#/invitation/", "#/einladung/")
    private val TOKEN = Regex("^[A-Za-z0-9_\\-]{16,200}$")

    fun extract(input: String): String? {
        val text = input.trim()
        if (text.isEmpty()) return null
        val marker = MARKERS.firstOrNull { it in text }
        val candidate = if (marker != null) {
            text.substringAfter(marker).takeWhile { it != '?' && it != '&' && it != '/' && it != '#' && !it.isWhitespace() }
        } else {
            text
        }
        return candidate.takeIf { TOKEN.matches(it) }
    }
}

/** Dateisortierung der Dateiliste (Werte wie `sort`/`order` in docs/API.md). */
enum class FileSortKey(val api: String) { NAME("name"), MODIFIED("modified"), SIZE("size") }

/** Zerlegung von Pfaden innerhalb eines Snapshots (`/etc/nginx`), rein und unit-getestet. */
object SnapshotPaths {
    const val ROOT = "/"

    /** Übergeordneter Pfad; null für die Wurzel. */
    fun parent(path: String): String? {
        val parts = segments(path)
        if (parts.isEmpty()) return null
        return if (parts.size == 1) ROOT else "/" + parts.dropLast(1).joinToString("/")
    }

    /** Pfadteile ohne leere Segmente. */
    fun segments(path: String): List<String> = path.split('/').filter { it.isNotEmpty() }

    /** Absoluter Pfad bis einschließlich des [index]-ten Teils. */
    fun upTo(path: String, index: Int): String {
        val parts = segments(path)
        if (index < 0) return ROOT
        return "/" + parts.take(index + 1).joinToString("/")
    }

    /** Name der letzten Ebene (leer bei der Wurzel). */
    fun name(path: String): String = segments(path).lastOrNull().orEmpty()
}

/** MIME-Zuordnung für Dateien der Cloud (rein, unit-getestet). */
object FileMimes {
    const val FALLBACK = "application/octet-stream"

    private val SERVER_MIME = Regex("^[a-z0-9.+-]+/[a-z0-9.+-]+$")

    private val BY_EXTENSION: Map<String, String> = mapOf(
        "pdf" to "application/pdf",
        "txt" to "text/plain",
        "csv" to "text/csv",
        "html" to "text/html",
        "htm" to "text/html",
        "json" to "application/json",
        "xml" to "application/xml",
        "zip" to "application/zip",
        "gz" to "application/gzip",
        "7z" to "application/x-7z-compressed",
        "rar" to "application/vnd.rar",
        "tar" to "application/x-tar",
        "apk" to "application/vnd.android.package-archive",
        "doc" to "application/msword",
        "docx" to "application/vnd.openxmlformats-officedocument.wordprocessingml.document",
        "xls" to "application/vnd.ms-excel",
        "xlsx" to "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
        "ppt" to "application/vnd.ms-powerpoint",
        "pptx" to "application/vnd.openxmlformats-officedocument.presentationml.presentation",
        "odt" to "application/vnd.oasis.opendocument.text",
        "ods" to "application/vnd.oasis.opendocument.spreadsheet",
        "odp" to "application/vnd.oasis.opendocument.presentation",
        "rtf" to "application/rtf",
        "epub" to "application/epub+zip",
        "mp3" to "audio/mpeg",
        "m4a" to "audio/mp4",
        "wav" to "audio/x-wav",
        "flac" to "audio/flac",
        "ogg" to "audio/ogg",
        "jpg" to "image/jpeg",
        "jpeg" to "image/jpeg",
        "png" to "image/png",
        "gif" to "image/gif",
        "webp" to "image/webp",
        "heic" to "image/heic",
        "svg" to "image/svg+xml",
        "mp4" to "video/mp4",
        "mov" to "video/quicktime",
        "mkv" to "video/x-matroska",
        "webm" to "video/webm",
        "avi" to "video/x-msvideo",
    )

    /**
     * Brauchbarer MIME-Typ: der vom Server, wenn er konkret ist (Haupt-/Untertyp, kein octet-stream), sonst aus der
     * Endung, sonst [FALLBACK].
     */
    fun resolve(mime: String?, fileName: String?): String {
        val m = mime?.substringBefore(';')?.trim()?.lowercase(Locale.ROOT).orEmpty()
        val slash = m.indexOf('/')
        // Nur Typen, die der Server annimmt (POST /files/uploads: ^[a-z0-9.+-]+/[a-z0-9.+-]+$, höchstens 100 Zeichen);
        // sonst würde die Datei mit 422 abgelehnt und nie gesichert
        if (slash in 1 until m.length - 1 && m != FALLBACK && m.length <= 100 && SERVER_MIME.matches(m)) return m
        val ext = fileName?.substringAfterLast('.', "")?.lowercase(Locale.ROOT).orEmpty()
        return BY_EXTENSION[ext] ?: FALLBACK
    }
}

/** Art eines Eintrags für das Symbol in der Dateiliste. */
enum class FileKind { FOLDER, IMAGE, VIDEO, AUDIO, DOCUMENT, ARCHIVE, OTHER }

object FileKinds {
    fun of(isFolder: Boolean, mime: String?, fileName: String?): FileKind {
        if (isFolder) return FileKind.FOLDER
        val m = FileMimes.resolve(mime, fileName)
        return when {
            m.startsWith("image/") -> FileKind.IMAGE
            m.startsWith("video/") -> FileKind.VIDEO
            m.startsWith("audio/") -> FileKind.AUDIO
            m == "application/zip" || m == "application/gzip" || m == "application/x-7z-compressed" ||
                m == "application/vnd.rar" || m == "application/x-tar" -> FileKind.ARCHIVE
            m == "application/pdf" || m.startsWith("text/") || m.contains("document") || m.contains("sheet") ||
                m.contains("presentation") || m == "application/msword" || m == "application/vnd.ms-excel" ||
                m == "application/vnd.ms-powerpoint" || m == "application/rtf" -> FileKind.DOCUMENT
            else -> FileKind.OTHER
        }
    }
}

/** Stabile Cache-Schlüssel (nur Buchstaben/Ziffern/Bindestriche) für geladene Dateien. */
object CacheKeys {
    /** Eine Datei der Cloud in einer bestimmten Version. */
    fun forNode(versionId: String?, nodeId: String): String = "n-" + (versionId ?: nodeId)

    /** Ordner als ZIP (ändert sich mit `updatedAt`). */
    fun forZip(nodeId: String, updatedAtMillis: Long?): String = "z-$nodeId-${updatedAtMillis ?: 0L}"

    /** Datei/Ordner eines Backup-Snapshots (der Snapshot ändert sich nicht). */
    fun forSnapshot(deviceId: String, snapshotId: String, path: String): String {
        val md = java.security.MessageDigest.getInstance("SHA-256")
        val digest = md.digest("$deviceId|$snapshotId|$path".toByteArray(Charsets.UTF_8))
        val hex = digest.joinToString("") { "%02x".format(it) }
        return "b-" + hex.take(32)
    }
}
