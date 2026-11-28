package com.lumamedien.polder.ui.files

import androidx.compose.animation.AnimatedVisibility
import androidx.compose.animation.animateColorAsState
import androidx.compose.animation.core.tween
import androidx.compose.animation.fadeIn
import androidx.compose.animation.fadeOut
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.WindowInsetsSides
import androidx.compose.foundation.layout.displayCutout
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.navigationBars
import androidx.compose.foundation.layout.only
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.statusBars
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.foundation.pager.HorizontalPager
import androidx.compose.foundation.pager.rememberPagerState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.automirrored.outlined.OpenInNew
import androidx.compose.material.icons.outlined.FileDownload
import androidx.compose.material.icons.outlined.ScreenRotation
import androidx.compose.material.icons.outlined.Share
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.hilt.navigation.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.paging.PagingData
import androidx.paging.compose.collectAsLazyPagingItems
import androidx.paging.compose.itemKey
import com.lumamedien.polder.R
import com.lumamedien.polder.data.player.StillFrames
import com.lumamedien.polder.ui.common.UiEventHandler
import com.lumamedien.polder.ui.common.asString
import com.lumamedien.polder.ui.common.formatBytes
import com.lumamedien.polder.ui.oneui.DarkOneUiColors
import com.lumamedien.polder.ui.oneui.LightOneUiColors
import com.lumamedien.polder.ui.oneui.OneUi
import com.lumamedien.polder.ui.oneui.OneUiIconButton
import com.lumamedien.polder.ui.oneui.OneUiSecondaryButton
import com.lumamedien.polder.ui.viewer.FilmStrip
import com.lumamedien.polder.ui.viewer.ImagePage
import com.lumamedien.polder.ui.viewer.LocalViewerImageSources
import com.lumamedien.polder.ui.viewer.VideoBridge
import com.lumamedien.polder.ui.viewer.VideoControlBar
import com.lumamedien.polder.ui.viewer.VideoLogic
import com.lumamedien.polder.ui.viewer.VideoPage
import com.lumamedien.polder.ui.viewer.ViewerIconButton
import com.lumamedien.polder.ui.viewer.ViewerSystemBars
import com.lumamedien.polder.ui.viewer.isPlainVideo
import com.lumamedien.polder.ui.viewer.pano.PanoImagePage
import com.lumamedien.polder.ui.viewer.pano.PanoVideoPage
import com.lumamedien.polder.ui.viewer.rememberOrientationToggle
import kotlinx.coroutines.flow.flowOf
import kotlinx.coroutines.launch
import java.text.DateFormat
import java.time.LocalDateTime
import java.util.Date

/**
 * Einzelansicht im Bereich „Dateien“ im Stil der Samsung Galerie: dieselben Seiten wie bei Medien (Pinch-Zoom,
 * Video-Player mit Spulen und Filmstreifen, 360°-Ansicht), oben Zurück und Dateiname, unten die Aktions-Pill mit
 * Teilen · Herunterladen · Öffnen mit … (keine Medien-Aktionen wie Favorit). Tippen blendet die Leisten ein/aus,
 * nach unten wischen schließt. Bei Link-Uploads mit Urhebernennung zeigt eine Leiste unter der Kopfzeile die Angaben
 * mit Profil-Links und „Credit kopieren“.
 */
@Composable
fun FileViewerScreen(onBack: () -> Unit, viewModel: FileViewerViewModel = hiltViewModel()) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val snackbar = remember { SnackbarHostState() }
    UiEventHandler(viewModel.events, snackbar, onSystemRequestResult = {}, onClose = onBack)
    val entries = state.entries
    val colors = OneUi.colors
    val density = LocalDensity.current
    val context = LocalContext.current
    val scope = rememberCoroutineScope()
    val current = state.current
    val shownItem = remember(current) { current?.toGalleryItem() }
    val plainVideo = shownItem?.isPlainVideo == true
    // Wie in der Medien-Einzelansicht: hell mit Leisten weiß, sonst schwarz – Videos immer schwarz
    val darkViewer = colors.dark || plainVideo
    val lightChrome = !darkViewer && state.chromeVisible
    val backgroundColor by animateColorAsState(if (lightChrome) Color.White else Color.Black, animationSpec = tween(220), label = "fileViewerBackground")
    val chromeColor = if (darkViewer) Color.White else colors.onBackground
    val pillColor = if (darkViewer) DarkOneUiColors.floatingBar else LightOneUiColors.floatingBar
    val onBackgroundColor = if (lightChrome) colors.onBackground else Color.White
    val videoBridge = remember { VideoBridge() }
    val toggleOrientation = rememberOrientationToggle()
    val captureStill: () -> Unit = {
        val bitmap = videoBridge.sessionFor(state.currentKey)?.captureFrame()
        scope.launch {
            val uri = if (bitmap != null) StillFrames.save(context, bitmap, VideoLogic.stillFileName(LocalDateTime.now())) else null
            snackbar.showSnackbar(context.getString(if (uri != null) R.string.viewer_capture_saved else R.string.viewer_capture_failed))
        }
    }
    ViewerSystemBars(visible = state.chromeVisible, lightBars = lightChrome)
    var dragDown by remember { mutableFloatStateOf(0f) }
    val sideInsets = WindowInsets.displayCutout.only(WindowInsetsSides.Horizontal)
    // Nach unten wischen schließt; Details gibt es hier nicht
    val onSwipeEnd: (Float, Float) -> Boolean = { dy, vy ->
        val distance = with(density) { 90.dp.toPx() }
        val flick = with(density) { 24.dp.toPx() }
        val fast = with(density) { 900.dp.toPx() }
        val down = dy > distance || (dy > flick && vy > fast)
        if (down) onBack()
        down
    }

    val sources = remember(entries) { FileViewerSources(entries.orEmpty()) }
    val galleryItems = remember(entries) { entries.orEmpty().map { it.toGalleryItem() } }
    val pages = remember(galleryItems) { flowOf(PagingData.from(galleryItems)) }.collectAsLazyPagingItems()

    CompositionLocalProvider(LocalViewerImageSources provides sources) {
        Box(
            Modifier
                .fillMaxSize()
                .drawBehind {
                    val fade = (dragDown.coerceAtLeast(0f) / (size.height * 0.6f).coerceAtLeast(1f)).coerceIn(0f, 0.4f)
                    drawRect(backgroundColor, alpha = 1f - fade)
                },
        ) {
            val error = state.error
            if (error != null) {
                Column(Modifier.align(Alignment.Center).padding(32.dp), horizontalAlignment = Alignment.CenterHorizontally) {
                    Text(error.asString(), color = onBackgroundColor, fontSize = 15.sp)
                    OneUiSecondaryButton(stringResource(R.string.retry), onClick = viewModel::load, modifier = Modifier.padding(top = 12.dp))
                }
            } else if (entries == null || pages.itemCount == 0) {
                CircularProgressIndicator(Modifier.align(Alignment.Center), color = onBackgroundColor)
            } else {
                val pagerState = rememberPagerState(initialPage = state.initialIndex.coerceIn(0, pages.itemCount - 1)) { pages.itemCount }
                val currentPage = pagerState.currentPage
                val currentItem = if (currentPage < pages.itemCount) pages.peek(currentPage) else null
                LaunchedEffect(currentItem?.key) { viewModel.onPageChanged(currentItem?.key) }
                HorizontalPager(
                    state = pagerState,
                    key = pages.itemKey { it.key },
                    beyondViewportPageCount = 1,
                    pageSpacing = 12.dp,
                    // aktive 360°-Ansicht: Ziehen dreht die Ansicht statt zu blättern
                    userScrollEnabled = state.panoActiveKey == null,
                    modifier = Modifier.fillMaxSize(),
                ) { page ->
                    val item = pages[page]
                    val chrome = state.chromeVisible
                    when {
                        item == null -> Box(Modifier.fillMaxSize())
                        item.isPano && item.isVideo -> PanoVideoPage(
                            item = item,
                            isCurrent = page == pagerState.settledPage,
                            active = state.panoActiveKey == item.key,
                            viewModel = viewModel,
                            chromeVisible = chrome,
                            onTap = viewModel::toggleChrome,
                            onSwipeEnd = onSwipeEnd,
                            onSwipeProgress = { dragDown = it },
                            controlsColor = onBackgroundColor,
                        )
                        item.isPano -> PanoImagePage(
                            item = item,
                            isCurrent = page == pagerState.currentPage,
                            active = state.panoActiveKey == item.key,
                            viewModel = viewModel,
                            chromeVisible = chrome,
                            onTap = viewModel::toggleChrome,
                            onSwipeEnd = onSwipeEnd,
                            onSwipeProgress = { dragDown = it },
                        )
                        item.isVideo -> VideoPage(
                            item = item,
                            isCurrent = page == pagerState.settledPage,
                            viewModel = viewModel,
                            bridge = videoBridge,
                            chromeVisible = chrome,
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

                // Unten: Videosteuerung, Filmstreifen, Aktions-Pill
                AnimatedVisibility(
                    visible = state.chromeVisible,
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
                        if (currentItem != null && currentItem.isPlainVideo) {
                            VideoControlBar(
                                item = currentItem,
                                session = videoBridge.sessionFor(currentItem.key),
                                idlePositionMs = viewModel.playbackOf(currentItem.key)?.positionMs ?: 0L,
                                muted = viewModel.videoMuted,
                                pillColor = pillColor,
                                contentColor = chromeColor,
                                onPlay = {
                                    videoBridge.touch()
                                    val session = videoBridge.sessionFor(currentItem.key)
                                    if (session != null) session.togglePlay() else viewModel.startVideo(currentItem.key)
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
                        if (state.panoActiveKey == null && pages.itemCount > 1) {
                            FilmStrip(
                                pages = pages,
                                pagerState = pagerState,
                                bridge = videoBridge,
                                onScrub = { item, fraction ->
                                    val session = videoBridge.sessionFor(item.key)
                                    val duration = session?.durationMs?.takeIf { it > 0L } ?: (item.durationMs ?: 0L)
                                    val target = VideoLogic.positionAt(fraction, duration)
                                    when {
                                        session != null -> session.scrubTo(target)
                                        viewModel.startedVideoKey == item.key -> viewModel.savePlayback(item.key, target, false)
                                        else -> viewModel.startVideo(item.key, target, play = false)
                                    }
                                },
                                onScrubEnd = { videoBridge.session?.endScrub() },
                                onInteraction = videoBridge::touch,
                                modifier = Modifier.padding(vertical = 6.dp),
                            )
                        }
                        FileActionPill(
                            pillColor = pillColor,
                            contentColor = chromeColor,
                            enabled = state.download == null,
                            onShare = viewModel::share,
                            onDownload = viewModel::saveToDevice,
                            onOpenWith = viewModel::openWith,
                        )
                    }
                }
            }

            // Kopfzeile: runder Zurück-Knopf, Dateiname mit Größe und Datum, bei Videos „Drehen“; darunter ggf. die
            // Leiste zur Urhebernennung (Workspace-Link-Uploads) mit „Credit kopieren“ und Profil-Links
            AnimatedVisibility(
                visible = state.chromeVisible,
                modifier = Modifier.align(Alignment.TopCenter),
                enter = fadeIn(),
                exit = fadeOut(),
            ) {
                Column(
                    Modifier
                        .fillMaxWidth()
                        .windowInsetsPadding(WindowInsets.statusBars)
                        .windowInsetsPadding(sideInsets),
                    horizontalAlignment = Alignment.CenterHorizontally,
                ) {
                    Row(
                        Modifier
                            .fillMaxWidth()
                            .padding(horizontal = 12.dp, vertical = 8.dp),
                        verticalAlignment = Alignment.CenterVertically,
                    ) {
                        Box(Modifier.size(48.dp).clip(CircleShape).background(pillColor), contentAlignment = Alignment.Center) {
                            OneUiIconButton(Icons.AutoMirrored.Filled.ArrowBack, stringResource(R.string.back), onClick = onBack, tint = chromeColor)
                        }
                        Spacer(Modifier.width(12.dp))
                        val file = current?.file
                        Column(Modifier.weight(1f)) {
                            if (file != null) {
                                Text(file.name, color = onBackgroundColor, fontSize = 16.sp, fontWeight = FontWeight.Medium, maxLines = 1, overflow = TextOverflow.Ellipsis)
                                val date = (file.modifiedAt ?: file.updatedAt)?.let { DateFormat.getDateTimeInstance(DateFormat.MEDIUM, DateFormat.SHORT).format(Date(it)) }
                                Text(
                                    listOfNotNull(formatBytes(file.size), date).joinToString(" · "),
                                    color = onBackgroundColor.copy(alpha = 0.7f),
                                    fontSize = 12.sp,
                                    maxLines = 1,
                                    overflow = TextOverflow.Ellipsis,
                                )
                            }
                        }
                        if (plainVideo) {
                            Spacer(Modifier.width(8.dp))
                            Box(Modifier.size(48.dp).clip(CircleShape).background(pillColor), contentAlignment = Alignment.Center) {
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
                        }
                    }
                    current?.file?.let { file ->
                        FileCreditBar(
                            item = file,
                            pillColor = pillColor,
                            contentColor = chromeColor,
                            linkColor = if (darkViewer) Color(0xFF8FC1FF) else colors.accent,
                            darkBar = darkViewer,
                            onCopy = viewModel::copyCredit,
                            modifier = Modifier.padding(horizontal = 12.dp),
                        )
                    }
                }
            }

            SnackbarHost(
                snackbar,
                Modifier
                    .align(Alignment.BottomCenter)
                    .windowInsetsPadding(WindowInsets.navigationBars)
                    .padding(bottom = if (plainVideo) 196.dp else 140.dp),
            )
        }
    }
    state.download?.let { download -> DownloadProgressDialog(download, onCancel = viewModel::cancelDownload) }
}

/** Aktions-Pill unten: Teilen · Herunterladen · Öffnen mit … (wie im Dateien-Bereich). */
@Composable
private fun FileActionPill(
    pillColor: Color,
    contentColor: Color,
    enabled: Boolean,
    onShare: () -> Unit,
    onDownload: () -> Unit,
    onOpenWith: () -> Unit,
) {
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
        ViewerIconButton(Icons.Outlined.Share, stringResource(R.string.action_share), onClick = onShare, tint = contentColor, enabled = enabled, modifier = Modifier.weight(1f))
        ViewerIconButton(Icons.Outlined.FileDownload, stringResource(R.string.files_download), onClick = onDownload, tint = contentColor, enabled = enabled, modifier = Modifier.weight(1f))
        ViewerIconButton(Icons.AutoMirrored.Outlined.OpenInNew, stringResource(R.string.files_open_with), onClick = onOpenWith, tint = contentColor, enabled = enabled, modifier = Modifier.weight(1f))
    }
}
