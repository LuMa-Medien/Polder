package com.lumamedien.polder.data.media

import androidx.paging.Pager
import androidx.paging.PagingConfig
import androidx.paging.PagingData
import androidx.paging.map
import com.lumamedien.polder.data.db.CloudMediaEntity
import com.lumamedien.polder.data.db.CloudSourceEntity
import com.lumamedien.polder.data.db.GalleryQueryBuilder
import com.lumamedien.polder.data.db.GalleryRow
import com.lumamedien.polder.data.db.LocalMediaEntity
import com.lumamedien.polder.data.db.PolderDatabase
import com.lumamedien.polder.data.db.MonthBucketRow
import com.lumamedien.polder.data.db.UiQueryBuilder
import com.lumamedien.polder.data.db.toSupport
import com.lumamedien.polder.data.model.AlbumOverview
import com.lumamedien.polder.data.model.AlbumTile
import com.lumamedien.polder.data.model.GalleryFilter
import com.lumamedien.polder.data.model.GalleryItem
import com.lumamedien.polder.data.model.ItemState
import com.lumamedien.polder.data.model.MediaDetails
import com.lumamedien.polder.data.model.MediaKind
import com.lumamedien.polder.data.model.NamedRef
import com.lumamedien.polder.data.model.SourceInfo
import com.lumamedien.polder.data.pano.PanoJson
import com.lumamedien.polder.data.pano.PanoSources
import com.lumamedien.polder.data.pano.PanoSpec
import com.lumamedien.polder.data.pano.Projections
import com.lumamedien.polder.data.preview.coil.ThumbRequest
import com.lumamedien.polder.data.preview.coil.thumbRequest
import com.lumamedien.polder.util.MediaTime
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.flowOf
import kotlinx.coroutines.flow.map
import java.time.LocalDateTime
import java.time.ZoneOffset
import javax.inject.Inject
import javax.inject.Singleton

/**
 * Lesender Zugriff für die UI: Zeitleiste/Alben (Paging), Einzelansicht-Details, Alben-Übersicht.
 * Alle Flows aktualisieren sich automatisch bei DB-Änderungen.
 */
@Singleton
class MediaRepository @Inject constructor(private val db: PolderDatabase) {

    private val gallery get() = db.galleryDao()

    /** 360°-Angaben eines Cloud-Mediums (null = kein 360°-Medium oder unbekannt). */
    suspend fun panoSpec(cloudId: String): PanoSpec? {
        val dao = db.cloudMediaDao()
        val row = dao.panoRow(cloudId) ?: return null
        val projection = row.projection?.takeIf { Projections.isKnown(it) } ?: return null
        val info = PanoJson.decode(row.panoJson)
        val playback = info?.playback.orEmpty()
        val proxyLocal = HashMap<String, String>()
        for (p in playback) {
            if (p.source != PanoSources.SOURCE_PROXY) continue
            val id = p.mediaId ?: continue
            dao.localUriOf(id)?.let { proxyLocal[id] = it }
        }
        return PanoSpec(row.id, projection, info?.params, row.videoCodec, row.width, row.height, row.localUri, playback, proxyLocal)
    }

    /** Paging-Liste eines Kontexts. [initialIndex] = Startposition (z. B. für die Einzelansicht). */
    fun pager(filter: GalleryFilter, initialIndex: Int = 0): Flow<PagingData<GalleryItem>> {
        val query = GalleryQueryBuilder.list(filter)
        return Pager(
            config = PagingConfig(
                pageSize = PAGE_SIZE,
                prefetchDistance = PAGE_SIZE * 2,
                initialLoadSize = PAGE_SIZE * 3,
                enablePlaceholders = true,
                maxSize = PAGE_SIZE * 20,
                // Weite Sprünge (Schnell-Scrollleiste) laden neu am Zielindex statt Seite für Seite zu holen
                jumpThreshold = PAGE_SIZE * 5,
            ),
            initialKey = initialIndex.coerceAtLeast(0),
            pagingSourceFactory = { gallery.pagingSourceFor(query) },
        ).flow.map { data -> data.map { toItem(it) } }
    }

    /** Alle Schlüssel eines Kontexts in Anzeigereihenfolge. */
    suspend fun keys(filter: GalleryFilter): List<String> = gallery.keys(GalleryQueryBuilder.keys(filter).toSupport())

    /** Alle Elemente eines Kontexts in Anzeigereihenfolge (für „Alle auswählen“). */
    suspend fun allItems(filter: GalleryFilter): List<GalleryItem> =
        gallery.rows(GalleryQueryBuilder.list(filter).toSupport()).map { toItem(it) }

    /** Medien eines Kontexts je Monat (neueste zuerst) für die Beschriftung der Schnell-Scrollleiste. */
    suspend fun monthBuckets(filter: GalleryFilter): List<MonthBucketRow> =
        db.uiDao().monthBuckets(UiQueryBuilder.monthBuckets(filter).toSupport())

    /** Alle Medien eines Kontexts zwischen zwei Kalendertagen (für „Tag/Monat/Jahr auswählen“). */
    suspend fun itemsBetweenDays(filter: GalleryFilter, fromDay: Long, toDay: Long): List<GalleryItem> =
        gallery.rows(UiQueryBuilder.itemsBetweenDays(filter, fromDay, toDay).toSupport()).map { toItem(it) }

    fun observeCount(filter: GalleryFilter): Flow<Int> = gallery.observeCountFor(GalleryQueryBuilder.count(filter))

    fun observeCover(filter: GalleryFilter): Flow<GalleryItem?> =
        gallery.observeRowsFor(GalleryQueryBuilder.first(filter)).map { rows -> rows.firstOrNull()?.let { toItem(it) } }

    suspend fun item(key: String): GalleryItem? = gallery.rows(GalleryQueryBuilder.byKey(key).toSupport()).firstOrNull()?.let { toItem(it) }

    fun observeItem(key: String): Flow<GalleryItem?> =
        gallery.observeRowsFor(GalleryQueryBuilder.byKey(key)).map { rows -> rows.firstOrNull()?.let { toItem(it) } }

    /** Position (0-basiert) eines Schlüssels im Kontext oder -1. */
    suspend fun positionOf(filter: GalleryFilter, key: String): Int {
        val row = gallery.rows(GalleryQueryBuilder.byKey(key).toSupport()).firstOrNull() ?: return -1
        return gallery.count(GalleryQueryBuilder.position(filter, row.localSortMillis, row.itemKey).toSupport())
    }

    /** Details für die Einzelansicht. */
    fun observeDetails(key: String): Flow<MediaDetails?> {
        val cloudId = GalleryItem.cloudIdOf(key)
        if (cloudId != null) {
            val cloudDao = db.cloudMediaDao()
            val albumDao = db.albumDao()
            return combine(
                cloudDao.observe(cloudId),
                cloudDao.observeSources(cloudId),
                albumDao.observeAlbumsOf(cloudId),
                albumDao.observePeopleOf(cloudId),
                db.localMediaDao().observeByCloudId(cloudId),
            ) { media, sources, albums, people, locals ->
                media?.let {
                    cloudDetails(
                        it, sources, locals,
                        albums.map { a -> NamedRef(a.id, a.title) },
                        people.map { p -> NamedRef(p.id, p.name) },
                    )
                }
            }
        }
        val localId = GalleryItem.localIdOf(key) ?: return flowOf(null)
        return db.localMediaDao().observe(localId).map { it?.let { e -> localDetails(e) } }
    }

    /** Alben-Übersicht: Kategorien, Google-Alben, Personen, Favoriten, Videos, Archiv, Papierkorb. */
    fun observeAlbumOverview(): Flow<AlbumOverview> {
        val categories = db.cloudMediaDao().observeCategories().map { rows ->
            rows.map { r ->
                AlbumTile(
                    title = r.categoryLabel,
                    count = r.itemCount,
                    cover = ThumbRequest(r.coverKey, r.coverUri),
                    filter = GalleryFilter.Category(r.categoryKey, r.categoryLabel),
                )
            }
        }
        val albums = db.albumDao().observeAlbums().map { list ->
            list.map { a ->
                AlbumTile(a.title, a.mediaCount, a.coverMediaId?.let { ThumbRequest(GalleryItem.cloudKey(it)) }, GalleryFilter.Album(a.id))
            }
        }
        val people = db.albumDao().observePeople().map { list ->
            list.map { p ->
                AlbumTile(p.name, p.mediaCount, p.coverMediaId?.let { ThumbRequest(GalleryItem.cloudKey(it)) }, GalleryFilter.Person(p.id))
            }
        }
        val specials = combine(
            special(GalleryFilter.Favorites),
            special(GalleryFilter.Videos),
            special(GalleryFilter.Archive),
            special(GalleryFilter.Trash),
        ) { fav, vid, arc, tr -> listOf(fav, vid, arc, tr) }
        return combine(categories, albums, people, specials) { c, a, p, s ->
            AlbumOverview(categories = c, googleAlbums = a, people = p, favorites = s[0], videos = s[1], archive = s[2], trash = s[3])
        }
    }

    private fun special(filter: GalleryFilter): Flow<AlbumTile> =
        combine(observeCount(filter), observeCover(filter)) { count, cover -> AlbumTile("", count, cover?.thumbRequest(), filter) }

    /** Titel eines Kontexts (Album-/Personenname, Kategorie-Label); Sonderalben → null (UI-Text). */
    fun observeTitle(filter: GalleryFilter): Flow<String?> = when (filter) {
        is GalleryFilter.Album -> db.albumDao().observeAlbum(filter.id).map { it?.title }
        is GalleryFilter.Person -> db.albumDao().observePerson(filter.id).map { it?.name }
        is GalleryFilter.Category -> flowOf(filter.label)
        else -> flowOf(null)
    }

    companion object {
        const val PAGE_SIZE = 120

        /** Rohzeile → Modell (rein). */
        fun toItem(r: GalleryRow): GalleryItem = GalleryItem(
            key = r.itemKey,
            cloudId = r.cloudId,
            localId = r.localId,
            contentUri = r.contentUri,
            takenAtMillis = r.takenAt,
            localSortMillis = r.localSortMillis,
            localDateEpochDay = r.localDateEpochDay,
            mediaType = MediaKind.fromApi(r.mediaType),
            mimeType = r.mimeType,
            isRaw = r.isRaw,
            isFavorite = r.isFavorite,
            durationMs = r.durationMs,
            width = r.width,
            height = r.height,
            state = ItemState.derive(r.cloudId, r.cloudBackupState, r.localBackupState, r.contentUri != null),
            hasRawPair = r.hasRawPair,
            projection = r.projection,
            purgeAtMillis = r.purgeAt,
        )

        private fun sourceInfo(s: CloudSourceEntity) = SourceInfo(
            origin = s.origin,
            deviceName = s.deviceName,
            relativePath = s.relativePath,
            bucketDisplayName = s.bucketDisplayName,
            ownerPackageName = s.ownerPackageName,
            originalFilename = s.originalFilename,
            takeoutAlbum = s.takeoutAlbum,
            isPrimary = s.isPrimary,
        )

        fun cloudDetails(
            m: CloudMediaEntity,
            sources: List<CloudSourceEntity>,
            locals: List<LocalMediaEntity>,
            albums: List<NamedRef>,
            people: List<NamedRef>,
        ): MediaDetails {
            val primary = sources.firstOrNull { it.isPrimary } ?: sources.firstOrNull()
            val local = locals.firstOrNull()
            return MediaDetails(
                key = GalleryItem.cloudKey(m.id),
                cloudId = m.id,
                localId = local?.mediastoreId,
                contentUri = local?.contentUri,
                fileName = primary?.originalFilename ?: local?.displayName,
                mimeType = m.mimeType,
                mediaType = MediaKind.fromApi(m.mediaType),
                isRaw = m.isRaw,
                sizeBytes = m.size,
                width = m.width,
                height = m.height,
                durationMs = m.durationMs,
                takenAtUtcMillis = m.takenAt,
                takenAtLocal = LocalDateTime.ofEpochSecond(Math.floorDiv(m.localSortMillis, 1000L), 0, ZoneOffset.UTC),
                offsetMin = m.takenAtOffsetMin,
                takenAtSource = m.takenAtSource,
                latitude = m.latitude,
                longitude = m.longitude,
                altitude = m.altitude,
                description = m.description,
                isFavorite = m.isFavorite,
                isArchived = m.archivedAt != null,
                isTrashed = m.trashedAt != null,
                purgeAtMillis = m.purgeAt,
                state = ItemState.derive(m.id, m.backupState, null, local != null),
                categoryKey = m.categoryKey,
                categoryLabel = m.categoryLabel,
                folder = primary?.relativePath ?: primary?.takeoutAlbum,
                deviceName = primary?.deviceName,
                sources = sources.map { sourceInfo(it) },
                people = people,
                albums = albums,
                editedOriginalKey = m.editedOriginalId?.let { GalleryItem.cloudKey(it) },
                rawPairKey = (m.rawPairId ?: m.rawPairJpegId)?.let { GalleryItem.cloudKey(it) },
                lastError = null,
            )
        }

        fun localDetails(e: LocalMediaEntity): MediaDetails = MediaDetails(
            key = GalleryItem.localKey(e.mediastoreId),
            cloudId = e.cloudMediaId,
            localId = e.mediastoreId,
            contentUri = e.contentUri,
            fileName = e.displayName,
            mimeType = e.mimeType,
            mediaType = MediaKind.fromApi(e.mediaType),
            isRaw = e.isRaw,
            sizeBytes = e.size,
            width = e.width,
            height = e.height,
            durationMs = e.durationMs,
            takenAtUtcMillis = e.takenAt,
            takenAtLocal = LocalDateTime.ofEpochSecond(Math.floorDiv(e.localSortMillis, 1000L), 0, ZoneOffset.UTC),
            offsetMin = null,
            takenAtSource = if (e.dateTaken != null) "mediastore" else "file",
            latitude = null,
            longitude = null,
            altitude = null,
            description = null,
            isFavorite = e.isFavorite,
            isArchived = false,
            isTrashed = false,
            purgeAtMillis = null,
            state = ItemState.derive(null, null, e.backupState.name, true),
            categoryKey = e.categoryKey,
            categoryLabel = e.categoryLabel,
            folder = e.relativePath,
            deviceName = null,
            sources = listOf(
                SourceInfo("device", null, e.relativePath, e.bucketDisplayName, e.ownerPackageName, e.displayName, null, true),
            ),
            people = emptyList(),
            albums = emptyList(),
            editedOriginalKey = null,
            rawPairKey = null,
            lastError = e.lastError,
        )

        /** Hilfsfunktion für die UI: Ortszeit-Millis → Kalendertag. */
        fun epochDayOf(localMillis: Long): Long = MediaTime.epochDay(localMillis)
    }
}
