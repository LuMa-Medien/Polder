package com.lumamedien.polder.ui.files

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Check
import androidx.compose.material3.Icon
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardCapitalization
import androidx.compose.ui.unit.dp
import androidx.hilt.navigation.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.lumamedien.polder.R
import com.lumamedien.polder.data.files.PairCode
import com.lumamedien.polder.data.remote.dto.PairInfoDto
import com.lumamedien.polder.ui.backups.UnlockDialog
import com.lumamedien.polder.ui.common.asString
import com.lumamedien.polder.ui.oneui.OneUi
import com.lumamedien.polder.ui.oneui.OneUiDivider
import com.lumamedien.polder.ui.oneui.OneUiListRow
import com.lumamedien.polder.ui.oneui.OneUiPage
import com.lumamedien.polder.ui.oneui.OneUiPrimaryButton
import com.lumamedien.polder.ui.oneui.OneUiSecondaryButton
import com.lumamedien.polder.ui.oneui.OneUiText
import com.lumamedien.polder.ui.oneui.RoundedListGroup
import com.lumamedien.polder.util.MediaTime
import java.text.DateFormat
import java.util.Date

/**
 * Gerät koppeln: Den Code (`XXXX-XXXX`) eingeben, den `polder-agent` auf dem PC oder Server bzw. die Desktop-Oberfläche
 * anzeigt; danach die Gerätedaten prüfen und bestätigen.
 */
@Composable
fun PairDeviceScreen(onBack: () -> Unit, viewModel: PairDeviceViewModel = hiltViewModel()) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val colors = OneUi.colors

    OneUiPage(
        title = stringResource(R.string.pair_title),
        onBack = onBack,
        background = colors.background,
    ) {
        Column(
            Modifier
                .fillMaxSize()
                .verticalScroll(rememberScrollState())
                .padding(horizontal = 16.dp)
                .padding(top = 8.dp)
                .navigationBarsPadding()
                .padding(bottom = 24.dp),
            verticalArrangement = Arrangement.spacedBy(12.dp),
        ) {
            val paired = state.pairedName
            val info = state.info
            when {
                paired != null -> PairedCard(paired, onDone = onBack)
                info != null -> ConfirmCard(
                    info = info,
                    code = state.input,
                    busy = state.busy,
                    onApprove = viewModel::approve,
                    onCancel = viewModel::cancelConfirmation,
                )
                else -> {
                    Text(stringResource(R.string.pair_hint), style = OneUiText.ListSecondary, color = colors.secondary, modifier = Modifier.padding(horizontal = 4.dp))
                    OneUiTextField(
                        value = state.input,
                        onValueChange = viewModel::onInput,
                        placeholder = stringResource(R.string.pair_code_placeholder),
                        keyboardOptions = KeyboardOptions(
                            capitalization = KeyboardCapitalization.Characters,
                            imeAction = ImeAction.Done,
                        ),
                        keyboardActions = KeyboardActions(onDone = { viewModel.lookup() }),
                        requestFocus = true,
                    )
                    OneUiPrimaryButton(
                        text = stringResource(R.string.pair_continue),
                        onClick = viewModel::lookup,
                        enabled = state.canLookup,
                        modifier = Modifier.fillMaxWidth(),
                    )
                }
            }
            state.error?.let { Text(it.asString(), style = OneUiText.ListSecondary, color = colors.danger, modifier = Modifier.padding(horizontal = 4.dp)) }
            if (state.busy) {
                LinearProgressIndicator(Modifier.fillMaxWidth(), color = colors.control, trackColor = colors.divider)
            }
        }
    }

    // Backup-Passwort festgelegt: Bestätigen erst nach der Freischaltung (gleicher Dialog wie beim Durchsuchen der Backups)
    if (state.unlockRequired) {
        UnlockDialog(
            unlocking = state.unlocking,
            error = state.passwordError,
            onUnlock = viewModel::unlock,
            onCancel = viewModel::cancelUnlock,
            message = stringResource(R.string.pair_unlock_text),
        )
    }
}

/** Gerätedaten zum Code und die Entscheidung. */
@Composable
private fun ConfirmCard(info: PairInfoDto, code: String, busy: Boolean, onApprove: () -> Unit, onCancel: () -> Unit) {
    val colors = OneUi.colors
    Text(stringResource(R.string.pair_confirm_hint), style = OneUiText.ListSecondary, color = colors.secondary, modifier = Modifier.padding(horizontal = 4.dp))
    RoundedListGroup {
        OneUiListRow(title = stringResource(R.string.pair_code_label), subtitle = PairCode.normalize(code))
        OneUiDivider()
        OneUiListRow(title = stringResource(R.string.pair_device_name), subtitle = info.name.ifBlank { "–" })
        OneUiDivider()
        OneUiListRow(title = stringResource(R.string.pair_device_type), subtitle = "${platformLabel(info.platform)} · ${kindLabel(info.kind)}")
        if (!info.hostname.isNullOrBlank()) {
            OneUiDivider()
            OneUiListRow(title = stringResource(R.string.pair_device_host), subtitle = info.hostname)
        }
        val expires = MediaTime.parseIso(info.expiresAt)
        if (expires != null) {
            OneUiDivider()
            OneUiListRow(
                title = stringResource(R.string.pair_valid_until),
                subtitle = DateFormat.getTimeInstance(DateFormat.SHORT).format(Date(expires)),
            )
        }
    }
    OneUiPrimaryButton(text = stringResource(R.string.pair_approve), onClick = onApprove, enabled = !busy, modifier = Modifier.fillMaxWidth())
    OneUiSecondaryButton(text = stringResource(R.string.cancel), onClick = onCancel, enabled = !busy, modifier = Modifier.fillMaxWidth())
}

@Composable
private fun PairedCard(name: String, onDone: () -> Unit) {
    val colors = OneUi.colors
    Column(
        Modifier
            .fillMaxWidth()
            .clip(RoundedCornerShape(26.dp))
            .background(colors.card)
            .padding(24.dp),
        horizontalAlignment = Alignment.CenterHorizontally,
    ) {
        Icon(Icons.Filled.Check, contentDescription = null, tint = colors.control, modifier = Modifier.size(56.dp))
        Spacer(Modifier.height(12.dp))
        Text(stringResource(R.string.pair_done_title), style = OneUiText.ListTitle)
        Text(
            stringResource(R.string.pair_done_text, name),
            style = OneUiText.ListSecondary,
            color = colors.secondary,
            modifier = Modifier.padding(top = 4.dp),
        )
        Spacer(Modifier.height(16.dp))
        OneUiPrimaryButton(text = stringResource(R.string.pair_finish), onClick = onDone)
    }
}

@Composable
private fun platformLabel(platform: String): String = when (platform) {
    "windows" -> stringResource(R.string.pair_platform_windows)
    "macos" -> stringResource(R.string.pair_platform_macos)
    "linux" -> stringResource(R.string.pair_platform_linux)
    "android" -> stringResource(R.string.pair_platform_android)
    "web" -> stringResource(R.string.pair_kind_browser)
    else -> platform.ifBlank { "–" }
}

@Composable
private fun kindLabel(kind: String): String = when (kind) {
    "desktop" -> stringResource(R.string.pair_kind_desktop)
    "server" -> stringResource(R.string.pair_kind_server)
    "phone" -> stringResource(R.string.pair_kind_phone)
    "browser" -> stringResource(R.string.pair_kind_browser)
    else -> kind.ifBlank { "–" }
}
