package com.lumamedien.polder.ui.timeline

import android.content.ActivityNotFoundException
import android.content.Intent
import android.net.Uri
import android.provider.Settings
import androidx.activity.compose.BackHandler
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.lazy.grid.rememberLazyGridState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.CloudDone
import androidx.compose.material.icons.outlined.CloudOff
import androidx.compose.material.icons.outlined.CloudSync
import androidx.compose.material.icons.outlined.CloudUpload
import androidx.compose.material.icons.filled.PhotoLibrary
import androidx.compose.material.icons.outlined.Delete
import androidx.compose.material.icons.outlined.Share
import androidx.compose.material.icons.filled.MoreVert
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Text
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.SnackbarResult
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.sp
import androidx.compose.ui.unit.dp
import androidx.hilt.navigation.compose.hiltViewModel
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LifecycleEventEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.paging.LoadState
import androidx.paging.compose.collectAsLazyPagingItems
import com.lumamedien.polder.R
import com.lumamedien.polder.ui.common.ConfirmTrashDialog
import com.lumamedien.polder.ui.common.ShareDialogs
import com.lumamedien.polder.ui.common.UiEventHandler
import com.lumamedien.polder.ui.oneui.BarAction
import com.lumamedien.polder.ui.oneui.BarMenuItem
import com.lumamedien.polder.ui.oneui.DialogAction
import com.lumamedien.polder.ui.oneui.OneUi
import com.lumamedien.polder.ui.oneui.OneUiChoiceRow
import com.lumamedien.polder.ui.oneui.OneUiDialog
import com.lumamedien.polder.ui.oneui.OneUiDimens
import com.lumamedien.polder.ui.oneui.OneUiEmptyState
import com.lumamedien.polder.ui.oneui.OneUiIconButton
import com.lumamedien.polder.ui.oneui.OneUiOverflowMenu
import com.lumamedien.polder.ui.oneui.OneUiStatusBarSpace
import com.lumamedien.polder.ui.oneui.OneUiTopBar
import com.lumamedien.polder.ui.oneui.LocalBottomBarPadding
import com.lumamedien.polder.ui.oneui.GridSidePadding
import com.lumamedien.polder.ui.oneui.OneUiText
import com.lumamedien.polder.ui.oneui.OneUiTextButton
import com.lumamedien.polder.ui.oneui.PinchZoomGrid
import com.lumamedien.polder.ui.oneui.PublishSelectionBar
import com.lumamedien.polder.ui.oneui.SelectAllToggle
import com.lumamedien.polder.ui.oneui.formatCount
import com.lumamedien.polder.ui.oneui.pluralString
import com.lumamedien.polder.ui.start.requiredPermissions
import com.lumamedien.polder.util.DateLabels
import kotlinx.coroutines.launch
import java.time.LocalDate
import kotlin.math.abs

/** Pinch-Stufen wie in der Samsung Galerie: 2 → 3 → 4 Spalten (Tage), 12 (Monate), 20 (Jahre). */
private val ColumnLevels = TimelineViewModel.COLUMN_LEVELS

private fun levelIndexOf(columns: Int): Int =
    ColumnLevels.indices.minByOrNull { abs(ColumnLevels[it] - columns) } ?: 2

/**
 * Zeitleiste „Bilder“ wie in der Samsung Galerie (One UI 7): schlanke Kopfleiste mit Symbolen, dichtes Raster mit
 * fetten Datumsüberschriften, Pinch-Zoom zwischen Tagen (2–4 Spalten), Monaten (12) und Jahren (20), Mehrfachauswahl,
 * Schnell-Scrollleiste; Anzahl Bilder/Videos am Ende. Kein Pull-to-Refresh: Sync und Sicherung laufen automatisch,
 * der Stand erscheint als dezente Karte oben.
 * Logik im [TimelineViewModel].
 */
@Composable
fun TimelineScreen(
    onOpenViewer: (key: String, indexHint: Int) -> Unit,
    onOpenBackupStatus: () -> Unit,
    lastViewedKey: String? = null,
    onLastViewedHandled: () -> Unit = {},
    viewModel: TimelineViewModel = hiltViewModel(),
) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val entries = viewModel.entries.collectAsLazyPagingItems()
    val directory by viewModel.monthDirectory.collectAsStateWithLifecycle()
    val snackbar = remember { SnackbarHostState() }
    val scope = rememberCoroutineScope()
    UiEventHandler(viewModel.events, snackbar, viewModel::onSystemRequestResult, { key -> onOpenViewer(key, -1) })
    val colors = OneUi.colors
    val context = LocalContext.current
    val selection = state.selection
    val selectMode = state.selectMode
    BackHandler(enabled = selectMode) { viewModel.clearSelection() }
    var today by remember { mutableStateOf(LocalDate.now()) }
    LifecycleEventEffect(Lifecycle.Event.ON_RESUME) {
        viewModel.refreshPermissions()
        today = LocalDate.now()
    }

    val gridState = rememberLazyGridState()
    var confirmTrash by remember { mutableStateOf(false) }

    // Spaltenzahl: sofort lokal umschalten, das ViewModel speichert nach
    var pendingColumns by remember { mutableStateOf<Int?>(null) }
    LaunchedEffect(state.columns) {
        // Erst löschen, wenn der gespeicherte Wert den lokal gewählten erreicht hat (sonst Flackern bei schnellen Schritten)
        if (pendingColumns == state.columns) pendingColumns = null
    }
    // Ältere gespeicherte Werte (z. B. 7 = Monate) auf die heutigen Stufen abbilden
    val columns = TimelineViewModel.normalizeColumns(pendingColumns ?: state.columns)
    val setLevelColumns: (Int) -> Unit = { next ->
        if (next != columns) {
            pendingColumns = next
            viewModel.setColumns(next)
        }
    }
    val onPinchStep: (Int) -> Unit = { direction ->
        setLevelColumns(ColumnLevels[(levelIndexOf(columns) + direction).coerceIn(0, ColumnLevels.lastIndex)])
    }

    // Überschriften der Gruppen
    val todayText = stringResource(R.string.date_today)
    val yesterdayText = stringResource(R.string.date_yesterday)
    val headerLabel = remember(todayText, yesterdayText, today) {
        { header: TimelineEntry.Header ->
            when (header.grouping) {
                TimelineGrouping.DAY -> DateLabels.dayHeader(header.date, today, todayText, yesterdayText)
                TimelineGrouping.MONTH -> DateLabels.shortMonthYear(header.date)
                TimelineGrouping.YEAR -> DateLabels.year(header.date)
            }
        }
    }

    // Untere Aktionsleiste bei Mehrfachauswahl
    val labelShare = stringResource(R.string.action_share)
    val labelDelete = stringResource(R.string.action_delete)
    val labelMore = stringResource(R.string.action_more)
    val labelFavorite = stringResource(R.string.action_favorite)
    val labelUnfavorite = stringResource(R.string.action_unfavorite)
    val labelArchive = stringResource(R.string.action_archive)
    val labelSave = stringResource(R.string.action_save_to_device)
    val hasSelection = selection.active
    val allFavorite = selection.allFavorite
    val busy = state.busy
    val barActions = remember(selectMode, hasSelection, allFavorite, busy, labelShare, labelDelete, labelMore, labelFavorite, labelUnfavorite, labelArchive, labelSave) {
        if (!selectMode) {
            null
        } else {
            val enabled = hasSelection && !busy
            listOf(
                BarAction(Icons.Outlined.Share, labelShare, enabled = enabled, onClick = { viewModel.shareSelected() }),
                BarAction(Icons.Outlined.Delete, labelDelete, enabled = enabled, onClick = { confirmTrash = true }),
                BarAction(
                    Icons.Filled.MoreVert,
                    labelMore,
                    enabled = enabled,
                    menu = listOf(
                        BarMenuItem(if (allFavorite) labelUnfavorite else labelFavorite) { viewModel.favoriteSelected(!allFavorite) },
                        BarMenuItem(labelArchive) { viewModel.archiveSelected() },
                        BarMenuItem(labelSave) { viewModel.saveSelectedToDevice() },
                    ),
                ),
            )
        }
    }
    PublishSelectionBar(barActions)

    val title = when {
        !selectMode -> stringResource(R.string.nav_pictures)
        selection.count == 0 -> stringResource(R.string.select_items)
        else -> pluralString(R.plurals.selected_count, selection.count, selection.count)
    }
    val photosText = pluralString(R.plurals.count_photos, state.photoCount, formatCount(state.photoCount))
    val videosText = pluralString(R.plurals.count_videos, state.videoCount, formatCount(state.videoCount))
    val subtitle = when {
        selectMode || state.totalCount == 0 -> null
        state.videoCount == 0 -> photosText
        state.photoCount == 0 -> videosText
        else -> stringResource(R.string.count_photos_videos, photosText, videosText)
    }
    val backup = state.backup
    val showBackupLine = !selectMode && ((backup.enabled && (backup.running || backup.pending > 0)) || backup.syncing)
    val backupLine: (@Composable () -> Unit)? = if (showBackupLine) {
        {
            BackupHint(
                running = backup.running,
                syncing = backup.syncing,
                done = backup.progress.done + backup.progress.failed,
                total = backup.progress.total,
                pending = backup.pending,
                onClick = onOpenBackupStatus,
            )
        }
    } else {
        null
    }

    val openAppSettings: () -> Unit = {
        try {
            context.startActivity(Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.fromParts("package", context.packageName, null)))
        } catch (_: ActivityNotFoundException) {
            // keine Einstellungs-App
        }
    }
    val deniedText = stringResource(R.string.perm_denied_hint)
    val settingsLabel = stringResource(R.string.open_settings)
    val permissionLauncher = rememberLauncherForActivityResult(ActivityResultContracts.RequestMultiplePermissions()) { result ->
        viewModel.refreshPermissions()
        // Alles abgelehnt und kein Dialog mehr möglich (dauerhaft abgelehnt): zu den App-Einstellungen führen
        if (result.values.none { it }) {
            scope.launch {
                if (snackbar.showSnackbar(deniedText, actionLabel = settingsLabel) == SnackbarResult.ActionPerformed) openAppSettings()
            }
        }
    }

    val bottomPadding = LocalBottomBarPadding.current
    Box(Modifier.fillMaxSize().background(colors.galleryBackground)) {
        Column(Modifier.fillMaxSize()) {
            // Wie One UI 7, ohne Kopfleiste: der Inhalt beginnt direkt unter der Statusleiste. Nur im Auswahlmodus
            // erscheint die Leiste mit „Alle“ und „n ausgewählt“. Ansicht per Pinch, Auswahl per langem Druck.
            if (selectMode) {
                OneUiTopBar(
                    title = title,
                    navigation = {
                        SelectAllToggle(
                            allSelected = state.totalCount > 0 && selection.count >= state.totalCount,
                            onToggle = {
                                if (selection.count >= state.totalCount) viewModel.deselectAll() else viewModel.selectAll()
                            },
                        )
                    },
                )
            } else {
                OneUiStatusBarSpace(background = colors.galleryBackground)
            }
            if (state.noMediaAccess || state.partialAccess) {
                AccessHint(
                    noAccess = state.noMediaAccess,
                    onGrant = { permissionLauncher.launch(requiredPermissions()) },
                    onOpenSettings = openAppSettings,
                )
            }
            if (backupLine != null) {
                Box(Modifier.fillMaxWidth().padding(start = GridSidePadding, end = GridSidePadding, top = 4.dp), contentAlignment = Alignment.Center) {
                    backupLine()
                }
            }
            Box(Modifier.weight(1f).fillMaxWidth()) {
                val loaded = entries.loadState.refresh is LoadState.NotLoading
                if (!state.settingsLoaded) {
                    // Einstellung (Spalten/Gruppierung) wird gelesen: erst dann das Raster aufbauen
                } else if (entries.itemCount == 0 && loaded) {
                    OneUiEmptyState(
                        icon = Icons.Filled.PhotoLibrary,
                        title = stringResource(R.string.timeline_empty),
                        message = stringResource(R.string.timeline_empty_hint),
                        modifier = Modifier.align(Alignment.Center).padding(bottom = bottomPadding),
                    )
                } else {
                    PinchZoomGrid(
                        entries = entries,
                        columns = columns,
                        selection = selection,
                        selectionMode = selectMode,
                        gridState = gridState,
                        headerLabel = headerLabel,
                        onOpen = { item, index -> onOpenViewer(item.key, index) },
                        onToggle = viewModel::toggleSelection,
                        onSelectItems = viewModel::select,
                        onPinchStep = onPinchStep,
                        modifier = Modifier.fillMaxSize(),
                        // Der Inhalt scrollt hinter der schwebenden Leiste durch; unten bleibt Platz für das letzte Element
                        contentPadding = PaddingValues(bottom = bottomPadding + 8.dp),
                        onToggleGroup = viewModel::selectGroup,
                        fallbackLabel = { index ->
                            directory.epochDayAt(index)?.let { day ->
                                val date = LocalDate.ofEpochDay(day)
                                if (columns >= TimelineViewModel.YEAR_MIN_COLUMNS) DateLabels.year(date) else DateLabels.monthYear(date)
                            }
                        },
                        lastViewedKey = lastViewedKey,
                        positionOf = viewModel::positionOf,
                        onLastViewedHandled = onLastViewedHandled,
                        zoomLevels = ColumnLevels,
                        footer = if (subtitle != null) {
                            {
                                Text(
                                    subtitle,
                                    style = OneUiText.ListSecondary,
                                    color = colors.secondary,
                                    textAlign = TextAlign.Center,
                                    modifier = Modifier.fillMaxWidth().padding(vertical = 20.dp),
                                )
                            }
                        } else {
                            null
                        },
                    )
                }
                if (busy) {
                    LinearProgressIndicator(
                        Modifier.fillMaxWidth().align(Alignment.TopCenter),
                        color = colors.control,
                        trackColor = colors.divider,
                    )
                }
            }
        }
        SnackbarHost(snackbar, Modifier.align(Alignment.BottomCenter).padding(bottom = bottomPadding))
    }

    ShareDialogs(viewModel.actions)

    if (confirmTrash) {
        ConfirmTrashDialog(
            count = selection.count,
            onConfirm = {
                confirmTrash = false
                viewModel.trashSelected()
            },
            onDismiss = { confirmTrash = false },
        )
    }

}

/**
 * Dezente Banner-Karte unter dem großen Titel (One UI): Sicherungs-/Sync-Stand mit dünnem Fortschrittsbalken,
 * führt zum Sicherungsstatus. Verschwindet beim Einklappen des Kopfes mit dem Titel.
 */
@Composable
private fun BackupHint(running: Boolean, syncing: Boolean, done: Int, total: Int, pending: Int, onClick: () -> Unit) {
    val colors = OneUi.colors
    val text = when {
        running && total > 0 -> stringResource(R.string.backup_header_running, done.coerceAtMost(total), total)
        syncing && pending == 0 -> stringResource(R.string.backup_syncing)
        else -> stringResource(R.string.backup_header_pending, pending)
    }
    Column(
        Modifier
            .widthIn(max = 320.dp)
            .clip(RoundedCornerShape(18.dp))
            .background(colors.card)
            .clickable(role = Role.Button, onClick = onClick)
            .padding(horizontal = 16.dp, vertical = 10.dp),
        horizontalAlignment = Alignment.CenterHorizontally,
    ) {
        Text(
            text,
            style = OneUiText.ListSecondary,
            fontSize = 13.sp,
            color = colors.secondary,
            maxLines = 1,
            overflow = TextOverflow.Ellipsis,
        )
        if (running && total > 0) {
            LinearProgressIndicator(
                progress = { (done.toFloat() / total).coerceIn(0f, 1f) },
                modifier = Modifier
                    .padding(top = 8.dp)
                    .fillMaxWidth()
                    .height(3.dp)
                    .clip(RoundedCornerShape(2.dp)),
                color = colors.control,
                trackColor = colors.divider,
                drawStopIndicator = {},
                gapSize = 0.dp,
            )
        } else {
            LinearProgressIndicator(
                modifier = Modifier
                    .padding(top = 8.dp)
                    .fillMaxWidth()
                    .height(3.dp)
                    .clip(RoundedCornerShape(2.dp)),
                color = colors.control,
                trackColor = colors.divider,
                gapSize = 0.dp,
            )
        }
    }
}

/** Hinweis bei fehlendem oder nur teilweisem Medienzugriff („Nur ausgewählte Fotos“). */
@Composable
private fun AccessHint(noAccess: Boolean, onGrant: () -> Unit, onOpenSettings: () -> Unit) {
    val colors = OneUi.colors
    Column(
        Modifier
            .fillMaxWidth()
            .padding(horizontal = 16.dp, vertical = 8.dp)
            .clip(RoundedCornerShape(OneUiDimens.GroupRadius))
            .background(colors.card)
            .padding(start = 20.dp, end = 12.dp, top = 16.dp, bottom = 8.dp),
    ) {
        Text(
            stringResource(if (noAccess) R.string.no_access_title else R.string.partial_access_title),
            style = MaterialTheme.typography.titleMedium,
        )
        Text(
            stringResource(if (noAccess) R.string.no_access_text else R.string.partial_access_text),
            style = OneUiText.ListSecondary,
            color = colors.secondary,
            modifier = Modifier.padding(top = 4.dp, end = 8.dp),
        )
        Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.End) {
            OneUiTextButton(stringResource(R.string.open_settings), onOpenSettings)
            OneUiTextButton(stringResource(if (noAccess) R.string.permissions_grant else R.string.partial_access_button), onGrant)
        }
    }
}
