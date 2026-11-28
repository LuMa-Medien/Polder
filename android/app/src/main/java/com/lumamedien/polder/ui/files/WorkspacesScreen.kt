package com.lumamedien.polder.ui.files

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
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.Add
import androidx.compose.material.icons.outlined.FolderOpen
import androidx.compose.material.icons.outlined.Public
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.hilt.navigation.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.lumamedien.polder.R
import com.lumamedien.polder.data.workspaces.Workspace
import com.lumamedien.polder.ui.common.UiEventHandler
import com.lumamedien.polder.ui.common.asString
import com.lumamedien.polder.ui.oneui.BarMenuItem
import com.lumamedien.polder.ui.oneui.DialogAction
import com.lumamedien.polder.ui.oneui.OneUi
import com.lumamedien.polder.ui.oneui.OneUiChoiceRow
import com.lumamedien.polder.ui.oneui.OneUiDialog
import com.lumamedien.polder.ui.oneui.OneUiDivider
import com.lumamedien.polder.ui.oneui.OneUiEmptyState
import com.lumamedien.polder.ui.oneui.OneUiIconButton
import com.lumamedien.polder.ui.oneui.OneUiOverflowMenu
import com.lumamedien.polder.ui.oneui.OneUiPage
import com.lumamedien.polder.ui.oneui.OneUiPrimaryButton
import com.lumamedien.polder.ui.oneui.OneUiRowIcon
import com.lumamedien.polder.ui.oneui.OneUiSecondaryButton
import com.lumamedien.polder.ui.oneui.OneUiText
import com.lumamedien.polder.ui.oneui.pluralString

/**
 * Workspaces (docs/API.md „Workspaces“): Ordner, zu denen es öffentliche Links gibt – Gäste laden ohne Konto hoch
 * oder sehen sich den Inhalt an. Liste, anlegen (neuer Ordner unter „/Workspaces“ oder vorhandener eigener Ordner),
 * umbenennen, löschen (der Ordner bleibt). Antippen → Links und Aktivität.
 */
@Composable
fun WorkspacesScreen(
    onBack: () -> Unit,
    onOpenWorkspace: (String) -> Unit,
    viewModel: WorkspacesViewModel = hiltViewModel(),
) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val colors = OneUi.colors
    val snackbar = remember { SnackbarHostState() }
    UiEventHandler(viewModel.events, snackbar, onSystemRequestResult = {})
    val open by rememberUpdatedState(onOpenWorkspace)
    LaunchedEffect(viewModel) { viewModel.openDetail.collect { open(it) } }
    val bottomInset = WindowInsets.navigationBars.asPaddingValues().calculateBottomPadding()

    var renameItem by remember { mutableStateOf<Workspace?>(null) }
    var deleteItem by remember { mutableStateOf<Workspace?>(null) }
    val labelRefresh = stringResource(R.string.refresh)

    OneUiPage(
        title = stringResource(R.string.workspaces_title),
        onBack = onBack,
        background = colors.background,
        actions = {
            OneUiIconButton(Icons.Outlined.Add, stringResource(R.string.workspaces_new), onClick = viewModel::startCreate)
            OneUiOverflowMenu(
                items = listOf(BarMenuItem(labelRefresh) { viewModel.refresh() }),
                contentDescription = stringResource(R.string.cd_more_options),
            )
        },
    ) {
        Box(Modifier.fillMaxSize()) {
            val error = state.error
            when {
                error != null && state.items.isEmpty() -> OneUiEmptyState(
                    icon = Icons.Outlined.Public,
                    title = error.asString(),
                    modifier = Modifier.align(Alignment.Center),
                    action = { OneUiSecondaryButton(stringResource(R.string.retry), onClick = viewModel::refresh) },
                )
                state.items.isEmpty() && !state.loading -> OneUiEmptyState(
                    icon = Icons.Outlined.Public,
                    title = stringResource(R.string.workspaces_empty),
                    message = stringResource(R.string.workspaces_empty_hint),
                    modifier = Modifier.align(Alignment.Center),
                    action = { OneUiPrimaryButton(stringResource(R.string.workspaces_new), onClick = viewModel::startCreate) },
                )
                else -> LazyColumn(
                    Modifier.fillMaxSize().padding(horizontal = 16.dp),
                    contentPadding = PaddingValues(top = 8.dp, bottom = 16.dp + bottomInset),
                ) {
                    item(key = "intro") {
                        Text(
                            stringResource(R.string.workspaces_intro),
                            style = OneUiText.ListSecondary,
                            color = colors.secondary,
                            modifier = Modifier.padding(start = 4.dp, end = 4.dp, bottom = 12.dp),
                        )
                    }
                    itemsIndexed(state.items, key = { _, item -> item.id }) { index, item ->
                        val first = index == 0
                        val last = index == state.items.lastIndex
                        val radius = 26.dp
                        val shape = RoundedCornerShape(
                            topStart = if (first) radius else 0.dp,
                            topEnd = if (first) radius else 0.dp,
                            bottomStart = if (last) radius else 0.dp,
                            bottomEnd = if (last) radius else 0.dp,
                        )
                        Column(Modifier.fillMaxWidth().clip(shape).background(colors.card)) {
                            WorkspaceRow(
                                workspace = item,
                                onClick = { onOpenWorkspace(item.id) },
                                onRename = { renameItem = item },
                                onDelete = { deleteItem = item },
                            )
                            if (!last) OneUiDivider(startIndent = 80.dp)
                        }
                    }
                }
            }
            if (state.loading || state.busy) {
                LinearProgressIndicator(Modifier.fillMaxWidth().align(Alignment.TopCenter), color = colors.control, trackColor = colors.divider)
            }
            SnackbarHost(snackbar, Modifier.align(Alignment.BottomCenter).padding(bottom = bottomInset))
        }
    }

    // ---- Dialoge ----

    val picker = state.picker
    val create = state.create
    if (picker != null) {
        FolderPickerDialog(
            picker = picker,
            title = stringResource(R.string.workspaces_pick_folder),
            confirmLabel = stringResource(R.string.workspaces_pick_here),
            allowRoot = false,
            onUp = viewModel::pickerUp,
            onOpen = viewModel::browse,
            onConfirm = viewModel::pickHere,
            onCancel = viewModel::cancelPicker,
        )
    } else if (create != null) {
        CreateWorkspaceDialog(
            create = create,
            onName = viewModel::setCreateName,
            onUseExisting = viewModel::setUseExisting,
            onPickFolder = viewModel::openPicker,
            onConfirm = viewModel::create,
            onDismiss = viewModel::cancelCreate,
        )
    }
    renameItem?.let { item ->
        OneUiTextInputDialog(
            title = stringResource(R.string.workspaces_rename),
            message = stringResource(R.string.workspaces_rename_hint),
            initial = item.name,
            placeholder = stringResource(R.string.workspaces_name),
            confirmLabel = stringResource(R.string.save),
            onDismiss = { renameItem = null },
            onConfirm = { renameItem = null; viewModel.rename(item, it) },
        )
    }
    deleteItem?.let { item ->
        OneUiDialog(
            title = stringResource(R.string.workspaces_delete_title, item.name),
            message = stringResource(R.string.workspaces_delete_text),
            onDismissRequest = { deleteItem = null },
            actions = listOf(
                DialogAction(stringResource(R.string.cancel), { deleteItem = null }),
                DialogAction(stringResource(R.string.action_delete), { deleteItem = null; viewModel.delete(item) }, destructive = true),
            ),
        )
    }
}

/** Eine Zeile: Name, Zielordner (oder Hinweis „Ordner gelöscht“), Zahl der aktiven Links; ⋮ → Umbenennen, Löschen. */
@Composable
private fun WorkspaceRow(
    workspace: Workspace,
    onClick: () -> Unit,
    onRename: () -> Unit,
    onDelete: () -> Unit,
) {
    val colors = OneUi.colors
    val labelRename = stringResource(R.string.workspaces_rename)
    val labelDelete = stringResource(R.string.action_delete)
    val links = if (workspace.activeLinks == 0) {
        stringResource(R.string.workspaces_no_active_links)
    } else {
        pluralString(R.plurals.workspaces_active_links, workspace.activeLinks, workspace.activeLinks)
    }
    val folder = if (workspace.folderMissing) stringResource(R.string.workspaces_folder_missing_short) else workspace.folderPath ?: workspace.folderName.orEmpty()
    Row(
        Modifier
            .fillMaxWidth()
            .clickable(role = Role.Button, onClick = onClick)
            .defaultMinSize(minHeight = 64.dp)
            .padding(start = 16.dp, end = 4.dp, top = 8.dp, bottom = 8.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Box(Modifier.size(48.dp), contentAlignment = Alignment.Center) {
            OneUiRowIcon(Icons.Outlined.Public, tint = if (workspace.folderMissing) colors.secondary else colors.control)
        }
        Spacer(Modifier.width(12.dp))
        Column(Modifier.weight(1f)) {
            Text(workspace.name, style = OneUiText.ListTitle, maxLines = 1, overflow = TextOverflow.Ellipsis)
            Text(
                folder,
                style = OneUiText.ListSecondary,
                color = if (workspace.folderMissing) colors.danger else colors.secondary,
                maxLines = 1,
                overflow = TextOverflow.Ellipsis,
                modifier = Modifier.padding(top = 2.dp),
            )
            Text(links, style = OneUiText.Caption, color = colors.secondary, modifier = Modifier.padding(top = 2.dp))
        }
        OneUiOverflowMenu(
            items = listOf(BarMenuItem(labelRename, onRename), BarMenuItem(labelDelete, onDelete)),
            contentDescription = stringResource(R.string.cd_more_options),
        )
    }
}

/** „Neuer Workspace“: Name und Zielordner – neu unter „/Workspaces/<Name>“ oder ein vorhandener eigener Ordner. */
@Composable
private fun CreateWorkspaceDialog(
    create: CreateWorkspaceUi,
    onName: (String) -> Unit,
    onUseExisting: (Boolean) -> Unit,
    onPickFolder: () -> Unit,
    onConfirm: () -> Unit,
    onDismiss: () -> Unit,
) {
    val colors = OneUi.colors
    OneUiDialog(
        title = stringResource(R.string.workspaces_new),
        onDismissRequest = onDismiss,
        actions = listOf(
            DialogAction(stringResource(R.string.cancel), onDismiss),
            DialogAction(stringResource(R.string.files_create), onConfirm, emphasized = true),
        ),
        content = {
            OneUiTextField(
                value = create.name,
                onValueChange = onName,
                placeholder = stringResource(R.string.workspaces_name_placeholder),
                requestFocus = create.name.isEmpty(),
            )
            Text(
                stringResource(R.string.workspaces_target_folder),
                style = OneUiText.Section,
                color = colors.secondary,
                modifier = Modifier.padding(top = 16.dp, bottom = 4.dp),
            )
            OneUiChoiceRow(
                label = stringResource(R.string.workspaces_folder_new),
                selected = !create.useExisting,
                onClick = { onUseExisting(false) },
            )
            Text(
                stringResource(R.string.workspaces_folder_new_hint, create.name.trim().ifEmpty { "…" }),
                style = OneUiText.Caption,
                color = colors.secondary,
                modifier = Modifier.padding(start = 4.dp, bottom = 4.dp),
            )
            OneUiChoiceRow(
                label = stringResource(R.string.workspaces_folder_existing),
                selected = create.useExisting,
                onClick = { if (create.useExisting) onPickFolder() else onUseExisting(true) },
            )
            if (create.useExisting && create.folderLabel != null) {
                Row(
                    Modifier
                        .fillMaxWidth()
                        .clip(RoundedCornerShape(16.dp))
                        .clickable(role = Role.Button, onClick = onPickFolder)
                        .padding(horizontal = 4.dp, vertical = 8.dp),
                    verticalAlignment = Alignment.CenterVertically,
                ) {
                    OneUiRowIcon(Icons.Outlined.FolderOpen, tint = colors.control)
                    Spacer(Modifier.width(12.dp))
                    Text(create.folderLabel, style = OneUiText.ListSecondary, color = colors.accent, modifier = Modifier.weight(1f))
                    Text(stringResource(R.string.workspaces_change), style = OneUiText.Button, color = colors.accent)
                }
            }
            if (create.saving) {
                LinearProgressIndicator(Modifier.fillMaxWidth().padding(top = 12.dp), color = colors.control, trackColor = colors.divider)
            }
            create.error?.let {
                Text(it.asString(), style = OneUiText.ListSecondary, color = colors.danger, modifier = Modifier.padding(top = 8.dp))
            }
        },
    )
}
