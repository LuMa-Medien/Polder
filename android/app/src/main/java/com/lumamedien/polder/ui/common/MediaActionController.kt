package com.lumamedien.polder.ui.common

import android.content.IntentSender
import android.net.Uri
import com.lumamedien.polder.R
import com.lumamedien.polder.data.db.LocalFavoriteStore
import com.lumamedien.polder.data.media.LocalRemoval
import com.lumamedien.polder.data.media.LocalRemovalBatch
import com.lumamedien.polder.data.media.LocalRemovalPolicy
import com.lumamedien.polder.data.media.MediaActionsRepository
import com.lumamedien.polder.data.model.GalleryItem
import com.lumamedien.polder.data.restore.RestoreRepository
import com.lumamedien.polder.data.settings.SettingsRepository
import com.lumamedien.polder.data.share.ShareCheck
import com.lumamedien.polder.data.share.ShareFailure
import com.lumamedien.polder.data.share.ShareLauncher
import com.lumamedien.polder.data.share.SharePolicy
import com.lumamedien.polder.data.share.ShareProgress
import com.lumamedien.polder.data.share.ShareResult
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Job
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.launch
import javax.inject.Inject

/** Rückfrage vor dem Teilen: [downloadCount] Elemente müssen erst aus der Cloud geladen werden. */
data class ShareConfirm(val items: List<GalleryItem>, val downloadCount: Int, val totalBytes: Long?)

/**
 * Gemeinsame Aktionen für Zeitleiste, Alben, Einzelansicht und Papierkorb.
 * Wird von ViewModels mit deren viewModelScope verbunden ([attach]).
 *
 * Ablauf „Löschen“ mit lokaler Kopie: erst System-Anfrage (in Blöcken ≤ 500 URIs, damit der Binder-Transport nicht
 * überläuft) → bei Bestätigung Server-Papierkorb. Ohne lokale Kopie direkt Server. Die Anfrage ist
 * MediaStore.createTrashRequest (System-Papierkorb, rückholbar) – außer bei eingeschalteter Einstellung „Lokale Kopien
 * beim Löschen endgültig entfernen“ für Elemente mit geprüfter Cloud-Kopie: dann MediaStore.createDeleteRequest
 * (endgültig, unmittelbar davor auf frisch mit dem Server abgeglichenem Stand erneut geprüft; ohne Serverstand
 * Papierkorb; [LocalRemovalPolicy.recheckWithServer]). Mit „Medien verwalten“ ohne Systemdialog.
 * Der System-Dialog läuft als Suspend-Aufruf ([awaitSystemRequest]); das Ergebnis liefert die UI über
 * [onSystemRequestResult].
 */
class MediaActionController @Inject constructor(
    private val actions: MediaActionsRepository,
    private val restore: RestoreRepository,
    private val share: ShareLauncher,
    private val localFavorites: LocalFavoriteStore,
    private val settings: SettingsRepository,
) {
    private lateinit var scope: CoroutineScope
    private val _events = Channel<UiEvent>(Channel.BUFFERED)
    val events: Flow<UiEvent> = _events.receiveAsFlow()
    private val _busy = MutableStateFlow(false)
    val busy: StateFlow<Boolean> = _busy.asStateFlow()
    private var runningActions = 0

    val isShareAvailable: Boolean get() = share.isAvailable

    // ---- Teilen: Rückfrage, Fortschritt, Abbruch ----

    private val _shareConfirm = MutableStateFlow<ShareConfirm?>(null)

    /** Rückfrage vor einem großen Download (null = keine). */
    val shareConfirm: StateFlow<ShareConfirm?> = _shareConfirm.asStateFlow()

    private val _sharing = MutableStateFlow(false)

    /** Die Dateien werden gerade für das Teilen vorbereitet (Fortschrittsdialog mit „Abbrechen“). */
    val sharing: StateFlow<Boolean> = _sharing.asStateFlow()

    /** Download-Fortschritt des Teilens (null = nichts aktiv). */
    val shareProgress: StateFlow<ShareProgress?> get() = share.progress

    private var shareJob: Job? = null

    /** Ausstehender System-Dialog; das Ergebnis löst die wartende Aktion. */
    private var systemResult: CompletableDeferred<Boolean>? = null

    fun attach(scope: CoroutineScope) {
        this.scope = scope
    }

    fun emit(event: UiEvent) {
        _events.trySend(event)
    }

    private fun message(res: Int, vararg args: Any) = emit(UiEvent.Message(UiText.Res(res, args.toList())))

    private fun launchAction(block: suspend () -> Unit) {
        scope.launch {
            runningActions++
            _busy.value = true
            try {
                block()
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                emit(UiEvent.Message(e.toUiText()))
            } finally {
                runningActions--
                _busy.value = runningActions > 0
            }
        }
    }

    /** Startet einen System-Dialog und wartet auf dessen Ergebnis (true = bestätigt). */
    private suspend fun awaitSystemRequest(sender: IntentSender): Boolean {
        val result = CompletableDeferred<Boolean>()
        systemResult = result
        emit(UiEvent.LaunchIntentSender(sender))
        return try {
            result.await()
        } finally {
            systemResult = null
        }
    }

    /** Ergebnis des System-Dialogs (RESULT_OK = true). */
    fun onSystemRequestResult(ok: Boolean) {
        systemResult?.complete(ok)
    }

    // ---- Aktionen ----

    /** Cloud-Medien über den Server, nur lokale Medien über die eigene Datenbank (kein System-Dialog). */
    fun setFavorite(items: List<GalleryItem>, favorite: Boolean) = launchAction {
        val cloudIds = items.mapNotNull { it.cloudId }
        if (cloudIds.isNotEmpty()) actions.setFavorite(cloudIds, favorite)
        val localIds = items.filter { it.cloudId == null }.mapNotNull { it.localId }
        if (localIds.isNotEmpty()) localFavorites.set(localIds, favorite)
    }

    fun setArchived(items: List<GalleryItem>, archived: Boolean) = launchAction {
        val cloudIds = items.mapNotNull { it.cloudId }
        if (cloudIds.size < items.size) message(R.string.msg_only_backed_up)
        if (cloudIds.isEmpty()) return@launchAction
        cloudIds.chunked(SERVER_CHUNK).forEach { actions.setArchived(it, archived) }
        emit(UiEvent.Message(UiText.Quantity(if (archived) R.plurals.msg_archived else R.plurals.msg_unarchived, cloudIds.size)))
    }

    fun setDescription(cloudId: String, text: String?) = launchAction {
        actions.setDescription(cloudId, text)
    }

    /**
     * In den Papierkorb. [after] wird nach Erfolg aufgerufen (z. B. Auswahl leeren / Ansicht schließen).
     * Lokale Kopien: Papierkorb oder – Einstellung an und Cloud-Kopie geprüft – endgültig ([LocalRemovalPolicy]).
     */
    fun trash(items: List<GalleryItem>, after: (() -> Unit)? = null) = launchAction {
        val withLocal = actions.localUrisOf(items).filter { it.second.isNotEmpty() }
        val localKeys = withLocal.mapTo(HashSet()) { it.first.key }
        val permanent = settings.current().deleteLocalPermanent
        // Nur-lokale Medien (ohne Cloud-ID) haben nie eine geprüfte Cloud-Kopie
        val verified = if (permanent) {
            actions.verifiedLocalUris(withLocal.filter { it.first.cloudId != null }.flatMap { it.second })
        } else {
            emptySet<Uri>()
        }
        val queue = ArrayDeque(
            LocalRemovalPolicy.planDelete(
                items = withLocal,
                permanentSetting = permanent,
                isVerified = { (item, uris) -> item.cloudId != null && uris.all { it in verified } },
            ),
        )
        var trashed = 0
        var offlineShown = false
        while (true) {
            var batch = queue.removeFirstOrNull() ?: break
            if (batch.removal == LocalRemoval.DELETE) {
                // Unmittelbar vor dem endgültigen Löschen: Serverstand holen (/sync/changes), dann erneut prüfen;
                // nicht mehr Sicheres – und ohne Serverstand alles – geht in den Papierkorb
                val serverFresh = actions.refreshServerState()
                if (!serverFresh && !offlineShown) {
                    message(R.string.msg_permanent_offline)
                    offlineShown = true
                }
                val (keep, fallback) = LocalRemovalPolicy.recheckWithServer(
                    batch.items,
                    serverFresh,
                    if (serverFresh) actions.verifiedLocalUris(batch.uris) else emptySet(),
                )
                LocalRemovalPolicy.batches(fallback).forEach { queue.addLast(LocalRemovalBatch(LocalRemoval.TRASH, it)) }
                if (keep.isEmpty()) continue
                batch = LocalRemovalBatch(LocalRemoval.DELETE, keep)
            }
            val sender = when (batch.removal) {
                LocalRemoval.DELETE -> actions.localDeleteRequest(batch.uris)
                LocalRemoval.TRASH -> actions.localTrashRequest(batch.uris, true)
            }
            if (!awaitSystemRequest(sender)) {
                if (trashed > 0) emit(UiEvent.Message(UiText.Quantity(R.plurals.msg_trashed, trashed)))
                message(R.string.msg_cancelled)
                return@launchAction
            }
            // Endgültig gelöschte Dateien bekommen keinen Wiederherstellen-Merker (createTrashRequest(false) entfällt)
            when (batch.removal) {
                LocalRemoval.DELETE -> actions.onLocalDeleted(batch.items)
                LocalRemoval.TRASH -> actions.onLocalTrashed(batch.items)
            }
            batch.items.mapNotNull { it.first.cloudId }.chunked(SERVER_CHUNK).forEach { actions.trash(it) }
            trashed += batch.items.size
        }
        items.filter { it.key !in localKeys }.mapNotNull { it.cloudId }.chunked(SERVER_CHUNK).forEach {
            actions.trash(it)
            trashed += it.size
        }
        emit(UiEvent.Message(UiText.Quantity(R.plurals.msg_trashed, trashed)))
        after?.invoke()
    }

    /** Aus dem Papierkorb holen; lokal mitgelöschte Kopien per System-Dialog wiederherstellen. */
    fun restoreFromTrash(items: List<GalleryItem>, after: (() -> Unit)? = null) = launchAction {
        val cloudIds = items.mapNotNull { it.cloudId }
        val localUris = mutableListOf<android.net.Uri>()
        cloudIds.chunked(SERVER_CHUNK).forEach { localUris += actions.restore(it) }
        emit(UiEvent.Message(UiText.Quantity(R.plurals.msg_restored, cloudIds.size)))
        after?.invoke()
        var anyOk = false
        for (chunk in localUris.chunked(LOCAL_CHUNK * 4)) {
            if (awaitSystemRequest(actions.localTrashRequest(chunk, false))) anyOk = true else break
        }
        if (anyOk) actions.onLocalRestored(cloudIds)
    }

    fun purge(items: List<GalleryItem>, after: (() -> Unit)? = null) = launchAction {
        val cloudIds = items.mapNotNull { it.cloudId }
        cloudIds.chunked(SERVER_CHUNK).forEach { actions.purge(it) }
        emit(UiEvent.Message(UiText.Quantity(R.plurals.msg_purged, cloudIds.size)))
        after?.invoke()
    }

    fun emptyTrash() = launchAction {
        actions.emptyTrash()
        message(R.string.msg_trash_emptied)
    }

    // ---- Teilen ----

    /**
     * Prüft vor dem Teilen über [ShareLauncher.checkShare]: zu viele Elemente oder zu wenig Platz → Meldung; viel zu
     * ladende Daten → Rückfrage ([shareConfirm], mit Größe); sonst sofort starten (Fortschrittsdialog über [sharing]).
     */
    fun share(items: List<GalleryItem>) {
        if (!share.isAvailable) {
            message(R.string.msg_share_unavailable)
            return
        }
        if (items.isEmpty()) return
        scope.launch {
            when (val check = share.checkShare(items)) {
                is ShareCheck.TooMany -> message(R.string.share_too_many, check.max)
                is ShareCheck.NotEnoughSpace -> message(R.string.share_not_enough_space, formatBytes(check.neededBytes))
                ShareCheck.NothingToShare -> message(R.string.share_nothing)
                is ShareCheck.NeedsConfirmation ->
                    _shareConfirm.value = ShareConfirm(items, check.downloadCount, check.downloadBytes.takeIf { it > 0L })
                is ShareCheck.Ok -> startShare(items)
            }
        }
    }

    /** Rückfrage bestätigt: Laden und Teilen starten. */
    fun confirmShare() {
        val confirm = _shareConfirm.value ?: return
        _shareConfirm.value = null
        startShare(confirm.items)
    }

    /** Rückfrage abgelehnt. */
    fun dismissShare() {
        _shareConfirm.value = null
    }

    /** Laufendes Laden fürs Teilen abbrechen (Teilreste werden vom Launcher gelöscht; er meldet „abgebrochen“). */
    fun cancelShare() {
        share.cancel()
    }

    private fun startShare(items: List<GalleryItem>) {
        shareJob?.cancel()
        shareJob = scope.launch {
            _sharing.value = true
            try {
                when (val result = share.prepareShare(items)) {
                    is ShareResult.Ready -> {
                        emit(UiEvent.StartActivity(result.intent))
                        if (result.skipped > 0) emit(UiEvent.Message(UiText.Quantity(R.plurals.share_skipped, result.skipped)))
                    }
                    ShareResult.Cancelled -> message(R.string.msg_share_cancelled)
                    is ShareResult.Failed -> emit(UiEvent.Message(shareFailureText(result)))
                }
            } finally {
                _sharing.value = false
            }
        }
    }

    private fun shareFailureText(failed: ShareResult.Failed): UiText = when (failed.reason) {
        ShareFailure.NOTHING_TO_SHARE -> UiText.Res(R.string.share_nothing)
        ShareFailure.TOO_MANY -> UiText.Res(R.string.share_too_many, listOf(SharePolicy.MAX_ITEMS))
        ShareFailure.OFFLINE -> UiText.Res(R.string.error_network)
        ShareFailure.SERVER_UNAVAILABLE -> UiText.Res(R.string.error_storage_unavailable)
        ShareFailure.NO_SPACE ->
            if (failed.neededBytes > 0L) UiText.Res(R.string.share_not_enough_space, listOf(formatBytes(failed.neededBytes)))
            else UiText.Res(R.string.share_no_space)
        ShareFailure.UNAUTHORIZED, ShareFailure.FAILED -> failed.cause?.toUiText() ?: UiText.Res(R.string.error_generic)
    }

    /** „Auf Gerät speichern“ (Hintergrund, RestoreWorker). */
    fun saveToDevice(items: List<GalleryItem>) = launchAction {
        val ids = items.filter { it.contentUri == null }.mapNotNull { it.cloudId }
        if (ids.isEmpty()) {
            message(R.string.msg_already_on_device)
        } else {
            restore.enqueue(ids)
            emit(UiEvent.Message(UiText.Quantity(R.plurals.msg_restore_queued, ids.size)))
        }
    }

    private companion object {
        /** Medien je Server-Anfrage. */
        const val SERVER_CHUNK = 500

        /** Medien je Android-Systemdialog (Binder-Limit der IntentSender-Extras). */
        const val LOCAL_CHUNK = 500
    }
}
