@file:OptIn(androidx.compose.foundation.layout.ExperimentalLayoutApi::class)

package com.lumamedien.polder.ui.menu

import androidx.activity.compose.BackHandler
import androidx.compose.animation.AnimatedVisibility
import androidx.compose.animation.core.tween
import androidx.compose.animation.fadeIn
import androidx.compose.animation.fadeOut
import androidx.compose.animation.slideInVertically
import androidx.compose.animation.slideOutVertically
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.navigationBarsIgnoringVisibility
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.Archive
import androidx.compose.material.icons.outlined.Backup
import androidx.compose.material.icons.outlined.Delete
import androidx.compose.material.icons.outlined.Cloud
import androidx.compose.material.icons.outlined.Devices
import androidx.compose.material.icons.outlined.Link
import androidx.compose.material.icons.outlined.Mail
import androidx.compose.material.icons.outlined.Settings
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.lumamedien.polder.R
import com.lumamedien.polder.data.auth.ServerModules
import com.lumamedien.polder.data.model.GalleryFilter
import com.lumamedien.polder.ui.oneui.FloatingBarGap
import com.lumamedien.polder.ui.oneui.OneUi

/** Eintrag des Menü-Blatts. */
private class MenuEntry(val icon: ImageVector, val label: String, val onClick: () -> Unit, val badge: Int = 0)

/** Einträge je Zeile wie in der Samsung Galerie. */
private const val MENU_COLUMNS = 4

/**
 * Menü wie in der Samsung Galerie (One UI 7): kein eigener Bildschirm, sondern ein Blatt über dem aktuellen Tab –
 * abgedunkelter Hintergrund, Karte mit großem Radius, darin runde Symbolflächen mit Beschriftung (4 je Zeile).
 * Tippen daneben oder Zurück schließt; jeder Eintrag schließt das Blatt und öffnet sein Ziel. Bilder, Videos, Alben,
 * Favoriten und Dateien sind Hauptziele der unteren Leiste und stehen hier nicht mehr.
 * Abmelden und Kontodaten liegen in den Einstellungen.
 */
@Composable
fun MenuSheet(
    visible: Boolean,
    onDismiss: () -> Unit,
    onOpenFilter: (GalleryFilter) -> Unit,
    onOpenTrash: () -> Unit,
    onOpenBackupStatus: () -> Unit,
    onOpenSettings: () -> Unit,
    onOpenSessions: () -> Unit,
    onOpenInvitations: () -> Unit,
    onOpenDeviceBackups: () -> Unit,
    onOpenPairDevice: () -> Unit,
    modifier: Modifier = Modifier,
    /** Offene Einladungen (Zähler am Eintrag „Einladungen“). */
    invitationCount: Int = 0,
    /** Aktive Module des Servers: nicht aktivierte Bereiche erscheinen nicht im Menü. */
    modules: ServerModules = ServerModules(),
) {
    val colors = OneUi.colors
    BackHandler(enabled = visible) { onDismiss() }
    fun go(action: () -> Unit): () -> Unit = {
        onDismiss()
        action()
    }
    val entries = buildList {
        if (modules.photos) {
            add(MenuEntry(Icons.Outlined.Archive, stringResource(R.string.album_archive), go { onOpenFilter(GalleryFilter.Archive) }))
            add(MenuEntry(Icons.Outlined.Delete, stringResource(R.string.album_trash), go(onOpenTrash)))
        }
        if (modules.drive) add(MenuEntry(Icons.Outlined.Mail, stringResource(R.string.invitations_title), go(onOpenInvitations), badge = invitationCount))
        if (modules.backup) add(MenuEntry(Icons.Outlined.Cloud, stringResource(R.string.backups_title), go(onOpenDeviceBackups)))
        if (modules.canPair) add(MenuEntry(Icons.Outlined.Link, stringResource(R.string.pair_title), go(onOpenPairDevice)))
        if (modules.photos) add(MenuEntry(Icons.Outlined.Backup, stringResource(R.string.menu_backup), go(onOpenBackupStatus)))
        add(MenuEntry(Icons.Outlined.Devices, stringResource(R.string.sessions_title), go(onOpenSessions)))
        add(MenuEntry(Icons.Outlined.Settings, stringResource(R.string.settings_title), go(onOpenSettings)))
    }

    Box(modifier.fillMaxSize(), contentAlignment = Alignment.BottomCenter) {
        // Abdunkelung (auch über Status- und Navigationsleiste); Tippen schließt
        AnimatedVisibility(visible = visible, enter = fadeIn(tween(180)), exit = fadeOut(tween(150))) {
            Box(
                Modifier
                    .fillMaxSize()
                    .background(Color(0x8C000000))
                    .pointerInput(Unit) { detectTapGestures { onDismiss() } },
            )
        }
        AnimatedVisibility(
            visible = visible,
            enter = slideInVertically(tween(240)) { it / 3 } + fadeIn(tween(180)),
            exit = slideOutVertically(tween(180)) { it / 3 } + fadeOut(tween(150)),
        ) {
            Column(
                Modifier
                    .windowInsetsPadding(WindowInsets.navigationBarsIgnoringVisibility)
                    .padding(start = 10.dp, end = 10.dp, bottom = FloatingBarGap)
                    .widthIn(max = 560.dp)
                    .fillMaxWidth()
                    .clip(RoundedCornerShape(30.dp))
                    .background(colors.sheet)
                    // Tippen auf die Karte selbst schließt nicht
                    .pointerInput(Unit) { detectTapGestures { } }
                    .padding(horizontal = 6.dp, vertical = 22.dp),
                verticalArrangement = Arrangement.spacedBy(14.dp),
            ) {
                entries.chunked(MENU_COLUMNS).forEach { row ->
                    Row(Modifier.fillMaxWidth()) {
                        row.forEach { entry -> MenuButton(entry, Modifier.weight(1f)) }
                        repeat(MENU_COLUMNS - row.size) { Spacer(Modifier.weight(1f)) }
                    }
                }
            }
        }
    }
}

/** Runde graue Symbolfläche mit Beschriftung darunter. */
@Composable
private fun MenuButton(entry: MenuEntry, modifier: Modifier = Modifier) {
    val colors = OneUi.colors
    Column(
        modifier
            .clip(RoundedCornerShape(18.dp))
            .clickable(role = Role.Button, onClick = entry.onClick)
            .padding(horizontal = 2.dp, vertical = 6.dp),
        horizontalAlignment = Alignment.CenterHorizontally,
    ) {
        Box {
            Box(
                Modifier.size(52.dp).clip(CircleShape).background(colors.sheetButton),
                contentAlignment = Alignment.Center,
            ) {
                Icon(entry.icon, contentDescription = null, tint = colors.onBackground, modifier = Modifier.size(24.dp))
            }
            if (entry.badge > 0) {
                Box(
                    Modifier
                        .align(Alignment.TopEnd)
                        .defaultMinSize(minWidth = 20.dp, minHeight = 20.dp)
                        .clip(CircleShape)
                        .background(colors.danger)
                        .padding(horizontal = 5.dp),
                    contentAlignment = Alignment.Center,
                ) {
                    Text(entry.badge.coerceAtMost(99).toString(), color = Color.White, fontSize = 11.sp, lineHeight = 14.sp)
                }
            }
        }
        Text(
            entry.label,
            color = colors.onBackground,
            fontSize = 14.sp,
            lineHeight = 18.sp,
            textAlign = TextAlign.Center,
            maxLines = 2,
            modifier = Modifier.padding(top = 10.dp),
        )
    }
}
