package com.lumamedien.polder.ui.files

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.asPaddingValues
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.navigationBars
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.Archive
import androidx.compose.material.icons.outlined.FileDownload
import androidx.compose.material.icons.outlined.FileUpload
import androidx.compose.material.icons.outlined.Folder
import androidx.compose.material.icons.outlined.FolderOff
import androidx.compose.material.icons.outlined.History
import androidx.compose.material.icons.outlined.Lock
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
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.hilt.navigation.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.lumamedien.polder.R
import com.lumamedien.polder.data.workspaces.ActivityAction
import com.lumamedien.polder.data.workspaces.LinkStatus
import com.lumamedien.polder.data.workspaces.WorkspaceActivity
import com.lumamedien.polder.data.workspaces.WorkspaceLink
import com.lumamedien.polder.data.workspaces.WorkspaceRules
import com.lumamedien.polder.data.workspaces.WorkspaceStats
import com.lumamedien.polder.ui.common.UiEventHandler
import com.lumamedien.polder.ui.common.asString
import com.lumamedien.polder.ui.common.formatBytes
import com.lumamedien.polder.ui.oneui.BarMenuItem
import com.lumamedien.polder.ui.oneui.DialogAction
import com.lumamedien.polder.ui.oneui.OneUi
import com.lumamedien.polder.ui.oneui.OneUiDialog
import com.lumamedien.polder.ui.oneui.OneUiDivider
import com.lumamedien.polder.ui.oneui.OneUiEmptyState
import com.lumamedien.polder.ui.oneui.OneUiListRow
import com.lumamedien.polder.ui.oneui.OneUiOverflowMenu
import com.lumamedien.polder.ui.oneui.OneUiPage
import com.lumamedien.polder.ui.oneui.OneUiPrimaryButton
import com.lumamedien.polder.ui.oneui.OneUiRowIcon
import com.lumamedien.polder.ui.oneui.OneUiSecondaryButton
import com.lumamedien.polder.ui.oneui.OneUiSectionTitle
import com.lumamedien.polder.ui.oneui.OneUiSwitchRow
import com.lumamedien.polder.ui.oneui.OneUiText
import com.lumamedien.polder.ui.oneui.OneUiTextButton
import com.lumamedien.polder.ui.oneui.RoundedListGroup
import com.lumamedien.polder.ui.oneui.pluralString
import java.text.DateFormat
import java.util.Date

/** Aktionen einer Link-Karte. */
private class LinkActions(
    val copy: (WorkspaceLink) -> Unit,
    val share: (WorkspaceLink) -> Unit,
    val open: (WorkspaceLink) -> Unit,
    val setAccess: (WorkspaceLink, Boolean, Boolean) -> Unit,
    val password: (WorkspaceLink) -> Unit,
    val expiry: (WorkspaceLink) -> Unit,
    val maxSize: (WorkspaceLink) -> Unit,
    val setAttribution: (WorkspaceLink, Boolean) -> Unit,
    val usageRights: (WorkspaceLink) -> Unit,
    val rename: (WorkspaceLink) -> Unit,
    val revoke: (WorkspaceLink) -> Unit,
)

/**
 * Detail eines Workspace: Zielordner, Statistik, Links (je Link Hochladen/Ansehen, Passwort, Ablaufdatum,
 * max. Dateigröße, Urhebernennung, Nutzungsrecht, Kopieren/Teilen/im Browser öffnen, Widerrufen) und die Aktivität
 * der letzten 90 Tage.
 */
@Composable
fun WorkspaceDetailScreen(onBack: () -> Unit, viewModel: WorkspaceDetailViewModel = hiltViewModel()) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val colors = OneUi.colors
    val snackbar = remember { SnackbarHostState() }
    UiEventHandler(viewModel.events, snackbar, onSystemRequestResult = {}, onClose = onBack)
    val bottomInset = WindowInsets.navigationBars.asPaddingValues().calculateBottomPadding()
    val now = System.currentTimeMillis()

    var renameWorkspace by remember { mutableStateOf(false) }
    var deleteWorkspace by remember { mutableStateOf(false) }
    var passwordFor by remember { mutableStateOf<WorkspaceLink?>(null) }
    var expiryFor by remember { mutableStateOf<WorkspaceLink?>(null) }
    var sizeFor by remember { mutableStateOf<WorkspaceLink?>(null) }
    var usageRightsFor by remember { mutableStateOf<WorkspaceLink?>(null) }
    var renameLinkFor by remember { mutableStateOf<WorkspaceLink?>(null) }
    var revokeFor by remember { mutableStateOf<WorkspaceLink?>(null) }

    val workspace = state.workspace
    val labelRename = stringResource(R.string.workspaces_rename)
    val labelRefresh = stringResource(R.string.refresh)
    val labelDelete = stringResource(R.string.workspaces_delete)
    val actions = LinkActions(
        copy = viewModel::copy,
        share = viewModel::share,
        open = viewModel::openInBrowser,
        setAccess = viewModel::setAccess,
        password = { passwordFor = it },
        expiry = { expiryFor = it },
        maxSize = { sizeFor = it },
        setAttribution = viewModel::setAttribution,
        usageRights = { usageRightsFor = it },
        rename = { renameLinkFor = it },
        revoke = { revokeFor = it },
    )

    OneUiPage(
        title = workspace?.name ?: stringResource(R.string.workspaces_title),
        onBack = onBack,
        background = colors.background,
        actions = {
            OneUiOverflowMenu(
                items = buildList {
                    if (workspace != null) add(BarMenuItem(labelRename) { renameWorkspace = true })
                    add(BarMenuItem(labelRefresh) { viewModel.refresh() })
                    if (workspace != null) add(BarMenuItem(labelDelete) { deleteWorkspace = true })
                },
                contentDescription = stringResource(R.string.cd_more_options),
            )
        },
    ) {
        Box(Modifier.fillMaxSize()) {
            val error = state.error
            when {
                error != null && workspace == null -> OneUiEmptyState(
                    icon = Icons.Outlined.Folder,
                    title = error.asString(),
                    modifier = Modifier.align(Alignment.Center),
                    action = { OneUiSecondaryButton(stringResource(R.string.retry), onClick = viewModel::refresh) },
                )
                workspace == null -> Unit
                else -> LazyColumn(
                    Modifier.fillMaxSize().padding(horizontal = 16.dp),
                    contentPadding = PaddingValues(top = 8.dp, bottom = 16.dp + bottomInset),
                ) {
                    item(key = "folder") {
                        RoundedListGroup {
                            if (workspace.folderMissing) {
                                OneUiListRow(
                                    title = stringResource(R.string.workspaces_folder_missing),
                                    subtitle = stringResource(R.string.workspaces_folder_missing_hint),
                                    titleColor = colors.danger,
                                    leading = { OneUiRowIcon(Icons.Outlined.FolderOff, tint = colors.danger) },
                                )
                            } else {
                                OneUiListRow(
                                    title = workspace.folderPath ?: workspace.folderName.orEmpty(),
                                    subtitle = stringResource(R.string.workspaces_folder_hint),
                                    leading = { OneUiRowIcon(Icons.Outlined.Folder, tint = colors.control) },
                                )
                            }
                        }
                    }
                    item(key = "stats") {
                        OneUiSectionTitle(stringResource(R.string.workspaces_stats))
                        StatsGroup(WorkspaceStats.of(state.links, now))
                    }
                    item(key = "links_header") {
                        Row(
                            Modifier.fillMaxWidth(),
                            verticalAlignment = Alignment.CenterVertically,
                        ) {
                            OneUiSectionTitle(stringResource(R.string.workspaces_links), Modifier.weight(1f))
                            OneUiPrimaryButton(
                                stringResource(R.string.workspaces_link_new),
                                onClick = viewModel::startCreateLink,
                                enabled = !workspace.folderMissing && !state.busy,
                                modifier = Modifier.padding(top = 14.dp),
                            )
                        }
                    }
                    val active = state.activeLinks
                    if (active.isEmpty()) {
                        item(key = "links_empty") {
                            Text(
                                stringResource(R.string.workspaces_links_empty),
                                style = OneUiText.ListSecondary,
                                color = colors.secondary,
                                modifier = Modifier.padding(horizontal = 20.dp, vertical = 8.dp),
                            )
                        }
                    }
                    items(active, key = { "link_" + it.id }) { link ->
                        LinkCard(link, now, enabled = !state.busy && !workspace.folderMissing, actions = actions)
                    }
                    val revoked = state.revokedLinks
                    if (revoked.isNotEmpty()) {
                        item(key = "revoked") {
                            OneUiSectionTitle(stringResource(R.string.workspaces_links_revoked))
                            RoundedListGroup {
                                revoked.forEachIndexed { index, link ->
                                    if (index > 0) OneUiDivider()
                                    OneUiListRow(
                                        title = link.label,
                                        subtitle = listOfNotNull(
                                            link.revokedAt?.let { stringResource(R.string.workspaces_revoked_at, formatDate(it)) },
                                            uploadSummary(link.uploadCount, link.uploadBytes),
                                        ).joinToString(" · "),
                                        titleColor = colors.secondary,
                                    )
                                }
                            }
                        }
                    }
                    item(key = "activity_header") {
                        OneUiSectionTitle(stringResource(R.string.workspaces_activity))
                    }
                    item(key = "activity") {
                        ActivityGroup(state.activity, state.activityError?.asString())
                        Text(
                            stringResource(R.string.workspaces_activity_hint),
                            style = OneUiText.Caption,
                            color = colors.secondary,
                            modifier = Modifier.padding(horizontal = 20.dp, vertical = 8.dp),
                        )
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

    if (state.showCreateLink) {
        NewLinkDialog(
            saving = state.creatingLink,
            error = state.createLinkError?.asString(),
            defaultUsageText = remember { viewModel.defaultUsageText() },
            onCreate = viewModel::createLink,
            onDismiss = viewModel::cancelCreateLink,
        )
    }
    if (renameWorkspace && workspace != null) {
        OneUiTextInputDialog(
            title = stringResource(R.string.workspaces_rename),
            message = stringResource(R.string.workspaces_rename_hint),
            initial = workspace.name,
            placeholder = stringResource(R.string.workspaces_name),
            confirmLabel = stringResource(R.string.save),
            onDismiss = { renameWorkspace = false },
            onConfirm = { renameWorkspace = false; viewModel.rename(it) },
        )
    }
    if (deleteWorkspace && workspace != null) {
        OneUiDialog(
            title = stringResource(R.string.workspaces_delete_title, workspace.name),
            message = stringResource(R.string.workspaces_delete_text),
            onDismissRequest = { deleteWorkspace = false },
            actions = listOf(
                DialogAction(stringResource(R.string.cancel), { deleteWorkspace = false }),
                DialogAction(stringResource(R.string.action_delete), { deleteWorkspace = false; viewModel.delete() }, destructive = true),
            ),
        )
    }
    passwordFor?.let { link ->
        PasswordDialog(
            protected = link.passwordProtected,
            onSet = { passwordFor = null; viewModel.setPassword(link, it) },
            onRemove = { passwordFor = null; viewModel.setPassword(link, null) },
            onDismiss = { passwordFor = null },
        )
    }
    expiryFor?.let { link ->
        ExpiryPickerDialog(
            initial = link.expiresAt,
            onPick = { expiryFor = null; viewModel.setExpiry(link, it) },
            onDismiss = { expiryFor = null },
        )
    }
    sizeFor?.let { link ->
        MaxSizeDialog(
            current = link.maxFileBytes,
            onPick = { sizeFor = null; viewModel.setMaxFileBytes(link, it) },
            onDismiss = { sizeFor = null },
        )
    }
    usageRightsFor?.let { link ->
        UsageRightsDialog(
            link = link,
            defaultText = remember(link.id) { viewModel.defaultUsageText() },
            onSave = { enabled, text -> usageRightsFor = null; viewModel.setUsageRights(link, enabled, text) },
            onDismiss = { usageRightsFor = null },
        )
    }
    renameLinkFor?.let { link ->
        OneUiTextInputDialog(
            title = stringResource(R.string.workspaces_link_rename),
            initial = link.label,
            placeholder = stringResource(R.string.workspaces_link_label),
            confirmLabel = stringResource(R.string.save),
            onDismiss = { renameLinkFor = null },
            onConfirm = { renameLinkFor = null; viewModel.renameLink(link, it) },
        )
    }
    revokeFor?.let { link ->
        OneUiDialog(
            title = stringResource(R.string.workspaces_revoke_title, link.label),
            message = stringResource(R.string.workspaces_revoke_text),
            onDismissRequest = { revokeFor = null },
            actions = listOf(
                DialogAction(stringResource(R.string.cancel), { revokeFor = null }),
                DialogAction(stringResource(R.string.workspaces_revoke), { revokeFor = null; viewModel.revoke(link) }, destructive = true),
            ),
        )
    }
}

@Composable
private fun StatsGroup(stats: WorkspaceStats) {
    RoundedListGroup {
        OneUiListRow(
            title = stringResource(R.string.workspaces_stats_active),
            subtitle = if (stats.activeLinks == 0) stringResource(R.string.workspaces_no_active_links)
            else pluralString(R.plurals.workspaces_active_links, stats.activeLinks, stats.activeLinks),
        )
        OneUiDivider()
        OneUiListRow(
            title = stringResource(R.string.workspaces_stats_uploads),
            subtitle = uploadSummary(stats.uploadCount, stats.uploadBytes),
        )
        OneUiDivider()
        OneUiListRow(
            title = stringResource(R.string.workspaces_stats_last_used),
            subtitle = stats.lastUsedAt?.let { formatDateTime(it) } ?: stringResource(R.string.workspaces_never_used),
        )
    }
}

/** Karte eines aktiven (ggf. abgelaufenen) Links. */
@Composable
private fun LinkCard(link: WorkspaceLink, now: Long, enabled: Boolean, actions: LinkActions) {
    val colors = OneUi.colors
    val status = link.status(now)
    val labelRename = stringResource(R.string.workspaces_link_rename)
    val labelRevoke = stringResource(R.string.workspaces_revoke)
    Column(
        Modifier
            .fillMaxWidth()
            .padding(bottom = 12.dp)
            .clip(RoundedCornerShape(26.dp))
            .background(colors.card)
            .padding(top = 12.dp, bottom = 8.dp),
    ) {
        Row(Modifier.fillMaxWidth().padding(start = 20.dp, end = 4.dp), verticalAlignment = Alignment.CenterVertically) {
            Column(Modifier.weight(1f)) {
                Text(link.label, style = OneUiText.ListTitle, fontWeight = FontWeight.Medium, maxLines = 1, overflow = TextOverflow.Ellipsis)
                Text(
                    link.url,
                    style = OneUiText.ListSecondary,
                    color = colors.secondary,
                    maxLines = 1,
                    overflow = TextOverflow.Ellipsis,
                    modifier = Modifier.padding(top = 2.dp),
                )
                if (status == LinkStatus.EXPIRED) {
                    Text(
                        stringResource(R.string.workspaces_link_expired),
                        style = OneUiText.Caption,
                        color = colors.danger,
                        modifier = Modifier.padding(top = 2.dp),
                    )
                }
            }
            if (enabled) {
                OneUiOverflowMenu(
                    items = listOf(BarMenuItem(labelRename) { actions.rename(link) }, BarMenuItem(labelRevoke) { actions.revoke(link) }),
                    contentDescription = stringResource(R.string.cd_more_options),
                )
            }
        }
        Row(
            Modifier.fillMaxWidth().padding(horizontal = 8.dp),
            horizontalArrangement = Arrangement.spacedBy(0.dp),
        ) {
            OneUiTextButton(stringResource(R.string.workspaces_copy), onClick = { actions.copy(link) })
            OneUiTextButton(stringResource(R.string.action_share), onClick = { actions.share(link) })
            OneUiTextButton(stringResource(R.string.workspaces_open_browser), onClick = { actions.open(link) })
        }
        OneUiDivider()
        OneUiSwitchRow(
            title = stringResource(R.string.workspaces_can_upload),
            subtitle = stringResource(R.string.workspaces_can_upload_hint),
            checked = link.canUpload,
            enabled = enabled,
            onCheckedChange = { actions.setAccess(link, it, link.canView) },
        )
        OneUiSwitchRow(
            title = stringResource(R.string.workspaces_can_view),
            subtitle = stringResource(R.string.workspaces_can_view_hint),
            checked = link.canView,
            enabled = enabled,
            onCheckedChange = { actions.setAccess(link, link.canUpload, it) },
        )
        AccessHint(link.canUpload, link.canView, Modifier.padding(horizontal = 20.dp, vertical = 4.dp))
        OneUiDivider(Modifier.padding(top = 8.dp))
        OneUiListRow(
            title = stringResource(R.string.workspaces_password),
            subtitle = stringResource(if (link.passwordProtected) R.string.workspaces_password_on else R.string.workspaces_password_off),
            subtitleColor = colors.accent,
            leading = { OneUiRowIcon(Icons.Outlined.Lock, tint = colors.secondary) },
            enabled = enabled,
            onClick = { actions.password(link) },
        )
        OneUiListRow(
            title = stringResource(R.string.workspaces_expiry),
            subtitle = expiryText(link.expiresAt, status),
            subtitleColor = if (status == LinkStatus.EXPIRED) colors.danger else colors.accent,
            leading = { OneUiRowIcon(Icons.Outlined.History, tint = colors.secondary) },
            enabled = enabled,
            onClick = { actions.expiry(link) },
        )
        OneUiListRow(
            title = stringResource(R.string.workspaces_max_size),
            subtitle = WorkspaceRules.sizeLabel(link.maxFileBytes),
            subtitleColor = colors.accent,
            leading = { OneUiRowIcon(Icons.Outlined.FileUpload, tint = colors.secondary) },
            enabled = enabled && link.canUpload,
            onClick = { actions.maxSize(link) },
        )
        LinkAttributionRows(
            link = link,
            enabled = enabled,
            onAttribution = { actions.setAttribution(link, it) },
            onUsageRights = { actions.usageRights(link) },
        )
        Text(
            listOfNotNull(
                uploadSummary(link.uploadCount, link.uploadBytes),
                link.lastUsedAt?.let { stringResource(R.string.workspaces_last_used, formatDateTime(it)) },
            ).joinToString(" · "),
            style = OneUiText.Caption,
            color = colors.secondary,
            modifier = Modifier.padding(horizontal = 20.dp, vertical = 6.dp),
        )
    }
}

/** Verständlicher Hinweis, was Gäste mit dieser Einstellung tun können. */
@Composable
internal fun AccessHint(canUpload: Boolean, canView: Boolean, modifier: Modifier = Modifier) {
    val colors = OneUi.colors
    val text = when {
        canUpload && canView -> R.string.workspaces_access_both
        canUpload -> R.string.workspaces_access_upload_only
        canView -> R.string.workspaces_access_view_only
        else -> R.string.workspaces_access_required
    }
    Text(
        stringResource(text),
        style = OneUiText.ListSecondary,
        color = if (canUpload || canView) colors.onBackground else colors.danger,
        modifier = modifier
            .fillMaxWidth()
            .clip(RoundedCornerShape(16.dp))
            .background(colors.background)
            .padding(horizontal = 14.dp, vertical = 10.dp),
    )
}

@Composable
private fun ActivityGroup(items: List<WorkspaceActivity>, error: String?) {
    val colors = OneUi.colors
    RoundedListGroup {
        when {
            items.isEmpty() && error != null -> OneUiListRow(title = error, titleColor = colors.danger)
            items.isEmpty() -> OneUiListRow(title = stringResource(R.string.workspaces_activity_empty), titleColor = colors.secondary)
            else -> items.forEachIndexed { index, item ->
                if (index > 0) OneUiDivider(startIndent = 60.dp)
                ActivityRow(item)
            }
        }
    }
}

@Composable
private fun ActivityRow(item: WorkspaceActivity) {
    val colors = OneUi.colors
    val (icon, actionLabel) = when (item.action) {
        ActivityAction.UPLOAD -> Icons.Outlined.FileUpload to R.string.workspaces_activity_upload
        ActivityAction.DOWNLOAD -> Icons.Outlined.FileDownload to R.string.workspaces_activity_download
        ActivityAction.ZIP -> Icons.Outlined.Archive to R.string.workspaces_activity_zip
        ActivityAction.UNLOCK_FAILED -> Icons.Outlined.Lock to R.string.workspaces_activity_unlock_failed
        ActivityAction.OTHER -> Icons.Outlined.History to R.string.workspaces_activity_other
    }
    val action = stringResource(actionLabel)
    val title = item.name?.takeIf { it.isNotBlank() && item.action != ActivityAction.UNLOCK_FAILED } ?: action
    val subtitle = listOfNotNull(
        action.takeIf { title != it },
        item.linkLabel?.takeIf { it.isNotBlank() }?.let { stringResource(R.string.workspaces_activity_via, it) },
        item.uploaderName?.let { stringResource(R.string.workspaces_activity_by, it) },
        item.size?.let { formatBytes(it) },
        item.at?.let { formatDateTime(it) },
    ).joinToString(" · ").let { base ->
        // Urheber und Nutzungsrecht in einer eigenen Zeile, damit die Benutzernamen lesbar bleiben
        val extra = if (item.action == ActivityAction.UPLOAD) activityAttributionParts(item.attribution, item.usageRightsAccepted) else emptyList()
        if (extra.isEmpty()) base else base + "\n" + extra.joinToString(" · ")
    }
    OneUiListRow(
        title = title,
        subtitle = subtitle,
        leading = { OneUiRowIcon(icon, tint = if (item.action == ActivityAction.UNLOCK_FAILED) colors.danger else colors.secondary) },
    )
}

@Composable
private fun expiryText(expiresAt: Long?, status: LinkStatus): String = when {
    expiresAt == null -> stringResource(R.string.workspaces_expiry_never)
    status == LinkStatus.EXPIRED -> stringResource(R.string.workspaces_expired_at, formatDate(expiresAt))
    else -> stringResource(R.string.workspaces_expires_at, formatDate(expiresAt))
}

@Composable
private fun uploadSummary(count: Long, bytes: Long): String {
    val n = count.coerceAtMost(Int.MAX_VALUE.toLong()).toInt()
    return if (n == 0) stringResource(R.string.workspaces_no_uploads)
    else pluralString(R.plurals.workspaces_uploads, n, n, formatBytes(bytes))
}

internal fun formatDate(millis: Long): String = DateFormat.getDateInstance(DateFormat.MEDIUM).format(Date(millis))

internal fun formatDateTime(millis: Long): String =
    DateFormat.getDateTimeInstance(DateFormat.MEDIUM, DateFormat.SHORT).format(Date(millis))
