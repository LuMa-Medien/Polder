package com.lumamedien.polder.ui.files

import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.combinedClickable
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.aspectRatio
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.PlayCircle
import androidx.compose.material3.Icon
import androidx.compose.material3.LocalTextStyle
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.Shadow
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import coil3.compose.AsyncImage
import com.lumamedien.polder.R
import com.lumamedien.polder.data.files.FileBadges
import com.lumamedien.polder.data.files.FileItem
import com.lumamedien.polder.data.files.FilePreviewRules
import com.lumamedien.polder.ui.common.formatDuration
import com.lumamedien.polder.ui.oneui.BarMenuItem
import com.lumamedien.polder.ui.oneui.OneUi
import com.lumamedien.polder.ui.oneui.OneUiOverflowMenu
import com.lumamedien.polder.ui.oneui.OneUiText
import com.lumamedien.polder.ui.oneui.SelectionCircle

/** Dezenter Schatten unter weißer Schrift auf Vorschaubildern (wie auf den Kacheln der Galerie). */
private val BadgeShadow = Shadow(color = Color(0x8C000000), offset = Offset(0f, 1f), blurRadius = 4f)

/**
 * Vorschaubild einer Datei (`GET /files/nodes/{id}/preview/thumb`, Coil mit dem gemeinsamen OkHttp-Client –
 * Authorization per Interceptor, Plattencache je URL und Version). Bis es geladen ist bzw. ohne Vorschau: [icon].
 */
@Composable
internal fun FileThumbImage(item: FileItem, icon: ImageVector, iconTint: Color, iconSize: Dp, modifier: Modifier = Modifier) {
    val url = remember(item.id, item.versionId, item.preview?.thumb) { FilePreviewRules.thumbUrl(item) }
    var loaded by remember(url) { mutableStateOf(false) }
    Box(modifier, contentAlignment = Alignment.Center) {
        if (!loaded) Icon(icon, contentDescription = null, tint = iconTint, modifier = Modifier.size(iconSize))
        if (url != null) {
            AsyncImage(
                model = url,
                contentDescription = null,
                contentScale = ContentScale.Crop,
                modifier = Modifier.fillMaxSize(),
                onSuccess = { loaded = true },
                onError = { loaded = false },
            )
        }
    }
}

/** Kennzeichen auf einem Vorschaubild: Video (Dauer und ▶) unten rechts, RAW/360° unten links. */
@Composable
internal fun BoxScope.FileBadgeOverlay(badges: FileBadges, compact: Boolean) {
    val pad = if (compact) 3.dp else 6.dp
    if (badges.video) {
        Row(Modifier.align(Alignment.BottomEnd).padding(end = pad, bottom = pad), verticalAlignment = Alignment.CenterVertically) {
            val duration = if (compact) "" else formatDuration(badges.durationMs)
            if (duration.isNotEmpty()) {
                Text(
                    duration,
                    color = Color.White,
                    fontSize = 12.sp,
                    fontWeight = FontWeight.Medium,
                    style = LocalTextStyle.current.copy(shadow = BadgeShadow),
                    modifier = Modifier.padding(end = 2.dp),
                )
            }
            Icon(Icons.Filled.PlayCircle, contentDescription = null, tint = Color.White, modifier = Modifier.size(if (compact) 14.dp else 16.dp))
        }
    }
    if (badges.raw || badges.pano) {
        Row(Modifier.align(Alignment.BottomStart).padding(start = pad, bottom = pad), verticalAlignment = Alignment.CenterVertically) {
            if (badges.raw) BadgeChip("RAW", compact)
            if (badges.pano) {
                if (badges.raw) Spacer(Modifier.width(4.dp))
                BadgeChip(stringResource(R.string.badge_360), compact)
            }
        }
    }
}

@Composable
private fun BadgeChip(text: String, compact: Boolean) {
    Text(
        text,
        color = Color.White,
        fontSize = if (compact) 8.sp else 9.sp,
        fontWeight = FontWeight.Bold,
        style = LocalTextStyle.current.copy(shadow = BadgeShadow),
        modifier = Modifier
            .border(1.dp, Color(0xCCFFFFFF), RoundedCornerShape(3.dp))
            .padding(horizontal = 3.dp),
    )
}

/** Symbol bzw. Vorschaubild am Anfang einer Zeile der Dateiliste (48 dp, abgerundet). */
@Composable
internal fun FileRowLeading(item: FileItem, icon: ImageVector, iconTint: Color) {
    val badges = remember(item) { FilePreviewRules.badges(item) }
    if (!badges.thumb) {
        Icon(icon, contentDescription = null, tint = iconTint, modifier = Modifier.size(24.dp))
        return
    }
    val colors = OneUi.colors
    Box(Modifier.size(48.dp).clip(RoundedCornerShape(10.dp)).background(colors.placeholder)) {
        FileThumbImage(item, icon, iconTint, 24.dp, Modifier.fillMaxSize())
        FileBadgeOverlay(badges, compact = true)
    }
}

/**
 * Kachel des Rasters (wie „Eigene Dateien“ bei Samsung): quadratische Vorschau bzw. Symbol, darunter Name und ⋮.
 * Im Auswahlmodus Auswahlkreis oben links; Pflicht zur Urhebernennung als „© Nennung“ oben rechts.
 */
@Composable
internal fun FileGridTile(
    item: FileItem,
    icon: ImageVector,
    iconTint: Color,
    selectMode: Boolean,
    selected: Boolean,
    menu: List<BarMenuItem>,
    onClick: () -> Unit,
    onLongClick: () -> Unit,
) {
    val colors = OneUi.colors
    val badges = remember(item) { FilePreviewRules.badges(item) }
    Column(
        Modifier
            .fillMaxWidth()
            .clip(RoundedCornerShape(14.dp))
            .combinedClickable(role = Role.Button, onClick = onClick, onLongClick = onLongClick)
            .padding(4.dp),
    ) {
        Box(
            Modifier
                .fillMaxWidth()
                .aspectRatio(1f)
                .clip(RoundedCornerShape(12.dp))
                .background(if (badges.thumb) colors.placeholder else colors.card),
        ) {
            FileThumbImage(item, icon, iconTint, 40.dp, Modifier.fillMaxSize())
            if (badges.thumb) FileBadgeOverlay(badges, compact = false)
            FileCreditTileBadge(item)
            if (selectMode) {
                SelectionCircle(
                    selected = selected,
                    size = 22.dp,
                    outline = if (badges.thumb) Color.White else colors.inactive,
                    onTile = badges.thumb,
                    modifier = Modifier.align(Alignment.TopStart).padding(6.dp),
                )
            }
        }
        Row(Modifier.fillMaxWidth().padding(top = 2.dp), verticalAlignment = Alignment.CenterVertically) {
            Text(
                item.name,
                style = OneUiText.ListSecondary,
                color = colors.onBackground,
                maxLines = 2,
                overflow = TextOverflow.Ellipsis,
                modifier = Modifier.weight(1f).padding(start = 4.dp),
            )
            if (!selectMode && menu.isNotEmpty()) {
                OneUiOverflowMenu(items = menu, contentDescription = stringResource(R.string.cd_more_options), tint = colors.secondary)
            }
        }
    }
}

