package com.lumamedien.polder.provider

import com.lumamedien.polder.util.MediaTypes
import java.security.MessageDigest
import java.util.Locale
import kotlin.math.roundToInt

/** Reine Hilfslogik des CloudMediaProviders (ohne Android, unit-getestet). */
object CloudPickerLogic {

    const val DEFAULT_PAGE_SIZE = 500
    const val MAX_PAGE_SIZE = 2000

    private const val TOKEN_PREFIX = "o:"

    /**
     * Fassung der Sammlungs-Kennung. Erhöhen, wenn die Bildauswahl ihren Cloud-Bestand einmal komplett verwerfen und neu
     * laden muss (sie vergleicht die Kennung bei jedem Abgleich; eine neue Kennung = Vollabgleich mit Zurücksetzen).
     * 1: ursprüngliche Kennung (ohne „:v…“ im Ausgangswert).
     * 2: MEDIA_STORE_URI wird geliefert – schon übernommene Einträge kennen ihre lokale Kopie sonst nicht.
     */
    const val COLLECTION_VERSION = 2

    /**
     * Stabile Kennung der Sammlung (Konto): erste 16 Hex-Zeichen von SHA-256 über Konto-ID, E-Mail und
     * [COLLECTION_VERSION].
     */
    fun collectionId(accountId: Long?, email: String?): String {
        val seed = "polder:" + (accountId?.toString() ?: "-") + ":" + (email?.trim()?.lowercase(Locale.ROOT) ?: "-") +
            ":v$COLLECTION_VERSION"
        val digest = MessageDigest.getInstance("SHA-256").digest(seed.toByteArray(Charsets.UTF_8))
        val sb = StringBuilder(16)
        for (i in 0 until 8) sb.append(String.format(Locale.ROOT, "%02x", digest[i].toInt() and 0xff))
        return sb.toString()
    }

    /** Seitengröße aus der Anfrage (≤ 0 oder fehlend → Standard, nach oben begrenzt). */
    fun pageSize(requested: Int): Int = if (requested <= 0) DEFAULT_PAGE_SIZE else minOf(requested, MAX_PAGE_SIZE)

    /** Seitenmarke "o:<Versatz>" → Versatz; fehlt/ungültig → 0. */
    fun pageOffset(token: String?): Int {
        if (token == null || !token.startsWith(TOKEN_PREFIX)) return 0
        return token.substring(TOKEN_PREFIX.length).toIntOrNull()?.takeIf { it >= 0 } ?: 0
    }

    /** Marke der nächsten Seite; null, wenn die Seite nicht voll war (= letzte Seite). */
    fun nextPageToken(offset: Int, returned: Int, pageSize: Int): String? =
        if (returned >= pageSize) TOKEN_PREFIX + (offset + returned) else null

    /** content://media/<Volume>/(images/media | video/media | file)/<ID> – Formen, die der Scanner speichert. */
    private val MEDIA_STORE_URI = Regex("content://media/([A-Za-z0-9_-]+)/(images/media|video/media|file)/([0-9]{1,18})")

    /**
     * Wert für MediaColumns.MEDIA_STORE_URI: die erste lokale Kopie als MediaStore-URI, sonst null.
     *
     * Die Bildauswahl (AOSP MediaProvider, PickerDbFacade.cursorToContentValue) liest daraus nur die ID
     * (ContentUris.parseId = letztes Pfadsegment als Zahl; ein nicht-numerisches Segment ließe die ganze Seite
     * scheitern) und speichert sie als local_id. Ein Cloud-Eintrag wird nur dann ausgeblendet (is_visible = NULL),
     * solange ein sichtbarer lokaler Eintrag mit derselben ID in ihrer Datenbank steht (UNIQUE(local_id, is_visible));
     * lokale Medien im Papierkorb, ausstehende (IS_PENDING) oder auf nicht eingebundenen Volumes fehlen dort, dann
     * bleibt das Cloud-Medium sichtbar. Verschwindet das lokale Medium später, macht die Bildauswahl den Cloud-Eintrag
     * selbst wieder sichtbar. Deshalb nur liefern, wenn sicher gültig: URI in einer der Scanner-Formen, ID im URI
     * gleich [localId] (sonst ist die Verknüpfung widersprüchlich) – Abfrage/Fragment werden entfernt.
     */
    fun mediaStoreUri(localId: Long?, localUri: String?): String? {
        if (localId == null || localId <= 0 || localUri.isNullOrEmpty()) return null
        val m = MEDIA_STORE_URI.matchEntire(localUri.substringBefore('#').substringBefore('?')) ?: return null
        val id = m.groupValues[3].toLongOrNull() ?: return null
        if (id != localId) return null
        return "content://media/" + m.groupValues[1] + "/" + m.groupValues[2] + "/" + id
    }

    /** Wert für MediaColumns.STANDARD_MIME_TYPE_EXTENSION: 0 = keine, 1 = GIF, 3 = animiertes WebP (hier nie erkannt). */
    fun standardMimeExtension(mime: String?): Int =
        if (mime != null && mime.substringBefore(';').trim().equals("image/gif", ignoreCase = true)) 1 else 0

    // ---- Alben ----

    /**
     * Frühere Album-ID für Favoriten. Wird nicht mehr angeboten (die Bildauswahl zeigt selbst ein zusammengeführtes
     * „Favoriten“-Album aus IS_FAVORITE), aber noch aufgelöst, falls die Bildauswahl sie zwischengespeichert hat.
     */
    const val LEGACY_FAVORITES_ALBUM_ID = "polder-favorites"

    /** Album-ID der Bildauswahl → Ordner (Nutzer-Album, Herkunfts-Kategorie, Favoriten); sonst null. */
    fun albumDir(albumId: String?): DocId.Dir? {
        if (albumId.isNullOrEmpty()) return null
        if (albumId == LEGACY_FAVORITES_ALBUM_ID) return DocId.Favorites
        return when (val id = DocId.parse(albumId)) {
            is DocId.Album, is DocId.Category, DocId.Favorites -> id as DocId.Dir
            else -> null
        }
    }

    /** Cover eines Nutzer-Albums: das vom Server gewählte, wenn es sichtbar ist, sonst das neueste Medium. */
    fun albumCover(preferredId: String?, preferredVisible: Boolean, newestId: String?): String? =
        if (!preferredId.isNullOrEmpty() && preferredVisible) preferredId else newestId

    /** Anzeigename eines Albums (leere Titel bekommen einen Platzhalter). */
    fun albumTitle(title: String?, fallback: String): String = title?.trim()?.ifEmpty { null } ?: fallback

    // ---- Anfrage-Argumente ----

    /**
     * Welche Argumente eine Medienabfrage berücksichtigt hat. Die Bildauswahl prüft das über
     * ContentResolver.EXTRA_HONORED_ARGS und verwirft den Cursor (IllegalStateException), wenn z. B. bei einer
     * Album- oder inkrementellen Synchronisierung EXTRA_ALBUM_ID bzw. EXTRA_SYNC_GENERATION fehlt.
     */
    data class Honored(val albumId: Boolean, val syncGeneration: Boolean, val pageSize: Boolean, val pageToken: Boolean)

    /** onQueryMedia: Album-ID schlägt den Synchronisierungsstand (Albuminhalt wird immer vollständig geliefert). */
    fun honoredForMedia(hasAlbumId: Boolean, hasSyncGeneration: Boolean, hasPageSize: Boolean, hasPageToken: Boolean): Honored =
        Honored(
            albumId = hasAlbumId,
            syncGeneration = hasSyncGeneration && !hasAlbumId,
            pageSize = hasPageSize,
            pageToken = hasPageToken,
        )

    // ---- Video-Vorschau ----

    /**
     * Fehlercode von Media3 (PlaybackException.errorCode) → wiederholbar? Nur Netz-/Zeitfehler; alles andere
     * (404, kein Zugriff, Format nicht lesbar, Decoder) ist dauerhaft.
     */
    fun isRetriablePlaybackError(errorCode: Int): Boolean = errorCode in RETRIABLE_PLAYBACK_ERRORS

    /** 1003 Zeitüberschreitung, 2000 E/A unbekannt, 2001 Verbindung fehlgeschlagen, 2002 Verbindungs-Zeitüberschreitung. */
    private val RETRIABLE_PLAYBACK_ERRORS = setOf(1003, 2000, 2001, 2002)

    /**
     * Anzeigegröße eines Videos für PLAYBACK_STATE_MEDIA_SIZE_CHANGED (Seitenverhältnis der Pixel berücksichtigt);
     * null bei unbekannter Größe.
     */
    fun videoDisplaySize(width: Int, height: Int, pixelRatio: Float): Pair<Int, Int>? {
        if (width <= 0 || height <= 0) return null
        val ratio = if (pixelRatio > 0f && pixelRatio.isFinite()) pixelRatio else 1f
        return Pair(maxOf(1, (width * ratio).roundToInt()), height)
    }
}

/** Art der Vorschau, die onOpenPreview liefert. */
enum class PreviewKind {
    /** Raster-Thumb (~320 px, dauerhaft gespeichert). */
    THUMB,

    /** Große Vorschau: große Server-Vorschau bzw. Original, auf die angefragte Größe verkleinert. */
    FULL,
}

/** Größenwahl für onOpenPreview (rein, unit-getestet). */
object PreviewMath {

    /** Bis zu dieser Kantenlänge (angefragt) reicht das Raster-Thumb. */
    const val THUMB_MAX_REQUEST = 512

    /** Kantenlänge großer Vorschauen, wenn die Anfrage keine brauchbare Größe nennt. */
    const val DEFAULT_FULL_EDGE = 2048

    /** Obergrenze großer Vorschauen (Speicher: 2560² × 4 Byte ≈ 26 MB je Bild beim Dekodieren). */
    const val MAX_FULL_EDGE = 2560

    /** Untergrenze großer Vorschauen. */
    const val MIN_FULL_EDGE = 768

    /** Stufen, damit ähnliche Anfragen dieselbe Cache-Datei treffen. */
    const val EDGE_STEP = 256

    /**
     * Thumb oder große Vorschau? Ausdrücklich angefragtes Thumb (EXTRA_PREVIEW_THUMBNAIL) oder kleine Anfrage
     * (Raster) → Thumb; sonst groß (auch bei fehlender/ungültiger Größe, z. B. „Originalgröße“ = negativ).
     */
    fun kind(thumbnailRequested: Boolean, reqWidth: Int, reqHeight: Int): PreviewKind {
        if (thumbnailRequested) return PreviewKind.THUMB
        val edge = maxOf(reqWidth, reqHeight)
        return if (edge in 1..THUMB_MAX_REQUEST) PreviewKind.THUMB else PreviewKind.FULL
    }

    /**
     * Längste Kante der großen Vorschau: längste angefragte Kante (das Bild passt dann auch gedreht in die Anzeige),
     * auf [EDGE_STEP] aufgerundet und auf [MIN_FULL_EDGE]..[MAX_FULL_EDGE] begrenzt.
     */
    fun fullEdge(reqWidth: Int, reqHeight: Int): Int {
        val edge = maxOf(reqWidth, reqHeight)
        if (edge <= 0) return DEFAULT_FULL_EDGE
        val stepped = ((edge.toLong() + EDGE_STEP - 1) / EDGE_STEP * EDGE_STEP).coerceAtMost(MAX_FULL_EDGE.toLong()).toInt()
        return stepped.coerceIn(MIN_FULL_EDGE, MAX_FULL_EDGE)
    }

    /** Größe innerhalb eines Quadrats [maxEdge] (Seitenverhältnis bleibt, nie vergrößert); null bei ungültiger Quelle. */
    fun fitWithin(srcWidth: Int, srcHeight: Int, maxEdge: Int): Pair<Int, Int>? {
        if (srcWidth <= 0 || srcHeight <= 0 || maxEdge <= 0) return null
        val longest = maxOf(srcWidth, srcHeight)
        if (longest <= maxEdge) return Pair(srcWidth, srcHeight)
        val scale = maxEdge.toDouble() / longest
        return Pair(maxOf(1, (srcWidth * scale).roundToInt()), maxOf(1, (srcHeight * scale).roundToInt()))
    }

    /**
     * Große Server-Vorschau statt Original (wie die Vollansicht, FullImageRequest): nur wenn es sie gibt und das
     * Original nicht (gut) dekodierbar ist – RAW ohne DNG oder HEIC ohne lokale Kopie.
     */
    fun preferLargePreview(hasLarge: Boolean, isRaw: Boolean, fileExt: String?, mime: String?, hasLocalCopy: Boolean): Boolean {
        if (!hasLarge) return false
        val rawUndecodable = isRaw && !MediaTypes.isDng(fileExt, mime)
        return rawUndecodable || (MediaTypes.isHeif(fileExt, mime) && !hasLocalCopy)
    }

    /** Name der Cache-Datei einer großen Vorschau (Stand im Namen: Änderungen am Medium erzeugen eine neue Datei). */
    fun fullCacheName(safeId: String, generation: Long, edge: Int): String = "$safeId-g$generation-p$edge.jpg"
}

/** Eintrag des Vorschau-Caches (Name, Größe, letzte Nutzung). */
data class CacheEntry(val name: String, val size: Long, val lastModified: Long)

/** Aufräumen des Vorschau-Caches cacheDir/cloudpicker (rein, unit-getestet). */
object PreviewCachePolicy {

    /** Ab dieser Gesamtgröße wird aufgeräumt … */
    const val MAX_BYTES = 128L * 1024 * 1024

    /** … bis höchstens diese Größe übrig ist (Abstand, damit nicht nach jeder Datei aufgeräumt wird). */
    const val TARGET_BYTES = 96L * 1024 * 1024

    /** Temp-Dateien, die älter sind, gelten als Reste abgebrochener Schreibvorgänge. */
    const val STALE_TMP_MS = 10L * 60 * 1000

    /**
     * Zu löschende Dateien: alte Temp-Dateien immer; liegt die Summe der übrigen über [maxBytes], die am längsten
     * nicht genutzten (lastModified aufsteigend), bis höchstens [targetBytes] übrig sind. Junge Temp-Dateien
     * (gerade im Schreiben) und [keep] (eben geliefert) bleiben unangetastet.
     */
    fun evictions(
        entries: List<CacheEntry>,
        now: Long,
        maxBytes: Long = MAX_BYTES,
        targetBytes: Long = TARGET_BYTES,
        keep: Set<String> = emptySet(),
    ): List<String> {
        val out = ArrayList<String>()
        val regular = ArrayList<CacheEntry>()
        for (e in entries) {
            if (e.name.endsWith(".tmp")) {
                if (now - e.lastModified > STALE_TMP_MS) out.add(e.name)
            } else {
                regular.add(e)
            }
        }
        var total = regular.sumOf { it.size }
        if (total <= maxBytes) return out
        for (e in regular.sortedWith(compareBy<CacheEntry>({ it.lastModified }, { it.name }))) {
            if (total <= targetBytes) break
            if (e.name in keep) continue
            out.add(e.name)
            total -= e.size
        }
        return out
    }
}

/** Größenberechnung für verkleinerte Vorschauen (rein, unit-getestet). */
object ThumbMath {

    /**
     * Größte Zweierpotenz als inSampleSize, bei der das Bild noch mindestens die angefragte Größe hat
     * (Breite UND Höhe). 1 = nicht verkleinern (Bild ist nicht größer als angefragt oder Eingaben ungültig).
     */
    fun inSampleSize(srcWidth: Int, srcHeight: Int, reqWidth: Int, reqHeight: Int): Int {
        if (srcWidth <= 0 || srcHeight <= 0 || reqWidth <= 0 || reqHeight <= 0) return 1
        var sample = 1
        while (srcWidth / (sample * 2) >= reqWidth && srcHeight / (sample * 2) >= reqHeight) sample *= 2
        return sample
    }
}
