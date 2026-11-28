package com.lumamedien.polder.ui.oneui

import androidx.compose.animation.AnimatedVisibility
import androidx.compose.animation.animateColorAsState
import androidx.compose.animation.core.MutableTransitionState
import androidx.compose.animation.core.tween
import androidx.compose.animation.fadeIn
import androidx.compose.animation.fadeOut
import androidx.compose.animation.slideInVertically
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawing
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.Immutable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import androidx.compose.ui.window.Dialog
import androidx.compose.ui.window.DialogProperties

/** Schaltfläche eines One-UI-Dialogs. */
@Immutable
class DialogAction(
    val text: String,
    val onClick: () -> Unit,
    val destructive: Boolean = false,
    val emphasized: Boolean = false,
)

/**
 * Dialog im One-UI-Stil: unten ausgerichtet, stark abgerundet, gleitet von unten ein, Text-Buttons nebeneinander
 * mit Trennstrich (bei mehr als zwei Aktionen untereinander). Der Inhalt scrollt, wenn der Platz nicht reicht
 * (Querformat, große Schrift). Tippen daneben schließt, wenn [dismissOnOutside] gesetzt ist.
 */
@Composable
fun OneUiDialog(
    title: String,
    onDismissRequest: () -> Unit,
    actions: List<DialogAction>,
    modifier: Modifier = Modifier,
    message: String? = null,
    dismissOnOutside: Boolean = true,
    content: (@Composable ColumnScope.() -> Unit)? = null,
) {
    val colors = OneUi.colors
    val appear = remember { MutableTransitionState(false).apply { targetState = true } }
    Dialog(
        onDismissRequest = onDismissRequest,
        properties = DialogProperties(usePlatformDefaultWidth = false, dismissOnClickOutside = dismissOnOutside),
    ) {
        Box(
            Modifier
                .fillMaxSize()
                // pointerInput statt clickable: kein „Doppeltippen zum Aktivieren“ für die Abdunkelungsfläche
                .pointerInput(dismissOnOutside) {
                    detectTapGestures { if (dismissOnOutside) onDismissRequest() }
                }
                .windowInsetsPadding(WindowInsets.safeDrawing)
                .padding(12.dp),
            contentAlignment = Alignment.BottomCenter,
        ) {
            AnimatedVisibility(
                visibleState = appear,
                enter = slideInVertically(tween(220)) { it / 2 } + fadeIn(tween(180)),
                exit = fadeOut(tween(120)),
            ) {
                Column(
                    modifier
                        .widthIn(max = 480.dp)
                        .fillMaxWidth()
                        .clip(RoundedCornerShape(OneUiDimens.DialogRadius))
                        .background(colors.cardElevated)
                        .pointerInput(Unit) { detectTapGestures { } },
                ) {
                    Column(
                        Modifier
                            .weight(1f, fill = false)
                            .verticalScroll(rememberScrollState())
                            .fillMaxWidth()
                            .padding(start = 24.dp, end = 24.dp, top = 24.dp, bottom = 8.dp),
                        horizontalAlignment = Alignment.Start,
                    ) {
                        Text(title, style = OneUiText.DialogTitle, modifier = Modifier.fillMaxWidth())
                        if (message != null) {
                            Text(
                                message,
                                style = OneUiText.DialogMessage,
                                color = colors.onBackground.copy(alpha = 0.8f),
                                modifier = Modifier.fillMaxWidth().padding(top = 12.dp),
                            )
                        }
                        if (content != null) {
                            Spacer(Modifier.height(10.dp))
                            content()
                        }
                    }
                    DialogButtons(actions)
                }
            }
        }
    }
}

@Composable
private fun DialogButtons(actions: List<DialogAction>) {
    val colors = OneUi.colors
    if (actions.size <= 2) {
        Row(Modifier.fillMaxWidth().padding(start = 12.dp, end = 12.dp, bottom = 6.dp).height(52.dp)) {
            actions.forEachIndexed { index, action ->
                if (index > 0) {
                    Box(
                        Modifier
                            .align(Alignment.CenterVertically)
                            .width(1.dp)
                            .height(20.dp)
                            .background(colors.divider),
                    )
                }
                DialogButton(action, Modifier.weight(1f).fillMaxHeight())
            }
        }
    } else {
        Column(Modifier.fillMaxWidth()) {
            actions.forEach { action ->
                OneUiDivider(startIndent = 0.dp, endIndent = 0.dp)
                DialogButton(action, Modifier.fillMaxWidth().height(52.dp))
            }
        }
    }
}

@Composable
private fun DialogButton(action: DialogAction, modifier: Modifier) {
    val colors = OneUi.colors
    Box(
        modifier
            .clip(RoundedCornerShape(18.dp))
            .clickable(role = Role.Button, onClick = action.onClick),
        contentAlignment = Alignment.Center,
    ) {
        Text(
            action.text,
            style = OneUiText.Button,
            color = if (action.destructive) colors.danger else colors.accent,
            fontWeight = if (action.emphasized) FontWeight.Bold else FontWeight.SemiBold,
            textAlign = TextAlign.Center,
            modifier = Modifier.padding(horizontal = 12.dp),
        )
    }
}

/** Auswahlzeile wie in One-UI-Dialogen: Radio-Knopf links, Beschriftung daneben. */
@Composable
fun OneUiChoiceRow(
    label: String,
    selected: Boolean,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
    /** Zusatzangabe rechts (grau), z. B. „≈ 1,2 GB“. */
    trailing: String? = null,
) {
    Row(
        modifier
            .fillMaxWidth()
            .clip(RoundedCornerShape(14.dp))
            .selectable(selected = selected, role = Role.RadioButton, onClick = onClick)
            .padding(horizontal = 2.dp, vertical = 13.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        OneUiRadio(selected)
        Spacer(Modifier.width(16.dp))
        Text(label, style = OneUiText.ListTitle, modifier = Modifier.weight(1f))
        if (trailing != null) {
            Spacer(Modifier.width(12.dp))
            Text(trailing, style = OneUiText.ListSecondary, color = OneUi.colors.secondary)
        }
    }
}

/** Radio-Knopf im One-UI-Stil: grauer Ring, ausgewählt blauer Ring mit Punkt. */
@Composable
fun OneUiRadio(selected: Boolean, modifier: Modifier = Modifier) {
    val colors = OneUi.colors
    val ring by animateColorAsState(if (selected) colors.control else colors.inactive, label = "radioRing")
    Box(
        modifier
            .size(22.dp)
            .drawBehind {
                val radius = size.minDimension / 2f
                val stroke = 2.dp.toPx()
                drawCircle(ring, radius = radius - stroke / 2f, style = Stroke(width = stroke))
                if (selected) drawCircle(ring, radius = radius * 0.5f)
            },
    )
}
