package com.lumamedien.polder.data.files

import com.lumamedien.polder.data.backups.BackupUnlockStore
import com.lumamedien.polder.data.remote.ApiClient
import com.lumamedien.polder.data.remote.dto.AcceptTokenRequest
import com.lumamedien.polder.data.remote.dto.DeviceDto
import com.lumamedien.polder.data.remote.dto.InvitationDto
import com.lumamedien.polder.data.remote.dto.PairApproveRequest
import com.lumamedien.polder.data.remote.dto.PairInfoDto
import com.lumamedien.polder.util.MediaTime
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import javax.inject.Inject
import javax.inject.Singleton

/** Offene Einladung zu einem freigegebenen Ordner. */
data class Invitation(
    val id: String,
    val folderName: String,
    /** viewer | editor */
    val role: String,
    /** Name (sonst E-Mail) der einladenden Person. */
    val inviter: String,
    val inviterEmail: String?,
    val invitedAt: Long?,
    val expiresAt: Long?,
)

fun InvitationDto.toInvitation(): Invitation = Invitation(
    id = id,
    folderName = folderName,
    role = role,
    inviter = invitedBy?.displayName?.takeIf { it.isNotBlank() } ?: invitedBy?.email.orEmpty(),
    inviterEmail = invitedBy?.email,
    invitedAt = MediaTime.parseIso(invitedAt),
    expiresAt = MediaTime.parseIso(expiresAt),
)

/**
 * Einladungen (docs/API.md „Freigaben“): Liste, annehmen, ablehnen, Link/Token einlösen. Hält die Zahl der offenen
 * Einladungen für das Menü ([count]).
 */
@Singleton
class InvitationsRepository @Inject constructor(private val apiClient: ApiClient) {

    private val _invitations = MutableStateFlow<List<Invitation>>(emptyList())
    val invitations: StateFlow<List<Invitation>> = _invitations.asStateFlow()

    /** Lädt die offenen Einladungen neu und liefert sie. */
    suspend fun refresh(): List<Invitation> {
        val list = apiClient.call { invitations() }.invitations.map { it.toInvitation() }
        _invitations.value = list
        return list
    }

    /** Annehmen; der Ordner erscheint danach unter „Für mich freigegeben“. */
    suspend fun accept(id: String): FileItem {
        val node = apiClient.call { acceptInvitation(id) }
        _invitations.value = _invitations.value.filter { it.id != id }
        return node.toItem()
    }

    suspend fun decline(id: String) {
        apiClient.callUnit { declineInvitation(id) }
        _invitations.value = _invitations.value.filter { it.id != id }
    }

    /** Einladungslink aus der Mail (Token gilt unabhängig von der E-Mail-Adresse des Kontos, einmalig). */
    suspend fun acceptToken(token: String): FileItem {
        val node = apiClient.call { acceptInvitationToken(AcceptTokenRequest(token)) }
        return node.toItem()
    }
}

/** Kopplung eines Geräts (PC/Server mit `polder-agent`) mit dem Code aus dem Terminal bzw. der Desktop-Oberfläche. */
@Singleton
class DevicePairingRepository @Inject constructor(
    private val apiClient: ApiClient,
    private val unlockStore: BackupUnlockStore,
) {

    /** Gerätedaten zum Code (zur Anzeige vor dem Bestätigen). 404 = Code ungültig oder abgelaufen. */
    suspend fun lookup(code: String): PairInfoDto = apiClient.call { pairInfo(code) }

    /**
     * Bestätigt den Code; das Gerät erhält danach sein eigenes Token. Ist das Backup-Passwort festgelegt, verlangt der
     * Server die Freischaltung: Ein gültiges Token aus dieser Sitzung geht mit, sonst
     * [com.lumamedien.polder.data.backups.BackupLockedException] → Passwort abfragen und erneut bestätigen.
     */
    suspend fun approve(code: String): DeviceDto = callWithOptionalBackupUnlock(unlockStore) { unlock ->
        apiClient.call { pairApprove(PairApproveRequest(code = code), unlock) }
    }
}
