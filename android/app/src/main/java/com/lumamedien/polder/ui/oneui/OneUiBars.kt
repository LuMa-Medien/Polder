@file:OptIn(androidx.compose.foundation.layout.ExperimentalLayoutApi::class)

package com.lumamedien.polder.ui.oneui

import androidx.compose.animation.animateColorAsState
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.RowScope
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.navigationBarsIgnoringVisibility
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.selection.toggleable
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Menu
import androidx.compose.material.icons.filled.MoreVert
import androidx.compose.material.icons.outlined.FavoriteBorder
import androidx.compose.material.icons.outlined.Folder
import androidx.compose.material.icons.outlined.Image
import androidx.compose.material.icons.outlined.PhotoAlbum
import androidx.compose.material.icons.outlined.VideoLibrary
import androidx.compose.material3.DropdownMenu
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.SideEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.runtime.compositionLocalOf
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.draw.shadow
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.lumamedien.polder.R

/**
 * Reiter der unteren Navigation: fünf Hauptziele (Bilder, Videos, Alben, Favoriten, Dateien); „Menü“ öffnet das
 * Menü-Blatt statt einer Seite.
 */
enum class OneUiTab { PICTURES, VIDEOS, ALBUMS, FAVORITES, FILES, MENU }

/** Höhe der schwebenden Leiste und ihr Abstand zur Systemleiste. */
val FloatingBarHeight = 60.dp
val FloatingBarGap = 8.dp

/**
 * Freier Platz, den Inhalte unter der schwebenden Leiste lassen müssen (inkl. Systemleiste), damit das
 * letzte Element erreichbar bleibt. 0 = keine Leiste sichtbar.
 */
val LocalBottomBarPadding = compositionLocalOf { 0.dp }

/** Schwebende Pille wie in der Samsung Galerie (One UI 7): voll gerundet, halbtransparent, Inhalt scrollt dahinter. */
@Composable
private fun FloatingPill(
    modifier: Modifier = Modifier,
    /** true = so breit wie der Bildschirm erlaubt (Einträge teilen sich die Breite), sonst so breit wie der Inhalt. */
    fillWidth: Boolean = false,
    content: @Composable RowScope.() -> Unit,
) {
    val colors = OneUi.colors
    Row(
        modifier
            .windowInsetsPadding(WindowInsets.navigationBarsIgnoringVisibility)
            .padding(start = if (fillWidth) 10.dp else 16.dp, end = if (fillWidth) 10.dp else 16.dp, bottom = FloatingBarGap)
            .then(if (fillWidth) Modifier.widthIn(max = PillMaxWidth).fillMaxWidth() else Modifier)
            .then(if (colors.dark) Modifier else Modifier.shadow(10.dp, CircleShape, clip = false))
            .clip(CircleShape)
            .background(colors.floatingBar)
            .height(FloatingBarHeight)
            .padding(5.dp),
        verticalAlignment = Alignment.CenterVertically,
        content = content,
    )
}

/** Größte Breite der Navigationspille (auf Tablets/Querformat bleibt sie kompakt). */
private val PillMaxWidth = 560.dp

/** Breite des reinen Symbol-Eintrags „Menü“. */
private val PillMenuWidth = 48.dp

/**
 * Untere Navigation als schwebende Pille: „Bilder“, „Videos“, „Alben“, „Favoriten“, „Dateien“ und rechts das
 * Menü (nur Symbol) – jeweils Symbol über Text, der aktive Eintrag mit hellerer Hinterlegung und fettem Text. Die
 * fünf Ziele teilen sich die Breite zu gleichen Teilen, damit auch bei 360 dp nichts abgeschnitten wird oder springt.
 */
@Composable
fun OneUiBottomTabs(
    selected: OneUiTab?,
    onSelect: (OneUiTab) -> Unit,
    modifier: Modifier = Modifier,
    /** Modul „Fotos“ aktiv (Bilder, Videos, Alben, Favoriten)? Sonst fehlen diese Ziele. */
    photos: Boolean = true,
    /** Modul „Drive“ aktiv („Dateien“)? Sonst fehlt das Ziel. */
    drive: Boolean = true,
) {
    FloatingPill(modifier, fillWidth = true) {
        if (photos) {
            TabEntry(Icons.Outlined.Image, R.string.nav_pictures, selected == OneUiTab.PICTURES) { onSelect(OneUiTab.PICTURES) }
            TabEntry(Icons.Outlined.VideoLibrary, R.string.nav_videos, selected == OneUiTab.VIDEOS) { onSelect(OneUiTab.VIDEOS) }
            TabEntry(Icons.Outlined.PhotoAlbum, R.string.nav_albums, selected == OneUiTab.ALBUMS) { onSelect(OneUiTab.ALBUMS) }
            TabEntry(Icons.Outlined.FavoriteBorder, R.string.nav_favorites, selected == OneUiTab.FAVORITES) { onSelect(OneUiTab.FAVORITES) }
        }
        if (drive) TabEntry(Icons.Outlined.Folder, R.string.nav_files, selected == OneUiTab.FILES) { onSelect(OneUiTab.FILES) }
        PillItem(
            icon = Icons.Filled.Menu,
            label = stringResource(R.string.nav_menu),
            selected = selected == OneUiTab.MENU,
            role = Role.Button,
            showLabel = false,
            modifier = Modifier.width(PillMenuWidth),
        ) { onSelect(OneUiTab.MENU) }
    }
}

@Composable
private fun RowScope.TabEntry(icon: ImageVector, label: Int, selected: Boolean, onClick: () -> Unit) {
    PillItem(
        icon = icon,
        label = stringResource(label),
        selected = selected,
        role = Role.Tab,
        modifier = Modifier.weight(1f),
        labelStyle = PillTabLabelStyle,
        onClick = onClick,
    )
}

/** Feste Maße eines Pillen-Eintrags: beim Wechsel aktiv/inaktiv verschiebt sich nichts. */
private val PillItemWidth = 84.dp
private val PillIconSize = 24.dp
private val PillLabelHeight = 17.dp

/**
 * Eintrag der Pille: Symbol über Text in fester Fläche. Aktiv = hellere Hinterlegung (nur Farbe, keine
 * Größenänderung) und fetter Text; die Breite der fetten Variante ist immer reserviert, der Text bleibt zentriert.
 */
@Composable
private fun PillItem(
    icon: ImageVector,
    label: String,
    selected: Boolean,
    role: Role,
    modifier: Modifier = Modifier,
    enabled: Boolean = true,
    /** false = nur das Symbol (Beschriftung dient als Inhaltsbeschreibung), z. B. „Menü“. */
    showLabel: Boolean = true,
    labelStyle: TextStyle = PillLabelStyle,
    onClick: () -> Unit,
) {
    val colors = OneUi.colors
    val background by animateColorAsState(if (selected) colors.floatingActive else Color.Transparent, label = "pillItem")
    val tint = if (enabled) colors.onBackground else colors.inactive.copy(alpha = 0.6f)
    Box(
        modifier
            .fillMaxHeight()
            .clip(CircleShape)
            .drawBehind { drawRect(background) }
            .selectable(selected = selected, enabled = enabled, role = role, onClick = onClick),
        contentAlignment = Alignment.Center,
    ) {
        if (!showLabel) {
            Icon(icon, contentDescription = label, tint = tint, modifier = Modifier.size(PillIconSize))
        } else {
            Column(horizontalAlignment = Alignment.CenterHorizontally) {
                Box(Modifier.size(PillIconSize), contentAlignment = Alignment.Center) {
                    Icon(icon, contentDescription = null, tint = tint, modifier = Modifier.size(PillIconSize))
                }
                Spacer(Modifier.height(2.dp))
                Box(Modifier.height(PillLabelHeight), contentAlignment = Alignment.Center) {
                    // Platzhalter in Fettschrift reserviert die Breite, damit der Wechsel nichts verschiebt
                    Text(label, style = labelStyle, fontWeight = FontWeight.Bold, color = Color.Transparent, maxLines = 1, softWrap = false)
                    Text(
                        label,
                        style = labelStyle,
                        color = tint,
                        fontWeight = if (selected) FontWeight.Bold else FontWeight.Normal,
                        maxLines = 1,
                        softWrap = false,
                        textAlign = TextAlign.Center,
                    )
                }
            }
        }
    }
}

private val PillLabelStyle = TextStyle(fontSize = 13.sp, lineHeight = 16.sp)

/** Beschriftung der Navigationseinträge: kleiner, damit fünf Ziele auch bei 360 dp Breite nebeneinander passen. */
private val PillTabLabelStyle = TextStyle(fontSize = 11.sp, lineHeight = 14.sp)

/** Eintrag im „Mehr“-Menü einer Aktion. */
class BarMenuItem(val label: String, val onClick: () -> Unit)

/**
 * Aktion der Auswahl-Leiste: Icon mit Beschriftung darunter. Mit [menu] öffnet ein Klick ein Menü
 * (z. B. „Mehr“), sonst wird [onClick] aufgerufen.
 */
class BarAction(
    val icon: ImageVector,
    val label: String,
    val enabled: Boolean = true,
    val menu: List<BarMenuItem> = emptyList(),
    val onClick: () -> Unit = {},
)

/** Aktionsleiste bei Mehrfachauswahl: dieselbe schwebende Pille wie die Navigation, mit Symbol und Text. */
@Composable
fun OneUiSelectionBar(actions: List<BarAction>, modifier: Modifier = Modifier) {
    FloatingPill(modifier) {
        actions.forEach { action -> BarActionItem(action) }
    }
}

@Composable
private fun BarActionItem(action: BarAction) {
    var menuOpen by remember { mutableStateOf(false) }
    Box {
        PillItem(
            icon = action.icon,
            label = action.label,
            selected = false,
            role = Role.Button,
            enabled = action.enabled,
            modifier = Modifier.width(PillItemWidth),
        ) { if (action.menu.isNotEmpty()) menuOpen = true else action.onClick() }
        OneUiDropdownMenu(expanded = menuOpen, onDismissRequest = { menuOpen = false }) {
            action.menu.forEach { item ->
                OneUiMenuItem(item.label) {
                    menuOpen = false
                    item.onClick()
                }
            }
        }
    }
}

/** Pop-up-Menü im One-UI-Stil: stark abgerundet, ohne Tönung, mit weichem Schatten. */
@Composable
fun OneUiDropdownMenu(
    expanded: Boolean,
    onDismissRequest: () -> Unit,
    modifier: Modifier = Modifier,
    content: @Composable ColumnScope.() -> Unit,
) {
    DropdownMenu(
        expanded = expanded,
        onDismissRequest = onDismissRequest,
        modifier = modifier.widthIn(min = 180.dp),
        shape = RoundedCornerShape(OneUiDimens.PopupRadius),
        containerColor = OneUi.colors.cardElevated,
        tonalElevation = 0.dp,
        shadowElevation = 10.dp,
        content = content,
    )
}

/** Eintrag eines [OneUiDropdownMenu]. */
@Composable
fun OneUiMenuItem(text: String, onClick: () -> Unit) {
    DropdownMenuItem(
        text = { Text(text, style = OneUiText.MenuItem) },
        onClick = onClick,
        contentPadding = PaddingValues(horizontal = 24.dp, vertical = 2.dp),
    )
}

/**
 * Brücke zwischen Bildschirm und Hauptleiste: Bildschirme veröffentlichen ihre Auswahl-Aktionen, die
 * Navigation ersetzt damit die untere Leiste (null = normale Tabs).
 */
@Stable
class BottomBarController {
    var selectionActions: List<BarAction>? by mutableStateOf(null)
}

val LocalBottomBarController = staticCompositionLocalOf { BottomBarController() }

/** Veröffentlicht [actions] (null = keine Auswahl) und nimmt sie beim Verlassen zurück. */
@Composable
fun PublishSelectionBar(actions: List<BarAction>?) {
    val controller = LocalBottomBarController.current
    SideEffect { controller.selectionActions = actions }
    DisposableEffect(controller) {
        onDispose { controller.selectionActions = null }
    }
}

/** „⋮“-Menü für die kompakte Kopfleiste. */
@Composable
fun OneUiOverflowMenu(
    items: List<BarMenuItem>,
    contentDescription: String,
    modifier: Modifier = Modifier,
    tint: Color = androidx.compose.material3.LocalContentColor.current,
) {
    var open by remember { mutableStateOf(false) }
    Box(modifier) {
        OneUiIconButton(Icons.Filled.MoreVert, contentDescription, onClick = { open = true }, tint = tint)
        OneUiDropdownMenu(expanded = open, onDismissRequest = { open = false }) {
            items.forEach { item ->
                OneUiMenuItem(item.label) {
                    open = false
                    item.onClick()
                }
            }
        }
    }
}

/** „Alle“-Auswahl in der Kopfleiste des Auswahlmodus wie in One UI: Kreis, darunter klein „Alle“. */
@Composable
fun SelectAllToggle(allSelected: Boolean, onToggle: () -> Unit, modifier: Modifier = Modifier) {
    Column(
        modifier
            .heightIn(min = OneUiDimens.TouchTarget)
            .clip(RoundedCornerShape(14.dp))
            .toggleable(value = allSelected, role = Role.Checkbox, onValueChange = { onToggle() })
            .padding(horizontal = 12.dp, vertical = 2.dp),
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.Center,
    ) {
        SelectionCircle(selected = allSelected, size = 22.dp, outline = OneUi.colors.inactive, onTile = false)
        Text(
            stringResource(R.string.select_all),
            style = OneUiText.Caption,
            fontSize = 11.sp,
            color = OneUi.colors.onBackground,
            maxLines = 1,
            modifier = Modifier.padding(top = 1.dp),
        )
    }
}
