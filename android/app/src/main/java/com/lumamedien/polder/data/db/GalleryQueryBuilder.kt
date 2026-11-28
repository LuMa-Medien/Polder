package com.lumamedien.polder.data.db

import com.lumamedien.polder.data.model.GalleryFilter
import com.lumamedien.polder.data.model.GalleryItem

/**
 * SQL + Argumente (reine Daten, unit-testbar).
 * [readsLocal] = die Abfrage liest local_media (→ muss auch auf Änderungen dort reagieren);
 * reine Cloud-Abfragen beobachten nur cloud_media & Co. (local_id/local_uri dort pflegen Trigger).
 */
data class SqlQuery(val sql: String, val args: List<Any?>, val readsLocal: Boolean = true)

/**
 * Baut die vereinheitlichte Abfrage „Cloud-Medien UNION ALL nur-lokale Medien“ für einen [GalleryFilter].
 * Ergebnisspalten passen zu [GalleryRow] (+ `sort_tie`). Sortierung: Ortszeit absteigend, dann `sort_tie`
 * (Cloud: id als TEXT, lokal: mediastore_id als INTEGER – in SQLite stets eindeutig vergleichbar).
 *
 * [list] liefert einen zusammengesetzten SELECT mit ORDER BY direkt am UNION ALL: SQLite mischt dann zwei
 * index-sortierte Ströme (MERGE) statt die gesamte Vereinigung pro Seite zu sortieren. Die lokale Kopie eines
 * Cloud-Mediums kommt aus den denormalisierten Spalten cloud_media.local_id/local_uri (keine Unterabfragen).
 *
 * Lokale Dateien, die schon in der Cloud sind (cloud_media_id gesetzt), erscheinen nur als Cloud-Eintrag
 * mit content_uri (Anzeige lädt dann lokal).
 */
object GalleryQueryBuilder {

    private const val CLOUD_COLUMNS = "'c:' || c.id AS item_key, " +
        "c.id AS cloud_id, " +
        "c.local_id AS local_id, " +
        "c.local_uri AS content_uri, " +
        "c.taken_at AS taken_at, " +
        "c.local_sort_millis AS local_sort_millis, " +
        "c.local_date_epoch_day AS local_date_epoch_day, " +
        "c.media_type AS media_type, " +
        "c.mime_type AS mime_type, " +
        "c.is_raw AS is_raw, " +
        "c.is_favorite AS is_favorite, " +
        "c.duration_ms AS duration_ms, " +
        "c.width AS width, " +
        "c.height AS height, " +
        "c.backup_state AS cloud_backup_state, " +
        "NULL AS local_backup_state, " +
        "CASE WHEN c.raw_pair_id IS NULL THEN 0 ELSE 1 END AS has_raw_pair, " +
        "c.purge_at AS purge_at, " +
        "c.projection AS projection, " +
        "c.id AS sort_tie"

    private const val LOCAL_COLUMNS = "'l:' || l.mediastore_id AS item_key, " +
        "NULL AS cloud_id, " +
        "l.mediastore_id AS local_id, " +
        "l.content_uri AS content_uri, " +
        "l.taken_at AS taken_at, " +
        "l.local_sort_millis AS local_sort_millis, " +
        "l.local_date_epoch_day AS local_date_epoch_day, " +
        "l.media_type AS media_type, " +
        "l.mime_type AS mime_type, " +
        "l.is_raw AS is_raw, " +
        "l.is_favorite AS is_favorite, " +
        "l.duration_ms AS duration_ms, " +
        "l.width AS width, " +
        "l.height AS height, " +
        "NULL AS cloud_backup_state, " +
        "l.backup_state AS local_backup_state, " +
        "0 AS has_raw_pair, " +
        "NULL AS purge_at, " +
        "NULL AS projection, " +
        "l.mediastore_id AS sort_tie"

    /** Cloud-Medium ist kein Proxy-Video (ausgehendes proxy_of, siehe [com.lumamedien.polder.data.media.LinkKinds]). */
    const val NOT_PROXY =
        "NOT EXISTS (SELECT 1 FROM media_link ml WHERE ml.media_id = c.id AND ml.kind = 'proxy_of' AND ml.direction = 'out')"

    /** Sortierung über Ergebnisspalten (gilt für [list] und für `SELECT * FROM (union)`). */
    const val ORDER = " ORDER BY local_sort_millis DESC, sort_tie DESC"

    /** Bedingungen je Teil; null = Teil entfällt. */
    private data class Parts(
        val cloudWhere: String?,
        val cloudArgs: List<Any?>,
        val localWhere: String?,
        val localArgs: List<Any?>,
    )

    private fun parts(filter: GalleryFilter): Parts = when (filter) {
        GalleryFilter.Timeline -> Parts("c.hidden_in_timeline = 0", emptyList(), "1 = 1", emptyList())
        GalleryFilter.Favorites -> Parts(
            "c.is_favorite = 1 AND c.trashed_at IS NULL AND c.link_hidden = 0", emptyList(),
            "l.is_favorite = 1", emptyList(),
        )
        GalleryFilter.Videos -> Parts(
            "c.hidden_in_timeline = 0 AND c.media_type = 'video'", emptyList(),
            "l.media_type = 'video'", emptyList(),
        )
        GalleryFilter.Archive -> Parts(
            "c.archived_at IS NOT NULL AND c.trashed_at IS NULL AND c.link_hidden = 0", emptyList(),
            null, emptyList(),
        )
        // Proxy-Videos der 360°-Kamera (proxy_of, LRV) liegen mit ihrem Original im Papierkorb und kommen mit ihm
        // zurück (Server) – keine eigene Kachel
        GalleryFilter.Trash -> Parts("c.trashed_at IS NOT NULL AND $NOT_PROXY", emptyList(), null, emptyList())
        is GalleryFilter.Category -> if (filter.key == GalleryFilter.OTHER_CATEGORY) {
            Parts(
                "c.category_key = ? AND c.hidden_in_timeline = 0 AND c.category_label = ?", listOf(filter.key, filter.label),
                "l.category_key = ? AND l.category_label = ?", listOf(filter.key, filter.label),
            )
        } else {
            Parts(
                "c.category_key = ? AND c.hidden_in_timeline = 0", listOf(filter.key),
                "l.category_key = ?", listOf(filter.key),
            )
        }
        is GalleryFilter.Album -> Parts(
            "c.trashed_at IS NULL AND c.link_hidden = 0 AND c.id IN (SELECT am.media_id FROM album_media am WHERE am.album_id = ?)",
            listOf(filter.id),
            null, emptyList(),
        )
        is GalleryFilter.Single -> {
            val cloudId = GalleryItem.cloudIdOf(filter.key)
            if (cloudId != null) {
                Parts("c.id = ?", listOf(cloudId), null, emptyList())
            } else {
                Parts(null, emptyList(), "l.mediastore_id = ?", listOf(GalleryItem.localIdOf(filter.key) ?: -1L))
            }
        }
        is GalleryFilter.Person -> Parts(
            "c.trashed_at IS NULL AND c.link_hidden = 0 AND c.id IN (SELECT pm.media_id FROM person_media pm WHERE pm.person_id = ?)",
            listOf(filter.id),
            null, emptyList(),
        )
    }

    /** Liest der Kontext nur-lokale Medien (local_media)? */
    fun readsLocal(filter: GalleryFilter): Boolean = parts(filter).localWhere != null

    /** Vereinigung ohne Sortierung (für COUNT/Position/eigene Hüllen). */
    fun union(filter: GalleryFilter): SqlQuery {
        val p = parts(filter)
        val sb = StringBuilder()
        val args = ArrayList<Any?>()
        if (p.cloudWhere != null) {
            sb.append("SELECT ").append(CLOUD_COLUMNS).append(" FROM cloud_media c WHERE ").append(p.cloudWhere)
            args.addAll(p.cloudArgs)
        }
        if (p.localWhere != null) {
            if (sb.isNotEmpty()) sb.append(" UNION ALL ")
            sb.append("SELECT ").append(LOCAL_COLUMNS)
                .append(" FROM local_media l WHERE l.cloud_media_id IS NULL AND ").append(p.localWhere)
            args.addAll(p.localArgs)
        }
        return SqlQuery(sb.toString(), args, p.localWhere != null)
    }

    /** Sortierte Liste (für PagingSource; ORDER BY direkt am UNION ALL → Index-Merge). */
    fun list(filter: GalleryFilter): SqlQuery {
        val u = union(filter)
        return u.copy(sql = u.sql + ORDER)
    }

    /** Nur die Schlüssel in Anzeigereihenfolge. */
    fun keys(filter: GalleryFilter): SqlQuery {
        val l = list(filter)
        return l.copy(sql = "SELECT item_key FROM (${l.sql})")
    }

    fun count(filter: GalleryFilter): SqlQuery {
        val u = union(filter)
        return u.copy(sql = "SELECT COUNT(*) FROM (${u.sql})")
    }

    /** Neuestes Element (Cover). */
    fun first(filter: GalleryFilter): SqlQuery {
        val l = list(filter)
        return l.copy(sql = l.sql + " LIMIT 1")
    }

    /** Sortier-Gleichstand eines Schlüssels: Cloud-ID (TEXT) bzw. MediaStore-ID (INTEGER). */
    fun sortTieOf(key: String): Any? = GalleryItem.cloudIdOf(key) ?: GalleryItem.localIdOf(key)

    /** Position (0-basiert) eines Elements in der sortierten Liste. */
    fun position(filter: GalleryFilter, localSortMillis: Long, key: String): SqlQuery {
        val u = union(filter)
        return u.copy(
            sql = "SELECT COUNT(*) FROM (${u.sql}) WHERE local_sort_millis > ? OR (local_sort_millis = ? AND sort_tie > ?)",
            args = u.args + listOf(localSortMillis, localSortMillis, sortTieOf(key)),
        )
    }

    /** Ein einzelnes Element per Schlüssel (für die Einzelansicht). */
    fun byKey(key: String): SqlQuery {
        val cloudId = key.removePrefix("c:")
        return if (key.startsWith("c:")) {
            SqlQuery("SELECT $CLOUD_COLUMNS FROM cloud_media c WHERE c.id = ?", listOf(cloudId), readsLocal = false)
        } else {
            SqlQuery(
                "SELECT $LOCAL_COLUMNS FROM local_media l WHERE l.mediastore_id = ?",
                listOf(key.removePrefix("l:").toLongOrNull() ?: -1L),
            )
        }
    }
}
