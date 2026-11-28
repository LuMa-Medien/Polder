package com.lumamedien.polder.ui.viewer.pano

import android.content.Context
import android.graphics.Bitmap
import android.hardware.Sensor
import android.hardware.SensorManager
import androidx.activity.compose.BackHandler
import androidx.annotation.OptIn
import androidx.compose.animation.core.animateDpAsState
import androidx.compose.animation.core.animateFloatAsState
import androidx.compose.animation.core.tween
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.statusBars
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled._360
import androidx.compose.material.icons.filled.ArrowDropDown
import androidx.compose.material.icons.filled.CenterFocusStrong
import androidx.compose.material.icons.filled.Check
import androidx.compose.material.icons.filled.Close
import androidx.compose.material.icons.filled.Image
import androidx.compose.material.icons.filled.Panorama
import androidx.compose.material.icons.filled.Pause
import androidx.compose.material.icons.filled.PlayArrow
import androidx.compose.material.icons.filled.Public
import androidx.compose.material.icons.filled.Replay
import androidx.compose.material.icons.filled.ScreenRotation
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.produceState
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.BlurredEdgeTreatment
import androidx.compose.ui.draw.blur
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.selected
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LifecycleEventEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.media3.common.PlaybackException
import androidx.media3.common.Player
import androidx.media3.common.VideoSize
import androidx.media3.common.util.UnstableApi
import coil3.BitmapImage
import coil3.SingletonImageLoader
import coil3.compose.AsyncImage
import coil3.request.CachePolicy
import coil3.request.ImageRequest
import coil3.request.SuccessResult
import coil3.request.allowHardware
import coil3.size.Precision
import coil3.size.Scale
import coil3.toBitmap
import com.lumamedien.polder.R
import com.lumamedien.polder.data.model.GalleryItem
import com.lumamedien.polder.data.pano.PanoDisplay
import com.lumamedien.polder.data.pano.PanoSource
import com.lumamedien.polder.data.pano.PanoSources
import com.lumamedien.polder.data.pano.PanoSpec
import com.lumamedien.polder.data.pano.Projections
import com.lumamedien.polder.data.transfer.InitialBuffer
import com.lumamedien.polder.ui.common.rememberTransferSnapshot
import com.lumamedien.polder.ui.oneui.OneUi
import com.lumamedien.polder.ui.oneui.OneUiDropdownMenu
import com.lumamedien.polder.ui.oneui.OneUiText
import com.lumamedien.polder.ui.oneui.OneUiTextButton
import com.lumamedien.polder.ui.oneui.verticalSwipe
import com.lumamedien.polder.ui.viewer.INITIAL_BUFFER_MS
import com.lumamedien.polder.ui.viewer.ImagePage
import com.lumamedien.polder.ui.viewer.LOADER_FADE_MS
import com.lumamedien.polder.ui.viewer.LOADING_BLUR
import com.lumamedien.polder.ui.viewer.LOADING_DIM
import com.lumamedien.polder.ui.viewer.LoadingOverlay
import com.lumamedien.polder.ui.viewer.PlayerUi
import com.lumamedien.polder.ui.viewer.SeekBar
import com.lumamedien.polder.ui.viewer.LocalViewerImageSources
import com.lumamedien.polder.ui.viewer.ViewerPlaybackHost
import com.lumamedien.polder.ui.viewer.viewerRemoteUrls
import com.lumamedien.polder.ui.viewer.rememberDelayedFlag
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.delay
import kotlinx.coroutines.withContext
import kotlin.math.roundToInt

/** Längste Kante der Foto-Textur (4096 × 2048 ARGB ≈ 32 MB; große Fotos werden beim Dekodieren verkleinert). */
private const val PHOTO_TEXTURE_EDGE = 4096

/** Größte Videoauflösung, die als Textur in Frage kommt (8K-Dual-Fisheye nebeneinander). */
private const val VIDEO_MAX_EDGE = 8192

/**
 * 360°-Foto: zunächst die normale Ansicht (Zoom, Blättern) mit Knopf „360°-Ansicht“; aktiv (ViewerUiState.panoActiveKey)
 * zeigt die GL-Ansicht zum Umsehen – Blättern ist dann gesperrt, Zurück oder ✕ beendet sie.
 */
@Composable
internal fun PanoImagePage(
    item: GalleryItem,
    isCurrent: Boolean,
    active: Boolean,
    viewModel: ViewerPlaybackHost,
    chromeVisible: Boolean,
    onTap: () -> Unit,
    onSwipeEnd: (distance: Float, velocity: Float) -> Boolean,
    onSwipeProgress: (Float) -> Unit,
) {
    if (!active || !isCurrent) {
        Box(Modifier.fillMaxSize()) {
            ImagePage(item, isCurrent, viewModel.transfers, onTap, onSwipeEnd, onSwipeProgress)
            // über Filmstreifen und Aktions-Pill der Einzelansicht
            if (isCurrent) PanoEnterButton(Modifier.align(Alignment.BottomCenter).navigationBarsPadding().padding(bottom = 148.dp)) {
                viewModel.setPanoActive(item.key)
            }
        }
        return
    }
    BackHandler { viewModel.setPanoActive(null) }
    val context = LocalContext.current
    val state = rememberPanoState(item.key, viewModel)
    val spec by produceState<PanoSpec?>(null, item.key) { value = viewModel.panoSpec(item) }
    var failed by remember(item.key) { mutableStateOf(false) }
    val sources = LocalViewerImageSources.current
    val full = remember(sources, item.key, item.cloudId, item.contentUri, item.mimeType, item.isRaw) { sources.panoImage(item) }
    val bitmap by produceState<Bitmap?>(null, item.key) {
        value = full?.let { loadBitmap(context, it) }
        if (value == null) failed = true
    }
    val remoteUrls = remember(full) { viewerRemoteUrls(full) }
    val loading = bitmap == null && !failed
    val showLoader = rememberDelayedFlag(loading)
    val transfer = rememberTransferSnapshot(viewModel.transfers, remoteUrls, enabled = showLoader)
    val thumb = remember(sources, item.key, item.contentUri, item.isVideo, item.mimeType) { sources.thumb(item) }
    Box(Modifier.fillMaxSize().background(Color.Black)) {
        if (bitmap == null) {
            AsyncImage(
                model = thumb,
                contentDescription = null,
                contentScale = ContentScale.Fit,
                modifier = Modifier.fillMaxSize().blur(LOADING_BLUR, BlurredEdgeTreatment.Unbounded),
            )
            Box(Modifier.fillMaxSize().background(Color.Black.copy(alpha = LOADING_DIM)))
        } else {
            PanoSurface(
                state = state,
                projection = spec?.projection ?: item.projection ?: Projections.EQUIRECTANGULAR,
                params = spec?.params,
                videoMode = false,
                bitmap = bitmap,
                onVideoSurface = {},
                onTap = onTap,
            )
        }
        LoadingOverlay(visible = showLoader, fraction = transfer.fraction, snapshot = transfer, modifier = Modifier.align(Alignment.Center))
        if (failed) Hint(stringResource(R.string.pano_image_error), Modifier.align(Alignment.Center))
        PanoToolbar(state, visible = chromeVisible, onClose = { viewModel.setPanoActive(null) }, onDisplay = { d -> selectDisplay(state, viewModel, d) })
    }
}

/** Foto als Software-Bitmap (für GLUtils) über den App-Coil-Lader: gleiche Quellen und Plattencache wie die Vollansicht. */
private suspend fun loadBitmap(context: Context, data: Any): Bitmap? = withContext(Dispatchers.IO) {
    try {
        val request = ImageRequest.Builder(context)
            .data(data)
            .size(PHOTO_TEXTURE_EDGE, PHOTO_TEXTURE_EDGE)
            .scale(Scale.FIT)
            .precision(Precision.INEXACT)
            .allowHardware(false)
            .memoryCachePolicy(CachePolicy.DISABLED)
            .build()
        val image = (SingletonImageLoader.get(context).execute(request) as? SuccessResult)?.image ?: return@withContext null
        (image as? BitmapImage)?.bitmap ?: image.toBitmap()
    } catch (e: kotlinx.coroutines.CancellationException) {
        throw e
    } catch (_: Exception) {
        null
    }
}

/**
 * 360°-Video: Standbild mit Play-Taste; Antippen startet die 360°-Wiedergabe (GL-Ansicht mit ExoPlayer-Surface).
 * Quelle: Original (lokal oder Range-Stream), kann das Gerät es nicht dekodieren, das Proxy-Video der Kamera (LRV),
 * danach die vom PC erzeugte Abspielversion; sonst eine klare Meldung mit „Auf Gerät speichern“. Der Server wandelt
 * nichts um. Die Darstellung wechselt ohne Neustart des Players (nur Shader-Parameter).
 */
@Composable
internal fun PanoVideoPage(
    item: GalleryItem,
    isCurrent: Boolean,
    active: Boolean,
    viewModel: ViewerPlaybackHost,
    chromeVisible: Boolean,
    onTap: () -> Unit,
    onSwipeEnd: (distance: Float, velocity: Float) -> Boolean,
    onSwipeProgress: (Float) -> Unit,
    controlsColor: Color,
) {
    val sources = LocalViewerImageSources.current
    val thumb = remember(sources, item.key, item.contentUri, item.isVideo, item.mimeType) { sources.thumb(item) }
    if (!active || !isCurrent) {
        val latestSwipeEnd by rememberUpdatedState(onSwipeEnd)
        val latestProgress by rememberUpdatedState(onSwipeProgress)
        val latestTap by rememberUpdatedState(onTap)
        Box(Modifier.fillMaxSize()) {
            AsyncImage(model = thumb, contentDescription = null, contentScale = ContentScale.Fit, modifier = Modifier.fillMaxSize())
            Box(
                Modifier
                    .fillMaxSize()
                    .verticalSwipe(item.key, onProgress = { latestProgress(it) }, onEnd = { d, v -> if (!latestSwipeEnd(d, v)) latestProgress(0f) })
                    .pointerInput(item.key) { detectTapGestures(onTap = { latestTap() }) },
            )
            if (isCurrent) {
                val label = stringResource(R.string.viewer_play)
                Column(Modifier.align(Alignment.Center), horizontalAlignment = Alignment.CenterHorizontally) {
                    Box(
                        Modifier
                            .size(72.dp)
                            .clip(CircleShape)
                            .background(Color(0x66000000))
                            .clickable(role = Role.Button, onClickLabel = label) { viewModel.setPanoActive(item.key) },
                        contentAlignment = Alignment.Center,
                    ) {
                        Icon(Icons.Filled.PlayArrow, contentDescription = label, tint = Color.White, modifier = Modifier.size(40.dp))
                    }
                    Text(stringResource(R.string.badge_360), color = Color.White, fontSize = 13.sp, modifier = Modifier.padding(top = 6.dp))
                }
            }
        }
        return
    }
    BackHandler { viewModel.setPanoActive(null) }
    val spec by produceState<PanoSpec?>(null, item.key) { value = viewModel.panoSpec(item) }
    var failedSources by remember(item.key) { mutableStateOf(emptySet<PanoSource>()) }
    // Quellenwahl abseits des Main-Threads (MediaCodecList)
    val pick by produceState<PickState>(PickState.Loading, spec, failedSources) {
        val s = spec
        value = if (s == null) {
            PickState.Loading
        } else {
            withContext(Dispatchers.Default) {
                PanoSources.pick(s.candidates(), VIDEO_MAX_EDGE, failedSources) { viewModel.decodeSupport(it) }
            }?.let { PickState.Ready(it) } ?: PickState.None(s)
        }
    }
    Box(Modifier.fillMaxSize().background(Color.Black)) {
        when (val p = pick) {
            PickState.Loading -> {
                AsyncImage(model = thumb, contentDescription = null, contentScale = ContentScale.Fit, modifier = Modifier.fillMaxSize())
                CircularProgressIndicator(Modifier.align(Alignment.Center).size(48.dp), color = Color.White, strokeWidth = 3.dp)
            }
            is PickState.None -> {
                AsyncImage(model = thumb, contentDescription = null, contentScale = ContentScale.Fit, modifier = Modifier.fillMaxSize())
                Box(Modifier.fillMaxSize().background(Color.Black.copy(alpha = 0.55f)))
                val k = PanoSources.kLabel(p.spec.width, p.spec.height)
                val text = when {
                    failedSources.isNotEmpty() -> stringResource(R.string.pano_failed)
                    p.spec.params?.layout == Projections.LAYOUT_TWO_TRACKS -> stringResource(R.string.pano_two_tracks)
                    k != null -> stringResource(R.string.pano_cannot_play, k)
                    else -> stringResource(R.string.pano_cannot_play_generic)
                }
                Column(Modifier.align(Alignment.Center).padding(32.dp), horizontalAlignment = Alignment.CenterHorizontally) {
                    Text(text, color = Color.White, fontSize = 15.sp)
                    Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                        OneUiTextButton(stringResource(R.string.action_save_to_device), onClick = viewModel::saveToDevice)
                        if (failedSources.isNotEmpty()) OneUiTextButton(stringResource(R.string.retry), onClick = { failedSources = emptySet() })
                    }
                }
            }
            is PickState.Ready -> ActivePanoVideo(
                item = item,
                pick = p.pick,
                thumb = thumb,
                viewModel = viewModel,
                chromeVisible = chromeVisible,
                controlsColor = controlsColor,
                onTap = onTap,
                onFailed = { failedSources = failedSources + p.pick.source },
            )
        }
        PanoToolbar(rememberPanoStateFor(item.key), visible = chromeVisible && pick !is PickState.Ready, onClose = { viewModel.setPanoActive(null) }, toolsEnabled = false)
    }
}

/** Ergebnis der Quellenwahl. */
private sealed interface PickState {
    data object Loading : PickState
    data class None(val spec: PanoSpec) : PickState
    data class Ready(val pick: PanoSources.Pick) : PickState
}

@Composable
private fun rememberPanoStateFor(key: String): PanoState = remember(key) { PanoState() }

/** Zustand der aktiven 360°-Ansicht mit der gemerkten Darstellung (folgt auch späteren Änderungen der Einstellung). */
@Composable
private fun rememberPanoState(key: String, host: ViewerPlaybackHost): PanoState {
    val display by host.panoDisplay.collectAsStateWithLifecycle()
    val state = remember(key) { PanoState(display) }
    LaunchedEffect(state, display) { state.setDisplay(display) }
    return state
}

/** Darstellung sofort umschalten (ohne auf den DataStore zu warten) und merken. */
private fun selectDisplay(state: PanoState, host: ViewerPlaybackHost, display: PanoDisplay) {
    state.setDisplay(display)
    host.setPanoDisplay(display)
}

@OptIn(UnstableApi::class)
@Composable
private fun ActivePanoVideo(
    item: GalleryItem,
    pick: PanoSources.Pick,
    thumb: Any?,
    viewModel: ViewerPlaybackHost,
    chromeVisible: Boolean,
    controlsColor: Color,
    onTap: () -> Unit,
    onFailed: () -> Unit,
) {
    val source = pick.source
    val state = rememberPanoState(item.key, viewModel)
    val exo = remember(item.key, source) { viewModel.createPlayer() }
    val ui = remember(exo) { PlayerUi() }
    val latestFailed by rememberUpdatedState(onFailed)
    val startingUp = !ui.everReady && !ui.error
    val showLoader = rememberDelayedFlag(startingUp)
    val streamUrl = remember(source) { viewModel.streamUrlFor(source) }
    val transfer = rememberTransferSnapshot(viewModel.transfers, listOfNotNull(streamUrl), enabled = startingUp)
    val bufferFraction = InitialBuffer.fraction(
        bufferedAheadMs = ui.bufferedAheadMs,
        targetMs = INITIAL_BUFFER_MS,
        remainingMs = (ui.durationMs - ui.positionMs).coerceAtLeast(0L),
    )
    val blurRadius by animateDpAsState(if (startingUp) LOADING_BLUR else 0.dp, tween(LOADER_FADE_MS), label = "panoBlur")
    val dim by animateFloatAsState(if (startingUp) LOADING_DIM else 0f, tween(LOADER_FADE_MS), label = "panoDim")
    var hint by remember(source) {
        mutableStateOf<Int?>(
            when {
                source.kind == PanoSource.Kind.PROXY -> R.string.pano_proxy_hint
                source.kind == PanoSource.Kind.GENERATED -> R.string.pano_generated_hint
                !pick.smooth -> R.string.pano_heavy_hint
                else -> null
            },
        )
    }
    DisposableEffect(exo) {
        onDispose {
            viewModel.savePlayback(item.key, if (ui.ended) 0L else exo.currentPosition.coerceAtLeast(0L), exo.playWhenReady)
            exo.clearVideoSurface()
            exo.release()
        }
    }
    LifecycleEventEffect(Lifecycle.Event.ON_PAUSE) { exo.pause() }
    // Seitenverhältnis für die Rohansicht: zunächst aus den Metadaten, dann aus dem Player
    LaunchedEffect(state, source) { state.setContentSize(source.width ?: 0, source.height ?: 0) }
    LaunchedEffect(exo) {
        val mediaItem = viewModel.mediaItemFor(source)
        if (mediaItem == null) {
            latestFailed()
            return@LaunchedEffect
        }
        val snapshot = viewModel.playbackOf(item.key)
        exo.setMediaItem(mediaItem, snapshot?.positionMs ?: 0L)
        exo.prepare()
        exo.playWhenReady = snapshot?.playing ?: true
    }
    DisposableEffect(exo) {
        val listener = object : Player.Listener {
            override fun onIsPlayingChanged(isPlaying: Boolean) {
                ui.isPlaying = isPlaying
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
                if (videoSize.width > 0 && videoSize.height > 0) {
                    state.setContentSize((videoSize.width * videoSize.pixelWidthHeightRatio).roundToInt(), videoSize.height)
                }
            }

            override fun onPlayerError(error: PlaybackException) {
                ui.error = true
                ui.buffering = false
                // Dekoder- (4xxx) und Formatfehler (3xxx) → nächste Quelle (z. B. das LRV); Netzfehler → „Erneut versuchen“
                val group = error.errorCode / 1000
                if (group == 3 || group == 4) latestFailed()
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
    LaunchedEffect(hint, ui.everReady) {
        if (hint != null && ui.everReady) {
            delay(5_000)
            hint = null
        }
    }

    Box(Modifier.fillMaxSize()) {
        PanoSurface(
            state = state,
            projection = source.projection,
            params = source.params,
            videoMode = true,
            bitmap = null,
            onVideoSurface = { s -> if (s != null) exo.setVideoSurface(s) else exo.clearVideoSurface() },
            onTap = onTap,
        )
        if (!ui.everReady) {
            AsyncImage(
                model = thumb,
                contentDescription = null,
                contentScale = ContentScale.Fit,
                modifier = Modifier.fillMaxSize().blur(blurRadius, BlurredEdgeTreatment.Unbounded),
            )
        }
        if (dim > 0f) Box(Modifier.fillMaxSize().background(Color.Black.copy(alpha = dim)))
        LoadingOverlay(visible = showLoader, fraction = bufferFraction, snapshot = transfer, modifier = Modifier.align(Alignment.Center))
        if (ui.error) {
            Column(Modifier.align(Alignment.Center).padding(32.dp), horizontalAlignment = Alignment.CenterHorizontally) {
                Text(stringResource(R.string.viewer_error), color = Color.White, fontSize = 15.sp)
                OneUiTextButton(stringResource(R.string.retry), onClick = {
                    ui.error = false
                    exo.prepare()
                    exo.play()
                })
            }
        } else if (ui.buffering && ui.everReady && !ui.ended) {
            CircularProgressIndicator(Modifier.align(Alignment.Center).size(48.dp), color = Color.White, strokeWidth = 3.dp)
        } else if (ui.everReady && (chromeVisible || !ui.isPlaying)) {
            Box(
                Modifier
                    .align(Alignment.Center)
                    .size(64.dp)
                    .clip(CircleShape)
                    .background(Color(0x55000000))
                    .clickable {
                        when {
                            ui.ended -> {
                                exo.seekTo(0L)
                                exo.play()
                            }
                            ui.isPlaying -> exo.pause()
                            else -> exo.play()
                        }
                    },
                contentAlignment = Alignment.Center,
            ) {
                Icon(
                    when {
                        ui.ended -> Icons.Filled.Replay
                        ui.isPlaying -> Icons.Filled.Pause
                        else -> Icons.Filled.PlayArrow
                    },
                    contentDescription = stringResource(
                        when {
                            ui.ended -> R.string.viewer_replay
                            ui.isPlaying -> R.string.viewer_pause
                            else -> R.string.viewer_play
                        },
                    ),
                    tint = Color.White,
                    modifier = Modifier.size(36.dp),
                )
            }
        }
        hint?.let { Hint(stringResource(it), Modifier.align(Alignment.BottomCenter).navigationBarsPadding().padding(bottom = 150.dp)) }
        if (chromeVisible) {
            SeekBar(
                ui = ui,
                color = controlsColor,
                onSeek = { exo.seekTo(it) },
                modifier = Modifier
                    .align(Alignment.BottomCenter)
                    .navigationBarsPadding()
                    .padding(bottom = 84.dp),
            )
        }
        PanoToolbar(
            state,
            visible = chromeVisible,
            onClose = { viewModel.setPanoActive(null) },
            onDisplay = { d -> selectDisplay(state, viewModel, d) },
            source = source,
        )
    }
}

/** Knopf „360°-Ansicht“ über der normalen Ansicht. */
@Composable
private fun PanoEnterButton(modifier: Modifier = Modifier, onClick: () -> Unit) {
    val label = stringResource(R.string.pano_enter)
    Row(
        modifier
            .clip(RoundedCornerShape(22.dp))
            .background(Color(0x99000000))
            .clickable(role = Role.Button, onClickLabel = label, onClick = onClick)
            .padding(horizontal = 16.dp, vertical = 10.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Icon(Icons.AutoMirrored.Filled._360, contentDescription = null, tint = Color.White, modifier = Modifier.size(22.dp))
        Text(label, color = Color.White, fontSize = 14.sp, modifier = Modifier.padding(start = 8.dp))
    }
}

/**
 * Werkzeuge der aktiven 360°-Ansicht (Pill oben): beenden, Darstellung (Menü, bei Videos mit der abgespielten Quelle),
 * Bewegungssensor (nur Rundumsicht), zurücksetzen.
 */
@Composable
private fun BoxScope.PanoToolbar(
    state: PanoState,
    visible: Boolean,
    onClose: () -> Unit,
    toolsEnabled: Boolean = true,
    onDisplay: (PanoDisplay) -> Unit = {},
    source: PanoSource? = null,
) {
    if (!visible) return
    val context = LocalContext.current
    val hasSensor = remember {
        val sm = context.getSystemService(Context.SENSOR_SERVICE) as? SensorManager
        sm?.getDefaultSensor(Sensor.TYPE_GAME_ROTATION_VECTOR) != null || sm?.getDefaultSensor(Sensor.TYPE_ROTATION_VECTOR) != null
    }
    Row(
        Modifier
            .align(Alignment.TopCenter)
            .windowInsetsPadding(WindowInsets.statusBars)
            .padding(top = 64.dp)
            .clip(RoundedCornerShape(24.dp))
            .background(Color(0x99000000))
            .padding(horizontal = 6.dp, vertical = 2.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        ToolButton(Icons.Filled.Close, stringResource(R.string.pano_exit), active = false, onClick = onClose)
        if (toolsEnabled) {
            DisplayMenu(state.display, source, onDisplay)
            if (hasSensor && state.display.gyro) {
                ToolButton(Icons.Filled.ScreenRotation, stringResource(R.string.pano_gyro), active = state.gyro) { state.gyro = !state.gyro }
            }
            if (state.display.draggable) {
                ToolButton(Icons.Filled.CenterFocusStrong, stringResource(R.string.pano_reset), active = false) { state.reset() }
            }
        }
    }
}

/** Darstellung als Pill mit Pfeil; das Menü listet die vier Darstellungen und darunter die abgespielte Quelle. */
@Composable
private fun DisplayMenu(current: PanoDisplay, source: PanoSource?, onSelect: (PanoDisplay) -> Unit) {
    var open by remember { mutableStateOf(false) }
    val label = stringResource(displayLabel(current))
    val description = stringResource(R.string.pano_display_current, label)
    val menuLabel = stringResource(R.string.pano_display)
    Box(Modifier.padding(horizontal = 4.dp)) {
        Row(
            Modifier
                .height(36.dp)
                .clip(RoundedCornerShape(18.dp))
                .background(Color(0x33FFFFFF))
                .clickable(role = Role.Button, onClickLabel = menuLabel) { open = true }
                .semantics(mergeDescendants = true) { contentDescription = description }
                .padding(start = 12.dp, end = 6.dp),
            verticalAlignment = Alignment.CenterVertically,
        ) {
            Icon(displayIcon(current), contentDescription = null, tint = Color.White, modifier = Modifier.size(18.dp))
            Text(label, color = Color.White, fontSize = 14.sp, maxLines = 1, modifier = Modifier.padding(start = 6.dp))
            Icon(Icons.Filled.ArrowDropDown, contentDescription = null, tint = Color.White, modifier = Modifier.size(20.dp))
        }
        OneUiDropdownMenu(expanded = open, onDismissRequest = { open = false }) {
            PanoDisplay.entries.forEach { d ->
                val isCurrent = d == current
                DropdownMenuItem(
                    text = { Text(stringResource(displayLabel(d)), style = OneUiText.MenuItem) },
                    leadingIcon = { Icon(displayIcon(d), contentDescription = null) },
                    trailingIcon = if (isCurrent) {
                        { Icon(Icons.Filled.Check, contentDescription = null, tint = OneUi.colors.accent) }
                    } else {
                        null
                    },
                    onClick = {
                        open = false
                        if (!isCurrent) onSelect(d)
                    },
                    contentPadding = PaddingValues(horizontal = 20.dp, vertical = 2.dp),
                    modifier = Modifier.semantics { selected = isCurrent },
                )
            }
            if (source != null) {
                HorizontalDivider(Modifier.padding(vertical = 4.dp), color = OneUi.colors.divider)
                Column(Modifier.padding(horizontal = 20.dp, vertical = 6.dp)) {
                    Text(stringResource(R.string.pano_source_title), style = OneUiText.Caption, color = OneUi.colors.secondary)
                    Text(sourceLabel(source), style = OneUiText.ListSecondary, color = OneUi.colors.onBackground)
                }
            }
        }
    }
}

private fun displayLabel(display: PanoDisplay): Int = when (display) {
    PanoDisplay.SPHERE -> R.string.pano_display_sphere
    PanoDisplay.RAW -> R.string.pano_display_raw
    PanoDisplay.FLAT -> R.string.pano_display_flat
    PanoDisplay.PLANET -> R.string.pano_display_planet
}

private fun displayIcon(display: PanoDisplay): ImageVector = when (display) {
    PanoDisplay.SPHERE -> Icons.AutoMirrored.Filled._360
    PanoDisplay.RAW -> Icons.Filled.Image
    PanoDisplay.FLAT -> Icons.Filled.Panorama
    PanoDisplay.PLANET -> Icons.Filled.Public
}

/** Kennzeichnung der abgespielten Quelle: Art und – falls bekannt – Auflösung. */
@Composable
private fun sourceLabel(source: PanoSource): String {
    val kind = stringResource(
        when (source.kind) {
            PanoSource.Kind.ORIGINAL -> R.string.pano_source_original
            PanoSource.Kind.PROXY -> R.string.pano_source_proxy
            PanoSource.Kind.GENERATED -> R.string.pano_source_generated
        },
    )
    val w = source.width
    val h = source.height
    return if (w != null && h != null && w > 0 && h > 0) stringResource(R.string.pano_source_size, kind, w, h) else kind
}

@Composable
private fun ToolButton(icon: ImageVector, label: String, active: Boolean, onClick: () -> Unit) {
    Box(
        Modifier
            .size(44.dp)
            .clip(CircleShape)
            .background(if (active) Color(0x40FFFFFF) else Color.Transparent)
            .clickable(role = Role.Button, onClickLabel = label, onClick = onClick),
        contentAlignment = Alignment.Center,
    ) {
        Icon(icon, contentDescription = label, tint = Color.White, modifier = Modifier.size(22.dp))
    }
}

@Composable
private fun Hint(text: String, modifier: Modifier = Modifier) {
    Text(
        text,
        color = Color.White,
        fontSize = 13.sp,
        modifier = modifier
            .padding(horizontal = 24.dp)
            .background(Color(0x99000000), RoundedCornerShape(14.dp))
            .padding(horizontal = 14.dp, vertical = 8.dp),
    )
}
