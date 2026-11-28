package com.lumamedien.polder.ui.files

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.BasicTextField
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.Gavel
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.SolidColor
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardCapitalization
import androidx.compose.ui.unit.dp
import com.lumamedien.polder.R
import com.lumamedien.polder.data.workspaces.Attribution
import com.lumamedien.polder.data.workspaces.AttributionRules
import com.lumamedien.polder.data.workspaces.CreatorNetwork
import com.lumamedien.polder.data.workspaces.UsageTextProblem
import com.lumamedien.polder.data.workspaces.WorkspaceLink
import com.lumamedien.polder.ui.common.UiText
import com.lumamedien.polder.ui.common.asString
import com.lumamedien.polder.ui.oneui.DialogAction
import com.lumamedien.polder.ui.oneui.OneUi
import com.lumamedien.polder.ui.oneui.OneUiDialog
import com.lumamedien.polder.ui.oneui.OneUiListRow
import com.lumamedien.polder.ui.oneui.OneUiRowIcon
import com.lumamedien.polder.ui.oneui.OneUiSwitchRow
import com.lumamedien.polder.ui.oneui.OneUiText
import com.lumamedien.polder.ui.oneui.OneUiTextButton

// Urhebernennung und Nutzungsrecht in der Workspace-Verwaltung (docs/API.md „Urhebernennung und Nutzungsrechte bei
// Link-Uploads“): Zeilen der Link-Karte, Editor für den Text, Dialog „Nutzungsrecht“ und Zusatzzeilen der Aktivität.

/** Eingabeproblem im Text des Nutzungsrechts → Text. */
internal fun usageTextProblemText(problem: UsageTextProblem): UiText = when (problem) {
    UsageTextProblem.TOO_SHORT -> UiText.Res(R.string.workspaces_usage_text_too_short, listOf(AttributionRules.MIN_TEXT_LENGTH))
    UsageTextProblem.TOO_LONG -> UiText.Res(R.string.workspaces_usage_text_too_long, listOf(AttributionRules.MAX_TEXT_LENGTH))
    UsageTextProblem.HTML -> UiText.Res(R.string.workspaces_usage_text_html)
    UsageTextProblem.CONTROL_CHARS -> UiText.Res(R.string.workspaces_usage_text_invalid)
}

/** Zeilen „Urhebernennung abfragen“ (Schalter) und „Nutzungsrecht einholen“ (öffnet den Dialog) einer Link-Karte. */
@Composable
internal fun LinkAttributionRows(
    link: WorkspaceLink,
    enabled: Boolean,
    onAttribution: (Boolean) -> Unit,
    onUsageRights: () -> Unit,
) {
    val colors = OneUi.colors
    // Beides wirkt nur auf der Upload-Seite; bei reinen Ansichtslinks bleibt der Zustand sichtbar, aber gesperrt
    val active = enabled && link.canUpload
    OneUiSwitchRow(
        title = stringResource(R.string.workspaces_attribution),
        subtitle = stringResource(if (link.canUpload) R.string.workspaces_attribution_hint else R.string.workspaces_usage_rights_upload_only),
        checked = link.attributionEnabled,
        enabled = active,
        onCheckedChange = onAttribution,
    )
    OneUiListRow(
        title = stringResource(R.string.workspaces_usage_rights),
        subtitle = stringResource(if (link.usageRights.enabled) R.string.workspaces_usage_rights_on else R.string.workspaces_usage_rights_off),
        subtitleColor = colors.accent,
        leading = { OneUiRowIcon(Icons.Outlined.Gavel, tint = colors.secondary) },
        enabled = active,
        onClick = onUsageRights,
    )
}

/**
 * Schalter „Nutzungsrecht einholen“ und – eingeschaltet – der mehrzeilige Text mit Zeichenzähler und
 * „Vorgabetext einsetzen“. Wird im Dialog „Neuer Link“ und im Dialog „Nutzungsrecht“ verwendet.
 */
@Composable
internal fun UsageRightsEditor(
    enabled: Boolean,
    onEnabledChange: (Boolean) -> Unit,
    text: String,
    onTextChange: (String) -> Unit,
    defaultText: String,
    modifier: Modifier = Modifier,
) {
    val colors = OneUi.colors
    Column(modifier) {
        OneUiSwitchRow(
            title = stringResource(R.string.workspaces_usage_rights),
            subtitle = if (enabled) null else stringResource(R.string.workspaces_usage_rights_off),
            checked = enabled,
            onCheckedChange = onEnabledChange,
        )
        if (enabled) {
            Text(
                stringResource(R.string.workspaces_usage_rights_hint),
                style = OneUiText.ListSecondary,
                color = colors.secondary,
                modifier = Modifier.padding(bottom = 8.dp),
            )
            UsageTextField(text, onTextChange)
            Row(Modifier.fillMaxWidth()) {
                Text(
                    stringResource(R.string.workspaces_usage_text_counter, AttributionRules.textLength(text), AttributionRules.MAX_TEXT_LENGTH),
                    style = OneUiText.Caption,
                    color = if (AttributionRules.checkText(text) == null) colors.secondary else colors.danger,
                    modifier = Modifier.padding(top = 14.dp).weight(1f),
                )
                if (text != defaultText) {
                    OneUiTextButton(stringResource(R.string.workspaces_usage_text_reset), onClick = { onTextChange(defaultText) })
                }
            }
        }
    }
}

/** Mehrzeiliges Textfeld im Stil von [OneUiTextField] (Zeilenumbrüche erlaubt). */
@Composable
private fun UsageTextField(value: String, onValueChange: (String) -> Unit) {
    val colors = OneUi.colors
    BasicTextField(
        value = value,
        onValueChange = onValueChange,
        modifier = Modifier.fillMaxWidth(),
        singleLine = false,
        minLines = 5,
        maxLines = 14,
        textStyle = OneUiText.ListSecondary.copy(color = colors.onBackground),
        cursorBrush = SolidColor(colors.control),
        keyboardOptions = KeyboardOptions(capitalization = KeyboardCapitalization.Sentences, imeAction = ImeAction.Default),
        decorationBox = { inner ->
            Box(
                Modifier
                    .fillMaxWidth()
                    .clip(RoundedCornerShape(16.dp))
                    .background(colors.background)
                    .padding(horizontal = 16.dp, vertical = 14.dp),
            ) {
                if (value.isEmpty()) {
                    Text(stringResource(R.string.workspaces_usage_text_placeholder), style = OneUiText.ListSecondary, color = colors.secondary)
                }
                inner()
            }
        },
    )
}

/**
 * Dialog „Nutzungsrecht“ eines bestehenden Links: ein-/ausschalten und Text bearbeiten. Beim Einschalten ohne
 * gespeicherten Text ist der Vorgabetext (mit dem Anzeigenamen des Kontos) vorausgefüllt.
 */
@Composable
internal fun UsageRightsDialog(
    link: WorkspaceLink,
    defaultText: String,
    onSave: (enabled: Boolean, text: String) -> Unit,
    onDismiss: () -> Unit,
) {
    val colors = OneUi.colors
    var enabled by remember { mutableStateOf(link.usageRights.enabled) }
    var text by remember { mutableStateOf(link.usageRights.text ?: defaultText) }
    var problem by remember { mutableStateOf<UsageTextProblem?>(null) }
    OneUiDialog(
        title = stringResource(R.string.workspaces_usage_rights),
        onDismissRequest = onDismiss,
        dismissOnOutside = false,
        actions = listOf(
            DialogAction(stringResource(R.string.cancel), onDismiss),
            DialogAction(stringResource(R.string.save), {
                val p = if (enabled) AttributionRules.checkText(text) else null
                if (p == null) onSave(enabled, text) else problem = p
            }, emphasized = true),
        ),
        content = {
            UsageRightsEditor(
                enabled = enabled,
                onEnabledChange = { enabled = it; problem = null },
                text = text,
                onTextChange = { text = it; problem = null },
                defaultText = defaultText,
            )
            problem?.let {
                Text(usageTextProblemText(it).asString(), style = OneUiText.ListSecondary, color = colors.danger, modifier = Modifier.padding(top = 8.dp))
            }
        },
    )
}

/** Schalter „Urhebernennung abfragen“ im Dialog „Neuer Link“. */
@Composable
internal fun AttributionSwitch(checked: Boolean, onCheckedChange: (Boolean) -> Unit) {
    OneUiSwitchRow(
        title = stringResource(R.string.workspaces_attribution),
        subtitle = stringResource(R.string.workspaces_attribution_hint),
        checked = checked,
        onCheckedChange = onCheckedChange,
    )
}

/** Zusatzangaben eines Upload-Eintrags der Aktivität: Urheber (Benutzernamen) und „Nutzungsrecht bestätigt“. */
@Composable
internal fun activityAttributionParts(attribution: Attribution?, usageRightsAccepted: Boolean): List<String> = buildList {
    if (attribution != null) {
        val names = attribution.handles.map { "${networkLabel(it.network)} ${it.display}" }.joinToString(", ")
        when {
            attribution.creditRequired && names.isNotEmpty() -> add(stringResource(R.string.workspaces_activity_credit_required, names))
            attribution.creditRequired -> add(stringResource(R.string.workspaces_activity_credit_required_plain))
            names.isNotEmpty() -> add(stringResource(R.string.workspaces_activity_creators, names))
        }
    }
    if (usageRightsAccepted) add(stringResource(R.string.workspaces_activity_usage_accepted))
}

@Composable
internal fun networkLabel(network: CreatorNetwork): String = stringResource(
    when (network) {
        CreatorNetwork.INSTAGRAM -> R.string.workspace_upload_instagram
        CreatorNetwork.TIKTOK -> R.string.workspace_upload_tiktok
        CreatorNetwork.OTHER -> R.string.workspace_upload_other
    },
)
