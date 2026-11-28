package com.lumamedien.polder.ui.oneui

import com.lumamedien.polder.util.rangeMinus

/*
 * Reine Logik der Gedrückt-halten-Gesten im Medienraster (ohne Compose/Android, unit-getestet).
 * Die Gesten selbst verdrahtet [PinchZoomGrid].
 *
 * Gesten-Entscheidung (Samsung Galerie, One UI):
 * - Außerhalb des Auswahlmodus öffnet langer Druck auf eine Kachel die Schnellvorschau, solange der Finger liegt.
 *   - Loslassen ohne Bewegung: Vorschau schließen, Kachel auswählen (Auswahlmodus startet).
 *   - Bewegung (etwas mehr als die Berührungsschwelle): Vorschau schließen, in die Auswahl per Ziehen übergehen
 *     (Startkachel ist ausgewählt, der überstrichene Bereich folgt dem Finger).
 *   - Zweiter Finger / Abbruch: Vorschau schließen, nichts auswählen.
 * - Im Auswahlmodus gibt es keine Vorschau: langer Druck startet sofort die Auswahl per Ziehen und erweitert
 *   (bzw. verkleinert, wenn die Startkachel schon ausgewählt war) die bestehende Auswahl.
 */

/** Was ein langer Druck auf eine Kachel auslöst. */
enum class HoldAction { PREVIEW, DRAG_SELECT }

/** Wie die Schnellvorschau endet. */
enum class PreviewEnd { RELEASED, MOVED, CANCELLED }

/** Langer Druck: im Auswahlmodus sofort Ziehen-Auswahl, sonst Schnellvorschau. */
fun holdActionFor(selectionMode: Boolean): HoldAction =
    if (selectionMode) HoldAction.DRAG_SELECT else HoldAction.PREVIEW

/** Änderung einer Ziehbewegung: [select] auswählen, [deselect] abwählen (nur Medien, keine Überschriften). */
class DragSelectDelta<T>(val select: List<T>, val deselect: List<T>) {
    val isEmpty: Boolean get() = select.isEmpty() && deselect.isEmpty()
}

/**
 * Auswahl per Ziehen: der Bereich zwischen Startkachel und aktueller Kachel (in Rasterreihenfolge, inklusive
 * Überschriften, die [moveTo]s `itemAt` mit null überspringt) wird ausgewählt ([selectMode] = true, die
 * Startkachel war nicht ausgewählt) bzw. abgewählt ([selectMode] = false). Was beim Zurückziehen aus dem
 * Bereich fällt, kehrt in den Zustand von [preSelected] (Auswahl beim Start) zurück.
 * Je Bewegung werden nur die Indizes angefasst, die neu dazukommen oder wegfallen (auch bei Bereichen über
 * viele tausend Elemente flüssig).
 */
class DragSelectRange<T>(
    val startIndex: Int,
    val selectMode: Boolean,
    private val preSelected: Set<String>,
    private val keyOf: (T) -> String,
) {
    /** Zuletzt angewandter Bereich (Rasterindizes) oder null vor der ersten Bewegung. */
    var applied: IntRange? = null
        private set

    /**
     * Finger über Rasterindex [index]; [count] = Anzahl der Rasterelemente, [itemAt] = Medium an einem Index
     * oder null (Überschrift, noch nicht geladen). Liefert die nötigen Änderungen (leer, wenn der Bereich gleich bleibt).
     */
    fun moveTo(index: Int, count: Int, itemAt: (Int) -> T?): DragSelectDelta<T> {
        if (count <= 0) return DragSelectDelta(emptyList(), emptyList())
        val lo = minOf(startIndex, index).coerceIn(0, count - 1)
        val hi = maxOf(startIndex, index).coerceIn(0, count - 1)
        val before = applied
        if (before != null && before.first == lo && before.last == hi) return DragSelectDelta(emptyList(), emptyList())
        val next = lo..hi
        // Aus dem Bereich gefallen: nur zurücksetzen, was beim Start anders war
        val leaving = itemsIn(rangeMinus(before, next), itemAt).filter { (keyOf(it) in preSelected) != selectMode }
        val entering = itemsIn(rangeMinus(next, before), itemAt)
        applied = next
        return if (selectMode) {
            DragSelectDelta(select = entering, deselect = leaving)
        } else {
            DragSelectDelta(select = leaving, deselect = entering)
        }
    }

    private fun itemsIn(ranges: List<IntRange>, itemAt: (Int) -> T?): List<T> {
        val out = ArrayList<T>()
        for (r in ranges) for (i in r) itemAt(i)?.let { out.add(it) }
        return out
    }
}

/**
 * Auto-Scroll beim Ziehen: Pixel je Schritt (negativ = nach oben) für die Fingerhöhe [y] in einem Raster der
 * Höhe [height]. In den Randzonen ([edge] hoch) wächst die Geschwindigkeit linear bis [maxStep]; außerhalb
 * des Rasters (Finger über/unter dem Raster) gilt [maxStep].
 */
fun dragAutoScrollStep(y: Float, height: Float, edge: Float, maxStep: Float): Float {
    if (height <= 0f || edge <= 0f) return 0f
    return when {
        y < edge -> -((edge - y) / edge).coerceIn(0f, 1f) * maxStep
        y > height - edge -> ((y - (height - edge)) / edge).coerceIn(0f, 1f) * maxStep
        else -> 0f
    }
}

/** Abmessungen der Vorschaukarte (gleiche Einheit wie die Eingaben). */
data class PreviewCardSize(val width: Float, val height: Float)

/** Grenzen des Seitenverhältnisses der Vorschaukarte (Panoramen/sehr hohe Bilder werden beschnitten). */
const val PREVIEW_MIN_ASPECT = 0.5f
const val PREVIEW_MAX_ASPECT = 2.4f

/** Seitenverhältnis (Breite/Höhe) aus den Metadaten, begrenzt; unbekannt → quadratisch. */
fun previewAspect(width: Int?, height: Int?): Float {
    if (width == null || height == null || width <= 0 || height <= 0) return 1f
    return (width.toFloat() / height.toFloat()).coerceIn(PREVIEW_MIN_ASPECT, PREVIEW_MAX_ASPECT)
}

/** Größte Karte mit Seitenverhältnis [aspect], die in [maxWidth] × [maxHeight] passt. */
fun previewCardSize(aspect: Float, maxWidth: Float, maxHeight: Float): PreviewCardSize {
    if (maxWidth <= 0f || maxHeight <= 0f) return PreviewCardSize(0f, 0f)
    val a = if (aspect.isFinite() && aspect > 0f) aspect.coerceIn(PREVIEW_MIN_ASPECT, PREVIEW_MAX_ASPECT) else 1f
    return if (maxWidth / maxHeight > a) {
        PreviewCardSize(maxHeight * a, maxHeight)
    } else {
        PreviewCardSize(maxWidth, maxWidth / a)
    }
}
