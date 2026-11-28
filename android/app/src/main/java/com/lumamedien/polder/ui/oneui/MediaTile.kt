package com.lumamedien.polder.ui.oneui

import androidx.compose.animation.AnimatedVisibility
import androidx.compose.animation.animateColorAsState
import androidx.compose.animation.expandHorizontally
import androidx.compose.animation.fadeIn
import androidx.compose.animation.fadeOut
import androidx.compose.animation.shrinkHorizontally
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.aspectRatio
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.offset
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.selection.toggleable
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Check
import androidx.compose.material.icons.filled.Favorite
import androidx.compose.material.icons.filled.PlayCircle
import androidx.compose.material.icons.outlined.Cloud
import androidx.compose.material.icons.outlined.CloudOff
import androidx.compose.material.icons.outlined.CloudUpload
import androidx.compose.material3.Icon
import androidx.compose.material3.LocalTextStyle
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.Immutable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.platform.LocalContext
import coil3.memory.MemoryCache
import coil3.request.ImageRequest
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.Shadow
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.onClick
import androidx.compose.ui.semantics.onLongClick
import androidx.compose.ui.semantics.selected
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import coil3.compose.AsyncImage
import com.lumamedien.polder.R
import com.lumamedien.polder.data.model.GalleryItem
import com.lumamedien.polder.data.model.ItemState
import com.lumamedien.polder.data.preview.coil.thumbRequest
import com.lumamedien.polder.ui.common.formatDuration
import com.lumamedien.polder.util.DateLabels
import java.time.LocalDate

/** Wie viel Overlay eine Kachel zeigt (hängt von ihrer Größe ab). */
enum class TileDensity { NORMAL, COMPACT, MICRO }

/** Beschriftungen für die Bedienungshilfen, einmal je Raster gelesen statt je Kachel. */
@Immutable
class TileTexts(val photo: String, val video: String, val withDate: String, val withDuration: String)

@Composable
fun rememberTileTexts(): TileTexts {
    val photo = stringResource(R.string.cd_photo)
    val video = stringResource(R.string.cd_video)
    val withDate = stringResource(R.string.cd_media_date)
    val withDuration = stringResource(R.string.cd_media_duration)
    return remember(photo, video, withDate, withDuration) { TileTexts(photo, video, withDate, withDuration) }
}

/**
 * Auswahlkreis wie in One UI: leer = weißer Ring mit leichtem Schatten (auf Kacheln) bzw. grauer Ring (in Listen),
 * ausgewählt = blau gefüllter Kreis mit weißem Haken.
 */
@Composable
fun SelectionCircle(
    selected: Boolean,
    modifier: Modifier = Modifier,
    size: Dp = 24.dp,
    outline: Color = Color.White,
    /** Auf einer Kachel: dunkler Schatten und Tönung, damit der Ring auf hellen Bildern sichtbar bleibt. */
    onTile: Boolean = outline == Color.White,
) {
    val colors = OneUi.colors
    val fill by animateColorAsState(if (selected) colors.control else Color.Transparent, label = "circleFill")
    Box(
        modifier
            .size(size)
            .drawBehind {
                val radius = this.size.minDimension / 2f
                val stroke = (radius * 0.14f).coerceIn(1.dp.toPx(), 2.dp.toPx())
                if (onTile) {
                    // weicher Schatten und leichte Tönung hinter dem Ring
                    drawCircle(Color(0x29000000), radius = radius)
                    drawCircle(Color(0x33000000), radius = radius, style = Stroke(width = stroke + 1.5f))
                }
                if (selected) {
                    drawCircle(fill, radius = radius)
                    if (onTile) drawCircle(Color.White, radius = radius - stroke / 2f, style = Stroke(width = stroke))
                } else {
                    drawCircle(outline, radius = radius - stroke / 2f, style = Stroke(width = stroke))
                }
            },
        contentAlignment = Alignment.Center,
    ) {
        if (selected) {
            Icon(Icons.Filled.Check, contentDescription = null, tint = Color.White, modifier = Modifier.size(size * 0.66f))
        }
    }
}

/** Dezenter Schatten unter weißer Schrift auf Kacheln (statt eines dunklen Verlaufs). */
private val TileTextShadow = Shadow(color = Color(0x8C000000), offset = Offset(0f, 1f), blurRadius = 4f)

/** Weißes Symbol mit leichtem Schatten (für Overlays auf Kacheln). */
@Composable
private fun ShadowedIcon(icon: ImageVector, description: String?, size: Dp, modifier: Modifier = Modifier, tint: Color = Color.White) {
    Box(modifier.size(size)) {
        Icon(
            icon,
            contentDescription = null,
            tint = Color(0x59000000),
            modifier = Modifier.matchParentSize().offset(y = 0.75.dp),
        )
        Icon(icon, contentDescription = description, tint = tint, modifier = Modifier.matchParentSize())
    }
}

/**
 * Rasterkachel: quadratisch ohne Rundung, Vorschau, Overlays (Video-Dauer, Favorit, RAW, Cloud/Status) und
 * Auswahlkreis oben links. Berührungen verarbeitet das Raster ([PinchZoomGrid]); [onActivate]/[onSelectStart]
 * dienen nur der Barrierefreiheit.
 */
@Composable
fun MediaTile(
    item: GalleryItem,
    selected: Boolean,
    selectionMode: Boolean,
    density: TileDensity,
    onActivate: () -> Unit,
    onSelectStart: () -> Unit,
    modifier: Modifier = Modifier,
    texts: TileTexts = rememberTileTexts(),
    /** Dezentes Symbol „nur auf dem Gerät“ (nur in der Tagesansicht ab 3 Spalten). */
    showLocalBadge: Boolean = false,
    overlay: @Composable BoxScope.() -> Unit = {},
) {
    val colors = OneUi.colors
    val description = remember(item.key, item.isVideo, item.durationMs, item.localDateEpochDay, texts) {
        val kind = if (item.isVideo) {
            val duration = formatDuration(item.durationMs)
            if (duration.isEmpty()) texts.video else String.format(texts.withDuration, texts.video, duration)
        } else {
            texts.photo
        }
        String.format(texts.withDate, kind, DateLabels.shortDateWithYear(LocalDate.ofEpochDay(item.localDateEpochDay)))
    }
    // Beim Pinch-Zoom ändert sich die Kachelgröße: das schon geladene Vorschaubild bleibt als Platzhalter
    // stehen, bis die neue Größe da ist (kein Aufblitzen leerer Kacheln)
    val context = LocalContext.current
    var loadedKey by remember(item.key) { mutableStateOf<MemoryCache.Key?>(null) }
    val model = remember(item.key, item.contentUri, item.isVideo, item.mimeType, loadedKey) {
        ImageRequest.Builder(context)
            .data(item.thumbRequest())
            .placeholderMemoryCacheKey(loadedKey)
            .build()
    }
    val isSelected = selected
    val circleSize = when (density) {
        TileDensity.NORMAL -> 22.dp
        TileDensity.COMPACT -> 16.dp
        TileDensity.MICRO -> 12.dp
    }
    val circlePad = when (density) {
        TileDensity.NORMAL -> 6.dp
        TileDensity.COMPACT -> 3.dp
        TileDensity.MICRO -> 2.dp
    }

    Box(
        modifier
            .aspectRatio(1f)
            .background(colors.placeholder)
            .semantics {
                contentDescription = description
                this.selected = isSelected
                onClick(label = null, action = { onActivate(); true })
                onLongClick(label = null, action = { onSelectStart(); true })
            },
    ) {
        AsyncImage(
            model = model,
            contentDescription = null,
            contentScale = ContentScale.Crop,
            modifier = Modifier.fillMaxSize(),
            onSuccess = { success ->
                val key = success.result.memoryCacheKey
                if (key != null && key != loadedKey) loadedKey = key
            },
        )
        TileOverlays(item, density, showLocalBadge)
        overlay()
        if (selectionMode) {
            SelectionCircle(
                selected = selected,
                size = circleSize,
                modifier = Modifier
                    .align(Alignment.TopStart)
                    .padding(circlePad),
            )
        }
    }
}

/** Overlays einer Kachel: Video-Dauer unten rechts, Herz/RAW/360° unten links, Status oben rechts – weiß mit Schatten. */
@Composable
private fun BoxScope.TileOverlays(item: GalleryItem, density: TileDensity, showLocalBadge: Boolean) {
    if (density == TileDensity.MICRO) return
    val normal = density == TileDensity.NORMAL
    val showRaw = (item.isRaw || item.hasRawPair) && normal
    val showPano = item.isPano && normal
    if (item.isVideo) {
        Row(
            Modifier.align(Alignment.BottomEnd).padding(end = if (normal) 6.dp else 3.dp, bottom = if (normal) 5.dp else 3.dp),
            verticalAlignment = Alignment.CenterVertically,
        ) {
            val duration = if (normal) formatDuration(item.durationMs) else ""
            if (duration.isNotEmpty()) {
                Text(
                    duration,
                    color = Color.White,
                    fontSize = 12.sp,
                    fontWeight = FontWeight.Medium,
                    style = LocalTextStyle.current.copy(shadow = TileTextShadow),
                    modifier = Modifier.padding(end = 2.dp),
                )
            }
            ShadowedIcon(Icons.Filled.PlayCircle, null, if (normal) 15.dp else 11.dp)
        }
    }
    if (item.isFavorite || showRaw || showPano) {
        Row(
            Modifier.align(Alignment.BottomStart).padding(start = if (normal) 6.dp else 3.dp, bottom = if (normal) 5.dp else 3.dp),
            verticalAlignment = Alignment.CenterVertically,
        ) {
            if (item.isFavorite) {
                ShadowedIcon(Icons.Filled.Favorite, stringResource(R.string.cd_favorite), if (normal) 14.dp else 10.dp)
            }
            if (showRaw) {
                if (item.isFavorite) Spacer(Modifier.width(5.dp))
                Text(
                    "RAW",
                    color = Color.White,
                    fontSize = 9.sp,
                    fontWeight = FontWeight.Bold,
                    style = LocalTextStyle.current.copy(shadow = TileTextShadow),
                    modifier = Modifier
                        .border(1.dp, Color(0xCCFFFFFF), RoundedCornerShape(3.dp))
                        .padding(horizontal = 3.dp),
                )
            }
            if (showPano) {
                if (item.isFavorite || showRaw) Spacer(Modifier.width(5.dp))
                Text(
                    stringResource(R.string.badge_360),
                    color = Color.White,
                    fontSize = 9.sp,
                    fontWeight = FontWeight.Bold,
                    style = LocalTextStyle.current.copy(shadow = TileTextShadow),
                    modifier = Modifier
                        .border(1.dp, Color(0xCCFFFFFF), RoundedCornerShape(3.dp))
                        .padding(horizontal = 3.dp),
                )
            }
        }
    }
    if (normal) StateBadge(item.state, showLocalBadge, Modifier.align(Alignment.TopEnd).padding(6.dp))
}

/**
 * Dezenter Sicherungsstatus (kleines Wolken-Symbol, kein Kreis): durchgestrichene Wolke = nur auf dem Gerät
 * (nur wenn [showLocalBadge]), Pfeil = wird hochgeladen, Wolke = nur in der Cloud. Gesicherte Medien zeigen nichts.
 */
@Composable
private fun StateBadge(state: ItemState, showLocalBadge: Boolean, modifier: Modifier = Modifier) {
    when (state) {
        ItemState.BACKED_UP -> Unit
        ItemState.LOCAL_ONLY -> if (showLocalBadge) {
            ShadowedIcon(Icons.Outlined.CloudOff, stringResource(R.string.state_local_only), 13.dp, modifier, tint = Color(0xE6FFFFFF))
        }
        ItemState.UPLOADING, ItemState.PENDING_SERVER ->
            ShadowedIcon(Icons.Outlined.CloudUpload, stringResource(R.string.state_uploading), 14.dp, modifier)
        ItemState.CLOUD_ONLY -> ShadowedIcon(Icons.Outlined.Cloud, stringResource(R.string.state_cloud_only), 14.dp, modifier)
    }
}

/**
 * Datumsüberschrift der Zeitleiste. Im Auswahlmodus erscheint links ein Kreis, der die ganze Gruppe
 * (Tag/Monat/Jahr) aus- bzw. abwählt.
 */
@Composable
fun DateHeaderRow(
    label: String,
    selectionMode: Boolean,
    groupSelected: Boolean,
    onToggleGroup: () -> Unit,
    modifier: Modifier = Modifier,
) {
    val colors = OneUi.colors
    val groupDescription = stringResource(R.string.cd_select_group, label)
    Row(
        modifier
            .fillMaxWidth()
            .padding(end = 12.dp, top = 18.dp, bottom = 10.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        AnimatedVisibility(
            visible = selectionMode,
            enter = fadeIn() + expandHorizontally(),
            exit = fadeOut() + shrinkHorizontally(),
        ) {
            Box(
                Modifier
                    .size(width = 36.dp, height = 40.dp)
                    .semantics { contentDescription = groupDescription }
                    .toggleable(value = groupSelected, role = Role.Checkbox, onValueChange = { onToggleGroup() }),
                contentAlignment = Alignment.CenterStart,
            ) {
                SelectionCircle(selected = groupSelected, size = 22.dp, outline = colors.inactive, onTile = false)
            }
        }
        Text(
            label,
            style = OneUiText.DateHeader,
            color = colors.onBackground,
            modifier = Modifier
                .weight(1f)
                .semantics { heading() },
        )
    }
}

/** Platzhalterkachel (Paging lädt noch). */
@Composable
fun TilePlaceholder(modifier: Modifier = Modifier) {
    Box(modifier.aspectRatio(1f).background(OneUi.colors.placeholder))
}

/** Textmarke auf einer Kachel (z. B. „12 Tage“ im Papierkorb). */
@Composable
fun BoxScope.TileLabel(text: String) {
    Text(
        text,
        color = Color.White,
        fontSize = 12.sp,
        fontWeight = FontWeight.Medium,
        style = LocalTextStyle.current.copy(shadow = TileTextShadow),
        modifier = Modifier
            .align(Alignment.BottomStart)
            .padding(start = 6.dp, bottom = 5.dp),
    )
}
