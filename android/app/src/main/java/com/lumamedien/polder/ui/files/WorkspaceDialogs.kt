package com.lumamedien.polder.ui.files

import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material3.DatePicker
import androidx.compose.material3.DatePickerDialog
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.SelectableDates
import androidx.compose.material3.Text
import androidx.compose.material3.rememberDatePickerState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.input.PasswordVisualTransformation
import androidx.compose.ui.unit.dp
import com.lumamedien.polder.R
import com.lumamedien.polder.data.workspaces.NewLink
import com.lumamedien.polder.data.workspaces.WorkspaceRules
import com.lumamedien.polder.ui.common.asString
import com.lumamedien.polder.ui.oneui.DialogAction
import com.lumamedien.polder.ui.oneui.OneUi
import com.lumamedien.polder.ui.oneui.OneUiChoiceRow
import com.lumamedien.polder.ui.oneui.OneUiDialog
import com.lumamedien.polder.ui.oneui.OneUiListRow
import com.lumamedien.polder.ui.oneui.OneUiSwitchRow
import com.lumamedien.polder.ui.oneui.OneUiText
import com.lumamedien.polder.ui.oneui.OneUiTextButton
import java.time.LocalDate

/**
 * „Neuer Link“: Bezeichnung, Hochladen/Ansehen (mit Hinweis, was Gäste damit können), optional Passwort,
 * Ablaufdatum und max. Dateigröße; bei „Hochladen“ zusätzlich Urhebernennung und Nutzungsrecht (Text mit
 * [defaultUsageText] vorausgefüllt). Prüft die Eingaben im ViewModel; Fehler erscheinen unten im Dialog.
 */
@Composable
internal fun NewLinkDialog(
    saving: Boolean,
    error: String?,
    defaultUsageText: String,
    onCreate: (NewLink) -> Unit,
    onDismiss: () -> Unit,
) {
    val colors = OneUi.colors
    var label by remember { mutableStateOf("") }
    var canUpload by remember { mutableStateOf(true) }
    var canView by remember { mutableStateOf(false) }
    var password by remember { mutableStateOf("") }
    var expiresAt by remember { mutableStateOf<Long?>(null) }
    var maxFileBytes by remember { mutableStateOf(WorkspaceRules.DEFAULT_MAX_FILE_BYTES) }
    var pickExpiry by remember { mutableStateOf(false) }
    var pickSize by remember { mutableStateOf(false) }
    var attribution by remember { mutableStateOf(false) }
    var usageRights by remember { mutableStateOf(false) }
    var usageText by remember { mutableStateOf(defaultUsageText) }
    val defaultLabel = stringResource(R.string.workspaces_link_label_default)

    val submit = {
        onCreate(
            NewLink(
                label = label.ifBlank { defaultLabel },
                canUpload = canUpload,
                canView = canView,
                password = password.takeIf { it.isNotEmpty() },
                expiresAt = expiresAt,
                maxFileBytes = maxFileBytes,
                // Beides wirkt nur auf der Upload-Seite
                attributionEnabled = canUpload && attribution,
                usageRightsText = usageText.takeIf { canUpload && usageRights },
            ),
        )
    }
    OneUiDialog(
        title = stringResource(R.string.workspaces_link_new),
        onDismissRequest = onDismiss,
        dismissOnOutside = !saving,
        actions = listOf(
            DialogAction(stringResource(R.string.cancel), onDismiss),
            DialogAction(stringResource(R.string.files_create), { if (!saving) submit() }, emphasized = true),
        ),
        content = {
            OneUiTextField(
                value = label,
                onValueChange = { label = it },
                placeholder = stringResource(R.string.workspaces_link_label_placeholder, defaultLabel),
            )
            OneUiSwitchRow(
                title = stringResource(R.string.workspaces_can_upload),
                subtitle = stringResource(R.string.workspaces_can_upload_hint),
                checked = canUpload,
                onCheckedChange = { canUpload = it },
                modifier = Modifier.padding(top = 8.dp),
            )
            OneUiSwitchRow(
                title = stringResource(R.string.workspaces_can_view),
                subtitle = stringResource(R.string.workspaces_can_view_hint),
                checked = canView,
                onCheckedChange = { canView = it },
            )
            AccessHint(canUpload, canView, Modifier.padding(vertical = 4.dp))
            Text(
                stringResource(R.string.workspaces_password),
                style = OneUiText.Section,
                color = colors.secondary,
                modifier = Modifier.padding(top = 12.dp, bottom = 6.dp),
            )
            OneUiTextField(
                value = password,
                onValueChange = { password = it },
                placeholder = stringResource(R.string.workspaces_password_optional, WorkspaceRules.MIN_PASSWORD_LENGTH),
                keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Password, imeAction = ImeAction.Done),
                visualTransformation = PasswordVisualTransformation(),
            )
            OneUiListRow(
                title = stringResource(R.string.workspaces_expiry),
                subtitle = expiresAt?.let { stringResource(R.string.workspaces_expires_at, formatDate(it)) }
                    ?: stringResource(R.string.workspaces_expiry_never),
                subtitleColor = colors.accent,
                onClick = { pickExpiry = true },
                modifier = Modifier.padding(top = 4.dp),
            )
            OneUiListRow(
                title = stringResource(R.string.workspaces_max_size),
                subtitle = WorkspaceRules.sizeLabel(maxFileBytes),
                subtitleColor = colors.accent,
                enabled = canUpload,
                onClick = { pickSize = true },
            )
            if (canUpload) {
                AttributionSwitch(attribution, onCheckedChange = { attribution = it })
                UsageRightsEditor(
                    enabled = usageRights,
                    onEnabledChange = { usageRights = it },
                    text = usageText,
                    onTextChange = { usageText = it },
                    defaultText = defaultUsageText,
                )
            }
            if (saving) {
                LinearProgressIndicator(Modifier.fillMaxWidth().padding(top = 8.dp), color = colors.control, trackColor = colors.divider)
            }
            error?.let { Text(it, style = OneUiText.ListSecondary, color = colors.danger, modifier = Modifier.padding(top = 8.dp)) }
        },
    )
    if (pickExpiry) {
        ExpiryPickerDialog(
            initial = expiresAt,
            onPick = { expiresAt = it; pickExpiry = false },
            onDismiss = { pickExpiry = false },
        )
    }
    if (pickSize) {
        MaxSizeDialog(
            current = maxFileBytes,
            onPick = { maxFileBytes = it; pickSize = false },
            onDismiss = { pickSize = false },
        )
    }
}

/** Passwort eines Links setzen oder (falls geschützt) entfernen. Ein neues Passwort meldet angemeldete Gäste ab. */
@Composable
internal fun PasswordDialog(
    protected: Boolean,
    onSet: (String) -> Unit,
    onRemove: () -> Unit,
    onDismiss: () -> Unit,
) {
    val colors = OneUi.colors
    var password by remember { mutableStateOf("") }
    var problem by remember { mutableStateOf<String?>(null) }
    val problemText = WorkspaceRules.checkPassword(password)?.let { passwordProblemText(it) }?.asString()
    val confirm = {
        if (problemText == null) onSet(password) else problem = problemText
    }
    OneUiDialog(
        title = stringResource(if (protected) R.string.workspaces_password_change else R.string.workspaces_password_set_title),
        message = stringResource(if (protected) R.string.workspaces_password_change_hint else R.string.workspaces_password_set_hint),
        onDismissRequest = onDismiss,
        actions = buildList {
            add(DialogAction(stringResource(R.string.cancel), onDismiss))
            if (protected) add(DialogAction(stringResource(R.string.workspaces_password_remove), onRemove, destructive = true))
            add(DialogAction(stringResource(R.string.save), { confirm() }, emphasized = true))
        },
        content = {
            OneUiTextField(
                value = password,
                onValueChange = { password = it; problem = null },
                placeholder = stringResource(R.string.workspaces_password_placeholder, WorkspaceRules.MIN_PASSWORD_LENGTH),
                keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Password, imeAction = ImeAction.Done),
                visualTransformation = PasswordVisualTransformation(),
                requestFocus = true,
            )
            problem?.let { Text(it, style = OneUiText.ListSecondary, color = colors.danger, modifier = Modifier.padding(top = 8.dp)) }
        },
    )
}

/**
 * Datumsauswahl für das Ablaufdatum: heute oder später; der Link gilt bis zum Ende des gewählten Tages.
 * „Kein Ablauf“ liefert `null`.
 */
@Composable
internal fun ExpiryPickerDialog(initial: Long?, onPick: (Long?) -> Unit, onDismiss: () -> Unit) {
    val today = remember { LocalDate.now() }
    val selectable = remember(today) {
        object : SelectableDates {
            override fun isSelectableDate(utcTimeMillis: Long): Boolean = WorkspaceRules.isSelectableDay(utcTimeMillis, today)
            override fun isSelectableYear(year: Int): Boolean = year >= today.year
        }
    }
    val pickerState = rememberDatePickerState(
        initialSelectedDateMillis = initial?.let { WorkspaceRules.pickerMillisFor(it) }?.takeIf { WorkspaceRules.isSelectableDay(it, today) },
        selectableDates = selectable,
    )
    DatePickerDialog(
        onDismissRequest = onDismiss,
        confirmButton = {
            OneUiTextButton(
                stringResource(R.string.ok),
                onClick = { pickerState.selectedDateMillis?.let { onPick(WorkspaceRules.expiryFromPicker(it)) } ?: onDismiss() },
            )
        },
        dismissButton = {
            Row {
                OneUiTextButton(stringResource(R.string.workspaces_expiry_never), onClick = { onPick(null) })
                OneUiTextButton(stringResource(R.string.cancel), onClick = onDismiss)
            }
        },
    ) {
        DatePicker(state = pickerState, showModeToggle = false)
    }
}

/** Auswahl der max. Dateigröße je hochgeladener Datei (100 MB … 50 GB). */
@Composable
internal fun MaxSizeDialog(current: Long, onPick: (Long) -> Unit, onDismiss: () -> Unit) {
    val colors = OneUi.colors
    OneUiDialog(
        title = stringResource(R.string.workspaces_max_size),
        message = stringResource(R.string.workspaces_max_size_hint),
        onDismissRequest = onDismiss,
        actions = listOf(DialogAction(stringResource(R.string.cancel), onDismiss)),
        content = {
            // Ein im Web gesetzter Zwischenwert bleibt sichtbar
            if (current !in WorkspaceRules.MAX_FILE_SIZE_OPTIONS) {
                OneUiChoiceRow(label = WorkspaceRules.sizeLabel(current), selected = true, onClick = onDismiss)
            }
            WorkspaceRules.MAX_FILE_SIZE_OPTIONS.forEach { bytes ->
                OneUiChoiceRow(
                    label = WorkspaceRules.sizeLabel(bytes),
                    selected = bytes == current,
                    onClick = { onPick(bytes) },
                    trailing = if (bytes == WorkspaceRules.DEFAULT_MAX_FILE_BYTES) stringResource(R.string.workspaces_default) else null,
                )
            }
            Text(
                stringResource(R.string.workspaces_max_size_server_hint),
                style = OneUiText.Caption,
                color = colors.secondary,
                modifier = Modifier.padding(top = 8.dp),
            )
        },
    )
}
