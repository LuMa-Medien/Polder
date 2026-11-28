package com.lumamedien.polder.ui.common

import android.app.Activity
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.IntentSenderRequest
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.ui.res.stringResource
import androidx.hilt.navigation.compose.hiltViewModel
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewModelScope
import com.lumamedien.polder.R
import com.lumamedien.polder.data.freeup.FreeUpManager
import com.lumamedien.polder.data.freeup.FreeUpRequest
import com.lumamedien.polder.data.settings.FreeUpPermanentConsent
import com.lumamedien.polder.data.settings.SettingsRepository
import com.lumamedien.polder.ui.oneui.DialogAction
import com.lumamedien.polder.ui.oneui.OneUiDialog
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.launch
import javax.inject.Inject

/**
 * Zugang der Oberfläche zu [FreeUpManager] und zur einmaligen Rückfrage „Endgültig löschen statt Papierkorb?“ für
 * Bestandsinstallationen ([FreeUpPermanentConsent]).
 */
@HiltViewModel
class FreeUpViewModel @Inject constructor(
    val manager: FreeUpManager,
    private val settings: SettingsRepository,
) : ViewModel() {
    /** Rückfrage in dieser Sitzung weggetippt → erst beim nächsten Öffnen wieder (bis dahin Papierkorb). */
    private val postponed = MutableStateFlow(false)

    private val askFlow: Flow<Boolean> = combine(settings.settings, postponed) { s, later ->
        !later && FreeUpPermanentConsent.needsQuestion(s.freeUpPermanentAsk, s.freeUpAfterDays)
    }

    /** Rückfrage zeigen (Bestandsinstallation, „Speicher freigeben“ aktiv, noch nicht beantwortet). */
    val askPermanent: StateFlow<Boolean> = askFlow.stateIn(viewModelScope, SharingStarted.Eagerly, false)

    /** Antwort Ja/Nein: wird als Einstellung gespeichert, die Rückfrage verschwindet. */
    fun answerPermanent(permanent: Boolean) {
        viewModelScope.launch { settings.setFreeUpPermanent(permanent) }
    }

    fun postponePermanent() {
        postponed.value = true
    }

    /** Vor einem Freigabe-Lauf: offene Rückfrage erst beantworten (oder wegtippen) lassen. */
    suspend fun awaitPermanentAnswer() {
        askFlow.first { !it }
    }
}

/** Ergebnis der gerade laufenden MediaStore-Anfrage (eine zur Zeit). */
private class PendingResult {
    var deferred: CompletableDeferred<Boolean>? = null
}

/**
 * Führt „Speicher freigeben“ aus, sobald [FreeUpManager.pending] gesetzt ist (täglicher Prüflauf bei sichtbarer App,
 * angetippte Benachrichtigung, geänderte Einstellung): je Stapel (≤ 500) eine MediaStore-Anfrage über diese Activity –
 * endgültig löschen oder in den Papierkorb ([FreeUpManager.removalRequest], unmittelbar davor erneut geprüft,
 * endgültig nur nach frischem Serverabgleich) – mit „Medienverwaltung“ ohne Rückfrage, sonst bestätigt der Nutzer im
 * Systemdialog. Mit „Zugriff auf alle Dateien“ und „endgültig löschen“ löscht der Manager direkt, ohne Systemdialog
 * ([FreeUpRequest.Removed]); nur was dabei nicht ging, kommt als Anfrage. Abbrechen oder fehlender Serverstand beendet den Durchgang. Zeigt außerdem die einmalige Rückfrage
 * „Endgültig löschen statt Papierkorb?“ für Bestandsinstallationen; ein Lauf wartet auf deren Antwort.
 * Gehört in den angemeldeten Hauptbereich.
 */
@Composable
fun FreeUpHost(viewModel: FreeUpViewModel = hiltViewModel()) {
    val manager = viewModel.manager
    val pendingResult = remember { PendingResult() }
    val launcher = rememberLauncherForActivityResult(ActivityResultContracts.StartIntentSenderForResult()) { result ->
        pendingResult.deferred?.complete(result.resultCode == Activity.RESULT_OK)
    }
    val askPermanent by viewModel.askPermanent.collectAsStateWithLifecycle()
    if (askPermanent) {
        OneUiDialog(
            title = stringResource(R.string.free_up_permanent_ask_title),
            message = stringResource(R.string.free_up_permanent_ask_text),
            onDismissRequest = viewModel::postponePermanent,
            actions = listOf(
                DialogAction(stringResource(R.string.free_up_permanent_ask_no), { viewModel.answerPermanent(false) }),
                DialogAction(stringResource(R.string.free_up_permanent_ask_yes), { viewModel.answerPermanent(true) }, emphasized = true),
            ),
        )
    }
    LaunchedEffect(manager) {
        manager.pending.collect { requested ->
            if (!requested) return@collect
            manager.consume()
            // Offene Rückfrage zuerst; bis zur Antwort gilt Papierkorb (wirksame Einstellung)
            viewModel.awaitPermanentAnswer()
            val requestedIds = HashSet<Long>()
            for (round in 0 until FreeUpManager.MAX_BATCHES) {
                val batch = manager.nextBatch(requestedIds)
                if (batch.isEmpty()) break
                requestedIds.addAll(batch.map { it.mediastoreId })
                val request = try {
                    manager.removalRequest(batch)
                } catch (e: CancellationException) {
                    throw e
                } catch (e: Exception) {
                    break
                }
                val sender = when (request) {
                    is FreeUpRequest.Launch -> request.sender
                    is FreeUpRequest.Removed -> {
                        // Direkt gelöscht („Zugriff auf alle Dateien“); nur der Rest braucht die Anfrage
                        val rest = request.rest
                        if (rest == null) {
                            manager.afterRequest()
                            continue
                        }
                        rest
                    }
                    FreeUpRequest.Skip -> continue // bei der erneuten Prüfung nichts mehr sicher → nächster Stapel
                    FreeUpRequest.Stop -> break // Serverstand nicht abrufbar → nichts endgültig löschen, später erneut
                }
                val deferred = CompletableDeferred<Boolean>()
                pendingResult.deferred = deferred
                launcher.launch(IntentSenderRequest.Builder(sender).build())
                val ok = deferred.await()
                pendingResult.deferred = null
                manager.afterRequest()
                if (!ok) break
            }
        }
    }
}
