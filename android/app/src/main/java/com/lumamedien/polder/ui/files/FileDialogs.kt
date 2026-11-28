package com.lumamedien.polder.ui.files

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.BasicTextField
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.graphics.SolidColor
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.VisualTransformation
import androidx.compose.ui.unit.dp
import com.lumamedien.polder.R
import com.lumamedien.polder.ui.common.TransferIndicator
import com.lumamedien.polder.ui.common.rememberSpeed
import com.lumamedien.polder.ui.oneui.DialogAction
import com.lumamedien.polder.ui.oneui.OneUi
import com.lumamedien.polder.ui.oneui.OneUiDialog
import com.lumamedien.polder.ui.oneui.OneUiText

/**
 * Einzeiliges Textfeld im One-UI-Stil (abgerundete Fläche, kein Material-Rahmen). Mit [visualTransformation] auch
 * für Passwörter.
 */
@Composable
fun OneUiTextField(
    value: String,
    onValueChange: (String) -> Unit,
    placeholder: String,
    modifier: Modifier = Modifier,
    keyboardOptions: KeyboardOptions = KeyboardOptions(imeAction = ImeAction.Done),
    keyboardActions: KeyboardActions = KeyboardActions.Default,
    visualTransformation: VisualTransformation = VisualTransformation.None,
    requestFocus: Boolean = false,
) {
    val colors = OneUi.colors
    val focus = remember { FocusRequester() }
    if (requestFocus) {
        LaunchedEffect(Unit) {
            // Beim ersten Aufbau kann der Fokus-Anker noch fehlen – dann eben ohne automatische Tastatur
            runCatching { focus.requestFocus() }
        }
    }
    BasicTextField(
        value = value,
        onValueChange = onValueChange,
        modifier = modifier.fillMaxWidth().focusRequester(focus),
        singleLine = true,
        textStyle = OneUiText.ListTitle.copy(color = colors.onBackground),
        cursorBrush = SolidColor(colors.control),
        keyboardOptions = keyboardOptions,
        keyboardActions = keyboardActions,
        visualTransformation = visualTransformation,
        decorationBox = { inner ->
            Box(
                Modifier
                    .fillMaxWidth()
                    .clip(RoundedCornerShape(16.dp))
                    .background(colors.background)
                    .padding(horizontal = 16.dp, vertical = 14.dp),
            ) {
                if (value.isEmpty()) {
                    Text(placeholder, style = OneUiText.ListTitle, color = colors.secondary)
                }
                inner()
            }
        },
    )
}

/** Dialog mit einer Texteingabe (Neuer Ordner, Umbenennen, Link einfügen …). */
@Composable
fun OneUiTextInputDialog(
    title: String,
    initial: String,
    placeholder: String,
    confirmLabel: String,
    onDismiss: () -> Unit,
    onConfirm: (String) -> Unit,
    message: String? = null,
) {
    var text by remember { mutableStateOf(initial) }
    val canConfirm = text.isNotBlank()
    OneUiDialog(
        title = title,
        message = message,
        onDismissRequest = onDismiss,
        actions = listOf(
            DialogAction(stringResource(R.string.cancel), onDismiss),
            DialogAction(confirmLabel, { if (canConfirm) onConfirm(text) }, emphasized = true),
        ),
        content = {
            OneUiTextField(
                value = text,
                onValueChange = { text = it },
                placeholder = placeholder,
                requestFocus = true,
                keyboardActions = KeyboardActions(onDone = { if (canConfirm) onConfirm(text) }),
            )
        },
    )
}

/** Fortschritt eines Downloads mit „Abbrechen“. */
@Composable
fun DownloadProgressDialog(download: DownloadUi, onCancel: () -> Unit) {
    val colors = OneUi.colors
    val fraction = if (download.total > 0) (download.done.toFloat() / download.total).coerceIn(0f, 1f) else null
    // Neue Datei (Name/Position) → Geschwindigkeit neu messen
    val speed = rememberSpeed(download.done, resetKey = download.name to download.index)
    OneUiDialog(
        title = stringResource(R.string.files_downloading),
        onDismissRequest = {},
        dismissOnOutside = false,
        actions = listOf(DialogAction(stringResource(R.string.cancel), onCancel)),
        content = {
            Column(Modifier.fillMaxWidth()) {
                Text(download.name, style = OneUiText.ListTitle, maxLines = 2)
                if (download.count > 1) {
                    Text(
                        stringResource(R.string.share_progress_file, download.index, download.count),
                        style = OneUiText.ListSecondary,
                        color = colors.secondary,
                        modifier = Modifier.padding(top = 2.dp),
                    )
                }
                // Ring mit Prozent (unbekannte Größe: kreisender Bogen), darunter „4,1 von 12,4 MB“ und die Geschwindigkeit
                TransferIndicator(
                    fraction = fraction,
                    done = download.done,
                    total = download.total,
                    bytesPerSecond = speed,
                    modifier = Modifier.fillMaxWidth().padding(top = 16.dp),
                )
            }
        },
    )
}
