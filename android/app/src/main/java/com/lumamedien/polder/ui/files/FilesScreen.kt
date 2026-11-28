package com.lumamedien.polder.ui.files

import androidx.activity.compose.BackHandler
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.combinedClickable
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.Arrangement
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
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.navigationBars
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.grid.GridCells
import androidx.compose.foundation.lazy.grid.LazyVerticalGrid
import androidx.compose.foundation.lazy.grid.items as gridItems
import androidx.compose.foundation.lazy.itemsIndexed
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.outlined.InsertDriveFile
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.outlined.Archive
import androidx.compose.material.icons.outlined.CreateNewFolder
import androidx.compose.material.icons.outlined.Delete
import androidx.compose.material.icons.outlined.Description
import androidx.compose.material.icons.outlined.FileDownload
import androidx.compose.material.icons.outlined.FileUpload
import androidx.compose.material.icons.outlined.Folder
import androidx.compose.material.icons.outlined.FolderOpen
import androidx.compose.material.icons.outlined.Image
import androidx.compose.material.icons.outlined.Movie
import androidx.compose.material.icons.outlined.MusicNote
import androidx.compose.material.icons.outlined.Restore
import androidx.compose.material.icons.outlined.Search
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
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.hilt.navigation.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.lumamedien.polder.R
import com.lumamedien.polder.data.files.FileItem
import com.lumamedien.polder.data.files.FileKind
import com.lumamedien.polder.data.files.FilePreviewRules
import com.lumamedien.polder.data.files.FileSortKey
import com.lumamedien.polder.data.files.FileUploadState
import com.lumamedien.polder.ui.common.UiEventHandler
import com.lumamedien.polder.ui.common.asString
import com.lumamedien.polder.ui.common.formatBytes
import com.lumamedien.polder.ui.common.formatDuration
import com.lumamedien.polder.ui.navigation.Route
import com.lumamedien.polder.ui.oneui.BarAction
import com.lumamedien.polder.ui.oneui.BarMenuItem
import com.lumamedien.polder.ui.oneui.DialogAction
import com.lumamedien.polder.ui.oneui.LocalBottomBarPadding
import com.lumamedien.polder.ui.oneui.OneUi
import com.lumamedien.polder.ui.oneui.OneUiChoiceRow
import com.lumamedien.polder.ui.oneui.OneUiDialog
import com.lumamedien.polder.ui.oneui.OneUiDivider
import com.lumamedien.polder.ui.oneui.OneUiEmptyState
import com.lumamedien.polder.ui.oneui.OneUiIconButton
import com.lumamedien.polder.ui.oneui.OneUiListRow
import com.lumamedien.polder.ui.oneui.OneUiOverflowMenu
import com.lumamedien.polder.ui.oneui.OneUiPage
import com.lumamedien.polder.ui.oneui.OneUiRowIcon
import com.lumamedien.polder.ui.oneui.OneUiSecondaryButton
import com.lumamedien.polder.ui.oneui.OneUiSwitchRow
import com.lumamedien.polder.ui.oneui.OneUiText
import com.lumamedien.polder.ui.oneui.OneUiTextButton
import com.lumamedien.polder.ui.oneui.PublishSelectionBar
import com.lumamedien.polder.ui.oneui.SelectAllToggle
import com.lumamedien.polder.ui.oneui.SelectionCircle
import com.lumamedien.polder.ui.oneui.pluralString
import java.text.DateFormat
import java.util.Date

/** Aktionen, die eine Zeile der Dateiliste anbietet. */
private class RowActions(
    val open: (FileItem) -> Unit,
    /** „Öffnen mit …“ bei Dateien, die sonst die Einzelansicht öffnet. */
    val openWith: (FileItem) -> Unit,
    val share: (FileItem) -> Unit,
    val shareAsWorkspace: (FileItem) -> Unit,
    val download: (FileItem) -> Unit,
    val rename: (FileItem) -> Unit,
    val move: (FileItem) -> Unit,
    val delete: (FileItem) -> Unit,
    val restore: (FileItem) -> Unit,
    val purge: (FileItem) -> Unit,
    /** Datei-Details (inkl. Nachweis bei Workspace-Link-Uploads). */
    val details: (FileItem) -> Unit,
)

/**
 * Bereich „Dateien“ (wie Google Drive, Konzept Abschnitt 7): Ordner mit Brotkrumen, Sortierung, Suche, „Für mich
 * freigegeben“, Papierkorb und Mehrfachauswahl; als Liste oder Raster mit Vorschaubildern (Video mit Dauer, 360°).
 * Datei mit Vorschau antippen → Einzelansicht ([onOpenFile]), sonst laden und mit einer App öffnen; ⋮ → Teilen,
 * Herunterladen, Umbenennen, Verschieben, Löschen. Hochladen über die Dateiauswahl des Systems.
 */
@Composable
fun FilesScreen(
    onBack: () -> Unit,
    /** false = Hauptziel der unteren Leiste: keine Zurück-Taste in der Kopfzeile ([onBack] gilt nur für die Zurück-Geste). */
    showBack: Boolean = true,
    /** Liste der Workspaces (öffentliche Links zu einem Ordner). */
    onOpenWorkspaces: () -> Unit = {},
    /** „Als Workspace freigeben“ im Kontextmenü eines eigenen Ordners. */
    onShareAsWorkspace: (FileItem) -> Unit = {},
    /** Einzelansicht für Dateien mit Vorschau (Bilder, RAW, Videos, 360°). */
    onOpenFile: (Route.FileViewer) -> Unit = {},
    viewModel: FilesViewModel = hiltViewModel(),
) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val colors = OneUi.colors
    val snackbar = remember { SnackbarHostState() }
    UiEventHandler(viewModel.events, snackbar, onSystemRequestResult = {})
    val bottomInset = maxOf(LocalBottomBarPadding.current, WindowInsets.navigationBars.asPaddingValues().calculateBottomPadding())
    BackHandler(enabled = true) { if (!viewModel.goBack()) onBack() }

    var showNewFolder by remember { mutableStateOf(false) }
    var renameItem by remember { mutableStateOf<FileItem?>(null) }
    var trashItems by remember { mutableStateOf<List<FileItem>?>(null) }
    var purgeItems by remember { mutableStateOf<List<FileItem>?>(null) }
    var confirmEmpty by remember { mutableStateOf(false) }
    var showSort by remember { mutableStateOf(false) }
    var detailsItem by remember { mutableStateOf<FileItem?>(null) }

    val picker = rememberLauncherForActivityResult(ActivityResultContracts.OpenMultipleDocuments()) { uris ->
        viewModel.upload(uris)
    }

    val selected = state.selectedItems
    // Angezeigte Einträge (Filter „Nur mit Urhebernennung“)
    val shown = remember(state.items, state.creditOnly) { state.shownItems }
    val inTrash = state.tab == FilesTab.TRASH
    val labelDownload = stringResource(R.string.files_download)
    val labelMove = stringResource(R.string.files_move)
    val labelDelete = stringResource(R.string.action_delete)
    val labelRestore = stringResource(R.string.action_restore)
    val labelPurge = stringResource(R.string.action_purge)
    val barActions = remember(state.selectMode, state.tab, state.selection, state.items, state.creditOnly, state.busy, labelDownload, labelMove, labelDelete) {
        if (!state.selectMode) {
            null
        } else {
            val hasSelection = selected.isNotEmpty()
            val editable = hasSelection && selected.all { it.canEdit } && !state.busy
            if (inTrash) {
                listOf(
                    BarAction(Icons.Outlined.Restore, labelRestore, enabled = hasSelection && !state.busy, onClick = { viewModel.restore(selected) }),
                    BarAction(Icons.Outlined.Delete, labelPurge, enabled = hasSelection && !state.busy, onClick = { purgeItems = selected }),
                )
            } else {
                listOf(
                    BarAction(Icons.Outlined.FileDownload, labelDownload, enabled = hasSelection && !state.busy, onClick = { viewModel.saveToDownloads(selected) }),
                    BarAction(Icons.Outlined.FolderOpen, labelMove, enabled = editable, onClick = { viewModel.startMove(selected) }),
                    BarAction(Icons.Outlined.Delete, labelDelete, enabled = editable, onClick = { trashItems = selected }),
                )
            }
        }
    }
    PublishSelectionBar(barActions)

    val title = when {
        state.selectMode ->
            if (state.selection.isEmpty()) stringResource(R.string.select_items)
            else pluralString(R.plurals.selected_count, state.selection.size, state.selection.size)
        state.searching -> stringResource(R.string.files_search)
        inTrash -> stringResource(R.string.album_trash)
        state.tab == FilesTab.SHARED && state.folderId == null -> stringResource(R.string.files_tab_shared)
        state.folder != null -> state.folder!!.name
        else -> stringResource(R.string.files_title)
    }

    val openFile: (FileItem) -> Unit = { item -> viewModel.viewerRouteFor(item)?.let(onOpenFile) ?: viewModel.open(item) }
    val rowActions = RowActions(
        open = openFile,
        openWith = { viewModel.open(it) },
        share = { viewModel.share(it) },
        shareAsWorkspace = onShareAsWorkspace,
        download = { viewModel.saveToDownloads(listOf(it)) },
        rename = { renameItem = it },
        move = { viewModel.startMove(listOf(it)) },
        delete = { trashItems = listOf(it) },
        restore = { viewModel.restore(listOf(it)) },
        purge = { purgeItems = listOf(it) },
        details = { detailsItem = it },
    )

    val labelSelect = stringResource(R.string.action_select)
    val labelSort = stringResource(R.string.files_sort)
    val labelRefresh = stringResource(R.string.refresh)
    val labelEmptyTrash = stringResource(R.string.action_empty)
    val labelWorkspaces = stringResource(R.string.workspaces_title)
    val labelView = stringResource(if (state.grid) R.string.files_view_list else R.string.files_view_grid)

    OneUiPage(
        title = title,
        compactTitle = title,
        onBack = if (state.selectMode || !showBack) null else onBack,
        background = colors.background,
        navigation = if (state.selectMode) {
            {
                SelectAllToggle(
                    allSelected = shown.isNotEmpty() && state.selection.size >= shown.size,
                    onToggle = { if (state.selection.size >= shown.size) viewModel.deselectAll() else viewModel.selectAll() },
                )
            }
        } else {
            null
        },
        actions = {
            if (!state.selectMode) {
                if (state.canCreateHere) {
                    OneUiIconButton(Icons.Outlined.FileUpload, stringResource(R.string.files_upload), onClick = { picker.launch(arrayOf("*/*")) })
                    OneUiIconButton(Icons.Outlined.CreateNewFolder, stringResource(R.string.files_new_folder), onClick = { showNewFolder = true })
                }
                if (!inTrash) {
                    OneUiIconButton(Icons.Outlined.Search, stringResource(R.string.files_search), onClick = viewModel::startSearch)
                }
                OneUiOverflowMenu(
                    items = buildList {
                        add(BarMenuItem(labelSelect) { viewModel.startSelection() })
                        add(BarMenuItem(labelSort) { showSort = true })
                        add(BarMenuItem(labelView) { viewModel.setGrid(!state.grid) })
                        add(BarMenuItem(labelRefresh) { viewModel.refresh() })
                        if (!inTrash) add(BarMenuItem(labelWorkspaces) { onOpenWorkspaces() })
                        if (inTrash && state.items.isNotEmpty()) add(BarMenuItem(labelEmptyTrash) { confirmEmpty = true })
                    },
                    contentDescription = stringResource(R.string.cd_more_options),
                )
            }
        },
    ) {
        Column(Modifier.fillMaxSize()) {
            if (state.searching) {
                OneUiTextField(
                    value = state.query,
                    onValueChange = viewModel::setQuery,
                    placeholder = stringResource(R.string.files_search_hint),
                    modifier = Modifier.padding(horizontal = 16.dp, vertical = 6.dp),
                    keyboardOptions = KeyboardOptions(imeAction = ImeAction.Search),
                    keyboardActions = KeyboardActions(onSearch = { viewModel.refresh() }),
                    requestFocus = true,
                )
            } else if (!state.selectMode && state.folderId == null) {
                TabPills(state.tab, viewModel::setTab)
            } else if (state.folderId != null && !inTrash) {
                Breadcrumbs(
                    rootLabel = stringResource(if (state.tab == FilesTab.SHARED) R.string.files_tab_shared else R.string.files_title),
                    crumbs = state.crumbs.map { it.name },
                    onOpen = viewModel::openCrumb,
                )
            }
            if (state.showCreditFilter && !state.selectMode) {
                CreditFilterChip(active = state.creditOnly, onToggle = viewModel::setCreditOnly)
            }
            if (state.upload.active) {
                UploadCard(state.upload, viewModel::cancelUpload)
            }
            Box(Modifier.weight(1f).fillMaxWidth()) {
                val error = state.error
                when {
                    error != null && state.items.isEmpty() -> OneUiEmptyState(
                        icon = Icons.Outlined.Folder,
                        title = error.asString(),
                        modifier = Modifier.align(Alignment.Center),
                        action = { OneUiSecondaryButton(stringResource(R.string.retry), onClick = viewModel::refresh) },
                    )
                    state.creditOnly && shown.isEmpty() && !state.loading -> OneUiEmptyState(
                        icon = Icons.Outlined.Folder,
                        title = stringResource(R.string.files_credit_filter_empty),
                        message = stringResource(R.string.files_credit_filter_empty_hint),
                        modifier = Modifier.align(Alignment.Center),
                        action = { OneUiSecondaryButton(stringResource(R.string.files_credit_filter_clear), onClick = { viewModel.setCreditOnly(false) }) },
                    )
                    state.items.isEmpty() && !state.loading -> OneUiEmptyState(
                        icon = Icons.Outlined.Folder,
                        title = emptyTitle(state),
                        message = emptyMessage(state),
                        modifier = Modifier.align(Alignment.Center),
                    )
                    state.grid -> FileGrid(
                        state = state,
                        items = shown,
                        actions = rowActions,
                        bottomInset = bottomInset,
                        onClick = { item ->
                            when {
                                state.selectMode || inTrash -> viewModel.toggleSelection(item)
                                item.isFolder -> viewModel.openFolder(item)
                                else -> openFile(item)
                            }
                        },
                        onLongClick = { viewModel.toggleSelection(it) },
                    )
                    else -> LazyColumn(
                        Modifier.fillMaxSize().padding(horizontal = 16.dp),
                        contentPadding = PaddingValues(top = 8.dp, bottom = 16.dp + bottomInset),
                    ) {
                        itemsIndexed(shown, key = { _, item -> item.id }) { index, item ->
                            val first = index == 0
                            val last = index == shown.lastIndex
                            val radius = 26.dp
                            val shape = RoundedCornerShape(
                                topStart = if (first) radius else 0.dp,
                                topEnd = if (first) radius else 0.dp,
                                bottomStart = if (last) radius else 0.dp,
                                bottomEnd = if (last) radius else 0.dp,
                            )
                            Column(Modifier.fillMaxWidth().clip(shape).background(colors.card)) {
                                FileRow(
                                    item = item,
                                    state = state,
                                    selected = item.id in state.selection,
                                    actions = rowActions,
                                    onClick = {
                                        when {
                                            state.selectMode || inTrash -> viewModel.toggleSelection(item)
                                            item.isFolder -> viewModel.openFolder(item)
                                            else -> openFile(item)
                                        }
                                    },
                                    onLongClick = { viewModel.toggleSelection(item) },
                                )
                                if (!last) OneUiDivider(startIndent = 80.dp)
                            }
                        }
                    }
                }
                if (state.loading || state.busy) {
                    LinearProgressIndicator(Modifier.fillMaxWidth().align(Alignment.TopCenter), color = colors.control, trackColor = colors.divider)
                }
            }
        }
        SnackbarHost(snackbar, Modifier.align(Alignment.BottomCenter).padding(bottom = bottomInset))
    }

    // ---- Dialoge ----

    if (showNewFolder) {
        OneUiTextInputDialog(
            title = stringResource(R.string.files_new_folder),
            initial = "",
            placeholder = stringResource(R.string.files_folder_name),
            confirmLabel = stringResource(R.string.files_create),
            onDismiss = { showNewFolder = false },
            onConfirm = { showNewFolder = false; viewModel.createFolder(it) },
        )
    }
    renameItem?.let { item ->
        OneUiTextInputDialog(
            title = stringResource(R.string.files_rename),
            initial = item.name,
            placeholder = stringResource(R.string.files_name),
            confirmLabel = stringResource(R.string.save),
            onDismiss = { renameItem = null },
            onConfirm = { renameItem = null; viewModel.rename(item, it) },
        )
    }
    trashItems?.let { items ->
        OneUiDialog(
            title = pluralString(R.plurals.files_trash_confirm_title, items.size, items.size),
            message = stringResource(R.string.files_trash_confirm_text),
            onDismissRequest = { trashItems = null },
            actions = listOf(
                DialogAction(stringResource(R.string.cancel), { trashItems = null }),
                DialogAction(stringResource(R.string.confirm_trash_action), { trashItems = null; viewModel.trash(items) }, destructive = true),
            ),
        )
    }
    purgeItems?.let { items ->
        OneUiDialog(
            title = stringResource(R.string.purge_confirm_title),
            message = stringResource(R.string.purge_confirm_text),
            onDismissRequest = { purgeItems = null },
            actions = listOf(
                DialogAction(stringResource(R.string.cancel), { purgeItems = null }),
                DialogAction(stringResource(R.string.action_delete), { purgeItems = null; viewModel.purge(items) }, destructive = true),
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
    if (showSort) {
        OneUiDialog(
            title = stringResource(R.string.files_sort),
            onDismissRequest = { showSort = false },
            actions = listOf(DialogAction(stringResource(R.string.cancel), { showSort = false })),
            content = {
                listOf(
                    FileSortKey.NAME to R.string.files_sort_name,
                    FileSortKey.MODIFIED to R.string.files_sort_modified,
                    FileSortKey.SIZE to R.string.files_sort_size,
                ).forEach { (key, label) ->
                    OneUiChoiceRow(
                        label = stringResource(label),
                        selected = state.sortKey == key,
                        onClick = { viewModel.setSort(key, state.descending) },
                    )
                }
                OneUiSwitchRow(
                    title = stringResource(R.string.files_sort_descending),
                    checked = state.descending,
                    onCheckedChange = { viewModel.setSort(state.sortKey, it) },
                )
            },
        )
    }
    state.move?.let { move ->
        MoveDialog(
            move = move,
            onUp = viewModel::moveUp,
            onOpen = viewModel::browseMove,
            onHere = viewModel::moveHere,
            onCancel = viewModel::cancelMove,
        )
    }
    state.download?.let { download -> DownloadProgressDialog(download, onCancel = viewModel::cancelDownload) }
    detailsItem?.let { item -> FileDetailsDialog(item, onDismiss = { detailsItem = null }) }
}

@Composable
private fun emptyTitle(state: FilesUiState): String = when {
    state.searching -> stringResource(if (state.query.isBlank()) R.string.files_search_hint else R.string.files_no_results)
    state.tab == FilesTab.TRASH -> stringResource(R.string.trash_empty)
    state.tab == FilesTab.SHARED && state.folderId == null -> stringResource(R.string.files_shared_empty)
    else -> stringResource(R.string.files_empty)
}

@Composable
private fun emptyMessage(state: FilesUiState): String? = when {
    state.searching -> null
    state.tab == FilesTab.MINE && state.canCreateHere -> stringResource(R.string.files_empty_hint)
    state.tab == FilesTab.SHARED && state.folderId == null -> stringResource(R.string.files_shared_empty_hint)
    else -> null
}

/** Reiter „Meine Dateien“ · „Für mich freigegeben“ · „Papierkorb“. */
@Composable
private fun TabPills(selected: FilesTab, onSelect: (FilesTab) -> Unit) {
    val colors = OneUi.colors
    Row(
        Modifier.fillMaxWidth().horizontalScroll(rememberScrollState()).padding(horizontal = 16.dp, vertical = 6.dp),
        horizontalArrangement = Arrangement.spacedBy(8.dp),
    ) {
        listOf(
            FilesTab.MINE to R.string.files_tab_mine,
            FilesTab.SHARED to R.string.files_tab_shared,
            FilesTab.TRASH to R.string.album_trash,
        ).forEach { (tab, label) ->
            val isSelected = tab == selected
            Box(
                Modifier
                    .clip(CircleShape)
                    .background(if (isSelected) colors.control else colors.card)
                    .selectable(selected = isSelected, role = Role.Tab, onClick = { onSelect(tab) })
                    .defaultMinSize(minHeight = 40.dp)
                    .padding(horizontal = 16.dp, vertical = 8.dp),
                contentAlignment = Alignment.Center,
            ) {
                Text(
                    stringResource(label),
                    style = OneUiText.Button,
                    color = if (isSelected) Color.White else colors.onBackground,
                )
            }
        }
    }
}

/** Brotkrumen: „Meine Dateien › Belege › 2026“; alle außer dem letzten sind antippbar. */
@Composable
internal fun Breadcrumbs(rootLabel: String, crumbs: List<String>, onOpen: (Int) -> Unit) {
    val colors = OneUi.colors
    Row(
        Modifier.fillMaxWidth().horizontalScroll(rememberScrollState()).padding(horizontal = 16.dp, vertical = 4.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        val rootIsLast = crumbs.isEmpty()
        Crumb(rootLabel, isLast = rootIsLast, onClick = { onOpen(-1) })
        crumbs.forEachIndexed { index, name ->
            Text("›", style = OneUiText.ListSecondary, color = colors.secondary, modifier = Modifier.padding(horizontal = 2.dp))
            Crumb(name, isLast = index == crumbs.lastIndex, onClick = { onOpen(index) })
        }
    }
}

@Composable
private fun Crumb(text: String, isLast: Boolean, onClick: () -> Unit) {
    val colors = OneUi.colors
    Text(
        text,
        style = OneUiText.ListSecondary,
        color = if (isLast) colors.onBackground else colors.accent,
        fontWeight = if (isLast) FontWeight.SemiBold else FontWeight.Normal,
        maxLines = 1,
        overflow = TextOverflow.Ellipsis,
        modifier = Modifier
            .widthIn(max = 200.dp)
            .clip(RoundedCornerShape(12.dp))
            .clickable(enabled = !isLast, role = Role.Button, onClick = onClick)
            .padding(horizontal = 8.dp, vertical = 8.dp),
    )
}

/** Fortschritt der laufenden Uploads. */
@Composable
private fun UploadCard(upload: FileUploadState, onCancel: () -> Unit) {
    val colors = OneUi.colors
    val finished = upload.done + upload.failed
    val fraction = if (upload.currentSize > 0) (upload.currentBytes.toFloat() / upload.currentSize).coerceIn(0f, 1f) else 0f
    Column(
        Modifier
            .fillMaxWidth()
            .padding(horizontal = 16.dp, vertical = 6.dp)
            .clip(RoundedCornerShape(20.dp))
            .background(colors.card)
            .padding(start = 20.dp, end = 8.dp, top = 12.dp, bottom = 4.dp),
    ) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Column(Modifier.weight(1f)) {
                Text(
                    stringResource(R.string.files_uploading, (finished + 1).coerceAtMost(upload.total), upload.total),
                    style = OneUiText.Section,
                    color = colors.secondary,
                )
                upload.currentName?.let {
                    Text(it, style = OneUiText.ListTitle, maxLines = 1, overflow = TextOverflow.Ellipsis, modifier = Modifier.padding(top = 2.dp))
                }
            }
            OneUiTextButton(stringResource(R.string.cancel), onClick = onCancel)
        }
        LinearProgressIndicator(
            progress = { fraction },
            modifier = Modifier.fillMaxWidth().padding(end = 12.dp, bottom = 12.dp, top = 6.dp).height(4.dp).clip(RoundedCornerShape(2.dp)),
            color = colors.control,
            trackColor = colors.divider,
            drawStopIndicator = {},
            gapSize = 0.dp,
        )
    }
}

private fun iconFor(kind: FileKind): ImageVector = when (kind) {
    FileKind.FOLDER -> Icons.Outlined.Folder
    FileKind.IMAGE -> Icons.Outlined.Image
    FileKind.VIDEO -> Icons.Outlined.Movie
    FileKind.AUDIO -> Icons.Outlined.MusicNote
    FileKind.DOCUMENT -> Icons.Outlined.Description
    FileKind.ARCHIVE -> Icons.Outlined.Archive
    FileKind.OTHER -> Icons.AutoMirrored.Outlined.InsertDriveFile
}

/** Eine Zeile der Dateiliste: Symbol (bzw. Auswahlkreis), Name, Zusatzzeile, ⋮-Menü. */
@Composable
private fun FileRow(
    item: FileItem,
    state: FilesUiState,
    selected: Boolean,
    actions: RowActions,
    onClick: () -> Unit,
    onLongClick: () -> Unit,
) {
    val colors = OneUi.colors
    val menu = fileMenu(item, state.tab == FilesTab.TRASH, actions)
    Row(
        Modifier
            .fillMaxWidth()
            .combinedClickable(role = Role.Button, onClick = onClick, onLongClick = onLongClick)
            .defaultMinSize(minHeight = 64.dp)
            .padding(start = 16.dp, end = 4.dp, top = 8.dp, bottom = 8.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Box(Modifier.size(48.dp), contentAlignment = Alignment.Center) {
            if (state.selectMode) {
                SelectionCircle(selected = selected, size = 26.dp, outline = colors.inactive, onTile = false)
            } else {
                FileRowLeading(item, iconFor(item.kind), if (item.isFolder) colors.control else colors.secondary)
            }
        }
        Spacer(Modifier.width(12.dp))
        Column(Modifier.weight(1f)) {
            Text(item.name, style = OneUiText.ListTitle, maxLines = 1, overflow = TextOverflow.Ellipsis)
            Text(
                rowSubtitle(item, state),
                style = OneUiText.ListSecondary,
                color = colors.secondary,
                maxLines = 1,
                overflow = TextOverflow.Ellipsis,
                modifier = Modifier.padding(top = 2.dp),
            )
            FileCreditLine(item, Modifier.padding(top = 3.dp))
        }
        if (!state.selectMode) {
            OneUiOverflowMenu(items = menu, contentDescription = stringResource(R.string.cd_more_options))
        } else {
            Spacer(Modifier.width(12.dp))
        }
    }
}

/** Einträge des ⋮-Menüs einer Datei bzw. eines Ordners (Liste und Raster). */
@Composable
private fun fileMenu(item: FileItem, inTrash: Boolean, actions: RowActions): List<BarMenuItem> {
    val labelOpen = stringResource(R.string.files_open)
    val labelOpenWith = stringResource(R.string.files_open_with)
    val labelShare = stringResource(R.string.action_share)
    val labelDownload = stringResource(R.string.files_download)
    val labelRename = stringResource(R.string.files_rename)
    val labelMove = stringResource(R.string.files_move)
    val labelDelete = stringResource(R.string.action_delete)
    val labelRestore = stringResource(R.string.action_restore)
    val labelPurge = stringResource(R.string.action_purge)
    val labelShareWorkspace = stringResource(R.string.workspaces_share_folder)
    val labelDetails = stringResource(R.string.action_details)
    return buildList {
        if (inTrash) {
            add(BarMenuItem(labelRestore) { actions.restore(item) })
            add(BarMenuItem(labelPurge) { actions.purge(item) })
        } else {
            if (!item.isFolder) {
                add(BarMenuItem(labelOpen) { actions.open(item) })
                // Mit Vorschau öffnet „Öffnen“ die Einzelansicht – eine andere App bleibt erreichbar
                if (FilePreviewRules.viewKind(item) != null) add(BarMenuItem(labelOpenWith) { actions.openWith(item) })
                add(BarMenuItem(labelShare) { actions.share(item) })
            }
            add(BarMenuItem(labelDownload) { actions.download(item) })
            // Nur eigene Ordner (nicht über eine Freigabe sichtbare) können Zielordner eines Workspace sein
            if (item.isFolder && item.role == "owner") {
                add(BarMenuItem(labelShareWorkspace) { actions.shareAsWorkspace(item) })
            }
            if (item.canEdit) {
                add(BarMenuItem(labelRename) { actions.rename(item) })
                add(BarMenuItem(labelMove) { actions.move(item) })
                add(BarMenuItem(labelDelete) { actions.delete(item) })
            }
        }
        if (!item.isFolder) add(BarMenuItem(labelDetails) { actions.details(item) })
    }
}

/** Raster mit Vorschaubildern (Ordner vor Dateien, wie die Liste). */
@Composable
private fun FileGrid(
    state: FilesUiState,
    items: List<FileItem>,
    actions: RowActions,
    bottomInset: androidx.compose.ui.unit.Dp,
    onClick: (FileItem) -> Unit,
    onLongClick: (FileItem) -> Unit,
) {
    val colors = OneUi.colors
    val inTrash = state.tab == FilesTab.TRASH
    LazyVerticalGrid(
        columns = GridCells.Adaptive(minSize = 104.dp),
        modifier = Modifier.fillMaxSize().padding(horizontal = 12.dp),
        contentPadding = PaddingValues(top = 8.dp, bottom = 16.dp + bottomInset),
    ) {
        gridItems(items, key = { it.id }) { item ->
            FileGridTile(
                item = item,
                icon = iconFor(item.kind),
                iconTint = if (item.isFolder) colors.control else colors.secondary,
                selectMode = state.selectMode,
                selected = item.id in state.selection,
                menu = fileMenu(item, inTrash, actions),
                onClick = { onClick(item) },
                onLongClick = { onLongClick(item) },
            )
        }
    }
}

@Composable
private fun rowSubtitle(item: FileItem, state: FilesUiState): String {
    val date = (item.modifiedAt ?: item.updatedAt)?.let { DateFormat.getDateInstance(DateFormat.MEDIUM).format(Date(it)) }
    val purge = item.purgeAt
    return when {
        state.tab == FilesTab.TRASH && purge != null -> {
            val days = (((purge - System.currentTimeMillis()) + DAY_MILLIS - 1) / DAY_MILLIS).toInt().coerceAtLeast(0)
            pluralString(R.plurals.trash_purge_in_days, days, days)
        }
        state.searching && !item.path.isNullOrBlank() -> item.path.orEmpty()
        state.tab == FilesTab.SHARED && state.folderId == null && !item.sharedBy.isNullOrBlank() ->
            stringResource(R.string.files_shared_by, item.sharedBy.orEmpty())
        item.isFolder -> listOfNotNull(
            item.childCount?.let { pluralString(R.plurals.count_items, it, it.toString()) },
            date,
        ).joinToString(" · ")
        else -> {
            // Videos mit bekannter Dauer: „1:23 · 45 MB · Datum“
            val duration = FilePreviewRules.badges(item).durationMs?.let { formatDuration(it) }?.takeIf { it.isNotEmpty() }
            listOfNotNull(duration, formatBytes(item.size), date).joinToString(" · ")
        }
    }
}

private const val DAY_MILLIS = 86_400_000L

/** Zielordner wählen: Unterordner durchblättern, „Hierher verschieben“. */
@Composable
private fun MoveDialog(
    move: MoveUi,
    onUp: () -> Unit,
    onOpen: (String) -> Unit,
    onHere: () -> Unit,
    onCancel: () -> Unit,
) {
    FolderPickerDialog(
        picker = move,
        title = stringResource(R.string.files_move_to),
        confirmLabel = stringResource(R.string.files_move_here),
        allowRoot = true,
        onUp = onUp,
        onOpen = onOpen,
        onConfirm = onHere,
        onCancel = onCancel,
    )
}

/**
 * Ordnerauswahl (Verschieben, Zielordner eines Workspace): Unterordner durchblättern, „eine Ebene hinauf“ und den
 * geöffneten Ordner übernehmen. Ohne [allowRoot] lässt sich „Meine Dateien“ selbst nicht wählen.
 */
@Composable
internal fun FolderPickerDialog(
    picker: MoveUi,
    title: String,
    confirmLabel: String,
    allowRoot: Boolean,
    onUp: () -> Unit,
    onOpen: (String) -> Unit,
    onConfirm: () -> Unit,
    onCancel: () -> Unit,
) {
    val colors = OneUi.colors
    val where = if (picker.crumbs.isEmpty()) stringResource(R.string.files_title) else picker.crumbs.joinToString(" › ") { it.name }
    val canConfirm = allowRoot || picker.folderId != null
    OneUiDialog(
        title = title,
        message = where,
        onDismissRequest = onCancel,
        actions = buildList {
            add(DialogAction(stringResource(R.string.cancel), onCancel))
            if (canConfirm) add(DialogAction(confirmLabel, onConfirm, emphasized = true))
        },
        content = {
            if (picker.loading) {
                LinearProgressIndicator(Modifier.fillMaxWidth().padding(vertical = 12.dp), color = colors.control, trackColor = colors.divider)
            }
            picker.error?.let { Text(it.asString(), style = OneUiText.ListSecondary, color = colors.danger, modifier = Modifier.padding(vertical = 8.dp)) }
            if (picker.folderId != null) {
                OneUiListRow(
                    title = stringResource(R.string.files_level_up),
                    leading = { OneUiRowIcon(Icons.AutoMirrored.Filled.ArrowBack) },
                    onClick = onUp,
                )
            }
            picker.folders.take(MAX_MOVE_FOLDERS).forEach { folder ->
                OneUiListRow(
                    title = folder.name,
                    leading = { OneUiRowIcon(Icons.Outlined.Folder, tint = colors.control) },
                    onClick = { onOpen(folder.id) },
                )
            }
        },
    )
}

private const val MAX_MOVE_FOLDERS = 100
