package com.lumamedien.polder.ui.oneui

import androidx.compose.animation.core.LinearEasing
import androidx.compose.animation.core.RepeatMode
import androidx.compose.animation.core.animateFloat
import androidx.compose.animation.core.infiniteRepeatable
import androidx.compose.animation.core.rememberInfiniteTransition
import androidx.compose.animation.core.tween
import androidx.compose.foundation.Canvas
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.size
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp

/**
 * Fortschrittsring im One-UI-Stil (Sicherungsstatus, Ladeanzeige der Einzelansicht, Downloads): Spur plus Bogen ab
 * 12 Uhr, Inhalt (z. B. Prozent) in der Mitte. [fraction] = null ergibt einen unbestimmten, kreisenden Bogen.
 */
@Composable
fun OneUiProgressRing(
    fraction: Float?,
    modifier: Modifier = Modifier.size(120.dp),
    strokeWidth: Dp = 10.dp,
    progressColor: Color = OneUi.colors.control,
    trackColor: Color = OneUi.colors.divider,
    content: @Composable BoxScope.() -> Unit = {},
) {
    // Nur im unbestimmten Zustand läuft eine Animation (sonst keine Dauerlast)
    val rotation = if (fraction == null) {
        val transition = rememberInfiniteTransition(label = "ringSpin")
        val angle by transition.animateFloat(
            initialValue = 0f,
            targetValue = 360f,
            animationSpec = infiniteRepeatable(tween(1100, easing = LinearEasing), RepeatMode.Restart),
            label = "ringAngle",
        )
        angle
    } else {
        0f
    }
    Box(modifier, contentAlignment = Alignment.Center) {
        Canvas(Modifier.fillMaxSize()) {
            val stroke = strokeWidth.toPx()
            val inset = stroke / 2f
            val arcSize = Size(size.width - stroke, size.height - stroke)
            drawArc(
                color = trackColor,
                startAngle = 0f,
                sweepAngle = 360f,
                useCenter = false,
                topLeft = Offset(inset, inset),
                size = arcSize,
                style = Stroke(width = stroke),
            )
            drawArc(
                color = progressColor,
                startAngle = -90f + rotation,
                sweepAngle = if (fraction == null) INDETERMINATE_SWEEP else 360f * fraction.coerceIn(0f, 1f),
                useCenter = false,
                topLeft = Offset(inset, inset),
                size = arcSize,
                style = Stroke(width = stroke, cap = StrokeCap.Round),
            )
        }
        content()
    }
}

private const val INDETERMINATE_SWEEP = 100f
