package com.lumamedien.polder.ui.viewer

import androidx.compose.foundation.Image
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.interaction.collectIsDraggedAsState
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.foundation.lazy.LazyRow
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.pager.PagerState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.VolumeOff
import androidx.compose.material.icons.automirrored.filled.VolumeUp
import androidx.compose.material.icons.filled.Pause
import androidx.compose.material.icons.filled.PlayArrow
import androidx.compose.material.icons.filled.Replay
import androidx.compose.material.icons.outlined.PhotoCamera
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.produceState
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.runtime.withFrameNanos
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.ImageBitmap
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.paging.compose.LazyPagingItems
import androidx.paging.compose.itemKey
import coil3.compose.AsyncImage
import com.lumamedien.polder.R
import com.lumamedien.polder.data.model.GalleryItem
import com.lumamedien.polder.data.player.VideoFrames
import com.lumamedien.polder.ui.oneui.OneUi
import kotlinx.coroutines.currentCoroutineContext
import kotlinx.coroutines.ensureActive
import kotlinx.coroutines.launch
import kotlin.math.abs

/** Video mit normaler Wiedergabe (360°-Videos aus der Cloud haben ihre eigene Ansicht). */
internal val GalleryItem.isPlainVideo: Boolean get() = isVideo && !(isPano && isCloud)

/** Maße des Filmstreifens (an den Screenshots der Samsung Galerie ausgerichtet). */
internal object FilmStripDefaults {
    val Height = 52.dp
    val ThumbWidth = 30.dp
    val ThumbHeight = 40.dp
    val CurrentHeight = 48.dp
    val FrameHeight = 48.dp

    /** Abstand des aufgeklappten Videos zu den Nachbarn. */
    val VideoInset = 6.dp
    val Spacing = 2.dp
}

/** Breite des aufgeklappten Videos im Streifen (inkl. Rand). */
private fun expandedWidth(item: GalleryItem): Dp = VideoLogic.stripWidthDp(item.durationMs).dp

/**
 * Miniaturleiste (Filmstreifen) wie in der Samsung Galerie: Nachbarmedien als schmale Kacheln, das aktuelle Element
 * hervorgehoben. Der Abspielkopf ist die Mitte: Wischen im Streifen blättert den Pager mit, Antippen springt hin.
 * Ein aktuelles Video klappt zu einer Bildfolge über seine Dauer auf; Wischen darüber spult ([onScrub], Anteil 0 … 1),
 * während der Wiedergabe läuft der Streifen mit.
 */
@Composable
internal fun FilmStrip(
    pages: LazyPagingItems<GalleryItem>,
    pagerState: PagerState,
    bridge: VideoBridge,
    onScrub: (item: GalleryItem, fraction: Float) -> Unit,
    onScrubEnd: () -> Unit,
    onInteraction: () -> Unit,
    modifier: Modifier = Modifier,
) {
    val description = stringResource(R.string.cd_viewer_filmstrip)
    BoxWithConstraints(
        modifier
            .fillMaxWidth()
            .height(FilmStripDefaults.Height)
            .semantics { contentDescription = description },
    ) {
        val density = LocalDensity.current
        val half = maxWidth / 2
        val scope = rememberCoroutineScope()
        val latestScrub by rememberUpdatedState(onScrub)
        val latestScrubEnd by rememberUpdatedState(onScrubEnd)
        val current = pagerState.currentPage
        val currentItem = if (current < pages.itemCount) pages.peek(current) else null
        val thumbPx = with(density) { FilmStripDefaults.ThumbWidth.roundToPx() }
        val insetPx = with(density) { FilmStripDefaults.VideoInset.toPx() }
        // Mit Innenabstand = halbe Breite liegt der Anfang eines Elements bei scrollToItem(i, 0) genau in der Mitte
        val listState = rememberLazyListState(initialFirstVisibleItemIndex = current, initialFirstVisibleItemScrollOffset = thumbPx / 2)
        val dragged by listState.interactionSource.collectIsDraggedAsState()
        // Der Nutzer bewegt den Streifen (Ziehen + Nachlauf): dann folgt der Pager dem Streifen, nicht umgekehrt
        var driving by remember { mutableStateOf(false) }
        // Aufgeklapptes Video; ändert sich nicht während des Ziehens (sonst springt der Inhalt unter dem Finger)
        var expandedKey by remember { mutableStateOf(currentItem?.takeIf { it.isPlainVideo }?.key) }
        LaunchedEffect(currentItem?.key, driving) {
            if (!driving) expandedKey = currentItem?.takeIf { it.isPlainVideo }?.key
        }

        LaunchedEffect(dragged) {
            if (dragged) {
                driving = true
                onInteraction()
            }
        }
        LaunchedEffect(driving, dragged, listState.isScrollInProgress) {
            if (driving && !dragged && !listState.isScrollInProgress) driving = false
        }
        // Streifen → Pager / Spulen
        LaunchedEffect(driving) {
            if (!driving) return@LaunchedEffect
            var scrubbed = false
            try {
                snapshotFlow {
                    val info = listState.layoutInfo
                    val center = info.viewportStartOffset + info.viewportSize.width / 2f
                    val slots = info.visibleItemsInfo.map { StripSlot(it.index, it.offset, it.size) }
                    val expanded = expandedKey
                    StripMath.hit(center, slots) { index ->
                        if (expanded != null && index < pages.itemCount && pages.peek(index)?.key == expanded) insetPx else 0f
                    }
                }.collect { hit ->
                    if (hit == null || hit.index >= pages.itemCount) return@collect
                    if (hit.index != pagerState.currentPage) pagerState.scrollToPage(hit.index)
                    val item = pages.peek(hit.index)
                    if (item != null && item.key == expandedKey) {
                        scrubbed = true
                        latestScrub(item, hit.fraction)
                    }
                }
            } finally {
                if (scrubbed) latestScrubEnd()
            }
        }
        // Pager → Streifen: aktuelles Element (bzw. Wiedergabeposition des Videos) unter den Abspielkopf
        var placed by remember { mutableStateOf(false) }
        LaunchedEffect(current, expandedKey, driving) {
            if (driving) return@LaunchedEffect
            val item = currentItem
            val offset = if (item != null && item.key == expandedKey) {
                val size = with(density) { expandedWidth(item).toPx() }
                val session = bridge.sessionFor(item.key)
                val duration = session?.durationMs?.takeIf { it > 0L } ?: (item.durationMs ?: 0L)
                StripMath.offsetFor(VideoLogic.fractionOf(session?.shownPositionMs ?: 0L, duration), size, insetPx)
            } else {
                thumbPx / 2
            }
            if (placed) listState.tryAnimateTo(current, offset) else listState.trySnapTo(current, offset)
            placed = true
        }
        // Wiedergabe → Streifen: läuft Bild für Bild mit
        val session = bridge.sessionFor(expandedKey)
        LaunchedEffect(session, driving, current) {
            val s = session ?: return@LaunchedEffect
            val item = currentItem
            if (driving || item == null || item.key != s.key) return@LaunchedEffect
            val size = with(density) { expandedWidth(item).toPx() }
            while (true) {
                withFrameNanos { }
                val duration = s.durationMs
                if (duration <= 0L) continue
                val position = if (s.scrubbing) s.scrubPositionMs else s.player.currentPosition.coerceAtLeast(0L)
                val offset = StripMath.offsetFor(VideoLogic.fractionOf(position, duration), size, insetPx)
                if (listState.firstVisibleItemIndex != current || listState.firstVisibleItemScrollOffset != offset) {
                    listState.trySnapTo(current, offset)
                }
            }
        }

        LazyRow(
            state = listState,
            contentPadding = PaddingValues(horizontal = half),
            horizontalArrangement = Arrangement.spacedBy(FilmStripDefaults.Spacing),
            verticalAlignment = Alignment.CenterVertically,
            modifier = Modifier.fillMaxSize(),
        ) {
            items(count = pages.itemCount, key = pages.itemKey { it.key }) { index ->
                val item = pages[index]
                when {
                    item == null -> Box(
                        Modifier
                            .size(FilmStripDefaults.ThumbWidth, FilmStripDefaults.ThumbHeight)
                            .background(OneUi.colors.placeholder, RoundedCornerShape(3.dp)),
                    )
                    item.key == expandedKey -> ExpandedVideo(item)
                    else -> StripThumb(item, current = index == current) {
                        onInteraction()
                        scope.launch {
                            if (abs(index - pagerState.currentPage) > 3) pagerState.scrollToPage(index) else pagerState.animateScrollToPage(index)
                        }
                    }
                }
            }
        }
        if (expandedKey != null) {
            // Abspielkopf
            Box(
                Modifier
                    .align(Alignment.Center)
                    .width(3.dp)
                    .fillMaxHeight()
                    .background(Color.White, RoundedCornerShape(2.dp)),
            )
        }
    }
}

/** scrollToItem; vom Nutzer unterbrochen (höhere Priorität) ist kein Fehler. */
private suspend fun LazyListState.trySnapTo(index: Int, offset: Int) {
    try {
        scrollToItem(index, offset)
    } catch (_: kotlinx.coroutines.CancellationException) {
        currentCoroutineContext().ensureActive()
    }
}

private suspend fun LazyListState.tryAnimateTo(index: Int, offset: Int) {
    try {
        animateScrollToItem(index, offset)
    } catch (_: kotlinx.coroutines.CancellationException) {
        currentCoroutineContext().ensureActive()
    }
}

@Composable
private fun StripThumb(item: GalleryItem, current: Boolean, onClick: () -> Unit) {
    val sources = LocalViewerImageSources.current
    val model = remember(sources, item.key, item.contentUri, item.isVideo, item.mimeType) { sources.thumb(item) }
    val shape = RoundedCornerShape(if (current) 4.dp else 3.dp)
    Box(
        Modifier
            .width(FilmStripDefaults.ThumbWidth)
            .height(if (current) FilmStripDefaults.CurrentHeight else FilmStripDefaults.ThumbHeight)
            .clip(shape)
            .background(OneUi.colors.placeholder)
            .then(if (current) Modifier.border(2.dp, OneUi.colors.accent, shape) else Modifier)
            .clickable(role = Role.Button, onClick = onClick),
    ) {
        AsyncImage(model = model, contentDescription = null, contentScale = ContentScale.Crop, modifier = Modifier.fillMaxSize())
    }
}

/**
 * Aufgeklapptes Video: Einzelbilder über die Dauer. Lokale Videos liefern echte Bilder ([VideoFrames]);
 * reine Cloud-Videos zeigen das Vorschaubild wiederholt (Spulen funktioniert trotzdem über die Position).
 */
@Composable
private fun ExpandedVideo(item: GalleryItem) {
    val context = LocalContext.current
    val density = LocalDensity.current
    val width = expandedWidth(item)
    val w = item.width ?: 0
    val h = item.height ?: 0
    val aspect = if (w > 0 && h > 0) (w.toFloat() / h).coerceIn(0.5f, 1.8f) else 0.75f
    val tileWidth = FilmStripDefaults.FrameHeight.value * aspect
    val count = VideoLogic.frameCount(width.value - 2 * FilmStripDefaults.VideoInset.value, tileWidth)
    val maxEdgePx = with(density) { (FilmStripDefaults.FrameHeight * 2).roundToPx() }
    val frames by produceState<List<ImageBitmap>?>(null, item.key, item.contentUri, item.durationMs, count) {
        val uri = item.contentUri ?: return@produceState
        val duration = item.durationMs ?: return@produceState
        value = VideoFrames.load(context, uri, VideoLogic.frameTimesUs(duration, count), maxEdgePx)
    }
    val sources = LocalViewerImageSources.current
    val poster = remember(sources, item.key, item.contentUri, item.isVideo, item.mimeType) { sources.thumb(item) }
    Box(
        Modifier
            .width(width)
            .height(FilmStripDefaults.FrameHeight)
            .padding(horizontal = FilmStripDefaults.VideoInset),
    ) {
        Row(
            Modifier
                .fillMaxSize()
                .clip(RoundedCornerShape(4.dp))
                .background(OneUi.colors.placeholder),
        ) {
            val list = frames
            repeat(count) { i ->
                val tile = Modifier.weight(1f).fillMaxHeight()
                if (!list.isNullOrEmpty()) {
                    Image(bitmap = list[i * list.size / count], contentDescription = null, contentScale = ContentScale.Crop, modifier = tile)
                } else {
                    AsyncImage(model = poster, contentDescription = null, contentScale = ContentScale.Crop, modifier = tile)
                }
            }
        }
    }
}

/**
 * Videosteuerung über dem Filmstreifen wie in der Samsung Galerie: links Standbild aufnehmen, mittig Pill
 * „▶ 00:15 / 01:47“, rechts Stummschalten. Ohne laufenden Player ([session] = null) startet ▶ die Wiedergabe.
 */
@Composable
internal fun VideoControlBar(
    item: GalleryItem,
    session: VideoSession?,
    idlePositionMs: Long,
    muted: Boolean,
    pillColor: Color,
    contentColor: Color,
    onPlay: () -> Unit,
    onToggleMute: () -> Unit,
    onCapture: () -> Unit,
    modifier: Modifier = Modifier,
) {
    Box(modifier.fillMaxWidth().height(48.dp).padding(horizontal = 12.dp)) {
        RoundControl(
            icon = Icons.Outlined.PhotoCamera,
            label = stringResource(R.string.viewer_capture),
            onClick = onCapture,
            background = pillColor,
            tint = contentColor,
            enabled = session?.ui?.everReady == true,
            modifier = Modifier.align(Alignment.CenterStart),
        )
        val ui = session?.ui
        val ended = ui?.ended == true
        val playing = ui?.playWhenReady == true && !ended
        val duration = session?.durationMs?.takeIf { it > 0L } ?: (item.durationMs ?: 0L)
        val position = session?.shownPositionMs ?: idlePositionMs
        val label = stringResource(
            when {
                ended -> R.string.viewer_replay
                playing -> R.string.viewer_pause
                else -> R.string.viewer_play
            },
        )
        Row(
            Modifier
                .align(Alignment.Center)
                .height(40.dp)
                .clip(CircleShape)
                .background(pillColor)
                .clickable(role = Role.Button, onClickLabel = label, onClick = onPlay)
                .padding(start = 12.dp, end = 16.dp),
            verticalAlignment = Alignment.CenterVertically,
        ) {
            Icon(
                when {
                    ended -> Icons.Filled.Replay
                    playing -> Icons.Filled.Pause
                    else -> Icons.Filled.PlayArrow
                },
                contentDescription = label,
                tint = contentColor,
                modifier = Modifier.size(24.dp),
            )
            Spacer(Modifier.width(8.dp))
            Text(
                "${VideoLogic.formatTime(position, duration)} / ${VideoLogic.formatTime(duration, duration)}",
                color = contentColor,
                fontSize = 15.sp,
                maxLines = 1,
                // gleich breite Ziffern: die Pill wackelt beim Hochzählen nicht
                style = TextStyle(fontFeatureSettings = "tnum"),
            )
        }
        RoundControl(
            icon = if (muted) Icons.AutoMirrored.Filled.VolumeOff else Icons.AutoMirrored.Filled.VolumeUp,
            label = stringResource(if (muted) R.string.viewer_unmute else R.string.viewer_mute),
            onClick = onToggleMute,
            background = pillColor,
            tint = contentColor,
            modifier = Modifier.align(Alignment.CenterEnd),
        )
    }
}

/** Runde Taste mit Fläche (Zurück, Ton, Standbild). */
@Composable
internal fun RoundControl(
    icon: ImageVector,
    label: String,
    onClick: () -> Unit,
    background: Color,
    tint: Color,
    modifier: Modifier = Modifier,
    enabled: Boolean = true,
    size: Dp = 44.dp,
) {
    Box(
        modifier
            .size(size)
            .clip(CircleShape)
            .background(background)
            .clickable(enabled = enabled, role = Role.Button, onClickLabel = label, onClick = onClick),
        contentAlignment = Alignment.Center,
    ) {
        Icon(icon, contentDescription = label, tint = if (enabled) tint else tint.copy(alpha = 0.4f), modifier = Modifier.size(22.dp))
    }
}
