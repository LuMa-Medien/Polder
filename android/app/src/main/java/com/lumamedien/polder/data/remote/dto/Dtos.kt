package com.lumamedien.polder.data.remote.dto

import kotlinx.serialization.Serializable

// DTOs exakt nach docs/API.md (camelCase). Unbekannte Felder werden ignoriert, fehlende erhalten Standardwerte.

@Serializable
data class UserDto(
    val id: Long,
    val email: String,
    val displayName: String? = null,
    val avatarUrl: String? = null,
    val isAdmin: Boolean = false,
    val status: String = "active",
    /** Wirksame Rechte des Kontos (GET /me, docs/API.md „Rechte, Rollen und Limits“); null = älterer Server. */
    val permissions: List<String>? = null,
    /** Sprache des Kontos auf dem Server („en“/„de“, GET /me); fehlt bei älteren Servern. */
    val locale: String? = null,
)

@Serializable
data class PreviewsDto(
    val thumb: Boolean = false,
    val large: Boolean = false,
)

@Serializable
data class MediaSourceDto(
    val id: String? = null,
    val origin: String = "device",
    val deviceName: String? = null,
    val relativePath: String? = null,
    val bucketDisplayName: String? = null,
    val ownerPackageName: String? = null,
    val originalFilename: String? = null,
    val takeoutPath: String? = null,
    val takeoutAlbum: String? = null,
    val takeoutDeviceFolder: String? = null,
    val isPrimary: Boolean = false,
    val createdAt: String? = null,
)

@Serializable
data class MediaLinkDto(
    /** edited_from | raw_pair | motion_part | proxy_of */
    val kind: String,
    val mediaId: String,
    /** out | in */
    val direction: String,
)

@Serializable
data class MediaDto(
    val id: String,
    val sha256: String,
    val mediaType: String = "image",
    val mimeType: String = "application/octet-stream",
    val isRaw: Boolean = false,
    val fileExt: String? = null,
    val size: Long = 0,
    val width: Int? = null,
    val height: Int? = null,
    val durationMs: Long? = null,
    val takenAt: String? = null,
    val takenAtOffsetMin: Int? = null,
    val takenAtSource: String? = null,
    val latitude: Double? = null,
    val longitude: Double? = null,
    val altitude: Double? = null,
    val description: String? = null,
    val isFavorite: Boolean = false,
    val archivedAt: String? = null,
    val trashedAt: String? = null,
    val purgeAt: String? = null,
    /** pending | stored | verified */
    val backupState: String = "pending",
    val previews: PreviewsDto = PreviewsDto(),
    val sources: List<MediaSourceDto> = emptyList(),
    val albumIds: List<String> = emptyList(),
    val personIds: List<String> = emptyList(),
    val links: List<MediaLinkDto> = emptyList(),
    val createdAt: String? = null,
    val updatedAt: String? = null,
    /** 360°: equirectangular | dual_fisheye | null (docs/KONZEPT-360.md) */
    val projection: String? = null,
    /** metadata | camera | manual */
    val projectionSource: String? = null,
    val projectionParams: ProjectionParamsDto? = null,
    /** Codec der ersten Videospur (h264, hevc, …) */
    val videoCodec: String? = null,
    /** Leichtere Streaming-Quellen (Proxy-Video der Kamera, LRV; vom PC erzeugte Abspielversion) */
    val playback: List<PlaybackDto> = emptyList(),
)

/** Parameter der 360°-Projektion (ffmpeg-v360-Konventionen, siehe docs/API.md). */
@Serializable
data class ProjectionParamsDto(
    /** side_by_side | two_tracks (nur dual_fisheye) */
    val layout: String? = null,
    val fovDeg: Double? = null,
    val yawDeg: Double = 0.0,
    val pitchDeg: Double = 0.0,
    val rollDeg: Double = 0.0,
    /** top_bottom | left_right (nur equirectangular) */
    val stereo: String? = null,
    val crop: PanoCropDto? = null,
    val camera: String? = null,
)

@Serializable
data class PanoCropDto(
    val fullWidth: Int,
    val fullHeight: Int,
    val left: Int,
    val top: Int,
    val width: Int,
    val height: Int,
)

/**
 * Abspielversion eines 360°-Videos (docs/API.md „360°-Abspielversionen“). Mediathek: `proxy` (verknüpftes LRV,
 * [mediaId] = Proxy-Medium) bzw. `generated` ([mediaId] = Original, [id] = playbackId). Dateien
 * (`FileNode.preview.playback`): `lrv` ([id] = Knoten-ID der LRV) bzw. `generated` ([id] = ID der erzeugten Version).
 */
@Serializable
data class PlaybackDto(
    /** proxy | lrv | generated */
    val source: String,
    val mediaId: String? = null,
    /** playbackId für `/files/nodes/{id}/playback/{playbackId}` bzw. `/media/{id}/playback/{playbackId}` */
    val id: String? = null,
    val mimeType: String? = null,
    val size: Long = 0,
    val width: Int? = null,
    val height: Int? = null,
    val videoCodec: String? = null,
    val projection: String? = null,
    val projectionParams: ProjectionParamsDto? = null,
)

@Serializable
data class AlbumDto(
    val id: String,
    val origin: String = "google_takeout",
    val title: String = "",
    val description: String? = null,
    val mediaCount: Int = 0,
    val coverMediaId: String? = null,
    val createdAt: String? = null,
    val updatedAt: String? = null,
)

@Serializable
data class PersonDto(
    val id: String,
    val name: String = "",
    val mediaCount: Int = 0,
    val coverMediaId: String? = null,
)

// ---- Anmeldung / Sitzungen ----

@Serializable
data class GoogleAuthRequest(
    val idToken: String,
    val deviceName: String,
    val deviceModel: String,
    val appVersion: String,
    /** Zufällige ID dieser App-Installation (eine Sitzung je Gerät, API.md). */
    val installationId: String? = null,
)

@Serializable
data class PasswordAuthRequest(
    val email: String,
    val password: String,
    val deviceName: String,
    val deviceModel: String,
    val appVersion: String,
    val installationId: String? = null,
)

@Serializable
data class RegisterRequest(
    val email: String,
    val password: String,
    val displayName: String? = null,
    val deviceName: String,
    val deviceModel: String,
    val appVersion: String,
    val installationId: String? = null,
)

/** GET /auth/config (docs/API.md „Einrichtung und Anmeldewege“). */
@Serializable
data class AuthConfigDto(
    val instanceName: String = "Polder",
    val setupRequired: Boolean = false,
    val login: LoginMethodsDto = LoginMethodsDto(),
    val push: PushConfigDto = PushConfigDto(),
    /** Aktive Module (backup, dashboard, photos, drive); null = älterer Server ohne die Angabe = alle. */
    val modules: List<String>? = null,
)

@Serializable
data class LoginMethodsDto(
    val password: Boolean = true,
    val google: GoogleLoginDto? = null,
    val registration: String = "approval",
)

@Serializable
data class GoogleLoginDto(val webClientId: String)

@Serializable
data class PushConfigDto(val fcm: FcmConfigDto? = null)

@Serializable
data class FcmConfigDto(
    val projectId: String,
    val applicationId: String,
    val apiKey: String,
    val senderId: String,
)

@Serializable
data class AuthResponse(
    val token: String,
    val expiresAt: String? = null,
    val user: UserDto,
)

@Serializable
data class SessionDto(
    val id: String,
    val deviceName: String? = null,
    val deviceModel: String? = null,
    val appVersion: String? = null,
    val createdAt: String? = null,
    val lastUsedAt: String? = null,
    val expiresAt: String? = null,
    val current: Boolean = false,
)

@Serializable
data class SessionsResponse(val sessions: List<SessionDto> = emptyList())

@Serializable
data class FcmTokenRequest(val token: String)

// ---- Hochladen ----

@Serializable
data class MediaCheckRequest(val sha256: List<String>)

@Serializable
data class MediaCheckResponse(val existing: Map<String, String> = emptyMap())

@Serializable
data class UploadSourceDto(
    val originalFilename: String,
    val relativePath: String? = null,
    val bucketDisplayName: String? = null,
    val ownerPackageName: String? = null,
    val mediastoreId: Long? = null,
    /** Sekunden seit Epoche (MediaStore DATE_ADDED). */
    val dateAdded: Long? = null,
    /** Sekunden seit Epoche (MediaStore DATE_MODIFIED). */
    val dateModified: Long? = null,
    val deviceName: String? = null,
)

@Serializable
data class UploadMetaDto(
    val mediaType: String,
    val mimeType: String,
    val width: Int? = null,
    val height: Int? = null,
    val durationMs: Long? = null,
    val takenAt: String? = null,
    val takenAtOffsetMin: Int? = null,
    /** exif | json | mediastore | file | upload */
    val takenAtSource: String? = null,
    val latitude: Double? = null,
    val longitude: Double? = null,
    val altitude: Double? = null,
    val isFavorite: Boolean = false,
)

@Serializable
data class CreateUploadRequest(
    val sha256: String,
    val size: Long,
    val source: UploadSourceDto,
    val meta: UploadMetaDto,
)

/** Antwort auf POST /uploads: status = "exists" (media gesetzt) oder "upload" (uploadId/offset gesetzt). */
@Serializable
data class CreateUploadResponse(
    val status: String,
    val media: MediaDto? = null,
    val uploadId: String? = null,
    val offset: Long = 0,
    val chunkSize: Long? = null,
    val expiresAt: String? = null,
) {
    val exists: Boolean get() = status == "exists"
}

@Serializable
data class UploadStatusResponse(
    val uploadId: String,
    val offset: Long,
    val size: Long,
    val expiresAt: String? = null,
)

@Serializable
data class MediaEnvelope(val media: MediaDto)

// ---- Medien ----

@Serializable
data class MediaPage(
    val items: List<MediaDto> = emptyList(),
    val nextCursor: String? = null,
)

@Serializable
data class BatchRequest(
    val ids: List<String>,
    /** trash | restore | purge | favorite | unfavorite | archive | unarchive */
    val action: String,
)

@Serializable
data class BatchResponse(
    val media: List<MediaDto> = emptyList(),
    val deleted: List<String> = emptyList(),
)

@Serializable
data class AlbumsResponse(val albums: List<AlbumDto> = emptyList())

@Serializable
data class PeopleResponse(val people: List<PersonDto> = emptyList())

// ---- Vorschau-Pakete ----

@Serializable
data class PackDto(
    val id: String,
    val period: String,
    val variant: String = "thumb",
    val segment: Int = 1,
    val entryCount: Int = 0,
    val size: Long = 0,
    val createdAt: String? = null,
)

@Serializable
data class PacksResponse(val packs: List<PackDto> = emptyList())

// ---- Synchronisierung ----

@Serializable
data class SyncStateResponse(
    val cursor: String,
    val sourceRulesVersion: String? = null,
)

@Serializable
data class SyncChangesResponse(
    val cursor: String,
    val hasMore: Boolean = false,
    val media: List<MediaDto> = emptyList(),
    val deletedMedia: List<String> = emptyList(),
    val albums: List<AlbumDto> = emptyList(),
    val deletedAlbums: List<String> = emptyList(),
    val people: List<PersonDto> = emptyList(),
    val deletedPeople: List<String> = emptyList(),
    val sourceRulesVersion: String? = null,
)

@Serializable
data class SourceRuleDto(
    val priority: Int,
    val categoryKey: String,
    val label: String,
    val field: String,
    val pattern: String,
)

@Serializable
data class SourceRulesResponse(
    val version: String,
    val rules: List<SourceRuleDto> = emptyList(),
)

@Serializable
data class HealthResponse(val status: String = "")
