package com.lumamedien.polder.ui.sessions

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Refresh
import androidx.compose.material.icons.outlined.Smartphone
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import androidx.hilt.navigation.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.lumamedien.polder.R
import com.lumamedien.polder.data.remote.dto.SessionDto
import com.lumamedien.polder.ui.common.asString
import com.lumamedien.polder.ui.oneui.DialogAction
import com.lumamedien.polder.ui.oneui.OneUi
import com.lumamedien.polder.ui.oneui.OneUiDialog
import com.lumamedien.polder.ui.oneui.OneUiDivider
import com.lumamedien.polder.ui.oneui.OneUiIconButton
import com.lumamedien.polder.ui.oneui.OneUiListRow
import com.lumamedien.polder.ui.oneui.OneUiPage
import com.lumamedien.polder.ui.oneui.OneUiRowIcon
import com.lumamedien.polder.ui.oneui.OneUiText
import com.lumamedien.polder.ui.oneui.OneUiTextButton
import com.lumamedien.polder.ui.oneui.RoundedListGroup
import com.lumamedien.polder.util.MediaTime
import java.text.DateFormat
import java.util.Date

private fun formatIso(value: String?): String {
    val millis = MediaTime.parseIso(value) ?: return ""
    return DateFormat.getDateTimeInstance(DateFormat.MEDIUM, DateFormat.SHORT).format(Date(millis))
}

private fun SessionDto.displayName(): String = deviceName ?: deviceModel ?: "?"

/** Geräte: alle angemeldeten Sitzungen; andere Geräte lassen sich nach Bestätigung abmelden. */
@Composable
fun SessionsScreen(onBack: () -> Unit, viewModel: SessionsViewModel = hiltViewModel()) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val colors = OneUi.colors
    var confirm by remember { mutableStateOf<SessionDto?>(null) }

    OneUiPage(
        title = stringResource(R.string.sessions_title),
        onBack = onBack,
        background = colors.background,
        actions = {
            OneUiIconButton(Icons.Filled.Refresh, stringResource(R.string.refresh), onClick = viewModel::refresh)
        },
    ) {
        Column(
            Modifier
                .fillMaxSize()
                .verticalScroll(rememberScrollState())
                .padding(horizontal = 16.dp)
                .navigationBarsPadding()
                .padding(top = 8.dp, bottom = 24.dp),
        ) {
            state.error?.let { error ->
                Text(
                    error.asString(),
                    color = colors.danger,
                    style = OneUiText.ListSecondary,
                    modifier = Modifier.fillMaxWidth().padding(horizontal = 12.dp, vertical = 8.dp),
                )
            }
            if (state.loading && state.sessions.isEmpty()) {
                Box(Modifier.fillMaxWidth().padding(32.dp), contentAlignment = Alignment.Center) {
                    CircularProgressIndicator(color = colors.accent)
                }
            }
            if (state.sessions.isNotEmpty()) {
                RoundedListGroup {
                    state.sessions.forEachIndexed { index, session ->
                        if (index > 0) OneUiDivider(startIndent = 60.dp)
                        SessionRow(
                            session = session,
                            revoking = state.revoking == session.id,
                            onRevoke = { confirm = session },
                        )
                    }
                }
                Text(
                    stringResource(R.string.sessions_hint),
                    style = OneUiText.ListSecondary,
                    color = colors.secondary,
                    modifier = Modifier.padding(start = 16.dp, end = 16.dp, top = 12.dp),
                )
            }
        }
    }

    confirm?.let { session ->
        OneUiDialog(
            title = stringResource(R.string.sessions_revoke_title),
            message = stringResource(R.string.sessions_revoke_text, session.displayName()),
            onDismissRequest = { confirm = null },
            actions = listOf(
                DialogAction(stringResource(R.string.cancel), { confirm = null }),
                DialogAction(
                    stringResource(R.string.sessions_revoke),
                    {
                        confirm = null
                        viewModel.revoke(session.id)
                    },
                    destructive = true,
                ),
            ),
        )
    }
}

@Composable
private fun SessionRow(session: SessionDto, revoking: Boolean, onRevoke: () -> Unit) {
    val colors = OneUi.colors
    OneUiListRow(
        title = if (session.current) stringResource(R.string.sessions_current_title, session.displayName()) else session.displayName(),
        subtitle = listOfNotNull(
            session.deviceModel?.takeIf { it.isNotBlank() && it != session.deviceName },
            session.appVersion?.takeIf { it.isNotBlank() }?.let { stringResource(R.string.sessions_version, it) },
            formatIso(session.lastUsedAt).takeIf { it.isNotBlank() }?.let { stringResource(R.string.sessions_last_active, it) },
        ).joinToString(" · ").ifBlank { null },
        leading = { OneUiRowIcon(Icons.Outlined.Smartphone, if (session.current) colors.accent else colors.onBackground) },
        trailing = when {
            revoking -> {
                { CircularProgressIndicator(Modifier.size(22.dp), strokeWidth = 2.dp, color = colors.accent) }
            }
            !session.current -> {
                { OneUiTextButton(stringResource(R.string.sessions_revoke), onClick = onRevoke) }
            }
            else -> null
        },
    )
}
