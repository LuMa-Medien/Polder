package com.lumamedien.polder.ui.common

import android.os.SystemClock
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableLongStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.lumamedien.polder.R
import com.lumamedien.polder.data.transfer.SpeedMeter
import com.lumamedien.polder.data.transfer.TransferMonitor
import com.lumamedien.polder.data.transfer.TransferSnapshot
import com.lumamedien.polder.ui.oneui.OneUi
import com.lumamedien.polder.ui.oneui.OneUiProgressRing
import com.lumamedien.polder.util.ByteFormat
import kotlinx.coroutines.flow.combine

/**
 * Geschwindigkeit (Bytes/s, gleitender Mittelwert über 3 s) eines wachsenden Zählers, z. B. [done] eines Downloads
 * mit Fortschrittsmeldungen. [resetKey] wechselt, wenn eine neue Übertragung beginnt (Messung startet neu).
 */
@Composable
fun rememberSpeed(done: Long, resetKey: Any?): Long {
    val meter = remember(resetKey) { SpeedMeter() }
    var speed by remember(resetKey) { mutableLongStateOf(0L) }
    LaunchedEffect(resetKey, done) {
        val now = SystemClock.elapsedRealtime()
        meter.add(now, done)
        speed = meter.bytesPerSecond(now)
    }
    return speed
}

/**
 * Beobachtet die Übertragungen der [urls] (Original, große Vorschau …) und liefert den Stand der aktivsten. Läuft nur,
 * solange [enabled]; beim Verlassen der Komposition wird die Beobachtung beendet (nichts bleibt im Speicher).
 */
@Composable
fun rememberTransferSnapshot(monitor: TransferMonitor, urls: List<String>, enabled: Boolean): TransferSnapshot {
    var snapshot by remember(urls) { mutableStateOf(TransferSnapshot.IDLE) }
    LaunchedEffect(monitor, urls, enabled) {
        if (!enabled || urls.isEmpty()) {
            snapshot = TransferSnapshot.IDLE
            return@LaunchedEffect
        }
        val watches = urls.map { monitor.watch(it) }
        try {
            combine(watches.map { it.state }) { all -> all.maxByOrNull { it.done } ?: TransferSnapshot.IDLE }
                .collect { snapshot = it }
        } finally {
            watches.forEach { it.close() }
        }
    }
    return snapshot
}

/**
 * Ladeanzeige: Ring mit Prozent in der Mitte (unbekannte Größe: kreisender Bogen mit geladenen MB), darunter klein
 * „4,1 von 12,4 MB“ (bzw. „4,1 MB geladen“) und die Geschwindigkeit „3,2 MB/s“. Gleicher Stil wie der Fortschrittsring
 * der Sicherungsseite ([OneUiProgressRing]).
 *
 * [fraction] darf auch ohne Bytes gesetzt werden (Video-Anfangspuffer); [done]/[total] = 0 blendet die Textzeilen aus.
 */
@Composable
fun TransferIndicator(
    fraction: Float?,
    done: Long,
    total: Long,
    bytesPerSecond: Long,
    modifier: Modifier = Modifier,
    ringSize: Dp = 96.dp,
    contentColor: Color = OneUi.colors.onBackground,
    secondaryColor: Color = OneUi.colors.secondary,
    progressColor: Color = OneUi.colors.control,
    trackColor: Color = OneUi.colors.divider,
) {
    Column(modifier, horizontalAlignment = Alignment.CenterHorizontally, verticalArrangement = Arrangement.spacedBy(10.dp)) {
        OneUiProgressRing(
            fraction = fraction,
            modifier = Modifier.size(ringSize),
            strokeWidth = 8.dp,
            progressColor = progressColor,
            trackColor = trackColor,
        ) {
            if (fraction != null) {
                Text(
                    stringResource(R.string.percent_value, (fraction * 100).toInt().coerceIn(0, 100)),
                    color = contentColor,
                    fontSize = 22.sp,
                    fontWeight = FontWeight.Light,
                )
            } else if (done > 0L) {
                Text(ByteFormat.size(done), color = contentColor, fontSize = 13.sp, textAlign = TextAlign.Center)
            }
        }
        val amount = when {
            total > 0L && done > 0L -> ByteFormat.progress(done, total)
            total > 0L -> ByteFormat.size(total)
            done > 0L -> stringResource(R.string.transfer_loaded, ByteFormat.size(done))
            else -> null
        }
        if (amount != null) Text(amount, color = secondaryColor, fontSize = 12.sp, textAlign = TextAlign.Center)
        if (bytesPerSecond > 0L) Text(ByteFormat.speed(bytesPerSecond), color = secondaryColor, fontSize = 12.sp, textAlign = TextAlign.Center)
    }
}

/**
 * [TransferIndicator] auf dunkler, halbtransparenter Karte (liegt über dem unscharfen Vorschaubild der Einzelansicht,
 * lesbar auf hellem wie dunklem Hintergrund).
 */
@Composable
fun TransferOverlay(
    fraction: Float?,
    snapshot: TransferSnapshot,
    modifier: Modifier = Modifier,
) {
    TransferIndicator(
        fraction = fraction,
        done = snapshot.done,
        total = snapshot.total,
        bytesPerSecond = snapshot.bytesPerSecond,
        modifier = modifier
            .clip(RoundedCornerShape(26.dp))
            .background(Color(0xCC000000))
            .padding(horizontal = 28.dp, vertical = 22.dp),
        contentColor = Color.White,
        secondaryColor = Color(0xCCFFFFFF),
        progressColor = Color.White,
        trackColor = Color(0x40FFFFFF),
    )
}
