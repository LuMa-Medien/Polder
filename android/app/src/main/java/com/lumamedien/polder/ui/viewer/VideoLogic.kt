package com.lumamedien.polder.ui.viewer

import java.time.LocalDateTime
import java.util.Locale
import kotlin.math.abs
import kotlin.math.ceil
import kotlin.math.roundToLong

/** Wirkung eines Doppeltipps auf das laufende Video. */
internal enum class DoubleTapAction { RESET_ZOOM, SEEK_BACK, SEEK_FORWARD }

/**
 * Reine Logik der Videoansicht (ohne Android/Compose, per JVM-Test geprüft).
 *
 * Gesten-Entscheidung (wie die Samsung Galerie): Zoomen nur per Pinch. Doppeltipp spult im ungezoomten Video
 * 10 s zurück (linke Hälfte) bzw. vor (rechte Hälfte, bei RTL gespiegelt); ist das Video vergrößert, setzt der
 * Doppeltipp nur den Zoom zurück – so kollidieren Spulen und Zoom nie. Gedrückt halten und waagerecht wischen
 * spult frei (Scrubbing), ebenso Wischen über den aufgeklappten Filmstreifen.
 */
internal object VideoLogic {
    /** Schrittweite für Doppeltipp-Spulen. */
    const val SEEK_STEP_MS = 10_000L

    /** Größter Zoomfaktor im Video. */
    const val MAX_ZOOM = 5f

    /** Bedienelemente blenden während der Wiedergabe nach dieser Zeit ohne Eingabe aus. */
    const val AUTO_HIDE_MS = 3_000L

    /** Breite des aufgeklappten Videos im Filmstreifen (dp): mit der Dauer wachsend, begrenzt. */
    const val STRIP_MIN_DP = 200f
    const val STRIP_MAX_DP = 480f
    private const val STRIP_DP_PER_SECOND = 6f

    /** Höchstzahl der Einzelbilder im aufgeklappten Video. */
    const val MAX_FRAMES = 20
    private const val MIN_FRAMES = 4

    fun doubleTapAction(x: Float, width: Float, zoomed: Boolean, rtl: Boolean = false): DoubleTapAction {
        if (zoomed) return DoubleTapAction.RESET_ZOOM
        val leftHalf = width <= 0f || x < width / 2f
        val back = if (rtl) !leftHalf else leftHalf
        return if (back) DoubleTapAction.SEEK_BACK else DoubleTapAction.SEEK_FORWARD
    }

    /** Neue Position nach Spulen um [deltaMs], innerhalb 0 … Dauer (unbekannte Dauer: nur nicht negativ). */
    fun seekTarget(positionMs: Long, deltaMs: Long, durationMs: Long): Long {
        val target = (positionMs + deltaMs).coerceAtLeast(0L)
        return if (durationMs > 0L) target.coerceAtMost(durationMs) else target
    }

    /**
     * Zeit wie in der Samsung Galerie: „00:15“, ab einer Stunde Gesamtdauer „1:02:03“.
     * [totalMs] bestimmt das Format, damit Position und Dauer gleich aussehen.
     */
    fun formatTime(ms: Long, totalMs: Long = ms): String {
        val total = ms.coerceAtLeast(0L) / 1000
        val h = total / 3600
        val m = (total % 3600) / 60
        val s = total % 60
        return if (totalMs >= 3_600_000L || h > 0) {
            String.format(Locale.ROOT, "%d:%02d:%02d", h, m, s)
        } else {
            String.format(Locale.ROOT, "%02d:%02d", m, s)
        }
    }

    /** Zoomfaktor zum kurzen Einblenden, z. B. „2,0x“ (Dezimaltrenner nach [locale]). */
    fun zoomLabel(scale: Float, locale: Locale): String = String.format(locale, "%.1fx", scale)

    /**
     * Scrubbing per Gedrückthalten: [dx] Pixel waagerecht verschoben, die ganze Breite [widthPx] entspricht der
     * ganzen Dauer. Nach rechts = vorwärts.
     */
    fun scrubTarget(startMs: Long, dx: Float, widthPx: Float, durationMs: Long): Long {
        if (durationMs <= 0L || widthPx <= 0f) return startMs.coerceAtLeast(0L)
        val delta = (dx / widthPx * durationMs).roundToLong()
        return (startMs + delta).coerceIn(0L, durationMs)
    }

    /** Position zu einem Anteil 0 … 1 der Dauer. */
    fun positionAt(fraction: Float, durationMs: Long): Long =
        if (durationMs <= 0L) 0L else (fraction.coerceIn(0f, 1f) * durationMs).roundToLong()

    /** Anteil 0 … 1 der Position an der Dauer. */
    fun fractionOf(positionMs: Long, durationMs: Long): Float =
        if (durationMs <= 0L) 0f else (positionMs.toFloat() / durationMs).coerceIn(0f, 1f)

    /** Breite des aufgeklappten Videos im Filmstreifen (dp). */
    fun stripWidthDp(durationMs: Long?): Float {
        val seconds = (durationMs ?: 0L).coerceAtLeast(0L) / 1000f
        return (seconds * STRIP_DP_PER_SECOND).coerceIn(STRIP_MIN_DP, STRIP_MAX_DP)
    }

    /** Anzahl Einzelbilder, die die Streifenbreite mit Kacheln von [tileWidthDp] füllen. */
    fun frameCount(stripWidthDp: Float, tileWidthDp: Float): Int {
        if (tileWidthDp <= 0f) return MIN_FRAMES
        return ceil(stripWidthDp / tileWidthDp).toInt().coerceIn(MIN_FRAMES, MAX_FRAMES)
    }

    /** Zeitpunkte (µs) der Einzelbilder: jeweils die Mitte eines gleich langen Abschnitts. */
    fun frameTimesUs(durationMs: Long, count: Int): List<Long> {
        if (durationMs <= 0L || count <= 0) return emptyList()
        return (0 until count).map { i -> ((i + 0.5) / count * durationMs * 1000.0).toLong() }
    }

    /** Dateiname für ein aufgenommenes Standbild. */
    fun stillFileName(time: LocalDateTime): String =
        String.format(
            Locale.ROOT,
            "Polder_Still_%04d%02d%02d_%02d%02d%02d.jpg",
            time.year, time.monthValue, time.dayOfMonth, time.hour, time.minute, time.second,
        )
}

/** Sichtbares Element des Filmstreifens (Pixel, Koordinaten wie LazyListItemInfo). */
internal data class StripSlot(val index: Int, val offset: Int, val size: Int)

/** Element unter dem Abspielkopf und Anteil innerhalb seiner Bildfläche. */
internal data class StripHit(val index: Int, val fraction: Float)

/** Rechnung des Filmstreifens: Abspielkopf in der Mitte, das aufgeklappte Video hat innen einen Rand [inset]. */
internal object StripMath {
    /**
     * Element unter [center]; liegt die Mitte in einer Lücke, das nächstgelegene.
     * [insetOf] liefert den Innenrand eines Elements (nur das aufgeklappte Video hat einen).
     */
    fun hit(center: Float, slots: List<StripSlot>, insetOf: (Int) -> Float = { 0f }): StripHit? {
        if (slots.isEmpty()) return null
        val slot = slots.firstOrNull { center >= it.offset && center < it.offset + it.size }
            ?: slots.minBy { distance(center, it) }
        val inset = insetOf(slot.index)
        val inner = slot.size - 2f * inset
        val fraction = if (inner <= 0f) 0.5f else ((center - slot.offset - inset) / inner).coerceIn(0f, 1f)
        return StripHit(slot.index, fraction)
    }

    /** Scroll-Versatz (scrollToItem), damit der Anteil [fraction] des Elements unter dem Abspielkopf liegt. */
    fun offsetFor(fraction: Float, size: Float, inset: Float): Int {
        val inner = (size - 2f * inset).coerceAtLeast(0f)
        return (inset + fraction.coerceIn(0f, 1f) * inner).toInt()
    }

    private fun distance(center: Float, slot: StripSlot): Float = when {
        center < slot.offset -> slot.offset - center
        center >= slot.offset + slot.size -> center - (slot.offset + slot.size)
        else -> 0f
    }.let { abs(it) }
}
