package com.lumamedien.polder.data.media

import com.lumamedien.polder.data.db.CloudMediaBundle
import com.lumamedien.polder.data.db.CloudMediaEntity
import com.lumamedien.polder.data.db.CloudSourceEntity
import com.lumamedien.polder.data.db.MediaLinkEntity
import com.lumamedien.polder.data.pano.PanoJson
import com.lumamedien.polder.data.pano.Projections
import com.lumamedien.polder.data.remote.dto.MediaDto
import com.lumamedien.polder.data.remote.dto.MediaSourceDto
import com.lumamedien.polder.data.rules.SourceFacts
import com.lumamedien.polder.data.rules.SourceRuleEngine
import com.lumamedien.polder.util.MediaTime
import java.time.ZoneId

/** Verknüpfungsarten laut API.md. */
object LinkKinds {
    const val EDITED_FROM = "edited_from"
    const val RAW_PAIR = "raw_pair"
    const val MOTION_PART = "motion_part"
    /** Proxy-Video der 360°-Kamera (LRV) → Original; das Proxy wird nicht in der Zeitleiste gezeigt */
    const val PROXY_OF = "proxy_of"
    const val OUT = "out"
    const val IN = "in"
}

/** Abbildung Media-DTO → Room inkl. abgeleiteter Spalten (rein, unit-testbar). */
object MediaMapper {

    fun sourceFacts(s: MediaSourceDto): SourceFacts = SourceFacts(
        origin = s.origin,
        ownerPackageName = s.ownerPackageName,
        relativePath = s.relativePath,
        bucketDisplayName = s.bucketDisplayName,
        takeoutDeviceFolder = s.takeoutDeviceFolder,
        originalFilename = s.originalFilename,
        isPrimary = s.isPrimary,
    )

    fun sourceFacts(s: CloudSourceEntity): SourceFacts = SourceFacts(
        origin = s.origin,
        ownerPackageName = s.ownerPackageName,
        relativePath = s.relativePath,
        bucketDisplayName = s.bucketDisplayName,
        takeoutDeviceFolder = s.takeoutDeviceFolder,
        originalFilename = s.originalFilename,
        isPrimary = s.isPrimary,
    )

    /**
     * Ausgeblendet in der Zeitleiste wegen Verknüpfung:
     * eingehendes edited_from (Original einer Bearbeitung; der Server meldet es nur, solange die bearbeitete Version
     * nicht im Papierkorb liegt, und meldet das Original bei deren Papierkorb-Wechsel neu), ausgehendes motion_part (Video-Teil),
     * ausgehendes raw_pair (RAW – angezeigt wird das JPEG mit RAW-Kennzeichen), ausgehendes proxy_of
     * (Proxy-Video der 360°-Kamera, dient nur als Streaming-Quelle).
     */
    fun isLinkHidden(dto: MediaDto): Boolean = dto.links.any {
        (it.kind == LinkKinds.EDITED_FROM && it.direction == LinkKinds.IN) ||
            (it.kind == LinkKinds.MOTION_PART && it.direction == LinkKinds.OUT) ||
            (it.kind == LinkKinds.RAW_PAIR && it.direction == LinkKinds.OUT) ||
            (it.kind == LinkKinds.PROXY_OF && it.direction == LinkKinds.OUT)
    }

    fun toBundle(
        dto: MediaDto,
        engine: SourceRuleEngine,
        thumbPathIfExists: (String) -> String?,
        previous: CloudMediaEntity?,
        zone: ZoneId = ZoneId.systemDefault(),
    ): CloudMediaBundle {
        val takenAt = MediaTime.parseIso(dto.takenAt) ?: MediaTime.parseIso(dto.createdAt) ?: 0L
        val localMillis = MediaTime.localMillis(takenAt, dto.takenAtOffsetMin, zone)
        val archivedAt = MediaTime.parseIso(dto.archivedAt)
        val trashedAt = MediaTime.parseIso(dto.trashedAt)
        val linkHidden = isLinkHidden(dto)
        val category = engine.categorize(dto.sources.map { sourceFacts(it) })
        val media = CloudMediaEntity(
            id = dto.id,
            sha256 = dto.sha256.lowercase(),
            mediaType = dto.mediaType,
            mimeType = dto.mimeType,
            isRaw = dto.isRaw,
            fileExt = dto.fileExt,
            size = dto.size,
            width = dto.width,
            height = dto.height,
            durationMs = dto.durationMs,
            takenAt = takenAt,
            takenAtOffsetMin = dto.takenAtOffsetMin,
            takenAtSource = dto.takenAtSource,
            localSortMillis = localMillis,
            localDateEpochDay = MediaTime.epochDay(localMillis),
            packPeriod = MediaTime.period(takenAt, dto.takenAtOffsetMin),
            latitude = dto.latitude,
            longitude = dto.longitude,
            altitude = dto.altitude,
            description = dto.description,
            isFavorite = dto.isFavorite,
            archivedAt = archivedAt,
            trashedAt = trashedAt,
            purgeAt = MediaTime.parseIso(dto.purgeAt),
            backupState = dto.backupState,
            hasThumb = dto.previews.thumb,
            hasLarge = dto.previews.large,
            createdAt = MediaTime.parseIso(dto.createdAt),
            updatedAt = MediaTime.parseIso(dto.updatedAt),
            categoryKey = category.key,
            categoryLabel = category.label,
            hiddenInTimeline = linkHidden || archivedAt != null || trashedAt != null,
            linkHidden = linkHidden,
            rawPairId = dto.links.firstOrNull { it.kind == LinkKinds.RAW_PAIR && it.direction == LinkKinds.IN }?.mediaId,
            rawPairJpegId = dto.links.firstOrNull { it.kind == LinkKinds.RAW_PAIR && it.direction == LinkKinds.OUT }?.mediaId,
            editedOriginalId = dto.links.firstOrNull { it.kind == LinkKinds.EDITED_FROM && it.direction == LinkKinds.OUT }?.mediaId,
            localThumbPath = thumbPathIfExists(dto.id),
            localTrashedUris = previous?.localTrashedUris,
            // Werden von Triggern gepflegt; hier nur durchreichen (ein veralteter Wert wird sofort korrigiert)
            localId = previous?.localId,
            localUri = previous?.localUri,
            localRefChangedAt = previous?.localRefChangedAt,
            projection = dto.projection?.takeIf { Projections.isKnown(it) },
            panoJson = PanoJson.encode(dto),
            videoCodec = dto.videoCodec,
        )
        val sources = dto.sources.mapIndexed { index, s ->
            CloudSourceEntity(
                id = s.id ?: "${dto.id}#$index",
                mediaId = dto.id,
                position = index,
                origin = s.origin,
                deviceName = s.deviceName,
                relativePath = s.relativePath,
                bucketDisplayName = s.bucketDisplayName,
                ownerPackageName = s.ownerPackageName,
                originalFilename = s.originalFilename,
                takeoutPath = s.takeoutPath,
                takeoutAlbum = s.takeoutAlbum,
                takeoutDeviceFolder = s.takeoutDeviceFolder,
                isPrimary = s.isPrimary,
                createdAt = MediaTime.parseIso(s.createdAt),
            )
        }
        val links = dto.links.map { MediaLinkEntity(dto.id, it.kind, it.mediaId, it.direction) }.distinct()
        return CloudMediaBundle(media, sources, links, dto.albumIds.distinct(), dto.personIds.distinct())
    }

    /** Sichtbarkeit nach lokaler (optimistischer) Änderung neu berechnen. */
    fun withFlags(
        e: CloudMediaEntity,
        isFavorite: Boolean = e.isFavorite,
        archivedAt: Long? = e.archivedAt,
        trashedAt: Long? = e.trashedAt,
        purgeAt: Long? = e.purgeAt,
        description: String? = e.description,
    ): CloudMediaEntity = e.copy(
        isFavorite = isFavorite,
        archivedAt = archivedAt,
        trashedAt = trashedAt,
        purgeAt = purgeAt,
        description = description,
        hiddenInTimeline = e.linkHidden || archivedAt != null || trashedAt != null,
    )
}
