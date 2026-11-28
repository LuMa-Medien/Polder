package com.lumamedien.polder.data.remote

import com.lumamedien.polder.data.remote.dto.AcceptTokenRequest
import com.lumamedien.polder.data.remote.dto.AuthConfigDto
import com.lumamedien.polder.data.remote.dto.PasswordAuthRequest
import com.lumamedien.polder.data.remote.dto.RegisterRequest
import com.lumamedien.polder.data.remote.dto.BackupUnlockRequest
import com.lumamedien.polder.data.remote.dto.BackupUnlockResponse
import com.lumamedien.polder.data.remote.dto.CreateFolderRequest
import com.lumamedien.polder.data.remote.dto.DeviceDto
import com.lumamedien.polder.data.remote.dto.DevicesResponse
import com.lumamedien.polder.data.remote.dto.EnsureFolderRequest
import com.lumamedien.polder.data.remote.dto.FileEnvelope
import com.lumamedien.polder.data.remote.dto.FileListResponse
import com.lumamedien.polder.data.remote.dto.FileNodeDto
import com.lumamedien.polder.data.remote.dto.FileUploadRequest
import com.lumamedien.polder.data.remote.dto.FileUploadResponse
import com.lumamedien.polder.data.remote.dto.FolderChildrenResponse
import com.lumamedien.polder.data.remote.dto.InvitationsResponse
import com.lumamedien.polder.data.remote.dto.PairApproveRequest
import com.lumamedien.polder.data.remote.dto.PairInfoDto
import com.lumamedien.polder.data.remote.dto.RestoreNodeRequest
import com.lumamedien.polder.data.remote.dto.SnapshotListingResponse
import com.lumamedien.polder.data.remote.dto.SnapshotsResponse
import com.lumamedien.polder.data.remote.dto.FileVersionsResponse
import com.lumamedien.polder.data.remote.dto.AlbumsResponse
import com.lumamedien.polder.data.remote.dto.AuthResponse
import com.lumamedien.polder.data.remote.dto.BatchRequest
import com.lumamedien.polder.data.remote.dto.BatchResponse
import com.lumamedien.polder.data.remote.dto.CreateUploadRequest
import com.lumamedien.polder.data.remote.dto.CreateUploadResponse
import com.lumamedien.polder.data.remote.dto.FcmTokenRequest
import com.lumamedien.polder.data.remote.dto.GoogleAuthRequest
import com.lumamedien.polder.data.remote.dto.HealthResponse
import com.lumamedien.polder.data.remote.dto.MediaCheckRequest
import com.lumamedien.polder.data.remote.dto.MediaCheckResponse
import com.lumamedien.polder.data.remote.dto.MediaDto
import com.lumamedien.polder.data.remote.dto.MediaEnvelope
import com.lumamedien.polder.data.remote.dto.MediaPage
import com.lumamedien.polder.data.remote.dto.PacksResponse
import com.lumamedien.polder.data.remote.dto.PeopleResponse
import com.lumamedien.polder.data.remote.dto.SessionsResponse
import com.lumamedien.polder.data.remote.dto.SourceRulesResponse
import com.lumamedien.polder.data.remote.dto.SyncChangesResponse
import com.lumamedien.polder.data.remote.dto.SyncStateResponse
import com.lumamedien.polder.data.remote.dto.UploadStatusResponse
import com.lumamedien.polder.data.remote.dto.UserDto
import com.lumamedien.polder.data.remote.dto.CreateWorkspaceLinkRequest
import com.lumamedien.polder.data.remote.dto.WorkspaceActivityResponse
import com.lumamedien.polder.data.remote.dto.WorkspaceDto
import com.lumamedien.polder.data.remote.dto.WorkspaceLinkDto
import com.lumamedien.polder.data.remote.dto.WorkspaceUploadDto
import com.lumamedien.polder.data.remote.dto.WorkspacesResponse
import kotlinx.serialization.json.JsonObject
import okhttp3.RequestBody
import okhttp3.ResponseBody
import retrofit2.Response
import retrofit2.http.Body
import retrofit2.http.DELETE
import retrofit2.http.GET
import retrofit2.http.Header
import retrofit2.http.PATCH
import retrofit2.http.POST
import retrofit2.http.PUT
import retrofit2.http.Path
import retrofit2.http.Query
import retrofit2.http.Streaming

/**
 * Alle Endpunkte aus docs/API.md (Basis-URL endet auf "/api/v1/").
 * Endpunkte mit 204 liefern Response<Unit>; Fehler werden in [ApiClient] auf [ApiException] abgebildet.
 * Authorization-Header setzt [AuthInterceptor] – nie in der URL.
 */
interface PolderApi {

    // ---- Anmeldung ----

    @POST("auth/google")
    suspend fun authGoogle(@Body body: GoogleAuthRequest): AuthResponse

    /** Anmeldewege, Instanzname, öffentliche Firebase-Werte (ohne Anmeldung). */
    @GET("auth/config")
    suspend fun authConfig(): AuthConfigDto

    @POST("auth/password")
    suspend fun authPassword(@Body body: PasswordAuthRequest): AuthResponse

    @POST("auth/register")
    suspend fun authRegister(@Body body: RegisterRequest): AuthResponse

    @GET("me")
    suspend fun me(): UserDto

    @POST("auth/logout")
    suspend fun logout(): Response<Unit>

    @GET("sessions")
    suspend fun sessions(): SessionsResponse

    @DELETE("sessions/{id}")
    suspend fun deleteSession(@Path("id") id: String): Response<Unit>

    @PUT("sessions/current/fcm-token")
    suspend fun putFcmToken(@Body body: FcmTokenRequest): Response<Unit>

    // ---- Hochladen ----

    @POST("media/check")
    suspend fun checkMedia(@Body body: MediaCheckRequest): MediaCheckResponse

    /** 200 exists / 201 upload – beide als [CreateUploadResponse]. */
    @POST("uploads")
    suspend fun createUpload(@Body body: CreateUploadRequest): CreateUploadResponse

    @GET("uploads/{id}")
    suspend fun uploadStatus(@Path("id") id: String): UploadStatusResponse

    /** Body = Stück der Datei (Content-Type application/offset+octet-stream). Antwort 204 + Header Upload-Offset. */
    @PATCH("uploads/{id}")
    suspend fun patchUpload(
        @Path("id") id: String,
        @Header("Upload-Offset") offset: Long,
        @Body chunk: RequestBody,
    ): Response<Unit>

    @POST("uploads/{id}/complete")
    suspend fun completeUpload(@Path("id") id: String): MediaEnvelope

    @DELETE("uploads/{id}")
    suspend fun deleteUpload(@Path("id") id: String): Response<Unit>

    // ---- Vorschauen ----

    @PUT("media/{id}/previews/{variant}")
    suspend fun putPreview(
        @Path("id") id: String,
        @Path("variant") variant: String,
        @Header("X-Width") width: Int?,
        @Header("X-Height") height: Int?,
        @Body body: RequestBody,
    ): Response<Unit>

    @Streaming
    @GET("media/{id}/previews/{variant}")
    suspend fun getPreview(@Path("id") id: String, @Path("variant") variant: String): Response<ResponseBody>

    @GET("packs")
    suspend fun packs(@Query("variant") variant: String = "thumb"): PacksResponse

    /** LMB1-Stream – unbedingt mit byteStream() lesen. */
    @Streaming
    @GET("packs/{id}")
    suspend fun pack(@Path("id") id: String): Response<ResponseBody>

    // ---- Originale ----

    @Streaming
    @GET("media/{id}/original")
    suspend fun original(
        @Path("id") id: String,
        @Header("Range") range: String? = null,
    ): Response<ResponseBody>

    // ---- Medien ----

    @GET("media")
    suspend fun media(@Query("cursor") cursor: String?, @Query("limit") limit: Int = 200): MediaPage

    @GET("media/{id}")
    suspend fun mediaById(@Path("id") id: String): MediaDto

    /** Body: nur zu ändernde Felder, z. B. {"isFavorite":true} oder {"description":null}. */
    @PATCH("media/{id}")
    suspend fun patchMedia(@Path("id") id: String, @Body body: JsonObject): MediaDto

    @DELETE("media/{id}")
    suspend fun trashMedia(@Path("id") id: String): MediaDto

    @POST("media/{id}/restore")
    suspend fun restoreMedia(@Path("id") id: String): MediaDto

    @DELETE("trash/{id}")
    suspend fun purgeMedia(@Path("id") id: String): Response<Unit>

    @POST("trash/empty")
    suspend fun emptyTrash(): Response<Unit>

    @POST("media/batch")
    suspend fun batch(@Body body: BatchRequest): BatchResponse

    @GET("albums")
    suspend fun albums(): AlbumsResponse

    @GET("albums/{id}/media")
    suspend fun albumMedia(
        @Path("id") id: String,
        @Query("cursor") cursor: String?,
        @Query("limit") limit: Int = 200,
    ): MediaPage

    @GET("people")
    suspend fun people(): PeopleResponse

    @GET("people/{id}/media")
    suspend fun personMedia(
        @Path("id") id: String,
        @Query("cursor") cursor: String?,
        @Query("limit") limit: Int = 200,
    ): MediaPage

    // ---- Synchronisierung ----

    @GET("sync/state")
    suspend fun syncState(): SyncStateResponse

    @GET("sync/changes")
    suspend fun syncChanges(@Query("cursor") cursor: String, @Query("limit") limit: Int = 500): SyncChangesResponse

    @GET("source-rules")
    suspend fun sourceRules(): SourceRulesResponse

    // ---- Dateien (docs/API.md „Dateien“) ----

    /** [id] = Ordner-ID oder "root" (eigene Wurzel). */
    @GET("files/folders/{id}/children")
    suspend fun fileChildren(
        @Path("id") id: String,
        @Query("cursor") cursor: String?,
        @Query("limit") limit: Int = 200,
        @Query("sort") sort: String? = null,
        @Query("order") order: String? = null,
    ): FolderChildrenResponse

    @GET("files/nodes/{id}")
    suspend fun fileNode(@Path("id") id: String): FileNodeDto

    @POST("files/folders")
    suspend fun createFolder(@Body body: CreateFolderRequest): FileNodeDto

    /** Legt fehlende Ordner entlang des Pfads an („Geräte/Galaxy S24/Download“). */
    @POST("files/folders/ensure")
    suspend fun ensureFolder(@Body body: EnsureFolderRequest): FileNodeDto

    /** Body: nur zu ändernde Felder (`name`, `parentId` – auch explizit null für die Wurzel –, `onConflict`). */
    @PATCH("files/nodes/{id}")
    suspend fun patchFileNode(@Path("id") id: String, @Body body: JsonObject): FileNodeDto

    /** In den Papierkorb. */
    @DELETE("files/nodes/{id}")
    suspend fun trashFileNode(@Path("id") id: String): FileNodeDto

    @POST("files/nodes/{id}/restore")
    suspend fun restoreFileNode(@Path("id") id: String, @Body body: RestoreNodeRequest): FileNodeDto

    @GET("files/trash")
    suspend fun fileTrash(@Query("cursor") cursor: String? = null, @Query("limit") limit: Int = 200): FileListResponse

    @DELETE("files/trash/{id}")
    suspend fun purgeFileNode(@Path("id") id: String): Response<Unit>

    @POST("files/trash/empty")
    suspend fun emptyFileTrash(): Response<Unit>

    /** Inhalt einer Datei (Range wird unterstützt); [version] = bestimmte Version, sonst die aktuelle. */
    @Streaming
    @GET("files/nodes/{id}/content")
    suspend fun fileContent(
        @Path("id") id: String,
        @Query("version") version: String? = null,
        @Header("Range") range: String? = null,
    ): Response<ResponseBody>

    /** Ordner als ZIP (gestreamt). */
    @Streaming
    @GET("files/nodes/{id}/zip")
    suspend fun fileZip(@Path("id") id: String): Response<ResponseBody>

    @GET("files/search")
    suspend fun fileSearch(@Query("q") query: String, @Query("limit") limit: Int = 50): FileListResponse

    /** Angenommene Freigaben anderer („Für mich freigegeben“). */
    @GET("files/shared")
    suspend fun fileShared(): FileListResponse

    /** 200 exists / 201 upload – beide als [FileUploadResponse]; weiter mit `PATCH /uploads/{id}` wie bei Medien. */
    @POST("files/uploads")
    suspend fun createFileUpload(@Body body: FileUploadRequest): FileUploadResponse

    /** Abschluss eines Datei-Uploads (derselbe Pfad wie bei Medien, andere Antwort). */
    @POST("uploads/{id}/complete")
    suspend fun completeFileUpload(@Path("id") id: String): FileEnvelope

    // ---- Einladungen ----

    @GET("invitations")
    suspend fun invitations(): InvitationsResponse

    @POST("invitations/{id}/accept")
    suspend fun acceptInvitation(@Path("id") id: String): FileNodeDto

    @POST("invitations/{id}/decline")
    suspend fun declineInvitation(@Path("id") id: String): Response<Unit>

    @POST("invitations/accept-token")
    suspend fun acceptInvitationToken(@Body body: AcceptTokenRequest): FileNodeDto

    // ---- Workspaces (docs/API.md „Workspaces“, Teil „Verwaltung“) ----

    /** Neueste zuerst. */
    @GET("workspaces")
    suspend fun workspaces(): WorkspacesResponse

    /** Body: `name`, `folderId` (ausdrücklich `null` = Ordner unter „/Workspaces/<name>“ anlegen). */
    @POST("workspaces")
    suspend fun createWorkspace(@Body body: JsonObject): WorkspaceDto

    /** Workspace mit `links` (aktive zuerst, widerrufene danach). */
    @GET("workspaces/{id}")
    suspend fun workspace(@Path("id") id: String): WorkspaceDto

    /** Body: nur zu ändernde Felder (`name`, `folderId`); Umbenennen ändert den Ordnernamen nicht. */
    @PATCH("workspaces/{id}")
    suspend fun patchWorkspace(@Path("id") id: String, @Body body: JsonObject): WorkspaceDto

    /** Widerruft alle Links; der Ordner und sein Inhalt bleiben. */
    @DELETE("workspaces/{id}")
    suspend fun deleteWorkspace(@Path("id") id: String): Response<Unit>

    @POST("workspaces/{id}/links")
    suspend fun createWorkspaceLink(@Path("id") id: String, @Body body: CreateWorkspaceLinkRequest): WorkspaceLinkDto

    /** Body: nur zu ändernde Felder; `password: null` entfernt den Passwortschutz, `expiresAt: null` den Ablauf. */
    @PATCH("workspace-links/{id}")
    suspend fun patchWorkspaceLink(@Path("id") id: String, @Body body: JsonObject): WorkspaceLinkDto

    /** Widerruf (sofort wirksam; schon widerrufen → ebenfalls 204). */
    @DELETE("workspace-links/{id}")
    suspend fun revokeWorkspaceLink(@Path("id") id: String): Response<Unit>

    /** Neueste zuerst, 90 Tage, ohne IP-Adressen. */
    @GET("workspaces/{id}/activity")
    suspend fun workspaceActivity(@Path("id") id: String, @Query("limit") limit: Int = 100): WorkspaceActivityResponse

    /** Nachweis eines Link-Uploads inkl. Volltext des Nutzungsrechts (docs/API.md „Urhebernennung und Nutzungsrechte“). */
    @GET("files/nodes/{id}/workspace-upload")
    suspend fun fileWorkspaceUpload(@Path("id") id: String): WorkspaceUploadDto

    // ---- Geräte und Kopplung ----

    @GET("devices")
    suspend fun devices(): DevicesResponse

    /** Gerätedaten zu einem Kopplungscode („ABCD-2345“), zur Anzeige vor dem Bestätigen. */
    @GET("devices/pair/{code}")
    suspend fun pairInfo(@Path("code") code: String): PairInfoDto

    @POST("devices/pair/approve")
    suspend fun pairApprove(
        @Body body: PairApproveRequest,
        /** Nur bei festgelegtem Backup-Passwort nötig (sonst `403 backup_locked`); `null` = Header weglassen. */
        @Header("X-Backup-Unlock") unlock: String?,
    ): DeviceDto

    // ---- Geräte-Backups durchsuchen (nach Eingabe des Backup-Passworts) ----

    @POST("backup/unlock")
    suspend fun backupUnlock(@Body body: BackupUnlockRequest): BackupUnlockResponse

    @GET("devices/{id}/snapshots")
    suspend fun deviceSnapshots(
        @Path("id") id: String,
        @Header("X-Backup-Unlock") unlock: String,
    ): SnapshotsResponse

    @GET("devices/{id}/snapshots/{snapshotId}/ls")
    suspend fun snapshotListing(
        @Path("id") id: String,
        @Path("snapshotId") snapshotId: String,
        @Query("path") path: String,
        @Header("X-Backup-Unlock") unlock: String,
        /** 1…3; bei > 1 bringen Ordner ihre `children` mit (docs/API.md „Schnelles Durchsuchen“). */
        @Query("depth") depth: Int,
    ): SnapshotListingResponse

    /** Datei, bei Ordnern ein ZIP. */
    @Streaming
    @GET("devices/{id}/snapshots/{snapshotId}/download")
    suspend fun snapshotDownload(
        @Path("id") id: String,
        @Path("snapshotId") snapshotId: String,
        @Query("path") path: String,
        @Header("X-Backup-Unlock") unlock: String,
    ): Response<ResponseBody>

    /** Versionen einer Datei über alle Datei-Snapshots (docs/API.md „Versionen einer Datei“). */
    @GET("devices/{id}/versions")
    suspend fun fileVersions(
        @Path("id") id: String,
        @Query("path") path: String,
        @Header("X-Backup-Unlock") unlock: String,
    ): FileVersionsResponse

    // ---- Sonstiges ----

    @GET("health")
    suspend fun health(): HealthResponse
}
