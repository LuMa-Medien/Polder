package com.lumamedien.polder.ui.folders

import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.animation.core.animateFloatAsState
import androidx.compose.animation.core.tween
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.outlined.CreateNewFolder
import androidx.compose.material.icons.outlined.Folder
import androidx.compose.material.icons.outlined.FolderOpen
import androidx.compose.material.icons.outlined.Info
import androidx.compose.material.icons.outlined.Lock
import androidx.compose.material.icons.outlined.PhoneAndroid
import androidx.compose.material.icons.outlined.SdCard
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.hilt.navigation.compose.hiltViewModel
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LifecycleEventEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.lumamedien.polder.R
import com.lumamedien.polder.data.files.FolderBackupRules
import com.lumamedien.polder.data.folders.FolderBackupPhase
import com.lumamedien.polder.data.folders.FolderOverview
import com.lumamedien.polder.data.folders.LocalStorage
import com.lumamedien.polder.data.folders.StorageRoot
import com.lumamedien.polder.ui.common.UiEventHandler
import com.lumamedien.polder.ui.common.formatBytes
import com.lumamedien.polder.ui.oneui.DialogAction
import com.lumamedien.polder.ui.oneui.OneUi
import com.lumamedien.polder.ui.oneui.OneUiChoiceRow
import com.lumamedien.polder.ui.oneui.OneUiDialog
import com.lumamedien.polder.ui.oneui.OneUiDivider
import com.lumamedien.polder.ui.oneui.OneUiListRow
import com.lumamedien.polder.ui.oneui.OneUiPrimaryButton
import com.lumamedien.polder.ui.oneui.OneUiRowIcon
import com.lumamedien.polder.ui.oneui.OneUiSectionTitle
import com.lumamedien.polder.ui.oneui.OneUiText
import com.lumamedien.polder.ui.oneui.OneUiTextButton
import com.lumamedien.polder.ui.oneui.RoundedListGroup
import com.lumamedien.polder.ui.oneui.formatCount
import com.lumamedien.polder.util.middleEllipsis
import java.text.DateFormat
import java.util.Date

@Composable
private fun ageLabel(days: Int): String =
    if (days <= 0) stringResource(R.string.folders_age_immediately) else stringResource(R.string.folders_age_days, days)

@Composable
private fun folderSummary(folder: FolderOverview): String {
    val parts = ArrayList<String>()
    parts.add(
        stringResource(
            R.string.folders_summary,
            formatCount(folder.fileCount),
            formatCount(folder.uploaded),
            formatCount(folder.pending),
        ),
    )
    folder.lastRunAt?.let {
        parts.add(stringResource(R.string.folders_last_run, DateFormat.getDateTimeInstance(DateFormat.MEDIUM, DateFormat.SHORT).format(Date(it))))
    }
    if (folder.failed > 0) parts.add(stringResource(R.string.folders_failed, formatCount(folder.failed)))
    return parts.joinToString("\n")
}

/**
 * Abschnitt „Ordner sichern“ der Einstellungen: Ordner hinzufügen – mit „Zugriff auf alle Dateien“ über den eigenen
 * Ordner-Wähler ([LocalFolderPickerDialog], auch `Download`, das Android über SAF sperrt), sonst per
 * `ACTION_OPEN_DOCUMENT_TREE` (dauerhafte Leseberechtigung) samt Hinweis zum Erlauben –, Liste mit Stand (Dateien,
 * gesichert, ausstehend, letzter Lauf, „Zugriff fehlt“), entfernen und die Einstellung „Archive und Programme erst
 * sichern ab … Tagen“.
 */
@Composable
fun FolderBackupSection(snackbar: SnackbarHostState, viewModel: FolderBackupViewModel = hiltViewModel()) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val localPicker by viewModel.picker.collectAsStateWithLifecycle()
    val colors = OneUi.colors
    val context = LocalContext.current
    UiEventHandler(viewModel.events, snackbar, onSystemRequestResult = {})
    LifecycleEventEffect(Lifecycle.Event.ON_RESUME) { viewModel.refreshAccess() }
    val picker = rememberLauncherForActivityResult(ActivityResultContracts.OpenDocumentTree()) { uri -> viewModel.addFolder(uri) }
    val openAllFilesSettings: () -> Unit = { LocalStorage.openAllFilesAccessSettings(context) }
    var removeFolder by remember { mutableStateOf<FolderOverview?>(null) }
    var showAge by remember { mutableStateOf(false) }

    OneUiSectionTitle(stringResource(R.string.folders_section))
    RoundedListGroup {
        state.folders.forEach { folder ->
            OneUiListRow(
                title = folder.name,
                subtitle = folderSummary(folder),
                leading = { OneUiRowIcon(Icons.Outlined.Folder, tint = colors.control) },
                trailing = { OneUiTextButton(stringResource(R.string.folders_remove), onClick = { removeFolder = folder }) },
            )
            if (state.accessMissing(folder)) {
                // „Zugriff auf alle Dateien“ entzogen: Ordner und Stand bleiben, die Sicherung pausiert bis zum Erteilen
                Row(
                    Modifier.fillMaxWidth().padding(start = 60.dp, end = 8.dp, bottom = 6.dp),
                    verticalAlignment = Alignment.CenterVertically,
                ) {
                    Text(
                        stringResource(R.string.folders_access_missing),
                        style = OneUiText.Caption,
                        color = colors.danger,
                        modifier = Modifier.weight(1f),
                    )
                    OneUiTextButton(stringResource(R.string.folders_access_grant), onClick = openAllFilesSettings)
                }
            } else {
                folder.lastError?.let {
                    Text(
                        it,
                        style = OneUiText.Caption,
                        color = colors.danger,
                        modifier = Modifier.padding(start = 60.dp, end = 20.dp, bottom = 10.dp),
                    )
                }
            }
            OneUiDivider()
        }
        OneUiListRow(
            title = stringResource(R.string.folders_add),
            titleColor = colors.accent,
            leading = { OneUiRowIcon(Icons.Outlined.CreateNewFolder, tint = colors.accent) },
            // Mit „Zugriff auf alle Dateien“ der eigene Wähler, sonst wie bisher die Systemauswahl (SAF)
            onClick = { if (!viewModel.openLocalPicker()) picker.launch(null) },
        )
        OneUiDivider()
        if (!state.allFilesAccess) {
            OneUiListRow(
                title = stringResource(R.string.folders_all_files_hint),
                leading = { OneUiRowIcon(Icons.Outlined.Info, tint = colors.secondary) },
                trailing = { OneUiTextButton(stringResource(R.string.folders_all_files_allow), onClick = openAllFilesSettings) },
            )
            OneUiDivider()
        }
        OneUiListRow(
            title = stringResource(R.string.folders_age_title),
            subtitle = ageLabel(state.minAgeDays),
            subtitleColor = colors.accent,
            onClick = { showAge = true },
        )
    }
    Text(
        stringResource(R.string.folders_hint),
        style = OneUiText.ListSecondary,
        color = colors.secondary,
        modifier = Modifier.padding(start = 20.dp, end = 20.dp, top = 8.dp),
    )

    localPicker?.let { p ->
        LocalFolderPickerDialog(
            picker = p,
            onOpenRoot = viewModel::pickerOpenRoot,
            onOpen = viewModel::pickerOpen,
            onUp = viewModel::pickerUp,
            onChoose = viewModel::pickerChoose,
            onSystemPicker = {
                viewModel.closePicker()
                picker.launch(null)
            },
            onCancel = viewModel::closePicker,
        )
    }
    removeFolder?.let { folder ->
        OneUiDialog(
            title = stringResource(R.string.folders_remove_title, folder.name),
            message = stringResource(R.string.folders_remove_text),
            onDismissRequest = { removeFolder = null },
            actions = listOf(
                DialogAction(stringResource(R.string.cancel), { removeFolder = null }),
                DialogAction(stringResource(R.string.folders_remove), { removeFolder = null; viewModel.removeFolder(folder.id) }, destructive = true),
            ),
        )
    }
    if (showAge) {
        OneUiDialog(
            title = stringResource(R.string.folders_age_title),
            message = stringResource(R.string.folders_age_text),
            onDismissRequest = { showAge = false },
            actions = listOf(DialogAction(stringResource(R.string.cancel), { showAge = false })),
            content = {
                FolderBackupRules.AGE_LEVELS.forEach { days ->
                    OneUiChoiceRow(
                        label = ageLabel(days),
                        selected = days == state.minAgeDays,
                        onClick = {
                            showAge = false
                            viewModel.setMinAgeDays(days)
                        },
                    )
                }
            },
        )
    }
}

/**
 * Karte „Ordner“ auf der Sicherungsstatus-Seite: Zähler über alle gesicherten Ordner, Fortschritt des laufenden
 * Durchlaufs und „Jetzt sichern“. Ohne gewählte Ordner erscheint nichts.
 */
@Composable
fun FolderBackupCard(viewModel: FolderBackupViewModel = hiltViewModel()) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    if (state.folders.isEmpty()) return
    val colors = OneUi.colors
    val progress = state.progress
    val total = state.totalFiles
    val fraction = if (total > 0) state.uploaded.toFloat() / total else 1f
    val animated by animateFloatAsState(fraction.coerceIn(0f, 1f), animationSpec = tween(400), label = "folderRing")
    Column(
        Modifier
            .fillMaxWidth()
            .clip(RoundedCornerShape(26.dp))
            .background(colors.card)
            .padding(horizontal = 20.dp, vertical = 18.dp),
    ) {
        Text(stringResource(R.string.folders_card_title), style = OneUiText.Section, color = colors.secondary)
        Text(
            if (total == 0) {
                stringResource(R.string.folders_card_empty)
            } else {
                stringResource(R.string.folders_card_uploaded, formatCount(state.uploaded), formatCount(total))
            },
            style = OneUiText.ListTitle,
            fontWeight = FontWeight.Medium,
            modifier = Modifier.padding(top = 6.dp),
        )
        LinearProgressIndicator(
            progress = { animated },
            modifier = Modifier.fillMaxWidth().padding(top = 12.dp).height(4.dp).clip(RoundedCornerShape(2.dp)),
            color = colors.control,
            trackColor = colors.divider,
            drawStopIndicator = {},
            gapSize = 0.dp,
        )
        val detail = when {
            progress.running && progress.phase == FolderBackupPhase.SCANNING -> stringResource(R.string.folders_card_scanning)
            progress.running -> stringResource(R.string.folders_card_remaining, progress.remaining)
            state.pending > 0 -> stringResource(R.string.folders_card_waiting, formatCount(state.pending))
            else -> null
        }
        if (detail != null) {
            Text(detail, style = OneUiText.ListSecondary, color = colors.secondary, modifier = Modifier.padding(top = 8.dp))
        }
        val name = progress.currentName
        if (progress.running && name != null) {
            Text(
                middleEllipsis(name, 40),
                style = OneUiText.Caption,
                color = colors.secondary,
                maxLines = 1,
                overflow = TextOverflow.Ellipsis,
                modifier = Modifier.padding(top = 4.dp),
            )
            if (progress.currentSize > 0) {
                Text(
                    stringResource(R.string.backup_file_progress, formatBytes(progress.currentBytes.coerceIn(0L, progress.currentSize)), formatBytes(progress.currentSize)) +
                        if (progress.bytesPerSecond > 0) " · " + stringResource(R.string.backup_speed, formatBytes(progress.bytesPerSecond)) else "",
                    style = OneUiText.Caption,
                    color = colors.secondary,
                )
            }
        }
        if (state.failed > 0 && !progress.running) {
            Text(
                stringResource(R.string.folders_failed, formatCount(state.failed)),
                style = OneUiText.Caption,
                color = colors.danger,
                modifier = Modifier.padding(top = 6.dp),
            )
        }
        val error = progress.lastError
        if (!error.isNullOrBlank() && !progress.running) {
            Text(error, style = OneUiText.Caption, color = colors.danger, modifier = Modifier.padding(top = 4.dp))
        }
        if (!progress.running) {
            Row(Modifier.fillMaxWidth().padding(top = 10.dp), horizontalArrangement = Arrangement.End, verticalAlignment = Alignment.CenterVertically) {
                OneUiPrimaryButton(text = stringResource(R.string.backup_now), onClick = viewModel::backupNow)
            }
        }
    }
}

/**
 * Eigener Ordner-Wähler (nur mit „Zugriff auf alle Dateien“): Speicher → Unterordner durchblättern, „Hier sichern“.
 * Die Speicherwurzel selbst und `Android/data`/`Android/obb` sind nicht wählbar; symbolische Links und versteckte
 * Ordner erscheinen nicht. Für andere Speicherorte (z. B. Cloud-Anbieter) bleibt die Systemauswahl erreichbar.
 */
@Composable
private fun LocalFolderPickerDialog(
    picker: LocalPickerUi,
    onOpenRoot: (StorageRoot) -> Unit,
    onOpen: (LocalPickerEntry) -> Unit,
    onUp: () -> Unit,
    onChoose: () -> Unit,
    onSystemPicker: () -> Unit,
    onCancel: () -> Unit,
) {
    val colors = OneUi.colors
    val atRoots = picker.path == null
    OneUiDialog(
        title = stringResource(R.string.folders_picker_title),
        message = if (atRoots) stringResource(R.string.folders_picker_storages) else picker.crumbs.joinToString(" › "),
        onDismissRequest = onCancel,
        actions = listOf(
            DialogAction(stringResource(R.string.cancel), onCancel),
            DialogAction(
                stringResource(R.string.folders_picker_here),
                { if (picker.canChoose) onChoose() },
                emphasized = picker.canChoose,
            ),
        ),
        content = {
            if (picker.atStorageRoot) {
                Text(
                    stringResource(R.string.folders_picker_root_hint),
                    style = OneUiText.ListSecondary,
                    color = colors.secondary,
                    modifier = Modifier.padding(vertical = 6.dp),
                )
            }
            if (picker.loading) {
                LinearProgressIndicator(Modifier.fillMaxWidth().padding(vertical = 12.dp), color = colors.control, trackColor = colors.divider)
            }
            if (picker.unreadable) {
                Text(
                    stringResource(R.string.folders_picker_unreadable),
                    style = OneUiText.ListSecondary,
                    color = colors.danger,
                    modifier = Modifier.padding(vertical = 8.dp),
                )
            }
            if (atRoots) {
                picker.roots.forEach { root ->
                    OneUiListRow(
                        title = root.label,
                        leading = { OneUiRowIcon(if (root.primary) Icons.Outlined.PhoneAndroid else Icons.Outlined.SdCard, tint = colors.control) },
                        onClick = { onOpenRoot(root) },
                    )
                }
            } else {
                if (picker.canGoUp) {
                    OneUiListRow(
                        title = stringResource(R.string.files_level_up),
                        leading = { OneUiRowIcon(Icons.AutoMirrored.Filled.ArrowBack) },
                        onClick = onUp,
                    )
                }
                picker.entries.take(MAX_PICKER_FOLDERS).forEach { entry ->
                    if (entry.blocked) {
                        OneUiListRow(
                            title = entry.name,
                            subtitle = stringResource(R.string.folders_picker_blocked),
                            leading = { OneUiRowIcon(Icons.Outlined.Lock, tint = colors.secondary) },
                            enabled = false,
                        )
                    } else {
                        OneUiListRow(
                            title = entry.name,
                            leading = { OneUiRowIcon(Icons.Outlined.Folder, tint = colors.control) },
                            onClick = { onOpen(entry) },
                        )
                    }
                }
                if (picker.entries.size > MAX_PICKER_FOLDERS) {
                    Text(
                        stringResource(R.string.folders_picker_more, picker.entries.size - MAX_PICKER_FOLDERS),
                        style = OneUiText.Caption,
                        color = colors.secondary,
                        modifier = Modifier.padding(horizontal = 20.dp, vertical = 8.dp),
                    )
                }
                if (!picker.loading && !picker.unreadable && picker.entries.isEmpty()) {
                    Text(
                        stringResource(R.string.folders_picker_empty),
                        style = OneUiText.ListSecondary,
                        color = colors.secondary,
                        modifier = Modifier.padding(vertical = 8.dp),
                    )
                }
            }
            if (atRoots || picker.atStorageRoot) {
                OneUiListRow(
                    title = stringResource(R.string.folders_picker_system),
                    titleColor = colors.accent,
                    leading = { OneUiRowIcon(Icons.Outlined.FolderOpen, tint = colors.accent) },
                    onClick = onSystemPicker,
                )
            }
        },
    )
}

private const val MAX_PICKER_FOLDERS = 300
