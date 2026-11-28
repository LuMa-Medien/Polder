package com.lumamedien.polder.ui.files

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.asPaddingValues
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.navigationBars
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.Link
import androidx.compose.material.icons.outlined.Mail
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
import androidx.compose.ui.unit.dp
import androidx.hilt.navigation.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.lumamedien.polder.R
import com.lumamedien.polder.data.files.Invitation
import com.lumamedien.polder.ui.common.UiEventHandler
import com.lumamedien.polder.ui.common.asString
import com.lumamedien.polder.ui.oneui.OneUi
import com.lumamedien.polder.ui.oneui.OneUiEmptyState
import com.lumamedien.polder.ui.oneui.OneUiIconButton
import com.lumamedien.polder.ui.oneui.OneUiPage
import com.lumamedien.polder.ui.oneui.OneUiPrimaryButton
import com.lumamedien.polder.ui.oneui.OneUiSecondaryButton
import com.lumamedien.polder.ui.oneui.OneUiText
import com.lumamedien.polder.ui.oneui.OneUiTextButton
import java.text.DateFormat
import java.util.Date

/**
 * Einladungen zu freigegebenen Ordnern (Konzept Abschnitt 3.2): annehmen oder ablehnen. Zusätzlich lässt sich der
 * Link aus der Einladungsmail einfügen (die App fängt `https://…/#/einladung/<token>` nicht selbst ab, weil
 * Fragment-URLs keine App-Links sein können).
 */
@Composable
fun InvitationsScreen(onBack: () -> Unit, viewModel: InvitationsViewModel = hiltViewModel()) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val colors = OneUi.colors
    val snackbar = remember { SnackbarHostState() }
    UiEventHandler(viewModel.events, snackbar, onSystemRequestResult = {})
    val bottomInset = WindowInsets.navigationBars.asPaddingValues().calculateBottomPadding()
    var showRedeem by remember { mutableStateOf(false) }

    OneUiPage(
        title = stringResource(R.string.invitations_title),
        onBack = onBack,
        background = colors.background,
        actions = {
            OneUiIconButton(Icons.Outlined.Link, stringResource(R.string.invitations_redeem), onClick = { showRedeem = true })
        },
    ) {
        Box(Modifier.fillMaxSize()) {
            val error = state.error
            when {
                error != null && state.items.isEmpty() -> OneUiEmptyState(
                    icon = Icons.Outlined.Mail,
                    title = error.asString(),
                    modifier = Modifier.align(Alignment.Center),
                    action = { OneUiSecondaryButton(stringResource(R.string.retry), onClick = viewModel::refresh) },
                )
                state.items.isEmpty() && !state.loading -> OneUiEmptyState(
                    icon = Icons.Outlined.Mail,
                    title = stringResource(R.string.invitations_empty),
                    message = stringResource(R.string.invitations_empty_hint),
                    modifier = Modifier.align(Alignment.Center),
                )
                else -> LazyColumn(
                    Modifier.fillMaxSize().padding(horizontal = 16.dp),
                    contentPadding = PaddingValues(top = 8.dp, bottom = 16.dp + bottomInset),
                    verticalArrangement = Arrangement.spacedBy(12.dp),
                ) {
                    items(state.items, key = { it.id }) { invitation ->
                        InvitationCard(
                            invitation = invitation,
                            busy = state.busyId == invitation.id,
                            enabled = state.busyId == null,
                            onAccept = { viewModel.accept(invitation) },
                            onDecline = { viewModel.decline(invitation) },
                        )
                    }
                }
            }
            if (state.loading || state.redeeming) {
                LinearProgressIndicator(Modifier.fillMaxWidth().align(Alignment.TopCenter), color = colors.control, trackColor = colors.divider)
            }
            SnackbarHost(snackbar, Modifier.align(Alignment.BottomCenter).padding(bottom = bottomInset))
        }
    }

    if (showRedeem) {
        OneUiTextInputDialog(
            title = stringResource(R.string.invitations_redeem),
            message = stringResource(R.string.invitations_redeem_hint),
            initial = "",
            placeholder = stringResource(R.string.invitations_redeem_placeholder),
            confirmLabel = stringResource(R.string.invitations_accept),
            onDismiss = { showRedeem = false },
            onConfirm = { showRedeem = false; viewModel.redeem(it) },
        )
    }
}

@Composable
private fun InvitationCard(
    invitation: Invitation,
    busy: Boolean,
    enabled: Boolean,
    onAccept: () -> Unit,
    onDecline: () -> Unit,
) {
    val colors = OneUi.colors
    val role = stringResource(if (invitation.role == "editor") R.string.invitations_role_editor else R.string.invitations_role_viewer)
    Column(
        Modifier
            .fillMaxWidth()
            .clip(RoundedCornerShape(26.dp))
            .background(colors.card)
            .padding(start = 20.dp, end = 12.dp, top = 16.dp, bottom = 8.dp),
    ) {
        Text(invitation.folderName, style = OneUiText.ListTitle, fontWeight = FontWeight.Medium)
        Text(
            stringResource(R.string.invitations_from, invitation.inviter.ifBlank { "?" }, role),
            style = OneUiText.ListSecondary,
            color = colors.secondary,
            modifier = Modifier.padding(top = 2.dp),
        )
        invitation.expiresAt?.let {
            Text(
                stringResource(R.string.invitations_expires, DateFormat.getDateInstance(DateFormat.MEDIUM).format(Date(it))),
                style = OneUiText.Caption,
                color = colors.secondary,
                modifier = Modifier.padding(top = 2.dp),
            )
        }
        Row(Modifier.fillMaxWidth().padding(top = 8.dp), horizontalArrangement = Arrangement.End, verticalAlignment = Alignment.CenterVertically) {
            OneUiTextButton(stringResource(R.string.invitations_decline), onClick = onDecline, enabled = enabled)
            OneUiPrimaryButton(stringResource(R.string.invitations_accept), onClick = onAccept, enabled = enabled && !busy)
        }
    }
}
