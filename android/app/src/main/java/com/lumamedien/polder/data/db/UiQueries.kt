package com.lumamedien.polder.data.db

import androidx.room.ColumnInfo
import androidx.room.Dao
import androidx.room.Query
import androidx.room.RawQuery
import androidx.sqlite.db.SupportSQLiteQuery
import com.lumamedien.polder.data.model.GalleryFilter
import javax.inject.Inject
import javax.inject.Singleton

/** Ein Monat der Zeitleiste: jüngster Kalendertag darin und Anzahl der Medien (Verzeichnis der Schnell-Scrollleiste). */
data class MonthBucketRow(
    @ColumnInfo(name = "bucket_day") val epochDay: Long,
    @ColumnInfo(name = "bucket_count") val count: Int,
)

/**
 * Zusätzliche Abfragen nur für die Oberfläche (beobachten nichts, lösen daher keine Neuladungen aus):
 * Monatsverzeichnis, Gruppen-Auswahl über die Datenbank statt über geladene Seiten, lokale Favoriten.
 */
@Dao
interface UiDao {
    @RawQuery
    suspend fun monthBuckets(query: SupportSQLiteQuery): List<MonthBucketRow>

    @Query("UPDATE local_media SET is_favorite = :favorite WHERE mediastore_id IN (:ids)")
    suspend fun setLocalFavorite(ids: List<Long>, favorite: Boolean)
}

/** SQL der UI-Abfragen (rein, baut auf [GalleryQueryBuilder.union] auf). */
object UiQueryBuilder {
    /** Medien eines Kontexts je Monat, neueste zuerst. */
    fun monthBuckets(filter: GalleryFilter): SqlQuery {
        val u = GalleryQueryBuilder.union(filter)
        return SqlQuery(
            "SELECT MAX(local_date_epoch_day) AS bucket_day, COUNT(*) AS bucket_count FROM (${u.sql}) " +
                "GROUP BY strftime('%Y-%m', local_date_epoch_day * 86400, 'unixepoch') ORDER BY bucket_day DESC",
            u.args,
        )
    }

    /** Alle Medien eines Kontexts zwischen zwei Kalendertagen (einschließlich), in Anzeigereihenfolge. */
    fun itemsBetweenDays(filter: GalleryFilter, fromDay: Long, toDay: Long): SqlQuery {
        val u = GalleryQueryBuilder.union(filter)
        return SqlQuery(
            "SELECT * FROM (${u.sql}) WHERE local_date_epoch_day BETWEEN ? AND ?${GalleryQueryBuilder.ORDER}",
            u.args + listOf(fromDay, toDay),
        )
    }
}

/**
 * Favorit nur für lokale (noch nicht gesicherte) Medien: Markierung in der eigenen Datenbank, ohne System-Dialog.
 * Sie fließt beim Hochladen als `isFavorite` in die Metadaten ein.
 */
@Singleton
class LocalFavoriteStore @Inject constructor(private val db: PolderDatabase) {
    suspend fun set(mediastoreIds: List<Long>, favorite: Boolean) {
        mediastoreIds.chunked(500).forEach { db.uiDao().setLocalFavorite(it, favorite) }
    }
}
