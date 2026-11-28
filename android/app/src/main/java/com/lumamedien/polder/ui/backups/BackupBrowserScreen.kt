package com.lumamedien.polder.ui.backups

import androidx.activity.compose.BackHandler
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.asPaddingValues
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.navigationBars
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.itemsIndexed
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.outlined.InsertDriveFile
import androidx.compose.material.icons.outlined.Cloud
import androidx.compose.material.icons.outlined.Description
import androidx.compose.material.icons.outlined.Folder
import androidx.compose.material.icons.outlined.History
import androidx.compose.material.icons.outlined.Smartphone
import androidx.compose.material.icons.outlined.Schedule
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.SnackbarHost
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
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.input.PasswordVisualTransformation
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.hilt.navigation.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.lumamedien.polder.R
import com.lumamedien.polder.data.backups.BackupDevice
import com.lumamedien.polder.data.backups.BackupEntry
import com.lumamedien.polder.data.backups.BackupFileVersion
import com.lumamedien.polder.data.backups.BackupSnapshot
import com.lumamedien.polder.data.files.SnapshotPaths
import com.lumamedien.polder.ui.common.UiEventHandler
import com.lumamedien.polder.ui.common.UiText
import com.lumamedien.polder.ui.common.asString
import com.lumamedien.polder.ui.common.formatBytes
import com.lumamedien.polder.ui.files.Breadcrumbs
import com.lumamedien.polder.ui.files.DownloadProgressDialog
import com.lumamedien.polder.ui.files.OneUiTextField
import com.lumamedien.polder.ui.oneui.BarMenuItem
import com.lumamedien.polder.ui.oneui.DialogAction
import com.lumamedien.polder.ui.oneui.LocalBottomBarPadding
import com.lumamedien.polder.ui.oneui.OneUi
import com.lumamedien.polder.ui.oneui.OneUiDialog
import com.lumamedien.polder.ui.oneui.OneUiDivider
import com.lumamedien.polder.ui.oneui.OneUiEmptyState
import com.lumamedien.polder.ui.oneui.OneUiOverflowMenu
import com.lumamedien.polder.ui.oneui.OneUiPage
import com.lumamedien.polder.ui.oneui.OneUiRowIcon
import com.lumamedien.polder.ui.oneui.OneUiSecondaryButton
import com.lumamedien.polder.ui.oneui.OneUiText
import com.lumamedien.polder.ui.oneui.pluralString
import java.text.DateFormat
import java.util.Date

/**
 * Backups der Geräte durchsuchen (PCs, Server): erst nach Eingabe des Backup-Passworts. Geräte → Snapshots
 * (Datum/Uhrzeit) → Ordner durchblättern → Datei laden und öffnen/teilen/speichern; Ordner lassen sich als ZIP laden.
 * Je Datei „Versionen“: alle Stände über die Sicherungen des Geräts (von … bis …), jeder lässt sich laden.
 */
@Composable
fun BackupBrowserScreen(onBack: () -> Unit, viewModel: BackupBrowserViewModel = hiltViewModel()) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val colors = OneUi.colors
    val snackbar = remember { SnackbarHostState() }
    UiEventHandler(viewModel.events, snackbar, onSystemRequestResult = {})
    val bottomInset = maxOf(LocalBottomBarPadding.current, WindowInsets.navigationBars.asPaddingValues().calculateBottomPadding())
    BackHandler(enabled = true) { if (!viewModel.goBack()) onBack() }

    val device = state.device
    val snapshot = state.snapshot
    val versionsOf = state.versionsOf
    val title = when {
        versionsOf != null -> versionsOf.name
        snapshot != null -> if (state.path == SnapshotPaths.ROOT) formatTime(snapshot.time) else SnapshotPaths.name(state.path)
        device != null -> device.name
        else -> stringResource(R.string.backups_title)
    }
    val labelRefresh = stringResource(R.string.refresh)
    val labelLock = stringResource(R.string.backups_lock)

    OneUiPage(
        title = title,
        compactTitle = title,
        subtitle = when {
            versionsOf != null -> stringResource(R.string.backups_versions)
            snapshot != null -> device?.name
            else -> null
        },
        onBack = { if (!viewModel.goBack()) onBack() },
        background = colors.background,
        actions = {
            OneUiOverflowMenu(
                items = listOf(
                    BarMenuItem(labelRefresh) { viewModel.reload() },
                    BarMenuItem(labelLock) {
                        viewModel.lock()
                    },
                ),
                contentDescription = stringResource(R.string.cd_more_options),
            )
        },
    ) {
        Column(Modifier.fillMaxSize()) {
            if (snapshot != null && versionsOf == null) {
                Breadcrumbs(
                    rootLabel = formatTime(snapshot.time),
                    crumbs = SnapshotPaths.segments(state.path),
                    onOpen = viewModel::openCrumb,
                )
            }
            Box(Modifier.weight(1f).fillMaxWidth()) {
                val error = state.error
                val versions = state.versions
                val empty = when {
                    versionsOf != null -> versions?.versions.isNullOrEmpty()
                    snapshot != null -> state.entries.isEmpty()
                    device != null -> state.snapshots.isEmpty()
                    else -> state.devices.isEmpty()
                }
                when {
                    state.locked -> Unit
                    error != null && empty -> OneUiEmptyState(
                        icon = Icons.Outlined.Cloud,
                        title = error.asString(),
                        modifier = Modifier.align(Alignment.Center),
                        action = { OneUiSecondaryButton(stringResource(R.string.retry), onClick = viewModel::reload) },
                    )
                    versionsOf != null && empty -> if (!state.loading) {
                        OneUiEmptyState(
                            icon = Icons.Outlined.History,
                            title = stringResource(R.string.backups_versions_none),
                            modifier = Modifier.align(Alignment.Center),
                        )
                    }
                    versionsOf != null && versions != null -> Column(Modifier.fillMaxSize()) {
                        if (versions.deletedInLatest) {
                            val since = versions.deletedSince?.let { formatTime(it) }
                            Text(
                                if (since != null) stringResource(R.string.backups_versions_deleted_since, since) else stringResource(R.string.backups_versions_deleted),
                                style = OneUiText.ListSecondary,
                                color = colors.secondary,
                                modifier = Modifier.padding(horizontal = 28.dp, vertical = 8.dp),
                            )
                        }
                        Box(Modifier.weight(1f)) {
                            CardList(versions.versions, { it.snapshotId }, bottomInset) { version ->
                                VersionRow(version, viewModel)
                            }
                        }
                    }
                    empty && !state.loading -> OneUiEmptyState(
                        icon = Icons.Outlined.Cloud,
                        title = stringResource(
                            when {
                                snapshot != null -> R.string.backups_folder_empty
                                device != null -> R.string.backups_no_snapshots
                                else -> R.string.backups_no_devices
                            },
                        ),
                        message = if (device == null) stringResource(R.string.backups_no_devices_hint) else null,
                        modifier = Modifier.align(Alignment.Center),
                    )
                    snapshot != null -> CardList(state.entries, { it.path }, bottomInset) { entry ->
                        EntryRow(entry, viewModel)
                    }
                    device != null -> CardList(state.snapshots, { it.id }, bottomInset) { snap ->
                        SnapshotRow(snap) { viewModel.openSnapshot(snap) }
                    }
                    else -> CardList(state.devices, { it.id }, bottomInset) { dev ->
                        DeviceRow(dev) { viewModel.openDevice(dev) }
                    }
                }
                if (state.loading) {
                    LinearProgressIndicator(Modifier.fillMaxWidth().align(Alignment.TopCenter), color = colors.control, trackColor = colors.divider)
                }
            }
        }
        SnackbarHost(snackbar, Modifier.align(Alignment.BottomCenter).padding(bottom = bottomInset))
    }

    if (state.locked) {
        UnlockDialog(
            unlocking = state.unlocking,
            error = state.passwordError,
            onUnlock = viewModel::unlock,
            onCancel = onBack,
        )
    }
    state.download?.let { download -> DownloadProgressDialog(download, onCancel = viewModel::cancelDownload) }
}

/** Passwortabfrage: Das Passwort wird nur zum Prüfen gesendet und nirgends gespeichert. Auch beim Koppeln genutzt. */
@Composable
internal fun UnlockDialog(
    unlocking: Boolean,
    error: UiText?,
    onUnlock: (String) -> Unit,
    onCancel: () -> Unit,
    message: String = stringResource(R.string.backups_unlock_text),
) {
    val colors = OneUi.colors
    var password by remember { mutableStateOf("") }
    OneUiDialog(
        title = stringResource(R.string.backups_unlock_title),
        message = message,
        onDismissRequest = onCancel,
        dismissOnOutside = false,
        actions = listOf(
            DialogAction(stringResource(R.string.cancel), onCancel),
            DialogAction(stringResource(R.string.backups_unlock_action), { if (!unlocking) onUnlock(password) }, emphasized = true),
        ),
        content = {
            OneUiTextField(
                value = password,
                onValueChange = { password = it },
                placeholder = stringResource(R.string.backups_password),
                visualTransformation = PasswordVisualTransformation(),
                keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Password, imeAction = ImeAction.Done),
                keyboardActions = KeyboardActions(onDone = { if (!unlocking) onUnlock(password) }),
                requestFocus = true,
            )
            if (unlocking) {
                LinearProgressIndicator(Modifier.fillMaxWidth().padding(top = 12.dp), color = colors.control, trackColor = colors.divider)
            }
            error?.let {
                Text(it.asString(), style = OneUiText.ListSecondary, color = colors.danger, modifier = Modifier.padding(top = 10.dp))
            }
        },
    )
}

/** Liste in einer gerundeten Karte (erste/letzte Zeile mit runden Ecken, Trennlinien dazwischen). */
@Composable
private fun <T> CardList(
    items: List<T>,
    key: (T) -> Any,
    bottomInset: androidx.compose.ui.unit.Dp,
    row: @Composable (T) -> Unit,
) {
    val colors = OneUi.colors
    LazyColumn(
        Modifier.fillMaxSize().padding(horizontal = 16.dp),
        contentPadding = PaddingValues(top = 8.dp, bottom = 16.dp + bottomInset),
    ) {
        itemsIndexed(items, key = { _, item -> key(item) }) { index, item ->
            val first = index == 0
            val last = index == items.lastIndex
            val radius = 26.dp
            val shape = RoundedCornerShape(
                topStart = if (first) radius else 0.dp,
                topEnd = if (first) radius else 0.dp,
                bottomStart = if (last) radius else 0.dp,
                bottomEnd = if (last) radius else 0.dp,
            )
            Column(Modifier.fillMaxWidth().clip(shape).background(colors.card)) {
                row(item)
                if (!last) OneUiDivider(startIndent = 72.dp)
            }
        }
    }
}

@Composable
private fun BackupRow(
    icon: ImageVector,
    title: String,
    subtitle: String?,
    onClick: (() -> Unit)?,
    menu: List<BarMenuItem> = emptyList(),
    iconTint: androidx.compose.ui.graphics.Color = OneUi.colors.secondary,
) {
    val colors = OneUi.colors
    Row(
        Modifier
            .fillMaxWidth()
            .then(if (onClick != null) Modifier.clickable(onClick = onClick) else Modifier)
            .defaultMinSize(minHeight = 64.dp)
            .padding(start = 16.dp, end = 4.dp, top = 8.dp, bottom = 8.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Box(Modifier.size(48.dp), contentAlignment = Alignment.Center) { OneUiRowIcon(icon, tint = iconTint) }
        Spacer(Modifier.width(12.dp))
        Column(Modifier.weight(1f)) {
            Text(title, style = OneUiText.ListTitle, maxLines = 1, overflow = TextOverflow.Ellipsis)
            if (subtitle != null) {
                Text(
                    subtitle,
                    style = OneUiText.ListSecondary,
                    color = colors.secondary,
                    maxLines = 2,
                    overflow = TextOverflow.Ellipsis,
                    modifier = Modifier.padding(top = 2.dp),
                )
            }
        }
        if (menu.isNotEmpty()) {
            OneUiOverflowMenu(items = menu, contentDescription = stringResource(R.string.cd_more_options))
        } else {
            Spacer(Modifier.width(12.dp))
        }
    }
}

@Composable
private fun DeviceRow(device: BackupDevice, onClick: () -> Unit) {
    val last = device.lastSuccessAt?.let { stringResource(R.string.backups_last, DateFormat.getDateTimeInstance(DateFormat.MEDIUM, DateFormat.SHORT).format(Date(it))) }
    val subtitle = listOfNotNull(
        pluralString(R.plurals.backups_snapshot_count, device.snapshotCount, device.snapshotCount),
        if (device.sizeBytes > 0) formatBytes(device.sizeBytes) else null,
        last,
        if (device.overdue) stringResource(R.string.backups_overdue) else null,
    ).joinToString(" · ")
    BackupRow(
        icon = if (device.kind == "phone") Icons.Outlined.Smartphone else Icons.Outlined.Cloud,
        title = device.name.ifBlank { "–" },
        subtitle = subtitle,
        onClick = onClick,
    )
}

@Composable
private fun SnapshotRow(snapshot: BackupSnapshot, onClick: () -> Unit) {
    val subtitle = listOfNotNull(
        snapshot.shortId,
        snapshot.filesTotal?.let { pluralString(R.plurals.backups_file_count, it.coerceAtMost(Int.MAX_VALUE.toLong()).toInt(), it.toString()) },
        snapshot.bytesTotal?.takeIf { it > 0 }?.let { formatBytes(it) },
    ).joinToString(" · ")
    BackupRow(
        icon = Icons.Outlined.Schedule,
        title = formatTime(snapshot.time),
        subtitle = subtitle,
        onClick = onClick,
    )
}

@Composable
private fun EntryRow(entry: BackupEntry, viewModel: BackupBrowserViewModel) {
    val labelOpen = stringResource(R.string.files_open)
    val labelShare = stringResource(R.string.action_share)
    val labelDownload = stringResource(R.string.files_download)
    val labelZip = stringResource(R.string.backups_download_zip)
    val labelVersions = stringResource(R.string.backups_versions)
    val date = entry.mtime?.let { DateFormat.getDateInstance(DateFormat.MEDIUM).format(Date(it)) }
    val subtitle = when {
        entry.isSymlink -> stringResource(R.string.backups_symlink)
        entry.isDirectory -> date
        else -> listOfNotNull(entry.size?.let { formatBytes(it) }, date).joinToString(" · ")
    }
    val menu = when {
        entry.isSymlink -> emptyList()
        entry.isDirectory -> listOf(
            BarMenuItem(labelZip) { viewModel.saveToDownloads(entry) },
            BarMenuItem(labelShare) { viewModel.share(entry) },
        )
        else -> listOf(
            BarMenuItem(labelOpen) { viewModel.open(entry) },
            BarMenuItem(labelShare) { viewModel.share(entry) },
            BarMenuItem(labelDownload) { viewModel.saveToDownloads(entry) },
            BarMenuItem(labelVersions) { viewModel.showVersions(entry) },
        )
    }
    BackupRow(
        icon = when {
            entry.isDirectory -> Icons.Outlined.Folder
            entry.name.substringAfterLast('.', "").lowercase() in DOCUMENT_EXTENSIONS -> Icons.Outlined.Description
            else -> Icons.AutoMirrored.Outlined.InsertDriveFile
        },
        title = entry.name,
        subtitle = subtitle,
        onClick = if (entry.isSymlink) null else ({ viewModel.openEntry(entry) }),
        menu = menu,
        iconTint = if (entry.isDirectory) OneUi.colors.control else OneUi.colors.secondary,
    )
}

/** Version einer Datei: Zeitraum der Sicherungen, Größe und Änderungszeit; Tippen öffnet diesen Stand. */
@Composable
private fun VersionRow(version: BackupFileVersion, viewModel: BackupBrowserViewModel) {
    val span = if (version.isSingle) formatTime(version.until ?: version.from) else "${formatTime(version.from)} – ${formatTime(version.until)}"
    val subtitle = listOfNotNull(
        if (version.current) stringResource(R.string.backups_versions_current) else null,
        formatBytes(version.size),
        version.mtime?.let { stringResource(R.string.backups_versions_modified, formatTime(it)) },
        if (version.snapshotCount > 1) pluralString(R.plurals.backups_versions_snapshots, version.snapshotCount, version.snapshotCount) else null,
    ).joinToString(" · ")
    BackupRow(
        icon = Icons.Outlined.History,
        title = span,
        subtitle = subtitle,
        onClick = { viewModel.openVersion(version) },
        menu = listOf(
            BarMenuItem(stringResource(R.string.files_open)) { viewModel.openVersion(version) },
            BarMenuItem(stringResource(R.string.action_share)) { viewModel.shareVersion(version) },
            BarMenuItem(stringResource(R.string.files_download)) { viewModel.saveVersion(version) },
        ),
        iconTint = if (version.current) OneUi.colors.control else OneUi.colors.secondary,
    )
}

private val DOCUMENT_EXTENSIONS = setOf("pdf", "txt", "doc", "docx", "xls", "xlsx", "ppt", "pptx", "odt", "ods", "csv", "md", "conf", "log")

private fun formatTime(millis: Long?): String =
    if (millis == null) "–" else DateFormat.getDateTimeInstance(DateFormat.MEDIUM, DateFormat.SHORT).format(Date(millis))
