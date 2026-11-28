package com.lumamedien.polder.ui.viewer

import android.view.LayoutInflater
import androidx.annotation.OptIn
import androidx.compose.animation.AnimatedVisibility
import androidx.compose.animation.core.animateDpAsState
import androidx.compose.animation.core.animateFloatAsState
import androidx.compose.animation.core.tween
import androidx.compose.animation.fadeIn
import androidx.compose.animation.fadeOut
import androidx.compose.foundation.background
import androidx.compose.foundation.gestures.awaitEachGesture
import androidx.compose.foundation.gestures.awaitFirstDown
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.statusBars
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.FastForward
import androidx.compose.material.icons.filled.FastRewind
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.Icon
import androidx.compose.material3.Slider
import androidx.compose.material3.SliderDefaults
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableLongStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.BlurredEdgeTreatment
import androidx.compose.ui.draw.blur
import androidx.compose.ui.draw.clip
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.Shadow
import androidx.compose.ui.hapticfeedback.HapticFeedbackType
import androidx.compose.ui.input.pointer.PointerEventPass
import androidx.compose.ui.input.pointer.PointerInputScope
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalHapticFeedback
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.LayoutDirection
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.compose.ui.viewinterop.AndroidView
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LifecycleEventEffect
import androidx.media3.common.PlaybackException
import androidx.media3.common.Player
import androidx.media3.common.VideoSize
import androidx.media3.common.util.UnstableApi
import androidx.media3.ui.PlayerView
import coil3.compose.AsyncImage
import coil3.request.ImageRequest
import coil3.size.Size as CoilSize
import com.lumamedien.polder.R
import com.lumamedien.polder.data.model.GalleryItem
import com.lumamedien.polder.data.transfer.InitialBuffer
import com.lumamedien.polder.data.transfer.TransferMonitor
import com.lumamedien.polder.data.transfer.TransferSnapshot
import com.lumamedien.polder.ui.common.TransferOverlay
import com.lumamedien.polder.ui.common.formatDuration
import com.lumamedien.polder.ui.common.rememberTransferSnapshot
import com.lumamedien.polder.ui.oneui.OneUiTextButton
import com.lumamedien.polder.ui.oneui.ZoomState
import com.lumamedien.polder.ui.oneui.ZoomableBox
import com.lumamedien.polder.ui.oneui.rememberZoomState
import com.lumamedien.polder.ui.oneui.verticalSwipe
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.collectLatest
import kotlinx.coroutines.flow.drop
import java.util.Locale

/**
 * Bild: Vorschau sofort, Vollbild darüber (bis 2560 px, bei Panoramen bis 4096 px, damit Zoomen scharf bleibt).
 * Das Vollbild lädt nur die aktuelle Seite; Nachbarn zeigen nur die Vorschau (spart Speicher und Datenvolumen).
 * Pinch-Zoom, Pan und Doppeltipp-Zoom über [ZoomableBox]; Tippen blendet die Leisten ein/aus.
 */
@Composable
internal fun ImagePage(
    item: GalleryItem,
    isCurrent: Boolean,
    transfers: TransferMonitor,
    onTap: () -> Unit,
    onSwipeEnd: (distance: Float, velocity: Float) -> Boolean,
    onSwipeProgress: (Float) -> Unit,
) {
    val zoom = rememberZoomState(item.key)
    val scope = rememberCoroutineScope()
    val context = LocalContext.current
    LaunchedEffect(isCurrent) {
        if (!isCurrent) zoom.reset(scope, animated = false)
    }
    // Bildgröße für die Ränder beim Verschieben: zuerst Metadaten, dann die echte Größe des Bildes
    LaunchedEffect(item.key, item.width, item.height) {
        val w = item.width
        val h = item.height
        if (zoom.contentSize.width <= 0f && w != null && h != null && w > 0 && h > 0) {
            zoom.contentSize = Size(w.toFloat(), h.toFloat())
        }
    }
    val sources = LocalViewerImageSources.current
    val thumb = remember(sources, item.key, item.contentUri, item.isVideo, item.mimeType) { sources.thumb(item) }
    val fullData = remember(sources, item.key, item.cloudId, item.contentUri, item.mimeType, item.isRaw) { sources.full(item) }
    val full = remember(fullData, item.width, item.height) {
        // Panoramen bekommen mehr Breite: bei 2560 px wären sie beim Hineinzoomen unscharf
        val w = item.width ?: 0
        val h = item.height ?: 0
        val panorama = w > 0 && h > 0 && maxOf(w, h) >= 2 * minOf(w, h)
        val limit = if (panorama) 4096 else 2560
        fullData?.let { ImageRequest.Builder(context).data(it).size(CoilSize(limit, limit)).build() }
    }
    var failed by remember(item.key) { mutableStateOf(false) }
    var fullLoaded by remember(item.key) { mutableStateOf(false) }
    val description = stringResource(if (item.isVideo) R.string.cd_viewer_video else R.string.cd_viewer_photo)
    // Ladeanzeige: solange das Vollbild der aktuellen Seite lädt (erst nach kurzer Verzögerung, damit lokale Bilder nicht aufblitzen)
    val loading = isCurrent && full != null && !fullLoaded && !failed
    val showLoader = rememberDelayedFlag(loading)
    val remoteUrls = remember(fullData) { viewerRemoteUrls(fullData) }
    val transfer = rememberTransferSnapshot(transfers, remoteUrls, enabled = showLoader)
    val blurRadius by animateDpAsState(if (showLoader) LOADING_BLUR else 0.dp, tween(LOADER_FADE_MS), label = "loadingBlur")
    val dim by animateFloatAsState(if (showLoader) LOADING_DIM else 0f, tween(LOADER_FADE_MS), label = "loadingDim")
    Box(Modifier.fillMaxSize()) {
        ZoomableBox(
            state = zoom,
            modifier = Modifier.fillMaxSize(),
            onTap = onTap,
            onSwipeEnd = onSwipeEnd,
            onSwipeProgress = onSwipeProgress,
        ) {
            AsyncImage(
                model = thumb,
                contentDescription = null,
                contentScale = ContentScale.Fit,
                // Während des Ladens unscharf (ab Android 12; davor bleibt nur die Abdunklung)
                modifier = Modifier.fillMaxSize().blur(blurRadius, BlurredEdgeTreatment.Unbounded),
            )
            if (isCurrent && full != null) {
                AsyncImage(
                    model = full,
                    contentDescription = description,
                    contentScale = ContentScale.Fit,
                    modifier = Modifier.fillMaxSize(),
                    onSuccess = { success ->
                        failed = false
                        fullLoaded = true
                        val size = success.painter.intrinsicSize
                        if (size.width > 0f && size.height > 0f) zoom.contentSize = size
                    },
                    onError = { failed = true },
                )
            }
        }
        if (dim > 0f) Box(Modifier.fillMaxSize().background(Color.Black.copy(alpha = dim)))
        LoadingOverlay(visible = showLoader, fraction = transfer.fraction, snapshot = transfer, modifier = Modifier.align(Alignment.Center))
        if (failed && isCurrent) {
            Text(
                stringResource(R.string.viewer_image_error),
                color = Color.White,
                fontSize = 13.sp,
                modifier = Modifier
                    .align(Alignment.Center)
                    .background(Color(0x99000000), RoundedCornerShape(14.dp))
                    .padding(horizontal = 14.dp, vertical = 8.dp),
            )
        }
    }
}

/** Weiche Blende der Ladeanzeige und Stärke der Unschärfe des Vorschaubilds dahinter. */
internal const val LOADER_FADE_MS = 250
internal val LOADING_BLUR = 18.dp
internal const val LOADING_DIM = 0.35f

/** Pufferzeit bis zum Abspielstart (Standard von ExoPlayers DefaultLoadControl: 2,5 s). */
internal const val INITIAL_BUFFER_MS = 2_500L

/** Verzögerung, bevor die Ladeanzeige erscheint (schnelle Ladevorgänge zeigen keine flackernde Anzeige). */
private const val LOADER_DELAY_MS = 200L

/** true, sobald [active] länger als [LOADER_DELAY_MS] gilt; fällt sofort auf false zurück. */
@Composable
internal fun rememberDelayedFlag(active: Boolean): Boolean {
    var shown by remember { mutableStateOf(false) }
    LaunchedEffect(active) {
        if (active) {
            delay(LOADER_DELAY_MS)
            shown = true
        } else {
            shown = false
        }
    }
    return active && shown
}

/** Ladeanzeige (Ring mit Prozent, Größe, Geschwindigkeit) über dem abgedunkelten Vorschaubild; blendet sanft aus. */
@Composable
internal fun LoadingOverlay(visible: Boolean, fraction: Float?, snapshot: TransferSnapshot, modifier: Modifier = Modifier) {
    AnimatedVisibility(
        visible = visible,
        modifier = modifier,
        enter = fadeIn(tween(LOADER_FADE_MS)),
        exit = fadeOut(tween(LOADER_FADE_MS)),
    ) {
        TransferOverlay(fraction = fraction, snapshot = snapshot)
    }
}

/** Zustand der eigenen Videosteuerung. */
@Stable
internal class PlayerUi {
    var isPlaying by mutableStateOf(false)
    var buffering by mutableStateOf(false)
    var ended by mutableStateOf(false)
    var error by mutableStateOf(false)
    var positionMs by mutableLongStateOf(0L)
    var durationMs by mutableLongStateOf(0L)

    /** Schon einmal abspielbereit gewesen? Davor läuft die große Ladeanzeige, danach nur der kleine Kreis beim Puffern. */
    var everReady by mutableStateOf(false)

    /** Bereits vorgeladene Spieldauer ab der aktuellen Position (ms). */
    var bufferedAheadMs by mutableLongStateOf(0L)

    /** Wiedergabe gewünscht (auch während des Pufferns) – bestimmt das Symbol der Wiedergabe-Taste. */
    var playWhenReady by mutableStateOf(false)
}

/**
 * Video im Stil der Samsung Galerie (One UI): zuerst das Standbild, abgespielt wird erst auf Wunsch (Wiedergabe-Pill
 * unten, Spulen im Filmstreifen oder Gedrückthalten) – kein Autoplay, kein unerwarteter Ton und kein Streaming ohne
 * Absicht. Nur die aktuelle, gesetzte Seite kann einen Player haben; er wird beim Seitenwechsel und beim Verlassen
 * freigegeben. Bedienelemente (Wiedergabe, Ton, Standbild, Filmstreifen) zeichnet die Einzelansicht über die
 * [VideoBridge].
 *
 * Gesten (Entscheidung, siehe auch [VideoLogic]):
 * - Tippen: Leisten ein/aus. Vertikales Wischen: Details / Schließen wie beim Bild.
 * - Pinch: Zoom bis [VideoLogic.MAX_ZOOM] und Verschieben (während der Wiedergabe und pausiert); vergrößert wischt
 *   der Pager erst am Bildrand weiter (wie bei Bildern, [ZoomableBox]).
 * - Doppeltipp: nicht vergrößert linke/rechte Hälfte = 10 s zurück/vor (mit kurzer Einblendung); vergrößert =
 *   Zoom zurücksetzen. Ein Doppeltipp-Zoom wie bei Bildern entfällt bewusst (in der Samsung Galerie zoomt man Videos per Pinch).
 * - Gedrückt halten, dann waagerecht wischen: freies Spulen (Zielzeit groß in der Mitte).
 */
@Composable
internal fun VideoPage(
    item: GalleryItem,
    isCurrent: Boolean,
    viewModel: ViewerPlaybackHost,
    bridge: VideoBridge,
    chromeVisible: Boolean,
    onTap: () -> Unit,
    onSwipeEnd: (distance: Float, velocity: Float) -> Boolean,
    onSwipeProgress: (Float) -> Unit,
) {
    val sources = LocalViewerImageSources.current
    val thumb = remember(sources, item.key, item.contentUri, item.isVideo, item.mimeType) { sources.thumb(item) }
    val started = isCurrent && viewModel.startedVideoKey == item.key
    val zoom = rememberZoomState(item.key)
    val scope = rememberCoroutineScope()
    LaunchedEffect(isCurrent) {
        if (!isCurrent) zoom.reset(scope, animated = false)
    }
    // Videogröße für die Ränder beim Verschieben: zuerst Metadaten, dann die echte Größe aus dem Player
    LaunchedEffect(item.key, item.width, item.height) {
        val w = item.width
        val h = item.height
        if (zoom.contentSize.width <= 0f && w != null && h != null && w > 0 && h > 0) {
            zoom.contentSize = Size(w.toFloat(), h.toFloat())
        }
    }
    val haptics = LocalHapticFeedback.current
    val latestCurrent by rememberUpdatedState(isCurrent)
    val anchor = remember(item.key) { ScrubAnchor() }
    // Gedrückt halten + waagerecht wischen = Spulen; liegt außen, damit die Geste den Wechsel Standbild → Player übersteht
    val holdToScrub = Modifier.pointerInput(item.key) {
        detectHoldToScrub(
            enabled = { latestCurrent && !zoom.isZoomed },
            onStart = {
                haptics.performHapticFeedback(HapticFeedbackType.LongPress)
                bridge.touch()
                val session = bridge.sessionFor(item.key)
                if (session != null) {
                    session.beginScrub()
                    anchor.startMs = session.scrubPositionMs
                    anchor.durationMs = session.durationMs.takeIf { it > 0L } ?: (item.durationMs ?: 0L)
                } else {
                    anchor.startMs = viewModel.playbackOf(item.key)?.positionMs ?: 0L
                    anchor.durationMs = item.durationMs ?: 0L
                    viewModel.startVideo(item.key, anchor.startMs, play = false)
                }
            },
            onMove = { dx, width ->
                val session = bridge.sessionFor(item.key)
                session?.durationMs?.takeIf { it > 0L }?.let { anchor.durationMs = it }
                val target = VideoLogic.scrubTarget(anchor.startMs, dx, width, anchor.durationMs)
                if (session != null) session.scrubTo(target) else viewModel.savePlayback(item.key, target, false)
            },
            onEnd = { bridge.sessionFor(item.key)?.endScrub() },
        )
    }

    Box(Modifier.fillMaxSize().then(holdToScrub)) {
        if (!started) {
            val latestSwipeEnd by rememberUpdatedState(onSwipeEnd)
            val latestProgress by rememberUpdatedState(onSwipeProgress)
            val latestTap by rememberUpdatedState(onTap)
            AsyncImage(
                model = thumb,
                contentDescription = stringResource(R.string.cd_viewer_video),
                contentScale = ContentScale.Fit,
                modifier = Modifier.fillMaxSize(),
            )
            Box(
                Modifier
                    .fillMaxSize()
                    .verticalSwipe(item.key, onProgress = { latestProgress(it) }, onEnd = { distance, velocity ->
                        if (!latestSwipeEnd(distance, velocity)) latestProgress(0f)
                    })
                    .pointerInput(item.key) { detectTapGestures(onTap = { latestTap() }) },
            )
        } else {
            ActiveVideo(
                item = item,
                thumb = thumb,
                viewModel = viewModel,
                bridge = bridge,
                zoom = zoom,
                chromeVisible = chromeVisible,
                onTap = onTap,
                onSwipeEnd = onSwipeEnd,
                onSwipeProgress = onSwipeProgress,
            )
        }
        ZoomFactorBadge(zoom, Modifier.align(Alignment.TopCenter))
        val session = bridge.sessionFor(item.key)
        if (isCurrent && session != null && session.scrubbing) {
            // Zielzeit beim Spulen groß in der Mitte
            Text(
                VideoLogic.formatTime(session.scrubPositionMs, session.durationMs),
                color = Color.White,
                fontSize = 40.sp,
                fontWeight = FontWeight.SemiBold,
                style = TextStyle(shadow = Shadow(Color(0x99000000), blurRadius = 12f)),
                modifier = Modifier
                    .align(Alignment.Center)
                    .background(Color(0x59000000), RoundedCornerShape(24.dp))
                    .padding(horizontal = 20.dp, vertical = 8.dp),
            )
        }
    }
}

/** Ausgangspunkt eines Spulvorgangs per Gedrückthalten. */
private class ScrubAnchor {
    var startMs = 0L
    var durationMs = 0L
}

/**
 * Gedrückt halten (ohne Bewegung), dann waagerecht wischen: [onMove] erhält die Verschiebung seit dem Aufsetzen und
 * die Breite der Fläche. Beobachtet im Initial-Durchlauf und verbraucht erst nach dem langen Drücken – vorher
 * bleiben Tippen, Pinch, vertikales Wischen und Blättern unberührt.
 */
private suspend fun PointerInputScope.detectHoldToScrub(
    enabled: () -> Boolean,
    onStart: () -> Unit,
    onMove: (dx: Float, width: Float) -> Unit,
    onEnd: () -> Unit,
) {
    awaitEachGesture {
        val down = awaitFirstDown(requireUnconsumed = false, pass = PointerEventPass.Initial)
        if (!enabled()) return@awaitEachGesture
        val slop = viewConfiguration.touchSlop
        // null = Zeit abgelaufen, der Finger liegt still → langes Drücken
        val broken = withTimeoutOrNull(viewConfiguration.longPressTimeoutMillis) {
            var stop = false
            while (!stop) {
                val event = awaitPointerEvent(PointerEventPass.Initial)
                val change = event.changes.firstOrNull { it.id == down.id }
                stop = change == null ||
                    !change.pressed ||
                    change.isConsumed ||
                    event.changes.count { it.pressed } > 1 ||
                    (change.position - down.position).getDistance() > slop
            }
            true
        }
        if (broken != null || !enabled()) return@awaitEachGesture
        onStart()
        val width = size.width.toFloat()
        try {
            do {
                val event = awaitPointerEvent(PointerEventPass.Initial)
                val change = event.changes.firstOrNull { it.id == down.id }
                if (change != null && change.pressed) onMove(change.position.x - down.position.x, width)
                event.changes.forEach { it.consume() }
            } while (event.changes.any { it.pressed })
        } finally {
            onEnd()
        }
    }
}

/** Zoomfaktor („2,0x“) kurz einblenden, solange sich der Zoom ändert. */
@Composable
private fun ZoomFactorBadge(zoom: ZoomState, modifier: Modifier = Modifier) {
    var visible by remember(zoom) { mutableStateOf(false) }
    LaunchedEffect(zoom) {
        snapshotFlow { zoom.scale }.drop(1).collectLatest {
            visible = true
            delay(900)
            visible = false
        }
    }
    AnimatedVisibility(
        visible = visible,
        modifier = modifier.windowInsetsPadding(WindowInsets.statusBars).padding(top = 72.dp),
        enter = fadeIn(tween(120)),
        exit = fadeOut(tween(250)),
    ) {
        Text(
            VideoLogic.zoomLabel(zoom.scale, Locale.getDefault()),
            color = Color.White,
            fontSize = 15.sp,
            fontWeight = FontWeight.SemiBold,
            modifier = Modifier
                .background(Color(0x99000000), RoundedCornerShape(16.dp))
                .padding(horizontal = 14.dp, vertical = 6.dp),
        )
    }
}

/** Einblendung nach Doppeltipp-Spulen; mehrere Doppeltipps auf derselben Seite summieren sich (−10 s, −20 s …). */
private data class SeekFeedback(val forward: Boolean, val seconds: Int, val id: Long)

private fun SeekFeedback?.next(forward: Boolean): SeekFeedback {
    val step = (VideoLogic.SEEK_STEP_MS / 1000).toInt()
    val id = (this?.id ?: 0L) + 1
    return if (this != null && this.forward == forward) copy(seconds = seconds + step, id = id) else SeekFeedback(forward, step, id)
}

@OptIn(UnstableApi::class)
@Composable
private fun ActiveVideo(
    item: GalleryItem,
    thumb: Any?,
    viewModel: ViewerPlaybackHost,
    bridge: VideoBridge,
    zoom: ZoomState,
    chromeVisible: Boolean,
    onTap: () -> Unit,
    onSwipeEnd: (distance: Float, velocity: Float) -> Boolean,
    onSwipeProgress: (Float) -> Unit,
) {
    val exo = remember(item.key) { viewModel.createPlayer() }
    val ui = remember(exo) { PlayerUi() }
    val session = remember(exo) { VideoSession(item.key, exo, ui) }
    val scope = rememberCoroutineScope()
    val rtl = LocalLayoutDirection.current == LayoutDirection.Rtl
    // Ladeanzeige bis zum ersten Abspielstart: Prozent des Anfangspuffers, darunter Bytes/Geschwindigkeit des Streams
    val startingUp = !ui.everReady && !ui.error
    val showLoader = rememberDelayedFlag(startingUp && ui.buffering)
    val streamUrl = remember(item.key, item.cloudId, item.contentUri) { viewModel.streamUrlFor(item) }
    val transfer = rememberTransferSnapshot(viewModel.transfers, listOfNotNull(streamUrl), enabled = startingUp)
    val bufferFraction = InitialBuffer.fraction(
        bufferedAheadMs = ui.bufferedAheadMs,
        targetMs = INITIAL_BUFFER_MS,
        remainingMs = (ui.durationMs - ui.positionMs).coerceAtLeast(0L),
    )
    val blurRadius by animateDpAsState(if (showLoader) LOADING_BLUR else 0.dp, tween(LOADER_FADE_MS), label = "videoBlur")
    val dim by animateFloatAsState(if (showLoader) LOADING_DIM else 0f, tween(LOADER_FADE_MS), label = "videoDim")
    DisposableEffect(exo) {
        onDispose {
            // Stand merken (Drehen des Geräts), dann den Player sofort freigeben
            val position = if (session.scrubbing) session.scrubPositionMs else exo.currentPosition.coerceAtLeast(0L)
            viewModel.savePlayback(item.key, if (ui.ended) 0L else position, exo.playWhenReady)
            exo.release()
        }
    }
    // Nach dem Freigabe-Effekt angelegt → wird vor ihm aufgeräumt: die Leisten sehen nie einen freigegebenen Player
    DisposableEffect(session) {
        bridge.session = session
        onDispose {
            if (bridge.session === session) bridge.session = null
        }
    }
    LifecycleEventEffect(Lifecycle.Event.ON_PAUSE) { exo.pause() }
    LaunchedEffect(exo, item.key) {
        val mediaItem = viewModel.mediaItemFor(item)
        if (mediaItem == null) {
            ui.error = true
        } else {
            val snapshot = viewModel.playbackOf(item.key)
            exo.setMediaItem(mediaItem, snapshot?.positionMs ?: 0L)
            exo.prepare()
            exo.playWhenReady = snapshot?.playing ?: true
        }
    }
    val muted = viewModel.videoMuted
    LaunchedEffect(exo, muted) { exo.volume = if (muted) 0f else 1f }
    DisposableEffect(exo) {
        val listener = object : Player.Listener {
            override fun onIsPlayingChanged(isPlaying: Boolean) {
                ui.isPlaying = isPlaying
            }

            override fun onPlayWhenReadyChanged(playWhenReady: Boolean, reason: Int) {
                ui.playWhenReady = playWhenReady
            }

            override fun onPlaybackStateChanged(playbackState: Int) {
                ui.buffering = playbackState == Player.STATE_BUFFERING
                ui.ended = playbackState == Player.STATE_ENDED
                ui.durationMs = exo.duration.coerceAtLeast(0L)
                if (playbackState == Player.STATE_READY) {
                    ui.error = false
                    ui.everReady = true
                }
            }

            override fun onVideoSizeChanged(videoSize: VideoSize) {
                // Echte Bildgröße (inkl. Pixel-Seitenverhältnis) → richtige Ränder beim Verschieben im Zoom
                if (videoSize.width > 0 && videoSize.height > 0) {
                    zoom.contentSize = Size(videoSize.width * videoSize.pixelWidthHeightRatio, videoSize.height.toFloat())
                }
            }

            override fun onPlayerError(error: PlaybackException) {
                ui.error = true
                ui.buffering = false
            }
        }
        exo.addListener(listener)
        onDispose { exo.removeListener(listener) }
    }
    LaunchedEffect(exo) {
        while (true) {
            ui.positionMs = exo.currentPosition.coerceAtLeast(0L)
            ui.durationMs = exo.duration.coerceAtLeast(0L)
            ui.bufferedAheadMs = (exo.bufferedPosition - exo.currentPosition).coerceAtLeast(0L)
            delay(250)
        }
    }
    // Wie in der Samsung Galerie: während der Wiedergabe blenden die Leisten nach kurzer Zeit aus (pausiert bleiben sie)
    LaunchedEffect(chromeVisible, ui.isPlaying, session.scrubbing, bridge.lastInteraction, bridge.chromeHeld) {
        if (chromeVisible && ui.isPlaying && !session.scrubbing && !bridge.chromeHeld) {
            delay(VideoLogic.AUTO_HIDE_MS)
            viewModel.setChromeVisible(false)
        }
    }
    var seekFeedback by remember { mutableStateOf<SeekFeedback?>(null) }
    LaunchedEffect(seekFeedback) {
        if (seekFeedback != null) {
            delay(700)
            seekFeedback = null
        }
    }

    Box(Modifier.fillMaxSize()) {
        ZoomableBox(
            state = zoom,
            modifier = Modifier.fillMaxSize(),
            onTap = onTap,
            onSwipeEnd = onSwipeEnd,
            onSwipeProgress = onSwipeProgress,
            maxScale = VideoLogic.MAX_ZOOM,
            onDoubleTap = { position ->
                bridge.touch()
                when (VideoLogic.doubleTapAction(position.x, zoom.containerSize.width, zoom.isZoomed, rtl)) {
                    DoubleTapAction.RESET_ZOOM -> zoom.reset(scope)
                    DoubleTapAction.SEEK_BACK -> {
                        session.seekBy(-VideoLogic.SEEK_STEP_MS)
                        seekFeedback = seekFeedback.next(forward = false)
                    }
                    DoubleTapAction.SEEK_FORWARD -> {
                        session.seekBy(VideoLogic.SEEK_STEP_MS)
                        seekFeedback = seekFeedback.next(forward = true)
                    }
                }
            },
        ) {
            // Vorschaubild; während des Anfangspuffers unscharf und abgedunkelt
            AsyncImage(
                model = thumb,
                contentDescription = null,
                contentScale = ContentScale.Fit,
                modifier = Modifier.fillMaxSize().blur(blurRadius, BlurredEdgeTreatment.Unbounded),
            )
            // TextureView (aus dem Layout): folgt Pager und Zoom (graphicsLayer) synchron mit dem Bild
            AndroidView(
                factory = { ctx ->
                    (LayoutInflater.from(ctx).inflate(R.layout.view_player_texture, null, false) as PlayerView).apply {
                        player = exo
                        session.view = this
                    }
                },
                update = { view ->
                    view.player = exo
                    session.view = view
                },
                onRelease = { view ->
                    view.player = null
                    if (session.view === view) session.view = null
                },
                modifier = Modifier.fillMaxSize(),
            )
            // Fläche über der Videofläche: Berührungen gehören den Gesten oben, nicht der PlayerView
            Box(Modifier.fillMaxSize().pointerInput(Unit) { awaitPointerEventScope { while (true) awaitPointerEvent() } })
        }
        if (dim > 0f) Box(Modifier.fillMaxSize().background(Color.Black.copy(alpha = dim)))
        LoadingOverlay(visible = showLoader, fraction = bufferFraction, snapshot = transfer, modifier = Modifier.align(Alignment.Center))
        if (ui.error) {
            Column(
                Modifier.align(Alignment.Center).padding(32.dp),
                horizontalAlignment = Alignment.CenterHorizontally,
            ) {
                Text(stringResource(R.string.viewer_error), color = Color.White, fontSize = 15.sp)
                OneUiTextButton(
                    stringResource(R.string.retry),
                    onClick = {
                        ui.error = false
                        exo.prepare()
                        exo.play()
                    },
                )
            }
        } else if (ui.buffering && !ui.ended && ui.everReady && !session.scrubbing) {
            // Puffern mitten im Video: nur der kleine Kreis
            CircularProgressIndicator(Modifier.align(Alignment.Center).size(48.dp), color = Color.White, strokeWidth = 3.dp)
        }
        SeekFeedbackOverlay(seekFeedback)
    }
}

/** „−10 s“ / „+10 s“ auf der getippten Seite. */
@Composable
private fun BoxScope.SeekFeedbackOverlay(feedback: SeekFeedback?) {
    // Letzten Wert halten (ohne Zustand), damit der Text beim Ausblenden nicht verschwindet
    val last = remember { arrayOfNulls<SeekFeedback>(1) }
    if (feedback != null) last[0] = feedback
    val shown = last[0] ?: return
    AnimatedVisibility(
        visible = feedback != null,
        modifier = Modifier.align(if (shown.forward) Alignment.CenterEnd else Alignment.CenterStart).padding(horizontal = 40.dp),
        enter = fadeIn(tween(100)),
        exit = fadeOut(tween(250)),
    ) {
        Column(
            Modifier
                .size(104.dp)
                .clip(CircleShape)
                .background(Color(0x59000000)),
            horizontalAlignment = Alignment.CenterHorizontally,
            verticalArrangement = Arrangement.Center,
        ) {
            Icon(
                if (shown.forward) Icons.Filled.FastForward else Icons.Filled.FastRewind,
                contentDescription = null,
                tint = Color.White,
                modifier = Modifier.size(32.dp),
            )
            Text(
                stringResource(if (shown.forward) R.string.viewer_seek_forward_label else R.string.viewer_seek_back_label, shown.seconds),
                color = Color.White,
                fontSize = 14.sp,
                fontWeight = FontWeight.SemiBold,
            )
        }
    }
}

/** Zeitleiste mit Positions- und Gesamtzeit. */
@Composable
internal fun SeekBar(ui: PlayerUi, color: Color, onSeek: (Long) -> Unit, modifier: Modifier = Modifier) {
    var seeking by remember { mutableStateOf(false) }
    var seekValue by remember { mutableFloatStateOf(0f) }
    val duration = ui.durationMs.coerceAtLeast(1L)
    val shown = if (seeking) seekValue else ui.positionMs.toFloat().coerceIn(0f, duration.toFloat())
    Row(
        modifier.fillMaxWidth().padding(horizontal = 16.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Text(formatTime(shown.toLong()), color = color, fontSize = 12.sp, modifier = Modifier.width(42.dp))
        Slider(
            value = shown,
            onValueChange = {
                seeking = true
                seekValue = it
            },
            onValueChangeFinished = {
                onSeek(seekValue.toLong())
                seeking = false
            },
            valueRange = 0f..duration.toFloat(),
            colors = SliderDefaults.colors(
                thumbColor = color,
                activeTrackColor = color,
                inactiveTrackColor = color.copy(alpha = 0.35f),
            ),
            modifier = Modifier.weight(1f),
        )
        Text(formatTime(ui.durationMs), color = color, fontSize = 12.sp, modifier = Modifier.width(42.dp))
    }
}

private fun formatTime(ms: Long): String = formatDuration(ms).ifEmpty { "0:00" }
