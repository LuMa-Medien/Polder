package com.lumamedien.polder.ui.timeline

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import androidx.paging.PagingData
import androidx.paging.cachedIn
import androidx.paging.insertSeparators
import androidx.paging.map
import com.lumamedien.polder.data.backup.BackupProgress
import com.lumamedien.polder.data.backup.BackupProgressTracker
import com.lumamedien.polder.data.db.PolderDatabase
import com.lumamedien.polder.data.local.MediaOpener
import com.lumamedien.polder.data.media.MediaRepository
import com.lumamedien.polder.data.model.GalleryFilter
import com.lumamedien.polder.data.model.GalleryItem
import com.lumamedien.polder.data.settings.SettingsRepository
import com.lumamedien.polder.data.sync.SyncRepository
import com.lumamedien.polder.data.work.WorkScheduler
import com.lumamedien.polder.ui.common.MediaActionController
import com.lumamedien.polder.ui.common.SelectionState
import com.lumamedien.polder.ui.common.UiEvent
import com.lumamedien.polder.ui.common.rateLimit
import com.lumamedien.polder.ui.common.toUiText
import com.lumamedien.polder.util.MonthDirectory
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.filterNotNull
import kotlinx.coroutines.flow.flatMapLatest
import kotlinx.coroutines.flow.mapLatest
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.launch
import java.time.LocalDate
import java.time.temporal.TemporalAdjusters
import javax.inject.Inject

/** Gruppierung der Datums-Überschriften (Pinch-Zoom des UI-Agenten kann umschalten). */
enum class TimelineGrouping { DAY, MONTH, YEAR }

/** Eintrag der Zeitleiste: Datums-Überschrift oder Medium. */
sealed interface TimelineEntry {
    val key: String

    data class Header(val date: LocalDate, val grouping: TimelineGrouping, val epochDay: Long) : TimelineEntry {
        override val key: String get() = "h:$grouping:$epochDay"
    }

    data class Media(val item: GalleryItem) : TimelineEntry {
        override val key: String get() = item.key
    }
}

/** Kurzstatus der Sicherung für die Kopfzeile der Zeitleiste. */
data class BackupSummary(
    val running: Boolean = false,
    /** Noch nicht gesicherte lokale Dateien. */
    val pending: Int = 0,
    val progress: BackupProgress = BackupProgress(),
    val enabled: Boolean = true,
    /** Abgleich mit dem Server läuft (Sync). */
    val syncing: Boolean = false,
)

data class TimelineUiState(
    /** Gespeicherte Einstellungen sind gelesen (erst dann zeigt die Oberfläche das Raster). */
    val settingsLoaded: Boolean = false,
    val columns: Int = 4,
    val grouping: TimelineGrouping = TimelineGrouping.DAY,
    val selection: SelectionState = SelectionState(),
    val isRefreshing: Boolean = false,
    val backup: BackupSummary = BackupSummary(),
    val busy: Boolean = false,
    val isShareAvailable: Boolean = false,
    /** Auswahlmodus aktiv (auch ohne ausgewählte Elemente, z. B. nach „Auswählen“). */
    val selectMode: Boolean = false,
    /** Alle Elemente der Zeitleiste (Bilder + Videos). */
    val totalCount: Int = 0,
    val videoCount: Int = 0,
    /** Kein Zugriff auf Fotos/Videos. */
    val noMediaAccess: Boolean = false,
    /** Nur Teilzugriff („Nur ausgewählte Fotos“, Android 14+). */
    val partialAccess: Boolean = false,
) {
    val photoCount: Int get() = (totalCount - videoCount).coerceAtLeast(0)
}

/**
 * Zeitleiste: Paging über Cloud + nur-lokale Medien (neueste zuerst) mit Datums-Überschriften,
 * Spaltenzahl (gemerkt), Mehrfachauswahl, Batch-Aktionen, Pull-to-Refresh und Sicherungs-Kurzstatus.
 */
@HiltViewModel
class TimelineViewModel @Inject constructor(
    private val media: MediaRepository,
    private val settings: SettingsRepository,
    private val sync: SyncRepository,
    private val scheduler: WorkScheduler,
    progress: BackupProgressTracker,
    db: PolderDatabase,
    private val opener: MediaOpener,
    val actions: MediaActionController,
) : ViewModel() {

    init {
        actions.attach(viewModelScope)
    }

    /** Einmalige Ereignisse (Meldungen, System-Dialoge, Teilen). */
    val events: Flow<UiEvent> = actions.events

    /** null = gespeicherte Spaltenzahl noch nicht gelesen (kein vorschneller Pager mit falscher Gruppierung). */
    private val grouping = MutableStateFlow<TimelineGrouping?>(null)
    private val selection = MutableStateFlow(SelectionState())
    private val selecting = MutableStateFlow(false)
    private val refreshing = MutableStateFlow(false)
    private val permissions = MutableStateFlow(Permissions(opener.hasMediaPermission(), opener.hasOnlyPartialAccess()))

    private data class Permissions(val hasAccess: Boolean, val partial: Boolean)
    private data class Extras(val total: Int, val videos: Int, val selecting: Boolean, val permissions: Permissions)

    init {
        // Gespeicherte Spaltenzahl bestimmt die Gruppierung (2–4 Tage, 7 Monate, 12 Jahre)
        viewModelScope.launch {
            settings.settings.map { it.timelineColumns }.distinctUntilChanged().collect { grouping.value = groupingFor(it) }
        }
    }

    /** Medien mit Überschriften für LazyVerticalGrid (Überschrift über volle Breite). */
    val entries: Flow<PagingData<TimelineEntry>> = grouping.filterNotNull().flatMapLatest { g ->
        media.pager(GalleryFilter.Timeline).map { data -> withHeaders(data, g) }
    }.cachedIn(viewModelScope)

    /** Nur Medien (ohne Überschriften), z. B. für eigene Layouts des UI-Agenten. */
    val items: Flow<PagingData<GalleryItem>> = media.pager(GalleryFilter.Timeline).cachedIn(viewModelScope)

    private val backup: Flow<BackupSummary> = combine(
        progress.state,
        db.localMediaDao().observePendingCount(),
        settings.settings,
        sync.syncing,
    ) { p, pending, s, syncing ->
        BackupSummary(running = p.running, pending = pending, progress = p, enabled = s.backupEnabled, syncing = syncing)
    }.rateLimit(400)

    /**
     * Zähler gedrosselt: jede Schreibaktion der Sicherung invalidiert die Tabellen; ohne Bremse liefe die COUNT-Abfrage
     * über alle Medien bei jedem Fortschrittsschritt neu.
     */
    private val timelineCount: StateFlow<Int> = media.observeCount(GalleryFilter.Timeline)
        .rateLimit(COUNT_INTERVAL_MS)
        .stateIn(viewModelScope, SharingStarted.WhileSubscribed(5_000), 0)

    private val extras: Flow<Extras> = combine(
        timelineCount,
        media.observeCount(GalleryFilter.Videos).rateLimit(COUNT_INTERVAL_MS),
        selecting,
        permissions,
    ) { total, videos, sel, perm -> Extras(total, videos, sel, perm) }

    /** Monatsverzeichnis für die Beschriftung der Schnell-Scrollleiste bei Sprüngen in nicht geladene Bereiche. */
    val monthDirectory: StateFlow<MonthDirectory> = timelineCount
        .rateLimit(DIRECTORY_INTERVAL_MS)
        .mapLatest { count ->
            if (count == 0) {
                MonthDirectory.EMPTY
            } else {
                val rows = media.monthBuckets(GalleryFilter.Timeline)
                MonthDirectory.of(rows.map { it.count }, rows.map { it.epochDay })
            }
        }
        .stateIn(viewModelScope, SharingStarted.WhileSubscribed(5_000), MonthDirectory.EMPTY)

    private val baseState: Flow<TimelineUiState> = combine(
        settings.settings,
        grouping,
        selection,
        refreshing,
        combine(backup, actions.busy) { b, busy -> b to busy },
    ) { s, g, sel, refresh, backupAndBusy ->
        TimelineUiState(
            settingsLoaded = g != null,
            columns = s.timelineColumns,
            grouping = g ?: TimelineGrouping.DAY,
            selection = sel,
            isRefreshing = refresh,
            backup = backupAndBusy.first,
            busy = backupAndBusy.second,
            isShareAvailable = actions.isShareAvailable,
        )
    }

    val state: StateFlow<TimelineUiState> = combine(baseState, extras) { s, e ->
        s.copy(
            selectMode = s.selection.active || e.selecting,
            totalCount = e.total,
            videoCount = e.videos,
            noMediaAccess = !e.permissions.hasAccess,
            partialAccess = e.permissions.partial,
        )
    }.stateIn(viewModelScope, SharingStarted.WhileSubscribed(5_000), TimelineUiState())

    // ---- Ansicht ----

    /** Spaltenzahl (gespeichert); die Gruppierung folgt: ≤ 5 Tage, ≤ 9 Monate, sonst Jahre. */
    fun setColumns(columns: Int) {
        grouping.value = groupingFor(columns)
        viewModelScope.launch { settings.setTimelineColumns(columns) }
    }

    /** Berechtigungen neu lesen (nach Rückkehr aus den Einstellungen bzw. Berechtigungsdialog). */
    fun refreshPermissions() {
        permissions.value = Permissions(opener.hasMediaPermission(), opener.hasOnlyPartialAccess())
    }

    fun setGrouping(value: TimelineGrouping) {
        grouping.value = value
    }

    /** Sync + Scan/Sicherung von Hand anstoßen (kein Pull-to-Refresh mehr; sonst läuft alles automatisch). */
    fun refresh() {
        if (refreshing.value) return
        viewModelScope.launch {
            refreshing.value = true
            try {
                sync.sync()
            } catch (e: Exception) {
                actions.emit(UiEvent.Message(e.toUiText()))
            } finally {
                refreshing.value = false
            }
            scheduler.backupNow()
        }
    }

    // ---- Auswahl ----

    fun toggleSelection(item: GalleryItem) {
        selecting.value = true
        selection.value = selection.value.toggle(item)
    }

    /** Mehrere auf einmal (Ziehen über Kacheln / Tages-Häkchen). */
    fun select(items: List<GalleryItem>, selected: Boolean) {
        selecting.value = true
        selection.value = if (selected) selection.value.add(items) else selection.value.remove(items)
    }

    /** Auswahlmodus ohne Auswahl starten („Auswählen“ im Menü). */
    fun startSelection() {
        selecting.value = true
    }

    /** Alle Elemente der Zeitleiste auswählen. */
    fun selectAll() {
        selecting.value = true
        viewModelScope.launch {
            val all = media.allItems(GalleryFilter.Timeline)
            selection.value = SelectionState(all.associateBy { it.key })
        }
    }

    /** Ganze Datumsgruppe (Tag/Monat/Jahr) über die Datenbank (un)auswählen – auch für nicht geladene Seiten. */
    fun selectGroup(header: TimelineEntry.Header, selected: Boolean) {
        selecting.value = true
        viewModelScope.launch {
            val days = groupDayRange(header.grouping, header.epochDay)
            select(media.itemsBetweenDays(GalleryFilter.Timeline, days.first, days.last), selected)
        }
    }

    /** Position eines Mediums in der Zeitleiste (Rückkehr aus der Einzelansicht). */
    suspend fun positionOf(key: String): Int = media.positionOf(GalleryFilter.Timeline, key)

    /** Alle abwählen, der Auswahlmodus bleibt aktiv („Alle“-Häkchen). */
    fun deselectAll() {
        selection.value = SelectionState()
    }

    fun clearSelection() {
        selecting.value = false
        selection.value = SelectionState()
    }

    private val selectedItems: List<GalleryItem> get() = selection.value.items.values.toList()

    // ---- Batch-Aktionen ----

    fun favoriteSelected(favorite: Boolean) {
        actions.setFavorite(selectedItems, favorite)
        clearSelection()
    }

    fun archiveSelected() {
        actions.setArchived(selectedItems, true)
        clearSelection()
    }

    fun trashSelected() = actions.trash(selectedItems) { clearSelection() }

    fun shareSelected() = actions.share(selectedItems)

    fun saveSelectedToDevice() {
        actions.saveToDevice(selectedItems)
        clearSelection()
    }

    /** Ergebnis eines System-Dialogs (UiEvent.LaunchIntentSender). */
    fun onSystemRequestResult(ok: Boolean) = actions.onSystemRequestResult(ok)

    companion object {
        private const val COUNT_INTERVAL_MS = 1_500L
        private const val DIRECTORY_INTERVAL_MS = 4_000L

        /** Kalendertage einer Gruppe: [epochDay] ist der erste Tag der Gruppe (Tag, Monatsanfang, Jahresanfang). */
        fun groupDayRange(grouping: TimelineGrouping, epochDay: Long): LongRange = when (grouping) {
            TimelineGrouping.DAY -> epochDay..epochDay
            TimelineGrouping.MONTH -> epochDay..LocalDate.ofEpochDay(epochDay).with(TemporalAdjusters.lastDayOfMonth()).toEpochDay()
            TimelineGrouping.YEAR -> epochDay..LocalDate.ofEpochDay(epochDay).with(TemporalAdjusters.lastDayOfYear()).toEpochDay()
        }

        /** Zoomstufen wie in der Samsung Galerie: 2–4 Spalten = Tage, 12 = Monate, 20 = Jahre. */
        val COLUMN_LEVELS = listOf(2, 3, 4, 12, 20)

        /** Gruppierung zur Spaltenzahl: wenige Spalten = Tage, 6–15 = Monate (Standard 12), ab 16 = Jahre. */
        fun groupingFor(columns: Int): TimelineGrouping = when {
            columns >= YEAR_MIN_COLUMNS -> TimelineGrouping.YEAR
            columns >= MONTH_MIN_COLUMNS -> TimelineGrouping.MONTH
            else -> TimelineGrouping.DAY
        }

        const val MONTH_MIN_COLUMNS = 6
        const val YEAR_MIN_COLUMNS = 16

        /** Gespeicherte Spaltenzahl (auch aus älteren Versionen, z. B. 7 = Monate) auf die nächste Zoomstufe derselben Gruppierung. */
        fun normalizeColumns(columns: Int): Int = when (groupingFor(columns)) {
            TimelineGrouping.YEAR -> 20
            TimelineGrouping.MONTH -> 12
            TimelineGrouping.DAY -> columns.coerceIn(2, 4)
        }

        /** Gruppenschlüssel je Gruppierung (Tag, Monat, Jahr). */
        fun groupKey(epochDay: Long, grouping: TimelineGrouping): Long = when (grouping) {
            TimelineGrouping.DAY -> epochDay
            TimelineGrouping.MONTH -> LocalDate.ofEpochDay(epochDay).withDayOfMonth(1).toEpochDay()
            TimelineGrouping.YEAR -> LocalDate.ofEpochDay(epochDay).withDayOfYear(1).toEpochDay()
        }

        fun withHeaders(data: PagingData<GalleryItem>, grouping: TimelineGrouping): PagingData<TimelineEntry> =
            data.map { TimelineEntry.Media(it) }
                .insertSeparators<TimelineEntry.Media, TimelineEntry> { before, after ->
                    if (after == null) {
                        null
                    } else {
                        val key = groupKey(after.item.localDateEpochDay, grouping)
                        if (before == null || groupKey(before.item.localDateEpochDay, grouping) != key) {
                            TimelineEntry.Header(LocalDate.ofEpochDay(key), grouping, key)
                        } else {
                            null
                        }
                    }
                }
    }
}
