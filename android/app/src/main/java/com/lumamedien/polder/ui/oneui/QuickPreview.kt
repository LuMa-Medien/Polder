package com.lumamedien.polder.ui.oneui

import android.view.LayoutInflater
import androidx.annotation.OptIn
import androidx.compose.animation.AnimatedVisibility
import androidx.compose.animation.core.animateFloatAsState
import androidx.compose.animation.core.tween
import androidx.compose.animation.fadeIn
import androidx.compose.animation.fadeOut
import androidx.compose.animation.scaleIn
import androidx.compose.animation.scaleOut
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.LocalTextStyle
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.SideEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.shadow
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.Shadow
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.compose.ui.viewinterop.AndroidView
import androidx.media3.common.Player
import androidx.media3.common.VideoSize
import androidx.media3.common.util.UnstableApi
import androidx.media3.ui.AspectRatioFrameLayout
import androidx.media3.ui.PlayerView
import coil3.compose.AsyncImage
import coil3.request.ImageRequest
import coil3.size.Size as CoilSize
import com.lumamedien.polder.R
import com.lumamedien.polder.data.model.GalleryItem
import com.lumamedien.polder.data.player.PlayerFactory
import com.lumamedien.polder.data.preview.coil.fullImageRequest
import com.lumamedien.polder.data.preview.coil.thumbRequest
import com.lumamedien.polder.ui.common.formatDuration
import com.lumamedien.polder.util.DateLabels
import dagger.hilt.EntryPoint
import dagger.hilt.InstallIn
import dagger.hilt.android.EntryPointAccessors
import dagger.hilt.components.SingletonComponent
import java.time.LocalDate

/** Hilt-Zugang der Schnellvorschau (Composable im Raster, ohne eigenes ViewModel). */
@EntryPoint
@InstallIn(SingletonComponent::class)
interface QuickPreviewEntryPoint {
    fun playerFactory(): PlayerFactory
}

/** Kantenlänge, bis zu der das Bild der Vorschau dekodiert wird (Karte füllt höchstens die Bildschirmbreite). */
private const val PREVIEW_IMAGE_LIMIT = 1600

/** Abdunklung des Rasters hinter der Vorschau. */
private const val PREVIEW_SCRIM_ALPHA = 0.55f

private val PreviewShape = RoundedCornerShape(22.dp)
private val PreviewTextShadow = Shadow(color = Color(0x99000000), offset = Offset(0f, 1f), blurRadius = 6f)

/**
 * Schnellvorschau beim Gedrückthalten einer Kachel (Samsung Galerie): große, abgerundete Karte mit dem Bild
 * bzw. dem stumm abspielenden Video, darunter Datum (und Dauer). Der Hintergrund wird abgedunkelt (die
 * Unschärfe des Rasters setzt [PinchZoomGrid]). [item] = null blendet aus.
 *
 * Die Vorschau nimmt keine Berührungen an: der Finger liegt die ganze Zeit auf dem Raster, dessen Geste das
 * Ende (Loslassen/Bewegen) erkennt. Bilder kommen wie in der Einzelansicht aus Vorschaubild (sofort, aus dem
 * Speicher-Cache des Rasters) und Vollbild (FullImageRequest), Videos über die [PlayerFactory] der Einzelansicht.
 */
@Composable
internal fun QuickPreviewOverlay(item: GalleryItem?, contentPadding: PaddingValues, modifier: Modifier = Modifier) {
    // Beim Ausblenden bleibt das zuletzt gezeigte Medium stehen, bis die Animation fertig ist
    var last by remember { mutableStateOf<GalleryItem?>(null) }
    SideEffect { if (item != null) last = item }
    val shown = item ?: last
    val visible = item != null
    Box(modifier.fillMaxSize()) {
        AnimatedVisibility(
            visible = visible,
            modifier = Modifier.fillMaxSize(),
            enter = fadeIn(tween(160)),
            exit = fadeOut(tween(160)),
        ) {
            Box(Modifier.fillMaxSize().background(Color.Black.copy(alpha = PREVIEW_SCRIM_ALPHA)))
        }
        AnimatedVisibility(
            visible = visible,
            modifier = Modifier.fillMaxSize().padding(contentPadding),
            enter = fadeIn(tween(160)) + scaleIn(tween(220), initialScale = 0.86f),
            exit = fadeOut(tween(140)) + scaleOut(tween(140), targetScale = 0.94f),
        ) {
            if (shown != null) PreviewCard(shown)
        }
    }
}

@Composable
private fun PreviewCard(item: GalleryItem) {
    val context = LocalContext.current
    // Seitenverhältnis zuerst aus den Metadaten, dann aus dem geladenen Bild bzw. Video (Drehung berücksichtigt)
    var aspect by remember(item.key) { mutableFloatStateOf(previewAspect(item.width, item.height)) }
    val shownAspect by animateFloatAsState(aspect, tween(180), label = "previewAspect")
    val thumb = remember(item.key, item.contentUri, item.isVideo, item.mimeType) { item.thumbRequest() }
    val caption = remember(item.key, item.localDateEpochDay, item.isVideo, item.durationMs) {
        val date = DateLabels.shortDateWithYear(LocalDate.ofEpochDay(item.localDateEpochDay))
        val duration = if (item.isVideo) formatDuration(item.durationMs) else ""
        if (duration.isEmpty()) date else "$date · $duration"
    }
    val description = stringResource(R.string.cd_quick_preview, caption)

    BoxWithConstraints(Modifier.fillMaxSize(), contentAlignment = Alignment.Center) {
        val captionSpace = 40.dp
        val maxCardWidth = (maxWidth - 40.dp).coerceAtLeast(0.dp)
        val maxCardHeight = ((maxHeight - captionSpace) * 0.86f).coerceAtLeast(0.dp)
        val card = previewCardSize(shownAspect, maxCardWidth.value, maxCardHeight.value)
        Column(
            horizontalAlignment = Alignment.CenterHorizontally,
            verticalArrangement = Arrangement.Center,
        ) {
            Box(
                Modifier
                    .size(card.width.dp, card.height.dp)
                    .shadow(18.dp, PreviewShape)
                    .clip(PreviewShape)
                    .background(Color(0xFF1C1C1E))
                    .semantics { contentDescription = description },
            ) {
                AsyncImage(
                    model = thumb,
                    contentDescription = null,
                    contentScale = ContentScale.Crop,
                    modifier = Modifier.fillMaxSize(),
                )
                if (item.isVideo) {
                    PreviewVideo(item, onAspect = { aspect = it.coerceIn(PREVIEW_MIN_ASPECT, PREVIEW_MAX_ASPECT) })
                } else {
                    val full = remember(item.key, item.cloudId, item.contentUri, item.mimeType, item.isRaw) {
                        ImageRequest.Builder(context)
                            .data(item.fullImageRequest())
                            .size(CoilSize(PREVIEW_IMAGE_LIMIT, PREVIEW_IMAGE_LIMIT))
                            .build()
                    }
                    AsyncImage(
                        model = full,
                        contentDescription = null,
                        contentScale = ContentScale.Crop,
                        modifier = Modifier.fillMaxSize(),
                        onSuccess = { success ->
                            val size = success.painter.intrinsicSize
                            if (size.width > 0f && size.height > 0f) aspect = previewAspectOf(size.width, size.height)
                        },
                    )
                }
            }
            Text(
                caption,
                color = Color.White,
                fontSize = 14.sp,
                fontWeight = FontWeight.Medium,
                style = LocalTextStyle.current.copy(shadow = PreviewTextShadow),
                modifier = Modifier.padding(top = 14.dp),
            )
        }
    }
}

/** Seitenverhältnis aus Pixelmaßen (Float), begrenzt wie [previewAspect]. */
private fun previewAspectOf(width: Float, height: Float): Float =
    (width / height).coerceIn(PREVIEW_MIN_ASPECT, PREVIEW_MAX_ASPECT)

/**
 * Video der Vorschau: stumm, in Schleife, ohne Audiofokus (Musik anderer Apps läuft weiter). Bis zum ersten
 * Bild bleibt das Vorschaubild dahinter sichtbar; der Player wird beim Schließen sofort freigegeben.
 */
@OptIn(UnstableApi::class)
@Composable
private fun PreviewVideo(item: GalleryItem, onAspect: (Float) -> Unit) {
    val context = LocalContext.current
    val factory = remember(context) {
        EntryPointAccessors.fromApplication(context.applicationContext, QuickPreviewEntryPoint::class.java).playerFactory()
    }
    val exo = remember(item.key) {
        factory.create(manageAudio = false).apply {
            volume = 0f
            repeatMode = Player.REPEAT_MODE_ONE
        }
    }
    var firstFrame by remember(item.key) { mutableStateOf(false) }
    DisposableEffect(exo) {
        val listener = object : Player.Listener {
            override fun onRenderedFirstFrame() {
                firstFrame = true
            }

            override fun onVideoSizeChanged(videoSize: VideoSize) {
                if (videoSize.width > 0 && videoSize.height > 0) {
                    onAspect(videoSize.width * videoSize.pixelWidthHeightRatio / videoSize.height)
                }
            }
        }
        exo.addListener(listener)
        val mediaItem = factory.mediaItemFor(item)
        if (mediaItem != null) {
            exo.setMediaItem(mediaItem)
            exo.prepare()
            exo.playWhenReady = true
        }
        onDispose {
            exo.removeListener(listener)
            exo.release()
        }
    }
    // TextureView (aus dem Layout der Einzelansicht): lässt sich mit der Karte abrunden
    AndroidView(
        factory = { ctx ->
            (LayoutInflater.from(ctx).inflate(R.layout.view_player_texture, null, false) as PlayerView).apply {
                resizeMode = AspectRatioFrameLayout.RESIZE_MODE_ZOOM
                player = exo
            }
        },
        update = { view -> view.player = exo },
        onRelease = { view -> view.player = null },
        modifier = Modifier
            .fillMaxSize()
            .graphicsLayer { alpha = if (firstFrame) 1f else 0f },
    )
}
