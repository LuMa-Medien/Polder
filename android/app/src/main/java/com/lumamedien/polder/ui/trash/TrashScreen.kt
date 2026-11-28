package com.lumamedien.polder.ui.trash

import androidx.activity.compose.BackHandler
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.asPaddingValues
import androidx.compose.foundation.layout.navigationBars
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.grid.rememberLazyGridState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Delete
import androidx.compose.material.icons.outlined.Delete
import androidx.compose.material.icons.outlined.Restore
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import androidx.hilt.navigation.compose.hiltViewModel
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LifecycleEventEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.paging.LoadState
import androidx.paging.compose.collectAsLazyPagingItems
import androidx.paging.map
import com.lumamedien.polder.R
import com.lumamedien.polder.data.model.GalleryItem
import com.lumamedien.polder.ui.common.UiEventHandler
import com.lumamedien.polder.ui.oneui.BarAction
import com.lumamedien.polder.ui.oneui.BarMenuItem
import com.lumamedien.polder.ui.oneui.DialogAction
import com.lumamedien.polder.ui.oneui.OneUi
import com.lumamedien.polder.ui.oneui.OneUiDialog
import com.lumamedien.polder.ui.oneui.OneUiEmptyState
import com.lumamedien.polder.ui.oneui.OneUiOverflowMenu
import com.lumamedien.polder.ui.oneui.LocalBottomBarPadding
import com.lumamedien.polder.ui.oneui.OneUiPage
import com.lumamedien.polder.ui.oneui.OneUiText
import com.lumamedien.polder.ui.oneui.PinchZoomGrid
import com.lumamedien.polder.ui.oneui.PublishSelectionBar
import com.lumamedien.polder.ui.oneui.SelectAllToggle
import com.lumamedien.polder.ui.oneui.TileLabel
import com.lumamedien.polder.ui.oneui.formatCount
import com.lumamedien.polder.ui.oneui.pluralString
import com.lumamedien.polder.ui.oneui.rememberOneUiHeaderState
import com.lumamedien.polder.ui.timeline.TimelineEntry
import com.lumamedien.polder.util.MediaTime
import kotlinx.coroutines.flow.map

/**
 * Papierkorb im One-UI-Stil: Hinweis „nach 30 Tagen endgültig gelöscht“, Raster mit „n Tage“-Marke je
 * Kachel, ⋮ → Auswählen/Leeren, Auswahl → Wiederherstellen/Löschen (mit Bestätigung).
 */
@Composable
fun TrashScreen(
    onBack: () -> Unit,
    onOpenViewer: (key: String, indexHint: Int) -> Unit,
    viewModel: TrashViewModel = hiltViewModel(),
) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val entriesFlow = remember(viewModel) {
        viewModel.items.map { data -> data.map<GalleryItem, TimelineEntry> { item -> TimelineEntry.Media(item) } }
    }
    val entries = entriesFlow.collectAsLazyPagingItems()
    val snackbar = remember { SnackbarHostState() }
    UiEventHandler(viewModel.events, snackbar, viewModel::onSystemRequestResult, { key -> onOpenViewer(key, -1) })
    val colors = OneUi.colors
    val selection = state.selection
    val selectMode = state.selectMode
    BackHandler(enabled = selectMode) { viewModel.clearSelection() }
    val headerState = rememberOneUiHeaderState()
    val gridState = rememberLazyGridState()
    var columns by rememberSaveable { mutableStateOf(4) }
    // Unten Platz für die schwebende Auswahlleiste bzw. die Navigationsleiste des Systems
    val bottomInset = maxOf(LocalBottomBarPadding.current, WindowInsets.navigationBars.asPaddingValues().calculateBottomPadding())
    var confirmPurge by remember { mutableStateOf(false) }
    var confirmEmpty by remember { mutableStateOf(false) }
    // Neu lesen, wenn die Seite wieder in den Vordergrund kommt (Restzeit je Kachel)
    var now by remember { mutableStateOf(System.currentTimeMillis()) }
    LifecycleEventEffect(Lifecycle.Event.ON_RESUME) { now = System.currentTimeMillis() }

    val labelRestore = stringResource(R.string.action_restore)
    val labelDelete = stringResource(R.string.action_delete)
    val hasSelection = selection.active
    val busy = state.busy
    val barActions = remember(selectMode, hasSelection, busy, labelRestore, labelDelete) {
        if (!selectMode) {
            null
        } else {
            listOf(
                BarAction(Icons.Outlined.Restore, labelRestore, enabled = hasSelection && !busy, onClick = { viewModel.restoreSelected() }),
                BarAction(Icons.Outlined.Delete, labelDelete, enabled = hasSelection && !busy, onClick = { confirmPurge = true }),
            )
        }
    }
    PublishSelectionBar(barActions)

    val title = when {
        !selectMode -> stringResource(R.string.album_trash)
        selection.count == 0 -> stringResource(R.string.select_items)
        else -> pluralString(R.plurals.selected_count, selection.count, selection.count)
    }
    val subtitle = if (selectMode) null else pluralString(R.plurals.count_items, state.count, formatCount(state.count))

    OneUiPage(
        title = title,
        compactTitle = title,
        subtitle = subtitle,
        onBack = if (selectMode) null else onBack,
        background = colors.galleryBackground,
        headerState = headerState,
        navigation = if (selectMode) {
            {
                SelectAllToggle(
                    allSelected = state.count > 0 && selection.count >= state.count,
                    onToggle = { if (selection.count >= state.count) viewModel.deselectAll() else viewModel.selectAll() },
                )
            }
        } else {
            null
        },
        actions = {
            if (!selectMode) {
                OneUiOverflowMenu(
                    items = buildList {
                        add(BarMenuItem(stringResource(R.string.action_select)) { viewModel.startSelection() })
                        if (state.count > 0) add(BarMenuItem(stringResource(R.string.action_empty)) { confirmEmpty = true })
                    },
                    contentDescription = stringResource(R.string.cd_more_options),
                )
            }
        },
    ) {
        Column(Modifier.fillMaxSize()) {
            Text(
                stringResource(R.string.trash_hint),
                style = OneUiText.ListSecondary,
                color = colors.secondary,
                modifier = Modifier
                    .fillMaxWidth()
                    .padding(horizontal = 16.dp, vertical = 6.dp)
                    .clip(RoundedCornerShape(16.dp))
                    .background(colors.card)
                    .padding(horizontal = 16.dp, vertical = 12.dp),
            )
            Box(Modifier.weight(1f).fillMaxWidth()) {
                if (entries.itemCount == 0 && entries.loadState.refresh is LoadState.NotLoading) {
                    OneUiEmptyState(
                        icon = Icons.Filled.Delete,
                        title = stringResource(R.string.trash_empty),
                        modifier = Modifier.align(Alignment.Center),
                    )
                } else {
                    PinchZoomGrid(
                        entries = entries,
                        columns = columns,
                        selection = selection,
                        selectionMode = selectMode,
                        gridState = gridState,
                        headerLabel = { "" },
                        onOpen = { item, index -> onOpenViewer(item.key, index) },
                        onToggle = viewModel::toggleSelection,
                        onSelectItems = viewModel::select,
                        onPinchStep = { direction -> columns = (columns + direction).coerceIn(2, 4) },
                        modifier = Modifier.fillMaxSize(),
                        contentPadding = PaddingValues(bottom = 8.dp + bottomInset),
                        itemOverlay = { item ->
                            val purgeAt = item.purgeAtMillis
                            if (purgeAt != null) {
                                val days = ((purgeAt - now + MediaTime.DAY_MILLIS - 1) / MediaTime.DAY_MILLIS).toInt().coerceAtLeast(0)
                                TileLabel(pluralString(R.plurals.days_left, days, days))
                            }
                        },
                    )
                }
                if (busy) {
                    LinearProgressIndicator(Modifier.fillMaxWidth().align(Alignment.TopCenter), color = colors.accent, trackColor = colors.divider)
                }
            }
        }
        SnackbarHost(snackbar, Modifier.align(Alignment.BottomCenter).padding(bottom = bottomInset))
    }

    if (confirmPurge) {
        OneUiDialog(
            title = stringResource(R.string.purge_confirm_title),
            message = stringResource(R.string.purge_confirm_text),
            onDismissRequest = { confirmPurge = false },
            actions = listOf(
                DialogAction(stringResource(R.string.cancel), { confirmPurge = false }),
                DialogAction(stringResource(R.string.action_delete), { confirmPurge = false; viewModel.purgeSelected() }, destructive = true),
            ),
        )
    }
    if (confirmEmpty) {
        OneUiDialog(
            title = stringResource(R.string.empty_trash_confirm_title),
            message = stringResource(R.string.empty_trash_confirm_text),
            onDismissRequest = { confirmEmpty = false },
            actions = listOf(
                DialogAction(stringResource(R.string.cancel), { confirmEmpty = false }),
                DialogAction(stringResource(R.string.action_empty), { confirmEmpty = false; viewModel.emptyTrash() }, destructive = true),
            ),
        )
    }
}
