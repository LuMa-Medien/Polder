package com.lumamedien.polder.ui.oneui

import androidx.compose.animation.AnimatedVisibility
import androidx.compose.animation.fadeIn
import androidx.compose.animation.fadeOut
import androidx.compose.foundation.background
import androidx.compose.foundation.gestures.detectVerticalDragGestures
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.offset
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.lazy.grid.LazyGridState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.systemGestureExclusion
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.derivedStateOf
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.shadow
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.layout.onSizeChanged
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.IntOffset
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.lumamedien.polder.R
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import kotlin.math.roundToInt

/**
 * Schnell-Scrollleiste rechts: der Daumen erscheint beim Scrollen, ist ziehbar und zeigt beim Ziehen
 * eine Sprechblase (Monat/Jahr) über [labelFor]. Greift nur auf dem Daumen selbst, nicht am Rand.
 */
@Composable
fun FastScroller(
    state: LazyGridState,
    itemCount: Int,
    labelFor: (Int) -> String?,
    modifier: Modifier = Modifier,
    minItems: Int = 80,
) {
    val colors = OneUi.colors
    val density = LocalDensity.current
    val scope = rememberCoroutineScope()
    val currentCount by rememberUpdatedState(itemCount)
    val currentLabelFor by rememberUpdatedState(labelFor)
    var trackHeightPx by remember { mutableIntStateOf(0) }
    var dragging by remember { mutableStateOf(false) }
    var dragFraction by remember { mutableFloatStateOf(0f) }
    var label by remember { mutableStateOf<String?>(null) }
    var visible by remember { mutableStateOf(false) }
    val thumbHeightPx = with(density) { 56.dp.toPx() }
    val scrollerDescription = stringResource(R.string.cd_fast_scroll)

    val scrollFraction by remember(state) {
        derivedStateOf {
            val shown = state.layoutInfo.visibleItemsInfo.size
            val denominator = (state.layoutInfo.totalItemsCount - shown).coerceAtLeast(1)
            (state.firstVisibleItemIndex.toFloat() / denominator).coerceIn(0f, 1f)
        }
    }

    val scrolling = state.isScrollInProgress
    LaunchedEffect(scrolling, dragging) {
        if (scrolling || dragging) {
            visible = true
        } else {
            delay(1500)
            visible = false
        }
    }

    val fraction = if (dragging) dragFraction else scrollFraction
    val range = (trackHeightPx - thumbHeightPx).coerceAtLeast(0f)
    val thumbTop = (fraction * range).roundToInt()
    val enabled = itemCount >= minItems

    Box(modifier.fillMaxSize().onSizeChanged { trackHeightPx = it.height }) {
        AnimatedVisibility(
            visible = visible && enabled,
            enter = fadeIn(),
            exit = fadeOut(),
            modifier = Modifier
                .align(Alignment.TopEnd)
                .offset { IntOffset(0, thumbTop) },
        ) {
            Box(
                Modifier
                    // Breite Trefferfläche (48 dp) und vom Zurück-Wischen des Systems ausgenommen
                    .size(width = 48.dp, height = 56.dp)
                    .systemGestureExclusion()
                    .semantics { contentDescription = scrollerDescription }
                    .pointerInput(Unit) {
                        detectVerticalDragGestures(
                            onDragStart = {
                                dragging = true
                                dragFraction = scrollFraction
                                label = currentLabelFor((dragFraction * (currentCount - 1).coerceAtLeast(0)).roundToInt())
                            },
                            onDragEnd = { dragging = false },
                            onDragCancel = { dragging = false },
                            onVerticalDrag = { change, amount ->
                                change.consume()
                                val span = (trackHeightPx - thumbHeightPx).coerceAtLeast(1f)
                                dragFraction = (dragFraction + amount / span).coerceIn(0f, 1f)
                                val index = (dragFraction * (currentCount - 1).coerceAtLeast(0)).roundToInt().coerceIn(0, (currentCount - 1).coerceAtLeast(0))
                                currentLabelFor(index)?.let { label = it }
                                scope.launch { state.scrollToItem(index) }
                            },
                        )
                    },
                contentAlignment = Alignment.CenterEnd,
            ) {
                Box(
                    Modifier
                        .padding(end = 6.dp)
                        .size(width = 6.dp, height = 44.dp)
                        .clip(CircleShape)
                        .background(if (dragging) colors.control else colors.inactive),
                )
            }
        }
        val bubbleText = label
        AnimatedVisibility(
            visible = dragging && bubbleText != null,
            enter = fadeIn(),
            exit = fadeOut(),
            modifier = Modifier
                .align(Alignment.TopEnd)
                .offset { IntOffset(-with(density) { 56.dp.roundToPx() }, thumbTop + with(density) { 6.dp.roundToPx() }) },
        ) {
            Text(
                bubbleText.orEmpty(),
                fontSize = 15.sp,
                fontWeight = FontWeight.Medium,
                modifier = Modifier
                    .shadow(6.dp, RoundedCornerShape(22.dp))
                    .background(colors.cardElevated, RoundedCornerShape(22.dp))
                    .padding(horizontal = 18.dp, vertical = 10.dp),
            )
        }
    }
}
