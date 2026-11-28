package com.lumamedien.polder.ui.files

import android.widget.Toast
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.text.selection.SelectionContainer
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.outlined.OpenInNew
import androidx.compose.material3.Icon
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalUriHandler
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import androidx.hilt.navigation.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.lumamedien.polder.R
import com.lumamedien.polder.data.files.FileItem
import com.lumamedien.polder.data.workspaces.CreatorHandle
import com.lumamedien.polder.data.workspaces.WorkspaceUpload
import com.lumamedien.polder.ui.common.asString
import com.lumamedien.polder.ui.common.formatBytes
import com.lumamedien.polder.ui.oneui.DialogAction
import com.lumamedien.polder.ui.oneui.OneUi
import com.lumamedien.polder.ui.oneui.OneUiDialog
import com.lumamedien.polder.ui.oneui.OneUiListRow
import com.lumamedien.polder.ui.oneui.OneUiText
import com.lumamedien.polder.ui.oneui.OneUiTextButton

/**
 * Details einer Datei (⋮ → „Details“): Name, Größe, Änderungszeit und – bei Link-Uploads aus Workspaces – der
 * Nachweis „Über Workspace-Link hochgeladen“ (Link, Name, Urhebernennung mit Benutzernamen, Nutzungsrecht mit
 * „Text anzeigen“).
 */
@Composable
internal fun FileDetailsDialog(item: FileItem, onDismiss: () -> Unit) {
    val colors = OneUi.colors
    OneUiDialog(
        title = item.name,
        onDismissRequest = onDismiss,
        actions = listOf(DialogAction(stringResource(R.string.ok), onDismiss, emphasized = true)),
        content = {
            DetailLine(stringResource(R.string.file_details_size), formatBytes(item.size))
            (item.modifiedAt ?: item.updatedAt)?.let { DetailLine(stringResource(R.string.file_details_modified), formatDateTime(it)) }
            item.trashedAt?.let { DetailLine(stringResource(R.string.file_details_trashed), formatDateTime(it)) }
            item.workspaceUpload?.let { upload ->
                Text(
                    stringResource(R.string.workspace_upload_section),
                    style = OneUiText.Section,
                    color = colors.secondary,
                    modifier = Modifier.padding(top = 16.dp, bottom = 4.dp),
                )
                WorkspaceUploadSection(item.id, upload)
            }
        },
    )
}

/** Abschnitt „Über Workspace-Link hochgeladen“ (auch für andere Detailansichten verwendbar). */
@Composable
internal fun WorkspaceUploadSection(nodeId: String, upload: WorkspaceUpload) {
    val colors = OneUi.colors
    val viewModel: WorkspaceUploadViewModel = hiltViewModel()
    val textState by viewModel.text.collectAsStateWithLifecycle()

    upload.at?.let { DetailLine(stringResource(R.string.workspace_upload_at), formatDateTime(it)) }
    upload.linkLabel?.let { DetailLine(stringResource(R.string.workspace_upload_link), it) }
    DetailLine(
        stringResource(R.string.workspace_upload_name),
        upload.uploaderName ?: stringResource(R.string.workspace_upload_name_none),
    )
    val attribution = upload.attribution
    DetailLine(
        stringResource(R.string.workspace_upload_credit),
        stringResource(
            if (attribution?.creditRequired == true) R.string.workspace_upload_credit_required else R.string.workspace_upload_credit_optional,
        ),
    )
    attribution?.handles?.forEach { HandleLine(it) }
    DetailLine(
        stringResource(R.string.workspace_upload_usage),
        stringResource(if (upload.usageRightsAccepted) R.string.workspace_upload_usage_accepted else R.string.workspace_upload_usage_not_accepted),
    )
    if (upload.usageRightsAccepted) {
        OneUiTextButton(stringResource(R.string.workspace_upload_usage_show), onClick = { viewModel.showText(nodeId) })
    }

    textState?.takeIf { it.nodeId == nodeId }?.let { state ->
        OneUiDialog(
            title = stringResource(R.string.workspace_upload_usage_text_title),
            onDismissRequest = viewModel::closeText,
            actions = listOf(DialogAction(stringResource(R.string.ok), viewModel::closeText, emphasized = true)),
            content = {
                val loaded = state.upload
                when {
                    state.loading -> LinearProgressIndicator(Modifier.fillMaxWidth(), color = colors.control, trackColor = colors.divider)
                    state.error != null -> Text(state.error.asString(), style = OneUiText.ListSecondary, color = colors.danger)
                    loaded?.usageText == null -> Text(stringResource(R.string.workspace_upload_usage_text_missing), style = OneUiText.ListSecondary, color = colors.secondary)
                    else -> {
                        SelectionContainer {
                            Text(loaded.usageText, style = OneUiText.DialogMessage, color = colors.onBackground)
                        }
                        (loaded.usageTextId ?: upload.usageTextId)?.let {
                            Text(
                                stringResource(R.string.workspace_upload_text_id, it),
                                style = OneUiText.Caption,
                                color = colors.secondary,
                                modifier = Modifier.padding(top = 12.dp),
                            )
                        }
                    }
                }
            },
        )
    }
}

/** Benutzername; Instagram/TikTok mit gültigem Namen öffnen das Profil im Browser bzw. in der App. */
@Composable
private fun HandleLine(handle: CreatorHandle) {
    val colors = OneUi.colors
    val url = handle.url
    val uriHandler = LocalUriHandler.current
    val context = LocalContext.current
    val failed = stringResource(R.string.workspace_upload_open_profile_failed)
    OneUiListRow(
        title = networkLabel(handle.network),
        subtitle = handle.display,
        subtitleColor = if (url != null) colors.accent else colors.onBackground,
        trailing = if (url != null) {
            { Icon(Icons.AutoMirrored.Outlined.OpenInNew, contentDescription = null, tint = colors.secondary) }
        } else {
            null
        },
        onClick = url?.let {
            {
                runCatching { uriHandler.openUri(it) }.onFailure { Toast.makeText(context, failed, Toast.LENGTH_SHORT).show() }
                Unit
            }
        },
    )
}

@Composable
private fun DetailLine(label: String, value: String) {
    OneUiListRow(title = label, subtitle = value)
}
