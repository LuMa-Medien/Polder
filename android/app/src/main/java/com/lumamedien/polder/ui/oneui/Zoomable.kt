package com.lumamedien.polder.ui.oneui

import androidx.compose.animation.core.animate
import androidx.compose.animation.core.tween
import androidx.compose.foundation.gestures.awaitEachGesture
import androidx.compose.foundation.gestures.awaitFirstDown
import androidx.compose.foundation.gestures.calculateCentroid
import androidx.compose.foundation.gestures.calculatePan
import androidx.compose.foundation.gestures.calculateZoom
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.runtime.Composable
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clipToBounds
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.input.pointer.PointerEventPass
import androidx.compose.ui.input.pointer.PointerInputScope
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.input.pointer.positionChange
import androidx.compose.ui.input.pointer.positionChanged
import androidx.compose.ui.input.pointer.util.VelocityTracker
import androidx.compose.ui.input.pointer.util.addPointerInputChange
import androidx.compose.ui.layout.onSizeChanged
import androidx.compose.ui.util.lerp
import kotlinx.coroutines.Job
import kotlinx.coroutines.launch
import kotlin.math.abs
import kotlin.math.max
import kotlin.math.min

/**
 * Zoom-/Pan-Zustand eines Bildes in der Einzelansicht. Skalierung um den Mittelpunkt der Zeichenfläche,
 * Verschiebung (in px) wird so begrenzt, dass das Bild nie über seine Ränder hinaus gezogen werden kann.
 */
@Stable
class ZoomState {
    var scale by mutableFloatStateOf(1f)
        private set
    var offsetX by mutableFloatStateOf(0f)
        private set
    var offsetY by mutableFloatStateOf(0f)
        private set

    /** Vertikale Verschiebung beim Wischen nach oben/unten (Details / Schließen). */
    var swipeY by mutableFloatStateOf(0f)

    var containerSize by mutableStateOf(Size.Zero)

    /** Bildgröße (Pixel); bestimmt die Ränder beim Verschieben. Unbekannt = Zeichenfläche. */
    var contentSize by mutableStateOf(Size.Zero)

    private var animation: Job? = null

    val isZoomed: Boolean get() = scale > 1.02f

    private fun fitted(): Size = ZoomMath.fitted(containerSize, contentSize)

    private fun maxOffsetX(forScale: Float): Float = ZoomMath.maxOffset(fitted().width, containerSize.width, forScale)

    private fun maxOffsetY(forScale: Float): Float = ZoomMath.maxOffset(fitted().height, containerSize.height, forScale)

    /**
     * Lässt sich das vergrößerte Bild noch um [dx] (Fingerbewegung) horizontal verschieben? Am Rand nicht mehr:
     * dann gehört die Geste dem Pager (nächstes/voriges Bild).
     */
    fun canPanX(dx: Float): Boolean {
        val max = maxOffsetX(scale)
        return when {
            dx > 0f -> offsetX < max - 0.5f
            dx < 0f -> offsetX > -max + 0.5f
            else -> true
        }
    }

    /** Pinch/Pan um [centroid] (Koordinaten der Zeichenfläche). */
    fun transformBy(centroid: Offset, pan: Offset, zoom: Float, maxScale: Float) {
        val oldScale = scale
        val newScale = (oldScale * zoom).coerceIn(1f, maxScale)
        val ratio = newScale / oldScale
        val cx = containerSize.width / 2f
        val cy = containerSize.height / 2f
        val nx = (centroid.x - cx) - ratio * (centroid.x - cx - offsetX) + pan.x
        val ny = (centroid.y - cy) - ratio * (centroid.y - cy - offsetY) + pan.y
        scale = newScale
        offsetX = nx.coerceIn(-maxOffsetX(newScale), maxOffsetX(newScale))
        offsetY = ny.coerceIn(-maxOffsetY(newScale), maxOffsetY(newScale))
    }

    fun cancelAnimation() {
        animation?.cancel()
        animation = null
    }

    /** Auf Ausgangsgröße zurück (animiert), z. B. nach zu kleinem Pinch oder beim Seitenwechsel. */
    fun reset(scope: kotlinx.coroutines.CoroutineScope, animated: Boolean = true) {
        cancelAnimation()
        if (!animated) {
            scale = 1f
            offsetX = 0f
            offsetY = 0f
            swipeY = 0f
            return
        }
        animation = scope.launch { animateTo(1f, 0f, 0f) }
    }

    /** Doppeltipp: heranzoomen um [tap] oder zurück auf Ausgangsgröße. */
    fun toggleZoom(scope: kotlinx.coroutines.CoroutineScope, tap: Offset, target: Float) {
        cancelAnimation()
        animation = scope.launch {
            if (scale > 1.05f) {
                animateTo(1f, 0f, 0f)
            } else {
                val cx = containerSize.width / 2f
                val cy = containerSize.height / 2f
                val tx = ((tap.x - cx) - target * (tap.x - cx)).coerceIn(-maxOffsetX(target), maxOffsetX(target))
                val ty = ((tap.y - cy) - target * (tap.y - cy)).coerceIn(-maxOffsetY(target), maxOffsetY(target))
                animateTo(target, tx, ty)
            }
        }
    }

    /** Vertikale Wischverschiebung sanft zurücksetzen. */
    fun settleSwipe(scope: kotlinx.coroutines.CoroutineScope) {
        val from = swipeY
        if (from == 0f) return
        scope.launch {
            animate(from, 0f, animationSpec = tween(200)) { value, _ -> swipeY = value }
        }
    }

    private suspend fun animateTo(targetScale: Float, targetX: Float, targetY: Float) {
        val s0 = scale
        val x0 = offsetX
        val y0 = offsetY
        animate(0f, 1f, animationSpec = tween(260)) { p, _ ->
            scale = lerp(s0, targetScale, p)
            offsetX = lerp(x0, targetX, p)
            offsetY = lerp(y0, targetY, p)
        }
    }
}

@Composable
fun rememberZoomState(key: Any?): ZoomState = remember(key) { ZoomState() }

/** Reine Rechnung hinter [ZoomState] (ohne Compose-Zustand, per JVM-Test prüfbar). */
object ZoomMath {
    /**
     * Größe des eingepassten Inhalts (wie ContentScale.Fit bzw. resize_mode="fit") in der Zeichenfläche.
     * Unbekannte Inhaltsgröße = ganze Zeichenfläche.
     */
    fun fitted(container: Size, content: Size): Size {
        if (content.width <= 0f || content.height <= 0f || container.width <= 0f || container.height <= 0f) return container
        val factor = min(container.width / content.width, container.height / content.height)
        return Size(content.width * factor, content.height * factor)
    }

    /** Größte Verschiebung (px, je Richtung) bei [scale]: so weit, dass kein Rand des Inhalts in die Fläche rückt. */
    fun maxOffset(fittedExtent: Float, containerExtent: Float, scale: Float): Float =
        max(0f, (fittedExtent * scale - containerExtent) / 2f)
}

/**
 * Zeichenfläche mit Pinch-Zoom, Pan und Doppeltipp-Zoom. Solange das Bild vergrößert ist, werden alle
 * Bewegungen verbraucht (kein Pager-Wischen). Bei normaler Größe: Tippen → [onTap]; vertikales Wischen
 * folgt dem Finger, am Ende wird [onSwipeEnd] mit der Gesamtstrecke aufgerufen (negativ = nach oben).
 */
@Composable
fun ZoomableBox(
    state: ZoomState,
    modifier: Modifier = Modifier,
    onTap: () -> Unit = {},
    /** Vertikales Wischen beendet: Strecke, Geschwindigkeit (px/s); true = Bild bleibt verschoben (Ansicht schließt). */
    onSwipeEnd: (distance: Float, velocity: Float) -> Boolean = { _, _ -> false },
    /** Laufende vertikale Verschiebung (für das Ausblenden des Hintergrunds). */
    onSwipeProgress: (Float) -> Unit = {},
    maxScale: Float = 4f,
    doubleTapScale: Float = 2.5f,
    /** Eigene Doppeltipp-Belegung (z. B. Video: Spulen); null = Doppeltipp zoomt hinein/heraus. */
    onDoubleTap: ((Offset) -> Unit)? = null,
    content: @Composable BoxScope.() -> Unit,
) {
    val scope = rememberCoroutineScope()
    val currentOnTap by rememberUpdatedState(onTap)
    val currentOnDoubleTap by rememberUpdatedState(onDoubleTap)
    val currentOnSwipeEnd by rememberUpdatedState(onSwipeEnd)
    val currentOnSwipeProgress by rememberUpdatedState(onSwipeProgress)
    Box(
        modifier
            .onSizeChanged { state.containerSize = Size(it.width.toFloat(), it.height.toFloat()) }
            .clipToBounds()
            .pointerInput(state) {
                detectTapGestures(
                    onTap = { currentOnTap() },
                    onDoubleTap = { position ->
                        val custom = currentOnDoubleTap
                        if (custom != null) custom(position) else state.toggleZoom(scope, position, doubleTapScale)
                    },
                )
            }
            .pointerInput(state) {
                detectZoomGestures(
                    state = state,
                    maxScale = maxScale,
                    onPinchEnd = { if (state.scale < 1.05f) state.reset(scope) },
                    onSwipeProgress = { currentOnSwipeProgress(it) },
                    onSwipeEnd = { dy, vy ->
                        val keepPosition = currentOnSwipeEnd(dy, vy)
                        if (!keepPosition) {
                            state.settleSwipe(scope)
                            currentOnSwipeProgress(0f)
                        }
                    },
                )
            },
    ) {
        Box(
            Modifier
                .fillMaxSize()
                .graphicsLayer {
                    scaleX = state.scale
                    scaleY = state.scale
                    translationX = state.offsetX
                    translationY = state.offsetY + state.swipeY
                },
            content = content,
        )
    }
}

private suspend fun PointerInputScope.detectZoomGestures(
    state: ZoomState,
    maxScale: Float,
    onPinchEnd: () -> Unit,
    onSwipeProgress: (Float) -> Unit,
    onSwipeEnd: (distance: Float, velocity: Float) -> Unit,
) {
    awaitEachGesture {
        awaitFirstDown(requireUnconsumed = false)
        state.cancelAnimation()
        val slop = viewConfiguration.touchSlop
        val velocity = VelocityTracker()
        // 0 = offen, 1 = Zoom/Pan, 2 = vertikales Wischen, 3 = ignorieren (horizontal → Pager)
        var mode = 0
        var multiTouch = false
        var accumulated = Offset.Zero
        do {
            val event = awaitPointerEvent()
            val pressed = event.changes.count { it.pressed }
            if (pressed >= 2) multiTouch = true
            if (pressed >= 2 || (pressed >= 1 && state.isZoomed && mode != 3)) {
                val pan = event.calculatePan()
                // Vergrößert und am Bildrand weiter nach außen gezogen (ein Finger): Geste geht an den Pager
                if (!multiTouch && pressed == 1 && abs(pan.x) > abs(pan.y) && !state.canPanX(pan.x)) {
                    mode = 3
                } else {
                    if (mode == 2) {
                        state.swipeY = 0f
                        onSwipeProgress(0f)
                    }
                    mode = 1
                    state.transformBy(
                        centroid = event.calculateCentroid(),
                        pan = pan,
                        zoom = event.calculateZoom(),
                        maxScale = maxScale,
                    )
                    event.changes.forEach { if (it.positionChanged()) it.consume() }
                }
            } else if (pressed == 1 && (mode == 0 || mode == 2)) {
                val change = event.changes.first { it.pressed }
                velocity.addPointerInputChange(change)
                val delta = change.positionChange()
                accumulated += delta
                if (mode == 0 && accumulated.getDistance() > slop) {
                    mode = if (abs(accumulated.y) > abs(accumulated.x) * 1.2f) 2 else 3
                    if (mode == 2) state.swipeY = accumulated.y
                } else if (mode == 2) {
                    state.swipeY += delta.y
                }
                if (mode == 2) {
                    change.consume()
                    onSwipeProgress(state.swipeY)
                }
            }
        } while (event.changes.any { it.pressed })
        when (mode) {
            1 -> onPinchEnd()
            2 -> onSwipeEnd(state.swipeY, velocity.calculateVelocity().y)
        }
    }
}

/**
 * Nur vertikales Wischen (für Videos, die selbst keinen Zoom haben): beobachtet im Initial-Durchlauf und
 * verbraucht Bewegungen erst, wenn klar vertikal gewischt wird.
 */
fun Modifier.verticalSwipe(
    key: Any?,
    onProgress: (Float) -> Unit,
    onEnd: (distance: Float, velocity: Float) -> Unit,
): Modifier = pointerInput(key) {
    awaitEachGesture {
        awaitFirstDown(requireUnconsumed = false, pass = PointerEventPass.Initial)
        val slop = viewConfiguration.touchSlop
        val velocity = VelocityTracker()
        var mode = 0
        var total = Offset.Zero
        do {
            val event = awaitPointerEvent(PointerEventPass.Initial)
            if (event.changes.count { it.pressed } > 1) {
                mode = 3
            } else {
                val change = event.changes.firstOrNull { it.pressed }
                if (change != null && mode != 3) {
                    velocity.addPointerInputChange(change)
                    total += change.positionChange()
                    if (mode == 0 && total.getDistance() > slop) mode = if (abs(total.y) > abs(total.x) * 1.4f) 2 else 3
                    if (mode == 2) {
                        change.consume()
                        onProgress(total.y)
                    }
                }
            }
        } while (event.changes.any { it.pressed })
        if (mode == 2) onEnd(total.y, velocity.calculateVelocity().y)
    }
}
