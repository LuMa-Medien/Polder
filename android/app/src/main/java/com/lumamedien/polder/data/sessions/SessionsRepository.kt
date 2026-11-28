package com.lumamedien.polder.data.sessions

import com.lumamedien.polder.data.remote.ApiClient
import com.lumamedien.polder.data.remote.dto.SessionDto
import javax.inject.Inject
import javax.inject.Singleton

/** Geräte/Sitzungen des Kontos (GET /sessions, DELETE /sessions/{id}). */
@Singleton
class SessionsRepository @Inject constructor(private val apiClient: ApiClient) {

    suspend fun list(): List<SessionDto> = apiClient.call { sessions() }.sessions

    suspend fun revoke(id: String) = apiClient.callUnit { deleteSession(id) }
}
