@file:OptIn(androidx.compose.foundation.layout.ExperimentalLayoutApi::class)

package com.lumamedien.polder.ui.viewer

import android.content.pm.ActivityInfo
import android.content.res.Configuration
import androidx.activity.compose.BackHandler
import androidx.compose.animation.AnimatedVisibility
import androidx.compose.animation.animateColorAsState
import androidx.compose.animation.core.animateFloatAsState
import androidx.compose.animation.core.tween
import androidx.compose.animation.fadeIn
import androidx.compose.animation.fadeOut
import androidx.compose.animation.slideInVertically
import androidx.compose.animation.slideOutVertically
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.WindowInsetsSides
import androidx.compose.foundation.layout.displayCutout
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.layout.navigationBars
import androidx.compose.foundation.layout.only
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.statusBars
import androidx.compose.foundation.layout.statusBarsIgnoringVisibility
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.layout.onSizeChanged
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.IntSize
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LifecycleEventEffect
import com.lumamedien.polder.ui.common.ConfirmTrashDialog
import com.lumamedien.polder.ui.common.ShareDialogs
import com.lumamedien.polder.ui.oneui.verticalSwipe
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.pager.HorizontalPager
import androidx.compose.foundation.pager.rememberPagerState
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.filled.Favorite
import androidx.compose.material.icons.filled.MoreVert
import androidx.compose.material.icons.outlined.Delete
import androidx.compose.material.icons.outlined.FavoriteBorder
import androidx.compose.material.icons.outlined.Info
import androidx.compose.material.icons.outlined.ScreenRotation
import androidx.compose.material.icons.outlined.Share
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.ui.draw.clip
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.Icon
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalView
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.core.view.WindowCompat
import androidx.core.view.WindowInsetsCompat
import androidx.core.view.WindowInsetsControllerCompat
import androidx.hilt.navigation.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.paging.LoadState
import androidx.paging.compose.collectAsLazyPagingItems
import androidx.paging.compose.itemKey
import com.lumamedien.polder.R
import com.lumamedien.polder.data.player.StillFrames
import com.lumamedien.polder.ui.common.UiEventHandler
import com.lumamedien.polder.ui.oneui.DarkOneUiColors
import com.lumamedien.polder.ui.oneui.DialogAction
import com.lumamedien.polder.ui.oneui.LightOneUiColors
import com.lumamedien.polder.ui.oneui.OneUi
import com.lumamedien.polder.ui.oneui.OneUiDialog
import com.lumamedien.polder.ui.oneui.OneUiDropdownMenu
import com.lumamedien.polder.ui.oneui.OneUiIconButton
import com.lumamedien.polder.ui.oneui.OneUiMenuItem
import com.lumamedien.polder.ui.oneui.findActivity
import com.lumamedien.polder.ui.oneui.pluralString
import com.lumamedien.polder.ui.theme.PolderColors
import com.lumamedien.polder.ui.viewer.pano.PanoImagePage
import com.lumamedien.polder.ui.viewer.pano.PanoVideoPage
import kotlinx.coroutines.launch
import java.time.LocalDateTime

/**
 * Einzelansicht im Stil der Samsung Galerie (One UI 7): im hellen Design mit Leisten weiß, ohne Leisten, im dunklen
 * Design und bei Videos schwarz; HorizontalPager mit Bildern (Pinch-Zoom, Pan, Doppeltipp) und Videos (Pinch-Zoom,
 * Spulen, siehe [VideoPage]). Oben runder Zurück-Knopf und eine Pill mit Details/Menü, unten Videosteuerung,
 * Filmstreifen ([FilmStrip]) und die Aktions-Pill. Leisten per Tippen ein/aus (inkl. Systemleisten), nach oben
 * wischen = Details, nach unten wischen = schließen. Im Papierkorb unten „Wiederherstellen“ / „Löschen“.
 * [onViewed] meldet das gerade gezeigte Element (das Raster scrollt nach der Rückkehr dorthin).
 */
@Composable
fun ViewerScreen(
    onBack: () -> Unit,
    onOpenViewer: (key: String) -> Unit,
    onViewed: (key: String) -> Unit = {},
    viewModel: ViewerViewModel = hiltViewModel(),
) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val items = viewModel.items.collectAsLazyPagingItems()
    val snackbar = remember { SnackbarHostState() }
    UiEventHandler(viewModel.events, snackbar, viewModel::onSystemRequestResult, onOpenViewer, onBack)
    var editDescription by rememberSaveable { mutableStateOf(false) }
    var confirmPurge by remember { mutableStateOf(false) }
    var confirmTrash by remember { mutableStateOf(false) }
    val density = LocalDensity.current
    BackHandler(enabled = state.showDetails) { viewModel.setShowDetails(false) }
    val details = state.details
    val showDetails = state.showDetails
    val colors = OneUi.colors
    val shownItem = state.currentItem
    val plainVideo = shownItem?.isPlainVideo == true
    // Wie bei Samsung: im hellen Design mit eingeblendeten Leisten weißer Hintergrund, sonst schwarz – Videos immer schwarz
    val darkViewer = colors.dark || (plainVideo && !showDetails)
    val lightChrome = !darkViewer && (state.chromeVisible || showDetails)
    val backgroundColor by animateColorAsState(if (lightChrome) Color.White else Color.Black, animationSpec = tween(220), label = "viewerBackground")
    val chromeColor = if (darkViewer) Color.White else colors.onBackground
    // Flächen der Pills und runden Knöpfe (One UI: dunkel halbtransparent bzw. hellgrau)
    val pillColor = if (darkViewer) DarkOneUiColors.floatingBar else LightOneUiColors.floatingBar
    val onBackgroundColor = if (lightChrome) colors.onBackground else Color.White
    val videoBridge = remember { VideoBridge() }
    val scope = rememberCoroutineScope()
    val context = LocalContext.current
    val toggleOrientation = rememberOrientationToggle()
    // Standbild des aktuellen Videobilds unter „Bilder/Polder“ speichern
    val captureStill: () -> Unit = {
        val bitmap = videoBridge.sessionFor(state.currentKey)?.captureFrame()
        scope.launch {
            val uri = if (bitmap != null) StillFrames.save(context, bitmap, VideoLogic.stillFileName(LocalDateTime.now())) else null
            snackbar.showSnackbar(context.getString(if (uri != null) R.string.viewer_capture_saved else R.string.viewer_capture_failed))
        }
    }
    ViewerSystemBars(visible = state.chromeVisible || showDetails, lightBars = lightChrome)
    var dragDown by remember { mutableFloatStateOf(0f) }
    var rootSize by remember { mutableStateOf(IntSize.Zero) }
    val sideInsets = WindowInsets.displayCutout.only(WindowInsetsSides.Horizontal)

    // Wisch beendet: Strecke und Geschwindigkeit. Rückgabe true = Ansicht schließt (Bild bleibt dort, wo es ist).
    val onSwipeEnd: (Float, Float) -> Boolean = { dy, vy ->
        val distance = with(density) { 90.dp.toPx() }
        val flick = with(density) { 24.dp.toPx() }
        val fast = with(density) { 900.dp.toPx() }
        val up = dy < -distance || (dy < -flick && vy < -fast)
        val down = dy > distance || (dy > flick && vy > fast)
        when {
            showDetails -> {
                if (down) viewModel.setShowDetails(false)
                false
            }
            up -> {
                viewModel.setShowDetails(true)
                false
            }
            down -> {
                onBack()
                true
            }
            else -> false
        }
    }
    val detailsProgress by animateFloatAsState(if (showDetails) 1f else 0f, animationSpec = tween(280), label = "details")
    val statusTopPx = WindowInsets.statusBarsIgnoringVisibility.getTop(density)
    val topBarPx = with(density) { 64.dp.toPx() }

    Box(
        Modifier
            .fillMaxSize()
            .onSizeChanged { rootSize = it }
            // Beim Herunterwischen blendet der Hintergrund etwas aus (Rückkehr zum Raster)
            .drawBehind {
                val fade = (dragDown.coerceAtLeast(0f) / (size.height * 0.6f).coerceAtLeast(1f)).coerceIn(0f, 0.4f)
                drawRect(backgroundColor, alpha = 1f - fade)
            },
    ) {
        val initial = state.initialIndex
        val loaded = items.loadState.refresh is LoadState.NotLoading
        if (initial != null && loaded && items.itemCount == 0) {
            // Kontext leer (z. B. letztes Element gelöscht) → schließen
            LaunchedEffect(Unit) { onBack() }
        }
        if (initial == null || items.itemCount == 0) {
            CircularProgressIndicator(Modifier.align(Alignment.Center), color = onBackgroundColor)
        } else {
            // Neu aufsetzen, wenn die Startposition nachträglich korrigiert wird (Hinweis aus dem Raster war veraltet)
            key(initial) {
                val pagerState = rememberPagerState(initialPage = initial.coerceIn(0, items.itemCount - 1)) { items.itemCount }
                val currentPage = pagerState.currentPage
                val current = if (currentPage < items.itemCount) items.peek(currentPage) else null
                LaunchedEffect(current?.key) {
                    viewModel.onPageChanged(current)
                    current?.let { onViewed(it.key) }
                }
                HorizontalPager(
                    state = pagerState,
                    key = items.itemKey { it.key },
                    beyondViewportPageCount = 1,
                    pageSpacing = 12.dp,
                    // aktive 360°-Ansicht: Ziehen dreht die Ansicht statt zu blättern
                    userScrollEnabled = state.panoActiveKey == null,
                    modifier = Modifier
                        .fillMaxSize()
                        .graphicsLayer {
                            // Bei geöffneten Details rückt das ganze Bild verkleinert in den Bereich über dem Panel
                            val w = rootSize.width.toFloat()
                            val h = rootSize.height.toFloat()
                            if (h > 0f && detailsProgress > 0f) {
                                val areaTop = statusTopPx + topBarPx
                                val areaBottom = h * 0.36f
                                val areaHeight = (areaBottom - areaTop).coerceAtLeast(h * 0.18f)
                                val iw = shownItem?.width ?: 0
                                val ih = shownItem?.height ?: 0
                                val fitted = if (iw > 0 && ih > 0 && w > 0f) minOf(h, w * ih / iw) else h
                                val target = (areaHeight / fitted).coerceIn(0.25f, 1f)
                                val scale = 1f + (target - 1f) * detailsProgress
                                scaleX = scale
                                scaleY = scale
                                translationY = ((areaTop + areaBottom) / 2f - h / 2f) * detailsProgress
                            }
                        },
                ) { page ->
                    val item = items[page]
                    when {
                        item == null -> Box(Modifier.fillMaxSize())
                        item.isPano && item.isVideo && item.isCloud -> PanoVideoPage(
                            item = item,
                            isCurrent = page == pagerState.settledPage,
                            active = state.panoActiveKey == item.key,
                            viewModel = viewModel,
                            chromeVisible = state.chromeVisible && !showDetails,
                            onTap = viewModel::toggleChrome,
                            onSwipeEnd = onSwipeEnd,
                            onSwipeProgress = { dragDown = it },
                            controlsColor = onBackgroundColor,
                        )
                        item.isPano && item.isCloud -> PanoImagePage(
                            item = item,
                            isCurrent = page == pagerState.currentPage,
                            active = state.panoActiveKey == item.key,
                            viewModel = viewModel,
                            chromeVisible = state.chromeVisible && !showDetails,
                            onTap = viewModel::toggleChrome,
                            onSwipeEnd = onSwipeEnd,
                            onSwipeProgress = { dragDown = it },
                        )
                        item.isVideo -> VideoPage(
                            item = item,
                            // Erst auf der gesetzten Seite: beim Wischen entstehen keine Player für halb sichtbare Seiten
                            isCurrent = page == pagerState.settledPage,
                            viewModel = viewModel,
                            bridge = videoBridge,
                            chromeVisible = state.chromeVisible && !showDetails,
                            onTap = viewModel::toggleChrome,
                            onSwipeEnd = onSwipeEnd,
                            onSwipeProgress = { dragDown = it },
                        )
                        else -> ImagePage(
                            item = item,
                            isCurrent = page == pagerState.currentPage,
                            transfers = viewModel.transfers,
                            onTap = viewModel::toggleChrome,
                            onSwipeEnd = onSwipeEnd,
                            onSwipeProgress = { dragDown = it },
                        )
                    }
                }

                // Unten wie in der Samsung Galerie: Videosteuerung, Filmstreifen, Aktions-Pill (bei geöffneten Details ausgeblendet).
                // Unten rechts über dem Filmstreifen bleibt bei Bildern Platz für eine spätere Texterkennung.
                AnimatedVisibility(
                    visible = state.chromeVisible && !showDetails,
                    modifier = Modifier.align(Alignment.BottomCenter),
                    enter = fadeIn(),
                    exit = fadeOut(),
                ) {
                    Column(
                        Modifier
                            .fillMaxWidth()
                            .windowInsetsPadding(WindowInsets.navigationBars)
                            .windowInsetsPadding(sideInsets)
                            .padding(bottom = 12.dp),
                        horizontalAlignment = Alignment.CenterHorizontally,
                    ) {
                        if (current != null && current.isPlainVideo) {
                            VideoControlBar(
                                item = current,
                                session = videoBridge.sessionFor(current.key),
                                idlePositionMs = viewModel.playbackOf(current.key)?.positionMs ?: 0L,
                                muted = viewModel.videoMuted,
                                pillColor = pillColor,
                                contentColor = chromeColor,
                                onPlay = {
                                    videoBridge.touch()
                                    val session = videoBridge.sessionFor(current.key)
                                    if (session != null) session.togglePlay() else viewModel.startVideo(current.key)
                                },
                                onToggleMute = {
                                    videoBridge.touch()
                                    viewModel.toggleVideoMuted()
                                },
                                onCapture = {
                                    videoBridge.touch()
                                    captureStill()
                                },
                            )
                        }
                        // Aktive 360°-Ansicht: kein Blättern, also auch kein Streifen (ihre Zeitleiste liegt dort)
                        if (state.panoActiveKey == null) {
                            FilmStrip(
                                pages = items,
                                pagerState = pagerState,
                                bridge = videoBridge,
                                onScrub = { item, fraction ->
                                    val session = videoBridge.sessionFor(item.key)
                                    val duration = session?.durationMs?.takeIf { it > 0L } ?: (item.durationMs ?: 0L)
                                    val target = VideoLogic.positionAt(fraction, duration)
                                    when {
                                        session != null -> session.scrubTo(target)
                                        viewModel.startedVideoKey == item.key -> viewModel.savePlayback(item.key, target, false)
                                        // Spulen vor dem ersten Abspielen startet den Player angehalten an dieser Stelle
                                        else -> viewModel.startVideo(item.key, target, play = false)
                                    }
                                },
                                onScrubEnd = { videoBridge.session?.endScrub() },
                                onInteraction = videoBridge::touch,
                                modifier = Modifier.padding(vertical = 6.dp),
                            )
                        }
                        ViewerActionPill(
                            state = state,
                            pillColor = pillColor,
                            contentColor = chromeColor,
                            onFavorite = viewModel::toggleFavorite,
                            onShare = viewModel::share,
                            onDelete = { confirmTrash = true },
                            onRestore = viewModel::restoreFromTrash,
                            onPurge = { confirmPurge = true },
                        )
                    }
                }
            }
        }

        // Bei geöffneten Details schließt Tippen aufs Bild oder Herunterwischen das Panel
        if (showDetails && details != null) {
            val latestSwipeEnd by rememberUpdatedState(onSwipeEnd)
            Box(
                Modifier
                    .fillMaxSize()
                    .verticalSwipe("details", onProgress = {}, onEnd = { distance, velocity -> latestSwipeEnd(distance, velocity) })
                    .pointerInput(Unit) { detectTapGestures { viewModel.setShowDetails(false) } },
            )
        }

        // Kopfzeile wie bei Samsung (One UI 7): runder Zurück-Knopf links, rechts eine Pill mit Drehen (Video), Details (ⓘ) und Menü
        AnimatedVisibility(
            visible = state.chromeVisible || showDetails,
            modifier = Modifier.align(Alignment.TopCenter),
            enter = fadeIn(),
            exit = fadeOut(),
        ) {
            Row(
                Modifier
                    .fillMaxWidth()
                    .windowInsetsPadding(WindowInsets.statusBars)
                    .windowInsetsPadding(sideInsets)
                    .padding(horizontal = 12.dp, vertical = 8.dp),
                verticalAlignment = Alignment.CenterVertically,
            ) {
                Box(Modifier.size(48.dp).clip(CircleShape).background(pillColor), contentAlignment = Alignment.Center) {
                    OneUiIconButton(Icons.AutoMirrored.Filled.ArrowBack, stringResource(R.string.back), onClick = onBack, tint = chromeColor)
                }
                Spacer(Modifier.weight(1f))
                Row(
                    Modifier
                        .height(48.dp)
                        .clip(CircleShape)
                        .background(pillColor)
                        .padding(horizontal = 4.dp),
                    verticalAlignment = Alignment.CenterVertically,
                ) {
                    if (plainVideo && !showDetails) {
                        OneUiIconButton(
                            Icons.Outlined.ScreenRotation,
                            stringResource(R.string.viewer_rotate),
                            onClick = {
                                videoBridge.touch()
                                toggleOrientation()
                            },
                            tint = chromeColor,
                        )
                    }
                    OneUiIconButton(
                        Icons.Outlined.Info,
                        stringResource(R.string.action_details),
                        onClick = { viewModel.setShowDetails(!showDetails) },
                        tint = chromeColor,
                    )
                    if (!state.isTrashContext) {
                        MoreMenu(
                            state = state,
                            tint = chromeColor,
                            canEditDescription = details?.cloudId != null,
                            onDetails = { viewModel.setShowDetails(true) },
                            onEditDescription = { editDescription = true },
                            onSave = viewModel::saveToDevice,
                            onArchive = { archived -> viewModel.setArchived(archived) },
                            onOriginal = viewModel::showOriginal,
                            onRawPair = viewModel::showRawPair,
                            onOpenChange = { open -> videoBridge.chromeHeld = open },
                        )
                    }
                }
            }
        }

        // Details: hochfahrendes Panel
        AnimatedVisibility(
            visible = showDetails && details != null,
            modifier = Modifier.align(Alignment.BottomCenter),
            enter = slideInVertically(animationSpec = tween(280), initialOffsetY = { it }) + fadeIn(),
            exit = slideOutVertically(animationSpec = tween(220), targetOffsetY = { it }) + fadeOut(),
        ) {
            if (details != null) {
                DetailsPanel(
                    details = details,
                    canEditDescription = details.cloudId != null && !state.isTrashContext,
                    onEditDescription = { editDescription = true },
                    onClose = { viewModel.setShowDetails(false) },
                )
            }
        }

        if (state.busy) {
            LinearProgressIndicator(
                Modifier.fillMaxWidth().align(Alignment.TopCenter).windowInsetsPadding(WindowInsets.statusBars),
                color = if (lightChrome) colors.control else Color.White,
            )
        }
        SnackbarHost(
            snackbar,
            Modifier
                .align(Alignment.BottomCenter)
                .windowInsetsPadding(WindowInsets.navigationBars)
                .padding(bottom = if (plainVideo) 196.dp else 140.dp),
        )
    }

    ShareDialogs(viewModel.actions)

    if (confirmTrash) {
        ConfirmTrashDialog(
            count = 1,
            onConfirm = {
                confirmTrash = false
                viewModel.trash()
            },
            onDismiss = { confirmTrash = false },
        )
    }
    if (editDescription) {
        DescriptionDialog(
            initial = details?.description.orEmpty(),
            onDismiss = { editDescription = false },
            onSave = { text ->
                editDescription = false
                viewModel.setDescription(text)
            },
        )
    }
    if (confirmPurge) {
        OneUiDialog(
            title = stringResource(R.string.purge_confirm_title),
            message = stringResource(R.string.purge_confirm_text),
            onDismissRequest = { confirmPurge = false },
            actions = listOf(
                DialogAction(stringResource(R.string.cancel), { confirmPurge = false }),
                DialogAction(stringResource(R.string.action_delete), { confirmPurge = false; viewModel.purge() }, destructive = true),
            ),
        )
    }
}

/**
 * Aktions-Pill unten (One UI 7): Favorit · Teilen · Löschen; im Papierkorb Ablaufhinweis und „Wiederherstellen“ /
 * „Löschen“. Weitere Aktionen stehen im Menü (⋮) oben.
 */
@Composable
private fun ViewerActionPill(
    state: ViewerUiState,
    pillColor: Color,
    contentColor: Color,
    onFavorite: () -> Unit,
    onShare: () -> Unit,
    onDelete: () -> Unit,
    onRestore: () -> Unit,
    onPurge: () -> Unit,
) {
    if (state.isTrashContext) {
        val purgeAt = state.currentItem?.purgeAtMillis
        if (purgeAt != null) {
            val days = ((purgeAt - System.currentTimeMillis() + 86_400_000L - 1) / 86_400_000L).toInt().coerceAtLeast(0)
            Text(
                if (days <= 0) stringResource(R.string.trash_purge_today) else pluralString(R.plurals.trash_purge_in_days, days, days),
                color = contentColor,
                fontSize = 13.sp,
                modifier = Modifier
                    .padding(bottom = 6.dp)
                    .background(pillColor, RoundedCornerShape(14.dp))
                    .padding(horizontal = 12.dp, vertical = 4.dp),
            )
        }
    }
    Row(
        Modifier
            .padding(top = 4.dp, start = 32.dp, end = 32.dp)
            .widthIn(max = 360.dp)
            .fillMaxWidth()
            .height(56.dp)
            .clip(CircleShape)
            .background(pillColor)
            .padding(horizontal = 8.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        if (state.isTrashContext) {
            ViewerTextButton(stringResource(R.string.action_restore), contentColor, onClick = onRestore, modifier = Modifier.weight(1f))
            ViewerTextButton(stringResource(R.string.action_purge), contentColor, onClick = onPurge, modifier = Modifier.weight(1f))
        } else {
            val item = state.currentItem
            val favorite = item?.isFavorite == true
            ViewerIconButton(
                icon = if (favorite) Icons.Filled.Favorite else Icons.Outlined.FavoriteBorder,
                description = stringResource(if (favorite) R.string.action_unfavorite else R.string.action_favorite),
                onClick = onFavorite,
                tint = if (favorite) PolderColors.Favorite else contentColor,
                enabled = item != null,
                modifier = Modifier.weight(1f),
            )
            ViewerIconButton(Icons.Outlined.Share, stringResource(R.string.action_share), onClick = onShare, tint = contentColor, modifier = Modifier.weight(1f))
            ViewerIconButton(Icons.Outlined.Delete, stringResource(R.string.action_delete), onClick = onDelete, tint = contentColor, modifier = Modifier.weight(1f))
        }
    }
}

/** Reines Symbol der Aktions-Pill (Favorit · Teilen · Löschen). */
@Composable
internal fun ViewerIconButton(
    icon: ImageVector,
    description: String,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
    tint: Color = Color.White,
    enabled: Boolean = true,
) {
    Box(
        modifier
            .height(48.dp)
            .clip(CircleShape)
            .clickable(enabled = enabled, role = Role.Button, onClick = onClick),
        contentAlignment = Alignment.Center,
    ) {
        Icon(icon, contentDescription = description, tint = if (enabled) tint else tint.copy(alpha = 0.4f), modifier = Modifier.size(24.dp))
    }
}

/** Textschaltfläche der Aktions-Pill im Papierkorb („Wiederherstellen“ · „Löschen“). */
@Composable
private fun ViewerTextButton(label: String, color: Color, onClick: () -> Unit, modifier: Modifier = Modifier) {
    Box(
        modifier
            .height(48.dp)
            .clip(CircleShape)
            .clickable(role = Role.Button, onClick = onClick),
        contentAlignment = Alignment.Center,
    ) {
        Text(label, color = color, fontSize = 16.sp, fontWeight = FontWeight.Medium, maxLines = 1)
    }
}

/** „⋮“ oben in der Pill: Details, Beschreibung, Auf Gerät speichern, Archivieren, Original anzeigen, RAW/JPEG anzeigen. */
@Composable
private fun MoreMenu(
    state: ViewerUiState,
    tint: Color,
    canEditDescription: Boolean,
    onDetails: () -> Unit,
    onEditDescription: () -> Unit,
    onSave: () -> Unit,
    onArchive: (Boolean) -> Unit,
    onOriginal: () -> Unit,
    onRawPair: () -> Unit,
    modifier: Modifier = Modifier,
    /** Menü geöffnet/geschlossen (hält die Leisten eingeblendet). */
    onOpenChange: (Boolean) -> Unit = {},
) {
    var open by remember { mutableStateOf(false) }
    val latestOpenChange by rememberUpdatedState(onOpenChange)
    LaunchedEffect(open) { latestOpenChange(open) }
    val d = state.details
    Box(modifier) {
        OneUiIconButton(Icons.Filled.MoreVert, stringResource(R.string.action_more), onClick = { open = true }, tint = tint)
        OneUiDropdownMenu(expanded = open, onDismissRequest = { open = false }) {
            OneUiMenuItem(stringResource(R.string.action_details)) {
                open = false
                onDetails()
            }
            if (canEditDescription) {
                OneUiMenuItem(stringResource(R.string.action_edit_description)) {
                    open = false
                    onEditDescription()
                }
            }
            if (d?.cloudId != null && d.contentUri == null) {
                OneUiMenuItem(stringResource(R.string.action_save_to_device)) {
                    open = false
                    onSave()
                }
            }
            if (d?.cloudId != null) {
                OneUiMenuItem(stringResource(if (d.isArchived) R.string.action_unarchive else R.string.action_archive)) {
                    open = false
                    onArchive(!d.isArchived)
                }
            }
            if (d?.editedOriginalKey != null) {
                OneUiMenuItem(stringResource(R.string.action_show_original)) {
                    open = false
                    onOriginal()
                }
            }
            if (d?.rawPairKey != null) {
                OneUiMenuItem(stringResource(if (d.isRaw) R.string.action_show_jpeg else R.string.action_show_raw)) {
                    open = false
                    onRawPair()
                }
            }
        }
    }
}

/**
 * Systemleisten: Symbolfarbe passend zum Hintergrund ([lightBars] = dunkle Symbole auf Weiß), per Tippen ein-/ausblenden (WindowInsetsControllerCompat);
 * beim Verlassen wird der vorherige Zustand wiederhergestellt – und zwar sofort beim Start der Zurück-Animation
 * (ON_PAUSE des Navigationseintrags), damit die Zeitleiste darunter nicht mit ausgeblendeter Statusleiste misst.
 */
@Composable
internal fun ViewerSystemBars(visible: Boolean, lightBars: Boolean) {
    val view = LocalView.current
    val context = LocalContext.current
    val currentVisible by rememberUpdatedState(visible)
    fun apply(show: Boolean) {
        val window = context.findActivity()?.window ?: return
        val controller = WindowCompat.getInsetsController(window, view)
        if (show) controller.show(WindowInsetsCompat.Type.systemBars()) else controller.hide(WindowInsetsCompat.Type.systemBars())
    }
    DisposableEffect(Unit) {
        val window = context.findActivity()?.window
        if (window == null) {
            onDispose { }
        } else {
            val controller = WindowCompat.getInsetsController(window, view)
            val previousStatus = controller.isAppearanceLightStatusBars
            val previousNavigation = controller.isAppearanceLightNavigationBars
            val previousBehavior = controller.systemBarsBehavior
            controller.isAppearanceLightStatusBars = false
            controller.isAppearanceLightNavigationBars = false
            controller.systemBarsBehavior = WindowInsetsControllerCompat.BEHAVIOR_SHOW_TRANSIENT_BARS_BY_SWIPE
            onDispose {
                controller.show(WindowInsetsCompat.Type.systemBars())
                controller.isAppearanceLightStatusBars = previousStatus
                controller.isAppearanceLightNavigationBars = previousNavigation
                controller.systemBarsBehavior = previousBehavior
            }
        }
    }
    LaunchedEffect(visible) { apply(visible) }
    // Dunkle Symbole auf weißem Hintergrund (helles Design mit Leisten), sonst helle Symbole
    LaunchedEffect(lightBars) {
        val window = context.findActivity()?.window ?: return@LaunchedEffect
        val controller = WindowCompat.getInsetsController(window, view)
        controller.isAppearanceLightStatusBars = lightBars
        controller.isAppearanceLightNavigationBars = lightBars
    }
    LifecycleEventEffect(Lifecycle.Event.ON_PAUSE) { apply(true) }
    LifecycleEventEffect(Lifecycle.Event.ON_RESUME) { apply(currentVisible) }
}

/**
 * Taste „Drehen“ (Video): wechselt fest zwischen Hoch- und Querformat (requestedOrientation). Beim Verlassen der
 * Einzelansicht gilt wieder die vorherige Einstellung – nicht beim Neuaufbau durch das Drehen selbst.
 */
@Composable
internal fun rememberOrientationToggle(): () -> Unit {
    val activity = LocalContext.current.findActivity()
    val configuration = LocalConfiguration.current
    var original by rememberSaveable { mutableStateOf<Int?>(null) }
    val latestOriginal by rememberUpdatedState(original)
    DisposableEffect(activity) {
        onDispose {
            val previous = latestOriginal
            if (activity != null && previous != null && !activity.isChangingConfigurations) activity.requestedOrientation = previous
        }
    }
    val landscape = configuration.orientation == Configuration.ORIENTATION_LANDSCAPE
    return {
        if (activity != null) {
            if (original == null) original = activity.requestedOrientation
            activity.requestedOrientation = if (landscape) {
                ActivityInfo.SCREEN_ORIENTATION_SENSOR_PORTRAIT
            } else {
                ActivityInfo.SCREEN_ORIENTATION_SENSOR_LANDSCAPE
            }
        }
    }
}
