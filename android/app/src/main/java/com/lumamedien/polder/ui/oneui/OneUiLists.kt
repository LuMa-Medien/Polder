package com.lumamedien.polder.ui.oneui

import androidx.compose.animation.animateColorAsState
import androidx.compose.animation.core.animateDpAsState
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.offset
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.selection.toggleable
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.Icon
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.alpha
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.shadow
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp

/** Gruppierter Listencontainer mit stark abgerundeten Ecken (Menü, Einstellungen, Details). */
@Composable
fun RoundedListGroup(modifier: Modifier = Modifier, content: @Composable ColumnScope.() -> Unit) {
    Column(
        modifier
            .fillMaxWidth()
            .clip(RoundedCornerShape(OneUiDimens.GroupRadius))
            .background(OneUi.colors.card),
        content = content,
    )
}

/** Eingerückte Trennlinie wie in One UI. */
@Composable
fun OneUiDivider(modifier: Modifier = Modifier, startIndent: Dp = 20.dp, endIndent: Dp = 20.dp) {
    Box(
        modifier
            .fillMaxWidth()
            .padding(start = startIndent, end = endIndent)
            .height(1.dp)
            .background(OneUi.colors.divider),
    )
}

/** Abschnittsüberschrift über einer Gruppe (One UI: klein, dunkelgrau, bündig mit dem Zeilentext). */
@Composable
fun OneUiSectionTitle(text: String, modifier: Modifier = Modifier) {
    Text(
        text,
        style = OneUiText.Section,
        color = OneUi.colors.secondary,
        modifier = modifier
            .fillMaxWidth()
            .padding(start = 20.dp, end = 20.dp, top = 22.dp, bottom = 8.dp)
            .semantics { heading() },
    )
}

/** Symbol am Zeilenanfang. */
@Composable
fun OneUiRowIcon(icon: ImageVector, tint: Color = OneUi.colors.onBackground) {
    Icon(icon, contentDescription = null, tint = tint, modifier = Modifier.size(24.dp))
}

/** Eine Zeile in einer [RoundedListGroup]. Ohne [onClick] nicht anklickbar. */
@Composable
fun OneUiListRow(
    title: String,
    modifier: Modifier = Modifier,
    subtitle: String? = null,
    leading: (@Composable () -> Unit)? = null,
    trailing: (@Composable () -> Unit)? = null,
    titleColor: Color = Color.Unspecified,
    /** One UI zeigt gewählte Werte (z. B. „4 Spalten“) in Blau: dann [OneUiColors.accent] übergeben. */
    subtitleColor: Color = Color.Unspecified,
    enabled: Boolean = true,
    onClick: (() -> Unit)? = null,
) {
    val colors = OneUi.colors
    Row(
        modifier
            .fillMaxWidth()
            .then(if (onClick != null) Modifier.clickable(enabled = enabled, role = Role.Button, onClick = onClick) else Modifier)
            .defaultMinSize(minHeight = OneUiDimens.RowMinHeight)
            .padding(horizontal = 20.dp, vertical = 12.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        if (leading != null) {
            leading()
            Spacer(Modifier.width(16.dp))
        }
        Column(Modifier.weight(1f).alpha(if (enabled) 1f else 0.4f)) {
            Text(title, style = OneUiText.ListTitle, color = titleColor)
            if (subtitle != null) {
                Text(
                    subtitle,
                    style = OneUiText.ListSecondary,
                    color = if (subtitleColor != Color.Unspecified) subtitleColor else colors.secondary,
                    modifier = Modifier.padding(top = 2.dp),
                )
            }
        }
        if (trailing != null) {
            Spacer(Modifier.width(12.dp))
            trailing()
        }
    }
}

/** Rein darstellender Schalter im One-UI-Stil (blaue Spur, weißer Knopf mit leichtem Schatten). */
@Composable
fun OneUiSwitch(checked: Boolean, modifier: Modifier = Modifier, enabled: Boolean = true) {
    val colors = OneUi.colors
    val track by animateColorAsState(if (checked) colors.control else colors.switchOff, label = "switchTrack")
    val thumbX by animateDpAsState(if (checked) 21.dp else 3.dp, label = "switchThumb")
    Box(
        modifier
            .size(width = 46.dp, height = 28.dp)
            .alpha(if (enabled) 1f else 0.4f)
            .clip(CircleShape)
            .background(track),
    ) {
        Box(
            Modifier
                .align(Alignment.CenterStart)
                .offset(x = thumbX)
                .size(22.dp)
                .shadow(1.5.dp, CircleShape)
                .background(Color.White, CircleShape),
        )
    }
}

/** Zeile mit One-UI-Schalter; die ganze Zeile ist die Schaltfläche. */
@Composable
fun OneUiSwitchRow(
    title: String,
    checked: Boolean,
    onCheckedChange: (Boolean) -> Unit,
    modifier: Modifier = Modifier,
    subtitle: String? = null,
    enabled: Boolean = true,
) {
    OneUiListRow(
        title = title,
        subtitle = subtitle,
        enabled = enabled,
        modifier = modifier.toggleable(
            value = checked,
            enabled = enabled,
            role = Role.Switch,
            onValueChange = onCheckedChange,
        ),
        trailing = { OneUiSwitch(checked = checked, enabled = enabled) },
    )
}

/** Gefüllte, runde Hauptschaltfläche im Akzent. */
@Composable
fun OneUiPrimaryButton(
    text: String,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
    enabled: Boolean = true,
) {
    val colors = OneUi.colors
    Button(
        onClick = onClick,
        modifier = modifier.defaultMinSize(minHeight = 52.dp),
        enabled = enabled,
        shape = RoundedCornerShape(26.dp),
        colors = ButtonDefaults.buttonColors(containerColor = colors.control, contentColor = Color.White),
        elevation = null,
        contentPadding = PaddingValues(horizontal = 28.dp, vertical = 12.dp),
    ) {
        Text(text, style = OneUiText.Button)
    }
}

/** Zurückhaltende Schaltfläche mit Rand. */
@Composable
fun OneUiSecondaryButton(
    text: String,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
    enabled: Boolean = true,
) {
    val colors = OneUi.colors
    OutlinedButton(
        onClick = onClick,
        modifier = modifier.defaultMinSize(minHeight = 48.dp),
        enabled = enabled,
        shape = RoundedCornerShape(24.dp),
        contentPadding = PaddingValues(horizontal = 24.dp, vertical = 10.dp),
    ) {
        Text(text, style = OneUiText.Button, color = colors.accent)
    }
}

/** Reiner Textbutton im Akzent (graue Ripple statt blauer Welle wie bei Material). */
@Composable
fun OneUiTextButton(text: String, onClick: () -> Unit, modifier: Modifier = Modifier, enabled: Boolean = true) {
    Box(
        modifier
            .defaultMinSize(minWidth = 64.dp, minHeight = OneUiDimens.TouchTarget)
            .clip(RoundedCornerShape(20.dp))
            .clickable(enabled = enabled, role = Role.Button, onClick = onClick)
            .padding(horizontal = 14.dp, vertical = 8.dp),
        contentAlignment = Alignment.Center,
    ) {
        Text(text, style = OneUiText.Button, color = OneUi.colors.accent.copy(alpha = if (enabled) 1f else 0.4f))
    }
}

/** Leerzustand wie in der Samsung Galerie: zurückhaltend, graues Symbol und grauer Text, optional Aktion. */
@Composable
fun OneUiEmptyState(
    icon: ImageVector,
    title: String,
    modifier: Modifier = Modifier,
    message: String? = null,
    action: (@Composable () -> Unit)? = null,
) {
    val colors = OneUi.colors
    Column(
        modifier.fillMaxWidth().padding(horizontal = 40.dp, vertical = 32.dp),
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.Center,
    ) {
        Icon(icon, contentDescription = null, tint = colors.inactive.copy(alpha = 0.7f), modifier = Modifier.size(56.dp))
        Spacer(Modifier.height(16.dp))
        Text(title, style = OneUiText.ListTitle, fontSize = 19.sp, color = colors.secondary, textAlign = TextAlign.Center)
        if (message != null) {
            Text(
                message,
                style = OneUiText.ListSecondary,
                color = colors.secondary,
                textAlign = TextAlign.Center,
                modifier = Modifier.padding(top = 8.dp),
            )
        }
        if (action != null) {
            Spacer(Modifier.height(20.dp))
            action()
        }
    }
}
