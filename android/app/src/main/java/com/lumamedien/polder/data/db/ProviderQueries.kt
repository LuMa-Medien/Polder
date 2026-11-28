package com.lumamedien.polder.data.db

import androidx.room.ColumnInfo
import androidx.room.Dao
import androidx.room.Query
import androidx.room.RawQuery
import androidx.sqlite.db.SupportSQLiteQuery
import com.lumamedien.polder.provider.DocId

/** Medium für DocumentsProvider/CloudMediaProvider (nur Cloud-Medien). */
data class ProviderMediaRow(
    @ColumnInfo(name = "id") val id: String,
    @ColumnInfo(name = "mime_type") val mimeType: String,
    /** image | video */
    @ColumnInfo(name = "media_type") val mediaType: String,
    @ColumnInfo(name = "file_ext") val fileExt: String?,
    @ColumnInfo(name = "size") val size: Long,
    /** Aufnahmezeit UTC-Millis. */
    @ColumnInfo(name = "taken_at") val takenAt: Long,
    @ColumnInfo(name = "duration_ms") val durationMs: Long?,
    @ColumnInfo(name = "is_favorite") val isFavorite: Boolean,
    @ColumnInfo(name = "has_thumb") val hasThumb: Boolean,
    /** Änderungszähler: [ProviderQueries.GENERATION] (Server-Stand bzw. Stand der lokalen Verknüpfung, Millis). */
    @ColumnInfo(name = "generation_millis") val generationMillis: Long,
    @ColumnInfo(name = "pack_period") val packPeriod: String,
    @ColumnInfo(name = "category_key") val categoryKey: String,
    @ColumnInfo(name = "category_label") val categoryLabel: String,
    /** Originaldateiname der primären Herkunft oder null. */
    @ColumnInfo(name = "display_name") val displayName: String?,
    /** Anzeigebreite/-höhe (Server: bereits um die EXIF-Orientierung gedreht) oder null. */
    @ColumnInfo(name = "width") val width: Int? = null,
    @ColumnInfo(name = "height") val height: Int? = null,
    @ColumnInfo(name = "is_raw") val isRaw: Boolean = false,
    /** Große Server-Vorschau (2048 px, nur RAW/HEIC) vorhanden. */
    @ColumnInfo(name = "has_large") val hasLarge: Boolean = false,
    /** Erste lokale Kopie (content-URI) oder null. */
    @ColumnInfo(name = "local_uri") val localUri: String? = null,
    /** MediaStore-ID der ersten lokalen Kopie oder null. */
    @ColumnInfo(name = "local_id") val localId: Long? = null,
)

/** Nutzer-Album für den CloudMediaProvider (nur Medien, die auch die Hauptabfrage liefert). */
data class ProviderAlbumRow(
    @ColumnInfo(name = "album_id") val albumId: String,
    @ColumnInfo(name = "title") val title: String,
    /** Vom Server gewähltes Cover oder null. */
    @ColumnInfo(name = "cover_media_id") val coverMediaId: String?,
    @ColumnInfo(name = "item_count") val itemCount: Int,
    /** Aufnahmezeit (UTC-Millis) des neuesten Mediums. */
    @ColumnInfo(name = "newest_taken_at") val newestTakenAt: Long,
    /** Ist das Server-Cover unter den sichtbaren Medien? */
    @ColumnInfo(name = "cover_visible") val coverVisible: Boolean,
    /** Neuestes sichtbares Medium (Ersatz-Cover). */
    @ColumnInfo(name = "newest_id") val newestId: String?,
)

/** Jahr (4 Zeichen) bzw. Monat (2 Zeichen) mit Anzahl. */
data class ProviderBucketRow(
    @ColumnInfo(name = "bucket") val bucket: String,
    @ColumnInfo(name = "item_count") val itemCount: Int,
)

data class ProviderCategoryRow(
    @ColumnInfo(name = "category_key") val categoryKey: String,
    @ColumnInfo(name = "category_label") val categoryLabel: String,
    @ColumnInfo(name = "item_count") val itemCount: Int,
)

/** Lesezugriffe der Provider (SQL aus [ProviderQueries]). Keine Schemaänderung. */
@Dao
interface ProviderDao {
    @RawQuery
    suspend fun mediaRows(query: SupportSQLiteQuery): List<ProviderMediaRow>

    @RawQuery
    suspend fun bucketRows(query: SupportSQLiteQuery): List<ProviderBucketRow>

    @RawQuery
    suspend fun categoryRows(query: SupportSQLiteQuery): List<ProviderCategoryRow>

    @RawQuery
    suspend fun albumRows(query: SupportSQLiteQuery): List<ProviderAlbumRow>

    @RawQuery
    suspend fun ids(query: SupportSQLiteQuery): List<String>

    @RawQuery
    suspend fun count(query: SupportSQLiteQuery): Int

    @RawQuery
    suspend fun longValue(query: SupportSQLiteQuery): Long

    @Query("SELECT * FROM album ORDER BY title COLLATE NOCASE")
    suspend fun albums(): List<AlbumEntity>

    @Query("SELECT * FROM album WHERE id = :id")
    suspend fun album(id: String): AlbumEntity?

    @Query("SELECT * FROM person ORDER BY name COLLATE NOCASE")
    suspend fun people(): List<PersonEntity>

    @Query("SELECT * FROM person WHERE id = :id")
    suspend fun person(id: String): PersonEntity?
}

/**
 * SQL für die Provider (reine Daten, unit-testbar). Sichtbarkeit wie in der App ([GalleryQueryBuilder]):
 * Zeitleiste/Kategorien ohne Ausgeblendete (hidden_in_timeline), Alben/Personen/Favoriten ohne Papierkorb
 * und Verknüpfungs-Ausgeblendete. Sortierung: Ortszeit absteigend.
 */
object ProviderQueries {

    /**
     * Änderungszähler (Synchronisierungsstand der Bildauswahl) eines Mediums, Alias c: Server-Stand (updated_at, sonst
     * created_at, sonst Aufnahmezeit) bzw. – falls größer – Stand der letzten Änderung der lokalen Verknüpfung
     * (local_ref_changed_at, von Triggern gepflegt). Ohne Letzteres sähe die Bildauswahl eine erst später verknüpfte
     * lokale Kopie nie (MEDIA_STORE_URI) und zeigte das Medium doppelt.
     */
    const val GENERATION =
        "MAX(COALESCE(c.updated_at, c.created_at, c.taken_at), COALESCE(c.local_ref_changed_at, 0))"

    private const val COLUMNS = "c.id AS id, c.mime_type AS mime_type, c.media_type AS media_type, " +
        "c.file_ext AS file_ext, c.size AS size, c.taken_at AS taken_at, c.duration_ms AS duration_ms, " +
        "c.is_favorite AS is_favorite, c.has_thumb AS has_thumb, " +
        "$GENERATION AS generation_millis, " +
        "c.pack_period AS pack_period, c.category_key AS category_key, c.category_label AS category_label, " +
        "(SELECT s.original_filename FROM cloud_source s WHERE s.media_id = c.id " +
        "ORDER BY s.is_primary DESC, s.position LIMIT 1) AS display_name, " +
        "c.width AS width, c.height AS height, c.is_raw AS is_raw, c.has_large AS has_large, c.local_uri AS local_uri, " +
        "c.local_id AS local_id"

    private const val VISIBLE = "c.hidden_in_timeline = 0"
    private const val NOT_TRASHED_NOT_LINKED = "c.trashed_at IS NULL AND c.link_hidden = 0"
    const val ORDER = " ORDER BY c.local_sort_millis DESC, c.id"

    private const val LIKE_ESCAPE = '\\'

    /** Bedingung + Argumente für den Inhalt eines Ordners; null = Ordner enthält keine Medien direkt. */
    fun whereFor(dir: DocId.Dir): SqlQuery? = when (dir) {
        is DocId.Month -> SqlQuery("$VISIBLE AND c.pack_period = ?", listOf(dir.period))
        is DocId.Category -> SqlQuery(
            "$VISIBLE AND c.category_key = ? AND (c.category_key <> 'other' OR c.category_label = ?)",
            listOf(dir.key, dir.label),
        )
        is DocId.Album -> SqlQuery(
            "$NOT_TRASHED_NOT_LINKED AND c.id IN (SELECT am.media_id FROM album_media am WHERE am.album_id = ?)",
            listOf(dir.id),
        )
        is DocId.Person -> SqlQuery(
            "$NOT_TRASHED_NOT_LINKED AND c.id IN (SELECT pm.media_id FROM person_media pm WHERE pm.person_id = ?)",
            listOf(dir.id),
        )
        DocId.Favorites -> SqlQuery("c.is_favorite = 1 AND $NOT_TRASHED_NOT_LINKED", emptyList())
        DocId.Timeline, is DocId.Year, DocId.Albums, DocId.People -> null
    }

    /**
     * Medien eines Ordners (leer, wenn der Ordner nur Unterordner hat). [limit] = 0: alle.
     * [timelineVisibleOnly]: zusätzlich nur, was auch in der Zeitleiste sichtbar ist (kein Archiv); der
     * CloudMediaProvider braucht das, damit Alben nur Medien enthalten, die auch in seiner Hauptabfrage vorkommen.
     */
    fun mediaIn(
        dir: DocId.Dir,
        limit: Int = 0,
        offset: Int = 0,
        timelineVisibleOnly: Boolean = false,
        /** Zusätzliche Bedingung (z. B. [mimeFilter]), mit UND angehängt. */
        extra: SqlQuery? = null,
    ): SqlQuery? {
        val w = whereFor(dir) ?: return null
        var where = if (timelineVisibleOnly) "$VISIBLE AND (${w.sql})" else w.sql
        var args = w.args
        if (extra != null) {
            where = "$where AND (${extra.sql})"
            args = args + extra.args
        }
        return media(where, args, limit, offset)
    }

    /** Ein einzelnes (nicht gelöschtes) Medium. */
    fun mediaById(id: String): SqlQuery = media("c.id = ? AND c.trashed_at IS NULL", listOf(id), 1, 0)

    /** Zuletzt aufgenommene sichtbare Medien. */
    fun recent(limit: Int): SqlQuery = media(VISIBLE, emptyList(), limit, 0)

    /** Suche im Originaldateinamen (alle Herkünfte). */
    fun search(query: String, limit: Int): SqlQuery = media(
        "$VISIBLE AND EXISTS (SELECT 1 FROM cloud_source s WHERE s.media_id = c.id AND s.original_filename LIKE ? ESCAPE '$LIKE_ESCAPE')",
        listOf("%" + escapeLike(query) + "%"),
        limit,
        0,
    )

    /** Alle sichtbaren Medien, deren Änderungszähler größer als [afterGeneration] ist (CloudMediaProvider). */
    fun changedSince(afterGeneration: Long, limit: Int, offset: Int): SqlQuery = media(
        "$VISIBLE AND $GENERATION > ?",
        listOf(afterGeneration),
        limit,
        offset,
    )

    /**
     * IDs, die seit [afterGeneration] aus der Sicht verschwunden sind: alles, was [changedSince] nicht mehr liefert
     * (Papierkorb, Archiv, Verknüpfung ausgeblendet = hidden_in_timeline).
     */
    fun removedSince(afterGeneration: Long): SqlQuery = SqlQuery(
        "SELECT c.id FROM cloud_media c WHERE (c.hidden_in_timeline = 1 OR c.trashed_at IS NOT NULL OR c.link_hidden = 1) " +
            "AND $GENERATION > ?",
        listOf(afterGeneration),
    )

    /** Größter Änderungszähler aller Cloud-Medien (0 bei leerer Tabelle). */
    fun maxGeneration(): SqlQuery =
        SqlQuery("SELECT COALESCE(MAX($GENERATION), 0) FROM cloud_media c", emptyList())

    /** Ist das Medium im Ordner enthalten? (Ergebnis: Anzahl 0/1) */
    fun contains(dir: DocId.Dir, mediaId: String): SqlQuery? {
        val w = whereFor(dir) ?: return null
        return SqlQuery("SELECT COUNT(*) FROM cloud_media c WHERE (${w.sql}) AND c.id = ?", w.args + mediaId)
    }

    /** Gehört das Medium zu irgendeiner Person (nicht im Papierkorb, nicht ausgeblendet)? (Ergebnis: Anzahl 0/1) */
    fun inAnyPerson(mediaId: String): SqlQuery = SqlQuery(
        "SELECT COUNT(*) FROM cloud_media c WHERE c.id = ? AND $NOT_TRASHED_NOT_LINKED " +
            "AND c.id IN (SELECT pm.media_id FROM person_media pm)",
        listOf(mediaId),
    )

    fun years(): SqlQuery = SqlQuery(
        "SELECT substr(c.pack_period, 1, 4) AS bucket, COUNT(*) AS item_count FROM cloud_media c " +
            "WHERE $VISIBLE GROUP BY 1 ORDER BY 1 DESC",
        emptyList(),
    )

    fun months(year: Int): SqlQuery = SqlQuery(
        "SELECT substr(c.pack_period, 6, 2) AS bucket, COUNT(*) AS item_count FROM cloud_media c " +
            "WHERE $VISIBLE AND substr(c.pack_period, 1, 4) = ? GROUP BY 1 ORDER BY 1 DESC",
        listOf(String.format(java.util.Locale.ROOT, "%04d", year)),
    )

    fun categories(filter: SqlQuery? = null): SqlQuery = SqlQuery(
        "SELECT c.category_key AS category_key, MIN(c.category_label) AS category_label, COUNT(*) AS item_count " +
            "FROM cloud_media c WHERE $VISIBLE" + (filter?.let { " AND (${it.sql})" } ?: "") + " " +
            "GROUP BY c.category_key, CASE WHEN c.category_key = 'other' THEN c.category_label ELSE '' END " +
            "ORDER BY item_count DESC, category_label COLLATE NOCASE",
        filter?.args ?: emptyList(),
    )

    /**
     * Nutzer-Alben (Google-Takeout bzw. Server) für den CloudMediaProvider: nur Medien, die auch seine Hauptabfrage
     * liefert (in der Zeitleiste sichtbar), optional zusätzlich gefiltert ([mimeFilter] mit Alias "c" bzw. "c2").
     * Leere Alben fehlen. Ergebnis: [ProviderAlbumRow], sortiert nach Titel.
     */
    fun userAlbums(mimeTypes: List<String>? = null): SqlQuery {
        val outer = mimeFilter(mimeTypes, "c")
        val inner = mimeFilter(mimeTypes, "c2")
        val sql = "SELECT a.id AS album_id, a.title AS title, a.cover_media_id AS cover_media_id, " +
            "COUNT(*) AS item_count, MAX(c.taken_at) AS newest_taken_at, " +
            "MAX(CASE WHEN c.id = a.cover_media_id THEN 1 ELSE 0 END) AS cover_visible, " +
            "(SELECT c2.id FROM album_media am2 JOIN cloud_media c2 ON c2.id = am2.media_id " +
            "WHERE am2.album_id = a.id AND ${visibleAs("c2")}" + (inner?.let { " AND (${it.sql})" } ?: "") + " " +
            "ORDER BY c2.local_sort_millis DESC, c2.id LIMIT 1) AS newest_id " +
            "FROM album a JOIN album_media am ON am.album_id = a.id JOIN cloud_media c ON c.id = am.media_id " +
            "WHERE ${visibleAs("c")}" + (outer?.let { " AND (${it.sql})" } ?: "") + " " +
            "GROUP BY a.id ORDER BY a.title COLLATE NOCASE, a.id"
        // Reihenfolge der Platzhalter: zuerst die Unterabfrage (steht im SELECT), dann WHERE
        return SqlQuery(sql, (inner?.args ?: emptyList()) + (outer?.args ?: emptyList()))
    }

    /** Sichtbar wie [VISIBLE], mit ausdrücklichem Papierkorb-/Verknüpfungsausschluss, für Tabellen-Alias [alias]. */
    private fun visibleAs(alias: String): String =
        "$alias.hidden_in_timeline = 0 AND $alias.trashed_at IS NULL AND $alias.link_hidden = 0"

    /**
     * MIME-Filter der Bildauswahl (Intent.EXTRA_MIME_TYPES, z. B. "image/Stern", "video/mp4") als Bedingung für Alias
     * [alias]; null = kein Filter (fehlt, leer oder enthält "Stern/Stern"). Unbekannte Haupttypen passen auf nichts.
     */
    fun mimeFilter(mimeTypes: List<String>?, alias: String = "c"): SqlQuery? {
        val types = mimeTypes?.map { it.trim().lowercase(java.util.Locale.ROOT) }?.filter { it.isNotEmpty() }
        if (types.isNullOrEmpty() || types.any { it == "*/*" || it == "*" }) return null
        val parts = ArrayList<String>()
        val args = ArrayList<Any?>()
        for (t in types) {
            when {
                t == "image/*" -> parts.add("$alias.media_type = 'image'")
                t == "video/*" -> parts.add("$alias.media_type = 'video'")
                t.endsWith("/*") -> parts.add("0")
                else -> {
                    parts.add("LOWER($alias.mime_type) = ?")
                    args.add(t)
                }
            }
        }
        return SqlQuery(parts.joinToString(" OR "), args)
    }

    fun favoriteCount(timelineVisibleOnly: Boolean = false): SqlQuery = SqlQuery(
        "SELECT COUNT(*) FROM cloud_media c WHERE c.is_favorite = 1 AND $NOT_TRASHED_NOT_LINKED" +
            (if (timelineVisibleOnly) " AND $VISIBLE" else ""),
        emptyList(),
    )

    /** Anzahl der Medien, die in der Zeitleiste sichtbar sind (Ergebnis 0/1 für [id]). */
    fun visibleById(id: String): SqlQuery =
        SqlQuery("SELECT COUNT(*) FROM cloud_media c WHERE c.id = ? AND $VISIBLE", listOf(id))

    /** Ist das Medium in der Zeitleiste sichtbar UND im Jahr [year]? (Ergebnis: Anzahl 0/1) */
    fun inYear(year: Int, mediaId: String): SqlQuery = SqlQuery(
        "SELECT COUNT(*) FROM cloud_media c WHERE c.id = ? AND $VISIBLE AND substr(c.pack_period, 1, 4) = ?",
        listOf(mediaId, String.format(java.util.Locale.ROOT, "%04d", year)),
    )

    /** Liegt das Medium unter "Alben" (sichtbar in einer Kategorie ODER in einem Google-Album)? (Ergebnis: Anzahl 0/1) */
    fun inAnyAlbumFolder(mediaId: String): SqlQuery = SqlQuery(
        "SELECT COUNT(*) FROM cloud_media c WHERE c.id = ? AND ($VISIBLE OR " +
            "($NOT_TRASHED_NOT_LINKED AND c.id IN (SELECT am.media_id FROM album_media am)))",
        listOf(mediaId),
    )

    /** Aktuelle Bezeichnung einer Kategorie (eine Zeile oder keine). */
    fun categoryLabel(key: String): SqlQuery = SqlQuery(
        "SELECT c.category_label FROM cloud_media c WHERE c.category_key = ? AND $VISIBLE " +
            "ORDER BY c.category_label COLLATE NOCASE LIMIT 1",
        listOf(key),
    )

    private fun media(where: String, args: List<Any?>, limit: Int, offset: Int): SqlQuery {
        val sb = StringBuilder("SELECT ").append(COLUMNS).append(" FROM cloud_media c WHERE ").append(where).append(ORDER)
        if (limit > 0) {
            sb.append(" LIMIT ").append(limit)
            if (offset > 0) sb.append(" OFFSET ").append(offset)
        }
        return SqlQuery(sb.toString(), args)
    }

    /** LIKE-Muster maskieren: Backslash, Prozent, Unterstrich (mit ESCAPE-Zeichen Backslash). */
    fun escapeLike(s: String): String = buildString(s.length) {
        for (ch in s) {
            if (ch == LIKE_ESCAPE || ch == '%' || ch == '_') append(LIKE_ESCAPE)
            append(ch)
        }
    }
}
