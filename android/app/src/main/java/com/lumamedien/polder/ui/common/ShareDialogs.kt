package com.lumamedien.polder.ui.common

import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import androidx.hilt.navigation.compose.hiltViewModel
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewModelScope
import com.lumamedien.polder.R
import com.lumamedien.polder.data.settings.SettingsRepository
import com.lumamedien.polder.ui.oneui.DialogAction
import com.lumamedien.polder.ui.oneui.OneUi
import com.lumamedien.polder.ui.oneui.OneUiDialog
import com.lumamedien.polder.ui.oneui.OneUiText
import com.lumamedien.polder.ui.oneui.pluralString
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.stateIn
import javax.inject.Inject

/**
 * Untere One-UI-Dialoge zum Teilen: Rückfrage vor großen Downloads und Fortschritt mit „Abbrechen“.
 * Gehört in jeden Bildschirm, dessen ViewModel ein [MediaActionController] hat.
 */
@Composable
fun ShareDialogs(actions: MediaActionController) {
    val confirm by actions.shareConfirm.collectAsStateWithLifecycle()
    val sharing by actions.sharing.collectAsStateWithLifecycle()
    val progress by actions.shareProgress.collectAsStateWithLifecycle()
    val colors = OneUi.colors

    confirm?.let { c ->
        val sizeText = c.totalBytes?.let { stringResource(R.string.share_confirm_size, formatBytes(it)) }
        val text = pluralString(R.plurals.share_confirm_text, c.downloadCount, c.downloadCount)
        OneUiDialog(
            title = pluralString(R.plurals.share_confirm_title, c.items.size, c.items.size),
            message = if (sizeText != null) "$text $sizeText" else text,
            onDismissRequest = actions::dismissShare,
            actions = listOf(
                DialogAction(stringResource(R.string.cancel), actions::dismissShare),
                DialogAction(stringResource(R.string.share_confirm_action), actions::confirmShare, emphasized = true),
            ),
        )
    }

    if (sharing) {
        OneUiDialog(
            title = stringResource(R.string.share_progress_title),
            onDismissRequest = actions::cancelShare,
            dismissOnOutside = false,
            actions = listOf(DialogAction(stringResource(R.string.share_cancel), actions::cancelShare)),
            content = {
                val p = progress
                Column(Modifier.fillMaxWidth()) {
                    if (p != null && p.bytesTotal > 0L) {
                        LinearProgressIndicator(
                            progress = { (p.bytesDone.toFloat() / p.bytesTotal).coerceIn(0f, 1f) },
                            modifier = Modifier.fillMaxWidth(),
                            color = colors.accent,
                            trackColor = colors.divider,
                        )
                    } else {
                        LinearProgressIndicator(Modifier.fillMaxWidth(), color = colors.accent, trackColor = colors.divider)
                    }
                    Text(
                        if (p != null) stringResource(R.string.share_progress_file, p.index, p.total) else stringResource(R.string.share_progress_preparing),
                        style = OneUiText.ListSecondary,
                        color = colors.secondary,
                        modifier = Modifier.padding(top = 10.dp),
                    )
                    if (p != null && p.bytesTotal > 0L) {
                        Text(
                            "${formatBytes(p.bytesDone)} / ${formatBytes(p.bytesTotal)}",
                            style = OneUiText.Caption,
                            color = colors.secondary,
                            modifier = Modifier.padding(top = 2.dp),
                        )
                    }
                }
            },
        )
    }
}

/** Einstellung „Lokale Kopien beim Löschen endgültig entfernen“ für den Text von [ConfirmTrashDialog]. */
@HiltViewModel
class DeleteSettingsViewModel @Inject constructor(settings: SettingsRepository) : ViewModel() {
    val deleteLocalPermanent: StateFlow<Boolean> = settings.settings.map { it.deleteLocalPermanent }
        .stateIn(viewModelScope, SharingStarted.Eagerly, false)
}

/**
 * Unterer Bestätigungsdialog „n Elemente in den Papierkorb verschieben?“ (Raster, Alben und Einzelansicht). Mit der
 * Einstellung „Lokale Kopien beim Löschen endgültig entfernen“ sagt der Text, dass geprüft gesicherte lokale Kopien
 * endgültig vom Gerät verschwinden und nur in der Cloud bleiben.
 */
@Composable
fun ConfirmTrashDialog(
    count: Int,
    onConfirm: () -> Unit,
    onDismiss: () -> Unit,
    settingsViewModel: DeleteSettingsViewModel = hiltViewModel(),
) {
    val permanentLocal by settingsViewModel.deleteLocalPermanent.collectAsStateWithLifecycle()
    OneUiDialog(
        title = pluralString(R.plurals.confirm_trash_title, count, count),
        message = stringResource(if (permanentLocal) R.string.confirm_trash_text_permanent_local else R.string.confirm_trash_text),
        onDismissRequest = onDismiss,
        actions = listOf(
            DialogAction(stringResource(R.string.cancel), onDismiss),
            DialogAction(stringResource(R.string.confirm_trash_action), onConfirm, destructive = true),
        ),
    )
}
