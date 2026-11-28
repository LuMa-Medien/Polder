package com.lumamedien.polder.ui.oneui

import androidx.compose.animation.core.Animatable
import androidx.compose.animation.core.FastOutSlowInEasing
import androidx.compose.animation.core.tween
import androidx.compose.foundation.gestures.awaitEachGesture
import androidx.compose.foundation.gestures.awaitFirstDown
import androidx.compose.foundation.gestures.calculateCentroid
import androidx.compose.foundation.gestures.calculateZoom
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.TransformOrigin
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.input.pointer.PointerEventPass
import androidx.compose.ui.input.pointer.PointerInputScope
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.input.pointer.positionChanged
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch

/** Dauer des Einrastens in die Zielstufe nach dem Loslassen. */
private const val SETTLE_MS = 280

/** Ab dieser relativen Abweichung (12 %) rastet das Loslassen in die Nachbarstufe ein. */
private const val RELEASE_THRESHOLD = 0.12f

/**
 * Zustand eines stufenlosen Pinch-Zooms über einem Raster mit festen Spaltenstufen (wie in der Samsung Galerie):
 * [visual] ist die gerade *sichtbare* Spaltenzahl (kontinuierlich). Das Raster wird mit `Spalten / visual` skaliert –
 * während der Geste folgt es den Fingern, beim Stufenwechsel bleibt die Kachelgröße auf dem Bildschirm gleich, und
 * nach dem Loslassen gleitet [visual] weich auf die Zielstufe (kein harter Sprung).
 */
@Stable
class PinchZoomState internal constructor(initialColumns: Int) {
    internal val visual = Animatable(initialColumns.toFloat())
    internal val fade = Animatable(1f)

    /** Fingermittelpunkt (Ursprung der Skalierung) in Koordinaten des Rasters. */
    internal var pivot by mutableStateOf(Offset.Unspecified)
    internal var gestureActive by mutableStateOf(false)

    /** Ein Stufenwechsel ist angefordert, die neue Spaltenzahl aber noch nicht angekommen. */
    internal var awaitingColumns by mutableStateOf(false)

    /** Der nächste Spaltenwechsel bzw. das Gestenende soll animiert einrasten (sonst: direkt setzen). */
    internal var animateSettle = false

    internal var gestureBase = initialColumns.toFloat()

    /** Skalierung des Rasters bei [columns] tatsächlichen Spalten. */
    internal fun scaleFor(columns: Int): Float = (columns / visual.value.coerceAtLeast(0.1f)).coerceIn(0.3f, 3f)
}

@Composable
fun rememberPinchZoomState(columns: Int): PinchZoomState = remember { PinchZoomState(columns) }

/**
 * Darstellung: skaliert den Inhalt um den Fingermittelpunkt und blendet beim Stufenwechsel kurz über.
 * Gehört an den Container, der das Raster zeichnet (dieser sollte seinen Inhalt beschneiden).
 */
fun Modifier.pinchZoomLayer(state: PinchZoomState, columns: Int): Modifier = graphicsLayer {
    val scale = state.scaleFor(columns)
    scaleX = scale
    scaleY = scale
    alpha = state.fade.value
    val p = state.pivot
    transformOrigin = if (p == Offset.Unspecified || size.width <= 0f || size.height <= 0f) {
        TransformOrigin.Center
    } else {
        TransformOrigin((p.x / size.width).coerceIn(0f, 1f), (p.y / size.height).coerceIn(0f, 1f))
    }
}

/**
 * Einrasten und Überblenden: nach dem Loslassen bzw. nach einem Stufenwechsel gleitet die sichtbare Spaltenzahl
 * weich (≈ 280 ms) auf [columns]; Änderungen ohne Geste (Einstellung, Dialog) werden direkt übernommen.
 */
@Composable
fun PinchZoomSettle(state: PinchZoomState, columns: Int) {
    var previous by remember { mutableStateOf(columns) }
    LaunchedEffect(columns) {
        state.awaitingColumns = false
        if (columns != previous) {
            previous = columns
            // Neues Layout kurz überblenden (die Kacheln ordnen sich neu an)
            launch {
                state.fade.snapTo(0.82f)
                state.fade.animateTo(1f, tween(220))
            }
        }
    }
    // Sicherheitsnetz: kommt die angeforderte Stufe nicht an (z. B. schon die äußerste), trotzdem einrasten
    LaunchedEffect(state.awaitingColumns) {
        if (state.awaitingColumns) {
            delay(800)
            state.awaitingColumns = false
        }
    }
    LaunchedEffect(columns, state.gestureActive, state.awaitingColumns) {
        if (state.gestureActive || state.awaitingColumns) return@LaunchedEffect
        if (state.animateSettle) {
            state.visual.animateTo(columns.toFloat(), tween(SETTLE_MS, easing = FastOutSlowInEasing))
            state.animateSettle = false
        } else {
            state.visual.snapTo(columns.toFloat())
        }
    }
}

/**
 * Gesten-Modifier für den stufenlosen Pinch: während der Geste folgt die sichtbare Spaltenzahl den Fingern;
 * erreicht sie eine Nachbarstufe aus [levels], wechselt die Stufe schon während der Geste ([onStep]: −1 = weniger
 * Spalten, +1 = mehr). Beim Loslassen rastet sie ab 12 % Abweichung in die Nachbarstufe ein, sonst zurück.
 * [onStart] bekommt den Fingermittelpunkt (z. B. um das Element darunter als Anker zu merken).
 */
@Composable
fun Modifier.pinchZoomGesture(
    state: PinchZoomState,
    columns: Int,
    levels: List<Int>,
    onStep: (step: Int) -> Unit,
    onStart: (centroid: Offset) -> Unit = {},
): Modifier {
    val scope = rememberCoroutineScope()
    val currentColumns by rememberUpdatedState(columns)
    val currentLevels by rememberUpdatedState(levels)
    val currentOnStep by rememberUpdatedState(onStep)
    val currentOnStart by rememberUpdatedState(onStart)
    return pointerInput(state) {
        detectPinchGesture(
            onStart = { centroid ->
                state.gestureActive = true
                state.pivot = centroid
                state.gestureBase = state.visual.value
                scope.launch { state.visual.stop() }
                currentOnStart(centroid)
            },
            onZoom = { zoom, centroid ->
                state.pivot = centroid
                val lv = currentLevels
                val min = (lv.minOrNull() ?: currentColumns) * 0.7f
                val max = (lv.maxOrNull() ?: currentColumns) * 1.3f
                val target = (state.gestureBase / zoom).coerceIn(min, max)
                scope.launch { state.visual.snapTo(target) }
                if (!state.awaitingColumns) {
                    val cols = currentColumns
                    val lower = lv.lastOrNull { it < cols }
                    val upper = lv.firstOrNull { it > cols }
                    if (lower != null && target <= lower) {
                        state.awaitingColumns = true
                        currentOnStep(-1)
                    } else if (upper != null && target >= upper) {
                        state.awaitingColumns = true
                        currentOnStep(1)
                    }
                }
            },
            onEnd = {
                val cols = currentColumns
                val ratio = state.visual.value / cols
                val lv = currentLevels
                state.animateSettle = true
                when {
                    state.awaitingColumns -> Unit
                    ratio < 1f - RELEASE_THRESHOLD && lv.any { it < cols } -> {
                        state.awaitingColumns = true
                        currentOnStep(-1)
                    }
                    ratio > 1f + RELEASE_THRESHOLD && lv.any { it > cols } -> {
                        state.awaitingColumns = true
                        currentOnStep(1)
                    }
                    else -> Unit
                }
                state.gestureActive = false
            },
        )
    }
}

/**
 * Zwei-Finger-Geste: beobachtet im Initial-Durchlauf (damit das Raster nicht mitscrollt) und meldet den
 * kumulierten Zoomfaktor seit Gestenbeginn. Endet, sobald weniger als zwei Finger liegen.
 */
private suspend fun PointerInputScope.detectPinchGesture(
    onStart: (centroid: Offset) -> Unit,
    onZoom: (zoom: Float, centroid: Offset) -> Unit,
    onEnd: () -> Unit,
) {
    awaitEachGesture {
        awaitFirstDown(requireUnconsumed = false, pass = PointerEventPass.Initial)
        var started = false
        var ended = false
        var accumulated = 1f
        try {
            do {
                val event = awaitPointerEvent(PointerEventPass.Initial)
                val pressed = event.changes.count { it.pressed }
                if (pressed >= 2 && !ended) {
                    val centroid = event.calculateCentroid()
                    if (!started) {
                        started = true
                        onStart(centroid)
                    } else {
                        accumulated *= event.calculateZoom()
                        onZoom(accumulated, centroid)
                    }
                    event.changes.forEach { if (it.positionChanged()) it.consume() }
                } else if (started && !ended) {
                    ended = true
                    onEnd()
                }
                // Nach dem Pinch den übrigen Finger nicht scrollen lassen
                if (ended) event.changes.forEach { if (it.positionChanged()) it.consume() }
            } while (event.changes.any { it.pressed })
        } finally {
            if (started && !ended) onEnd()
        }
    }
}
