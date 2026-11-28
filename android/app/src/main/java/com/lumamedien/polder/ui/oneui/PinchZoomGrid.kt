package com.lumamedien.polder.ui.oneui

import androidx.compose.animation.core.Animatable
import androidx.compose.animation.core.Spring
import androidx.compose.animation.core.animateFloatAsState
import androidx.compose.animation.core.spring
import androidx.compose.animation.core.tween
import androidx.compose.foundation.gestures.awaitEachGesture
import androidx.compose.foundation.gestures.awaitFirstDown
import androidx.compose.foundation.gestures.calculateCentroid
import androidx.compose.foundation.gestures.calculateZoom
import androidx.compose.foundation.gestures.scrollBy
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.grid.GridCells
import androidx.compose.foundation.lazy.grid.GridItemSpan
import androidx.compose.foundation.lazy.grid.LazyGridState
import androidx.compose.foundation.lazy.grid.LazyVerticalGrid
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clipToBounds
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.BlurEffect
import androidx.compose.ui.graphics.TileMode
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.hapticfeedback.HapticFeedbackType
import androidx.compose.ui.input.pointer.PointerEventPass
import androidx.compose.ui.input.pointer.PointerInputScope
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.input.pointer.positionChanged
import androidx.compose.ui.layout.onSizeChanged
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalHapticFeedback
import androidx.compose.ui.unit.dp
import androidx.paging.compose.LazyPagingItems
import androidx.paging.compose.itemContentType
import androidx.paging.compose.itemKey
import com.lumamedien.polder.data.model.GalleryItem
import com.lumamedien.polder.ui.common.SelectionState
import com.lumamedien.polder.ui.timeline.TimelineEntry
import com.lumamedien.polder.ui.timeline.TimelineGrouping
import com.lumamedien.polder.util.DateLabels
import kotlinx.coroutines.delay
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch
import java.time.LocalDate

/** Spaltenzahl → Kachelgröße für die Overlays (Monats-/Jahresansicht: winzige Kacheln ohne Overlays). */
private fun densityFor(columns: Int): TileDensity = when {
    columns >= 9 -> TileDensity.MICRO
    columns >= 6 -> TileDensity.COMPACT
    else -> TileDensity.NORMAL
}

/** Ab dieser Spaltenzahl zeigt die Schnell-Scrollleiste Jahre statt Monate. */
private const val YEAR_VIEW_COLUMNS = 16

/** Seitenrand des Rasters wie in der Samsung Galerie (Kacheln und Überschriften bündig). */
val GridSidePadding = 9.dp

/** Tagesansicht ab 3 Spalten (nicht Monats-/Jahresansicht): dort erscheint das Symbol „nur auf dem Gerät“. */
private fun showsLocalBadge(columns: Int): Boolean = columns in 3..5

/** Obergrenze der Elemente, die für eine Überschrift (Auswahlstatus) durchsucht werden. */
private const val GROUP_SCAN_LIMIT = 600

/** Index des Rasterelements unter [position] (Koordinaten des Rasters) oder -1. */
private fun LazyGridState.indexAt(position: Offset): Int {
    val slop = 3f
    val hit = layoutInfo.visibleItemsInfo.firstOrNull { item ->
        position.x >= item.offset.x - slop && position.x < item.offset.x + item.size.width + slop &&
            position.y >= item.offset.y - slop && position.y < item.offset.y + item.size.height + slop
    }
    return hit?.index ?: -1
}

/** `peek` ohne Absturz bei veralteten Indizes (Liste kann zwischen Messung und Ereignis schrumpfen). */
internal fun <T : Any> LazyPagingItems<T>.peekOrNull(index: Int): T? =
    if (index in 0 until itemCount) peek(index) else null

/**
 * Geladene Medien einer Datumsgruppe (ab der Überschrift bis zur nächsten), höchstens [GROUP_SCAN_LIMIT].
 * [complete] = die Gruppe ist vollständig geladen (Ende durch nächste Überschrift oder Listenende); bei
 * nicht geladenen Seiten fehlt der Rest, dann liefert die Auswahl der Gruppe die Datenbank.
 */
private class GroupSlice(val items: List<GalleryItem>, val complete: Boolean)

private fun groupItemsOf(entries: LazyPagingItems<TimelineEntry>, headerIndex: Int): GroupSlice {
    val list = ArrayList<GalleryItem>()
    var i = headerIndex + 1
    val count = entries.itemCount
    while (i < count && list.size < GROUP_SCAN_LIMIT) {
        when (val entry = entries.peek(i)) {
            is TimelineEntry.Media -> list.add(entry.item)
            is TimelineEntry.Header -> return GroupSlice(list, true)
            null -> return GroupSlice(list, false)
        }
        i++
    }
    return GroupSlice(list, i >= count)
}

/** Anzahl der Medien vor einem Rasterindex (Überschriften zählen nicht): Position im Kontext der Einzelansicht. */
private fun mediaIndexOf(entries: LazyPagingItems<TimelineEntry>, gridIndex: Int): Int {
    var headers = 0
    for (i in 0 until gridIndex.coerceAtMost(entries.itemCount)) {
        if (entries.peek(i) is TimelineEntry.Header) headers++
    }
    return (gridIndex - headers).coerceAtLeast(0)
}

/** Rasterindex des Eintrags mit [key] nahe [around] (nur geladene Seiten) oder -1. */
private fun findIndexByKey(entries: LazyPagingItems<TimelineEntry>, key: String, around: Int, radius: Int = 3000): Int {
    val count = entries.itemCount
    if (count == 0) return -1
    val lo = (around - radius).coerceIn(0, count - 1)
    val hi = (around + radius).coerceIn(0, count - 1)
    for (i in lo..hi) if (entries.peek(i)?.key == key) return i
    return -1
}

private fun fastScrollLabel(entry: TimelineEntry?, yearView: Boolean): String? {
    val date: LocalDate = when (entry) {
        is TimelineEntry.Header -> entry.date
        is TimelineEntry.Media -> LocalDate.ofEpochDay(entry.item.localDateEpochDay)
        null -> return null
    }
    return if (yearView || (entry is TimelineEntry.Header && entry.grouping == TimelineGrouping.YEAR)) {
        DateLabels.year(date)
    } else {
        DateLabels.monthYear(date)
    }
}

/**
 * Auswahl per Ziehen im Raster: verbindet Fingerposition (Trefferprüfung über die sichtbaren Elemente) und die
 * reine Bereichslogik [DragSelectRange] mit der Auswahl des ViewModels.
 */
private class GridDragSelect(
    private val gridState: LazyGridState,
    private val entries: () -> LazyPagingItems<TimelineEntry>,
    private val currentSelection: () -> SelectionState,
    private val applySelection: (List<GalleryItem>, Boolean) -> Unit,
) {
    var active by mutableStateOf(false)
        private set
    var pointer: Offset = Offset.Zero
        private set
    private var range: DragSelectRange<GalleryItem>? = null

    /** Startet an Rasterindex [index]; [select] = true wählt den Bereich aus, false wählt ihn ab. */
    fun start(index: Int, select: Boolean, position: Offset) {
        range = DragSelectRange(index, select, currentSelection().items.keys.toSet()) { it.key }
        pointer = position
        active = true
        moveTo(index)
    }

    fun moveTo(index: Int) {
        val current = range
        if (!active || current == null) return
        val list = entries()
        val delta = current.moveTo(index, list.itemCount) { i -> (list.peekOrNull(i) as? TimelineEntry.Media)?.item }
        if (delta.deselect.isNotEmpty()) applySelection(delta.deselect, false)
        if (delta.select.isNotEmpty()) applySelection(delta.select, true)
    }

    fun onPointer(position: Offset) {
        pointer = position
        val index = gridState.indexAt(position)
        if (index >= 0) moveTo(index)
    }

    /** Nach Auto-Scroll: Bereich zur aktuellen Fingerposition neu bestimmen. */
    fun refreshAtPointer() = onPointer(pointer)

    fun end() {
        active = false
        range = null
    }
}

/** Kachel, deren Schnellvorschau gerade offen ist (Rasterindex beim langen Druck). */
private class HeldTile(val index: Int, val item: GalleryItem)

/** Unschärfe des Rasters hinter der Schnellvorschau (ab Android 12; davor nur die Abdunklung). */
private val PreviewBackdropBlur = 16.dp

/** Bewegung (Vielfaches der Berührungsschwelle), ab der die Vorschau in die Auswahl per Ziehen übergeht. */
private const val PREVIEW_MOVE_SLOP = 1.5f

/**
 * Medienraster der One-UI-Galerie: dichte quadratische Kacheln mit Datumsüberschriften, Pinch-Zoom in
 * Stufen ([onPinchStep] −1 = weniger Spalten/näher, +1 = mehr Spalten; je Geste ein Schritt, danach nur bei
 * deutlich weiterer Bewegung), Tippen (öffnen bzw. auswählen), Gedrückthalten und Schnell-Scrollleiste.
 *
 * Gedrückthalten wie in der Samsung Galerie (Entscheidung siehe GridHoldGestures.kt):
 * - außerhalb des Auswahlmodus: Schnellvorschau, solange der Finger liegt; Loslassen ohne Bewegung wählt die
 *   Kachel aus (Auswahlmodus), Bewegung schließt die Vorschau und geht in die Auswahl per Ziehen über,
 * - im Auswahlmodus: sofort Auswahl per Ziehen (erweitert die bestehende Auswahl),
 * - Ziehen markiert den Bereich zwischen Start- und aktueller Kachel (Rasterreihenfolge, Überschriften zählen
 *   nicht), Zurückziehen setzt zurück, am oberen/unteren Rand scrollt das Raster automatisch.
 * Bedienungshilfen: die Kacheln behalten ihre Semantik-Aktionen (Klick, langer Klick = auswählen).
 *
 * - [onOpen] bekommt zusätzlich die Position des Mediums im Kontext (Einzelansicht startet ohne Datenbank-Zählung).
 * - [onToggleGroup]: Auswahl einer ganzen Datumsgruppe über die Datenbank (auch nicht geladene Seiten).
 * - [fallbackLabel]: Beschriftung der Schnell-Scrollleiste für noch nicht geladene Bereiche.
 * - [lastViewedKey]: Medium, zu dem das Raster nach der Rückkehr aus der Einzelansicht scrollt.
 */
@Composable
fun PinchZoomGrid(
    entries: LazyPagingItems<TimelineEntry>,
    columns: Int,
    selection: SelectionState,
    selectionMode: Boolean,
    gridState: LazyGridState,
    headerLabel: (TimelineEntry.Header) -> String,
    onOpen: (GalleryItem, Int) -> Unit,
    onToggle: (GalleryItem) -> Unit,
    onSelectItems: (List<GalleryItem>, Boolean) -> Unit,
    onPinchStep: (Int) -> Unit,
    modifier: Modifier = Modifier,
    contentPadding: PaddingValues = PaddingValues(0.dp),
    onToggleGroup: (TimelineEntry.Header, Boolean) -> Unit = { _, _ -> },
    fallbackLabel: (Int) -> String? = { null },
    lastViewedKey: String? = null,
    positionOf: (suspend (String) -> Int)? = null,
    onLastViewedHandled: () -> Unit = {},
    /** Zeile unter dem letzten Medium (z. B. „1.234 Bilder, 56 Videos“). */
    footer: (@Composable () -> Unit)? = null,
    /** Spaltenstufen für den stufenlosen Pinch (Wechsel schon während der Geste, wenn eine Stufe erreicht ist). */
    zoomLevels: List<Int> = listOf(2, 3, 4),
    itemOverlay: @Composable BoxScope.(GalleryItem) -> Unit = {},
) {
    val density = LocalDensity.current
    val haptic = LocalHapticFeedback.current
    val currentEntries by rememberUpdatedState(entries)
    val currentSelection by rememberUpdatedState(selection)
    val currentSelectionMode by rememberUpdatedState(selectionMode)
    val currentOnOpen by rememberUpdatedState(onOpen)
    val currentOnToggle by rememberUpdatedState(onToggle)
    val currentOnSelectItems by rememberUpdatedState(onSelectItems)
    val currentOnPinch by rememberUpdatedState(onPinchStep)
    val currentFallbackLabel by rememberUpdatedState(fallbackLabel)
    var viewportHeight by remember { mutableIntStateOf(0) }
    val tileTexts = rememberTileTexts()

    val tileDensity = densityFor(columns)
    val localBadge = showsLocalBadge(columns)
    // Samsung: haarfeine Fugen zwischen den Kacheln, in allen Zoomstufen gleich
    val gap = 1.5.dp

    // Anker des Pinch-Zooms: das Medium unter den Fingern bleibt nach dem Spaltenwechsel an derselben Stelle
    var anchorKey by remember { mutableStateOf<String?>(null) }
    var anchorIndex by remember { mutableIntStateOf(0) }
    var anchorY by remember { mutableIntStateOf(0) }

    // Stufenloser Pinch: das Raster folgt den Fingern und gleitet nach dem Loslassen weich in die Zielstufe
    val zoom = rememberPinchZoomState(columns)
    PinchZoomSettle(zoom, columns)
    var previousColumns by remember { mutableIntStateOf(columns) }
    LaunchedEffect(columns) {
        if (columns != previousColumns) {
            previousColumns = columns
            // Anker wiederherstellen (bei geänderter Gruppierung lädt die Liste neu: kurz nachfassen)
            val key = anchorKey
            if (key != null) {
                for (attempt in 0 until 8) {
                    val index = findIndexByKey(currentEntries, key, anchorIndex)
                    if (index >= 0) {
                        gridState.scrollToItem(index, -anchorY.coerceIn(0, (viewportHeight / 2).coerceAtLeast(0)))
                        break
                    }
                    delay(if (attempt == 0) 30L else 80L)
                }
            }
        }
    }

    // Rückkehr aus der Einzelansicht: zum zuletzt angesehenen Medium scrollen
    LaunchedEffect(lastViewedKey) {
        val key = lastViewedKey ?: return@LaunchedEffect
        val visible = gridState.layoutInfo.visibleItemsInfo.any { it.key == key }
        if (!visible) {
            val mediaIndex = positionOf?.invoke(key)?.takeIf { it >= 0 }
            if (mediaIndex != null) {
                for (attempt in 0 until 10) {
                    val count = currentEntries.itemCount
                    if (count > 0) {
                        val found = findIndexByKey(currentEntries, key, mediaIndex + attempt * 50)
                        if (found >= 0) {
                            gridState.scrollToItem(found, -(viewportHeight / 3).coerceAtLeast(0))
                            break
                        }
                        gridState.scrollToItem(mediaIndex.coerceAtMost(count - 1))
                    }
                    delay(80)
                }
            }
        }
        onLastViewedHandled()
    }

    val dragSelect = remember(gridState) {
        GridDragSelect(
            gridState = gridState,
            entries = { currentEntries },
            currentSelection = { currentSelection },
            applySelection = { items, selected -> currentOnSelectItems(items, selected) },
        )
    }

    // Auto-Scroll am oberen/unteren Rand, solange gezogen wird
    LaunchedEffect(dragSelect.active) {
        if (!dragSelect.active) return@LaunchedEffect
        val edge = with(density) { 88.dp.toPx() }
        while (isActive) {
            val delta = dragAutoScrollStep(dragSelect.pointer.y, viewportHeight.toFloat(), edge, 36f)
            if (delta != 0f) {
                gridState.scrollBy(delta)
                dragSelect.refreshAtPointer()
            }
            delay(16)
        }
    }

    // Schnellvorschau beim Gedrückthalten (außerhalb des Auswahlmodus); das Raster dahinter wird unscharf
    var preview by remember { mutableStateOf<HeldTile?>(null) }
    val backdrop by animateFloatAsState(if (preview != null) 1f else 0f, tween(180), label = "previewBackdrop")
    val backdropBlur = with(density) { PreviewBackdropBlur.toPx() }

    Box(modifier.clipToBounds()) {
        // Seitenrand als Padding des Containers (nicht als contentPadding): Trefferprüfung und Kachel-Offsets bleiben deckungsgleich
        Box(
            Modifier
                .fillMaxSize()
                // Unschärfe nur in der Zeichenebene (keine Recomposition, Modifier-Kette des Rasters bleibt unverändert)
                .graphicsLayer {
                    val radius = backdrop * backdropBlur
                    renderEffect = if (radius >= 1f) BlurEffect(radius, radius, TileMode.Clamp) else null
                }
                .padding(horizontal = GridSidePadding),
        ) {
            LazyVerticalGrid(
                columns = GridCells.Fixed(columns),
                state = gridState,
                contentPadding = contentPadding,
                horizontalArrangement = Arrangement.spacedBy(gap),
                verticalArrangement = Arrangement.spacedBy(gap),
                modifier = Modifier
                    .fillMaxSize()
                    .onSizeChanged { viewportHeight = it.height }
                    // Geste vor (außerhalb) der Skalierung: Fingerkoordinaten bleiben unverzerrt
                    .pinchZoomGesture(
                        state = zoom,
                        columns = columns,
                        levels = zoomLevels,
                        onStart = { centroid ->
                            // Element unter den Fingern als Anker: bleibt nach dem Stufenwechsel an seiner Stelle
                            val index = gridState.indexAt(centroid).takeIf { it >= 0 } ?: gridState.firstVisibleItemIndex
                            // Überschrift unter den Fingern: das erste Medium der Gruppe als Anker
                            val at = if (currentEntries.peekOrNull(index) is TimelineEntry.Header) index + 1 else index
                            val info = gridState.layoutInfo.visibleItemsInfo.firstOrNull { it.index == index }
                            anchorKey = (currentEntries.peekOrNull(at) as? TimelineEntry.Media)?.key
                            anchorIndex = at
                            anchorY = info?.offset?.y ?: 0
                        },
                        onStep = { step -> currentOnPinch(step) },
                    )
                    .pinchZoomLayer(zoom, columns)
                    .pointerInput(gridState) {
                        detectGridTouches(
                            onTap = { position ->
                                val index = gridState.indexAt(position)
                                val entry = currentEntries.peekOrNull(index)
                                if (entry is TimelineEntry.Media) {
                                    if (currentSelectionMode) currentOnToggle(entry.item) else currentOnOpen(entry.item, mediaIndexOf(currentEntries, index))
                                }
                            },
                            onLongPress = { position ->
                                val index = gridState.indexAt(position)
                                val entry = currentEntries.peekOrNull(index)
                                if (entry is TimelineEntry.Media) {
                                    haptic.performHapticFeedback(HapticFeedbackType.LongPress)
                                    val action = holdActionFor(currentSelectionMode)
                                    when (action) {
                                        HoldAction.PREVIEW -> preview = HeldTile(index, entry.item)
                                        HoldAction.DRAG_SELECT ->
                                            dragSelect.start(index, !currentSelection.contains(entry.item.key), position)
                                    }
                                    action
                                } else {
                                    null
                                }
                            },
                            onPreviewEnd = { end, position ->
                                val held = preview
                                preview = null
                                if (held != null && end != PreviewEnd.CANCELLED) {
                                    // Index kann sich während des Haltens verschoben haben (Paging lädt nach)
                                    val key = held.item.key
                                    val index = if (currentEntries.peekOrNull(held.index)?.key == key) {
                                        held.index
                                    } else {
                                        findIndexByKey(currentEntries, key, held.index, radius = 300)
                                    }
                                    if (end == PreviewEnd.MOVED && index >= 0) {
                                        // Bewegung: Vorschau zu, Auswahl per Ziehen ab der gehaltenen Kachel
                                        haptic.performHapticFeedback(HapticFeedbackType.TextHandleMove)
                                        dragSelect.start(index, !currentSelection.contains(key), position)
                                        dragSelect.onPointer(position)
                                    } else {
                                        // Loslassen ohne Bewegung: Kachel auswählen (startet den Auswahlmodus)
                                        currentOnSelectItems(listOf(held.item), true)
                                    }
                                }
                            },
                            onDrag = { position -> dragSelect.onPointer(position) },
                            onDragEnd = { dragSelect.end() },
                        )
                    },
            ) {
                items(
                    count = entries.itemCount,
                    key = entries.itemKey { it.key },
                    span = { index ->
                        if (entries.peekOrNull(index) is TimelineEntry.Header) GridItemSpan(maxLineSpan) else GridItemSpan(1)
                    },
                    contentType = entries.itemContentType { if (it is TimelineEntry.Header) 0 else 1 },
                ) { index ->
                    when (val entry = entries[index]) {
                        is TimelineEntry.Header -> {
                            // Auswahlstatus nur im Auswahlmodus und nur aus den geladenen (höchstens 600) Elementen
                            val slice = if (selectionMode) groupItemsOf(entries, index) else null
                            val allSelected = slice != null && slice.items.isNotEmpty() && slice.items.all { selection.contains(it.key) }
                            DateHeaderRow(
                                label = headerLabel(entry),
                                selectionMode = selectionMode,
                                groupSelected = allSelected,
                                onToggleGroup = {
                                    val loaded = groupItemsOf(entries, index)
                                    if (loaded.complete) {
                                        onSelectItems(loaded.items, !allSelected)
                                    } else {
                                        onToggleGroup(entry, !allSelected)
                                    }
                                },
                            )
                        }
                        is TimelineEntry.Media -> {
                            val item = entry.item
                            MediaTile(
                                item = item,
                                selected = selection.contains(item.key),
                                selectionMode = selectionMode,
                                density = tileDensity,
                                onActivate = { if (selectionMode) onToggle(item) else onOpen(item, mediaIndexOf(entries, index)) },
                                onSelectStart = { onSelectItems(listOf(item), true) },
                                texts = tileTexts,
                                showLocalBadge = localBadge,
                                overlay = { itemOverlay(item) },
                            )
                        }
                        null -> TilePlaceholder()
                    }
                }
                if (footer != null && entries.itemCount > 0) {
                    item(key = "footer", span = { GridItemSpan(maxLineSpan) }, contentType = 2) { footer() }
                }
            }
            FastScroller(
                state = gridState,
                itemCount = entries.itemCount,
                labelFor = { index ->
                    val entry = currentEntries.peekOrNull(index)
                    if (entry != null) fastScrollLabel(entry, columns >= YEAR_VIEW_COLUMNS) else currentFallbackLabel(index)
                },
                modifier = Modifier.padding(contentPadding),
            )
        }
        QuickPreviewOverlay(item = preview?.item, contentPadding = contentPadding)
    }
}

/**
 * Tippen und langer Druck ohne eigene Klick-Handler an den Kacheln (sonst würde das Loslassen nach dem
 * langen Druck zusätzlich als Klick zählen). Nach dem langen Druck laufen die Bewegungen im
 * Initial-Durchlauf, damit das Raster nicht mitscrollt.
 *
 * [onLongPress] meldet, was der lange Druck ausgelöst hat (null = nichts, z. B. auf einer Überschrift):
 * - [HoldAction.PREVIEW]: die Vorschau bleibt offen, bis der Finger losgelassen wird ([PreviewEnd.RELEASED]),
 *   sich über die Berührungsschwelle bewegt ([PreviewEnd.MOVED], danach geht es mit [onDrag] weiter) oder die
 *   Geste abbricht ([PreviewEnd.CANCELLED], z. B. zweiter Finger). [onPreviewEnd] kommt immer genau einmal.
 * - [HoldAction.DRAG_SELECT]: sofort Ziehen.
 * Das Ziehen endet immer mit [onDragEnd], auch bei Abbruch.
 */
private suspend fun PointerInputScope.detectGridTouches(
    onTap: (Offset) -> Unit,
    onLongPress: (Offset) -> HoldAction?,
    onPreviewEnd: (PreviewEnd, Offset) -> Unit,
    onDrag: (Offset) -> Unit,
    onDragEnd: () -> Unit,
) {
    awaitEachGesture {
        val down = awaitFirstDown(requireUnconsumed = false)
        if (down.isConsumed) {
            // z. B. Antippen stoppt einen Fling: nichts auslösen
            do {
                val event = awaitPointerEvent()
            } while (event.changes.any { it.pressed })
            return@awaitEachGesture
        }
        // 0 = lange gedrückt, 1 = Tippen, 2 = abgebrochen (Scrollen, zweiter Finger)
        var outcome = 0
        withTimeoutOrNull(viewConfiguration.longPressTimeoutMillis) {
            while (true) {
                val event = awaitPointerEvent()
                val change = event.changes.firstOrNull { it.id == down.id }
                if (change == null || event.changes.count { it.pressed } > 1 || change.isConsumed) {
                    outcome = 2
                    break
                }
                if (!change.pressed) {
                    outcome = 1
                    break
                }
                if ((change.position - down.position).getDistance() > viewConfiguration.touchSlop) {
                    outcome = 2
                    break
                }
            }
        }
        if (outcome == 1) {
            onTap(down.position)
            return@awaitEachGesture
        }
        if (outcome != 0) return@awaitEachGesture
        val action = onLongPress(down.position) ?: return@awaitEachGesture
        if (action == HoldAction.PREVIEW) {
            var end = PreviewEnd.CANCELLED
            var position = down.position
            try {
                while (true) {
                    val event = awaitPointerEvent(PointerEventPass.Initial)
                    val change = event.changes.firstOrNull { it.id == down.id } ?: break
                    // zweiter Finger (Pinch): Vorschau schließen, nichts auswählen
                    if (event.changes.count { it.pressed } > 1) break
                    change.consume()
                    position = change.position
                    if (!change.pressed) {
                        end = PreviewEnd.RELEASED
                        break
                    }
                    // etwas großzügiger als die Berührungsschwelle: Zittern beim Halten schließt die Vorschau nicht
                    if ((change.position - down.position).getDistance() > viewConfiguration.touchSlop * PREVIEW_MOVE_SLOP) {
                        end = PreviewEnd.MOVED
                        break
                    }
                }
            } finally {
                onPreviewEnd(end, position)
            }
            if (end != PreviewEnd.MOVED) return@awaitEachGesture
        }
        try {
            while (true) {
                val event = awaitPointerEvent(PointerEventPass.Initial)
                val change = event.changes.firstOrNull { it.id == down.id } ?: break
                change.consume()
                if (!change.pressed) break
                onDrag(change.position)
            }
        } finally {
            onDragEnd()
        }
    }
}
