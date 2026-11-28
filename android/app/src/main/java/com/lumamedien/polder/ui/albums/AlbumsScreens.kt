package com.lumamedien.polder.ui.albums

import androidx.activity.compose.BackHandler
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.material3.LocalTextStyle
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.Shadow
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.Dp
import com.lumamedien.polder.ui.oneui.GridSidePadding
import com.lumamedien.polder.ui.oneui.LocalBottomBarPadding
import com.lumamedien.polder.ui.oneui.OneUiStatusBarSpace
import androidx.compose.ui.draw.clipToBounds
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.asPaddingValues
import androidx.compose.foundation.layout.navigationBars
import androidx.compose.foundation.layout.aspectRatio
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.lazy.grid.GridCells
import androidx.compose.foundation.lazy.grid.GridItemSpan
import androidx.compose.foundation.lazy.grid.LazyVerticalGrid
import androidx.compose.foundation.lazy.grid.items
import androidx.compose.foundation.lazy.grid.rememberLazyGridState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Archive
import androidx.compose.material.icons.filled.Collections
import androidx.compose.material.icons.filled.Favorite
import androidx.compose.material.icons.filled.MoreVert
import androidx.compose.material.icons.filled.Person
import androidx.compose.material.icons.filled.Videocam
import androidx.compose.material.icons.outlined.Delete
import androidx.compose.material.icons.outlined.Share
import androidx.compose.material3.Icon
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.hilt.navigation.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.paging.compose.collectAsLazyPagingItems
import androidx.paging.map
import coil3.compose.AsyncImage
import com.lumamedien.polder.R
import com.lumamedien.polder.data.model.AlbumTile
import com.lumamedien.polder.data.model.GalleryFilter
import com.lumamedien.polder.data.model.GalleryItem
import com.lumamedien.polder.ui.common.ConfirmTrashDialog
import com.lumamedien.polder.ui.common.ShareDialogs
import com.lumamedien.polder.ui.common.UiEventHandler
import com.lumamedien.polder.ui.oneui.BarAction
import com.lumamedien.polder.ui.oneui.BarMenuItem
import com.lumamedien.polder.ui.oneui.DialogAction
import com.lumamedien.polder.ui.oneui.OneUi
import com.lumamedien.polder.ui.oneui.OneUiChoiceRow
import com.lumamedien.polder.ui.oneui.OneUiDialog
import com.lumamedien.polder.ui.oneui.OneUiDimens
import com.lumamedien.polder.ui.oneui.OneUiEmptyState
import com.lumamedien.polder.ui.oneui.OneUiOverflowMenu
import com.lumamedien.polder.ui.oneui.OneUiPage
import com.lumamedien.polder.ui.oneui.OneUiText
import com.lumamedien.polder.ui.oneui.PinchZoomGrid
import com.lumamedien.polder.ui.oneui.PublishSelectionBar
import com.lumamedien.polder.ui.oneui.SelectAllToggle
import com.lumamedien.polder.ui.oneui.PinchZoomSettle
import com.lumamedien.polder.ui.oneui.pinchZoomGesture
import com.lumamedien.polder.ui.oneui.pinchZoomLayer
import com.lumamedien.polder.ui.oneui.rememberPinchZoomState
import com.lumamedien.polder.ui.oneui.formatCount
import com.lumamedien.polder.ui.oneui.pluralString
import com.lumamedien.polder.ui.oneui.rememberOneUiHeaderState
import com.lumamedien.polder.ui.timeline.TimelineEntry
import kotlinx.coroutines.flow.map

/** Zoomstufen der Alben wie in der Samsung Galerie: 1 = Liste, 2 und 3 Spalten (Standard 3). */
private const val MIN_ALBUM_COLUMNS = 1
private const val MAX_ALBUM_COLUMNS = 3
private val AlbumLevels = listOf(1, 2, 3)

/** Seitenverhältnis (Breite : Höhe) der hochformatigen Albumkacheln. */
private const val ALBUM_TILE_RATIO = 0.83f

/** Kamera zuerst, dann die übrigen Herkunfts-Kategorien nach Größe. */
private fun sortCategories(tiles: List<AlbumTile>): List<AlbumTile> =
    tiles.sortedWith(
        compareBy<AlbumTile> { (it.filter as? GalleryFilter.Category)?.key != "camera" }.thenByDescending { it.count },
    )

/** Eine Albumkachel mit Darstellungsart. */
private class AlbumEntry(val key: String, val tile: AlbumTile, val icon: ImageVector, val round: Boolean)

/**
 * Alben wie in der Samsung Galerie (One UI 7): schlanke Kopfleiste mit ⋮, Abschnitt „Alle Alben“ (Kamera und weitere
 * Herkunftsordner), danach Google-Alben, Personen und Weitere (Favoriten, Videos, Archiv). Drei Zoomstufen per Pinch
 * (oder ⋮ → Ansicht): Liste, 2 und 3 Spalten mit hochformatigen Kacheln, Name und Anzahl auf dem Bild.
 * Papierkorb liegt im Menü.
 */
@Composable
fun AlbumsScreen(
    onOpenFilter: (GalleryFilter) -> Unit,
    viewModel: AlbumsViewModel = hiltViewModel(),
) {
    val overview by viewModel.state.collectAsStateWithLifecycle()
    val columns by viewModel.columns.collectAsStateWithLifecycle()
    val colors = OneUi.colors
    val categories = remember(overview.categories) { sortCategories(overview.categories) }
    val more = listOf(
        AlbumTile(overview.favorites.title.ifBlank { stringResource(R.string.album_favorites) }, overview.favorites.count, overview.favorites.cover, overview.favorites.filter),
        AlbumTile(overview.videos.title.ifBlank { stringResource(R.string.album_videos) }, overview.videos.count, overview.videos.cover, overview.videos.filter),
        AlbumTile(overview.archive.title.ifBlank { stringResource(R.string.album_archive) }, overview.archive.count, overview.archive.cover, overview.archive.filter),
    )
    val sections = buildList {
        add(stringResource(R.string.albums_section_all) to categories.map { AlbumEntry("c:" + it.filter.encode(), it, Icons.Filled.Collections, false) })
        if (overview.googleAlbums.isNotEmpty()) {
            add(stringResource(R.string.albums_section_google) to overview.googleAlbums.map { AlbumEntry("g:" + it.filter.encode(), it, Icons.Filled.Collections, false) })
        }
        if (overview.people.isNotEmpty()) {
            add(stringResource(R.string.albums_section_people) to overview.people.map { AlbumEntry("p:" + it.filter.encode(), it, Icons.Filled.Person, true) })
        }
        add(
            stringResource(R.string.albums_section_more) to more.map { tile ->
                val icon = when (tile.filter) {
                    GalleryFilter.Favorites -> Icons.Filled.Favorite
                    GalleryFilter.Videos -> Icons.Filled.Videocam
                    else -> Icons.Filled.Archive
                }
                AlbumEntry("s:" + tile.filter.encode(), tile, icon, false)
            },
        )
    }
    val shownColumns = columns.coerceIn(MIN_ALBUM_COLUMNS, MAX_ALBUM_COLUMNS)
    val currentColumns by rememberUpdatedState(shownColumns)
    val zoom = rememberPinchZoomState(shownColumns)
    PinchZoomSettle(zoom, shownColumns)
    val bottomPadding = LocalBottomBarPadding.current

    Column(Modifier.fillMaxSize().background(colors.galleryBackground)) {
        // Ohne Kopfleiste: Inhalt direkt unter der Statusleiste; Ansicht per Pinch (oder in den Einstellungen)
        OneUiStatusBarSpace(background = colors.galleryBackground)
        LazyVerticalGrid(
            columns = GridCells.Fixed(shownColumns),
            modifier = Modifier
                .weight(1f)
                .fillMaxWidth()
                .clipToBounds()
                // Stufenloser Pinch wie in der Samsung Galerie: Spreizen = weniger Spalten (bis zur Liste),
                // Zusammenziehen = mehr; beim Loslassen weiches Einrasten
                .pinchZoomGesture(
                    state = zoom,
                    columns = shownColumns,
                    levels = AlbumLevels,
                    onStep = { step ->
                        val next = (currentColumns + step).coerceIn(MIN_ALBUM_COLUMNS, MAX_ALBUM_COLUMNS)
                        if (next != currentColumns) viewModel.setColumns(next)
                    },
                )
                .pinchZoomLayer(zoom, shownColumns),
            contentPadding = PaddingValues(start = GridSidePadding, end = GridSidePadding, bottom = bottomPadding + 12.dp),
            horizontalArrangement = Arrangement.spacedBy(GridSidePadding),
            verticalArrangement = Arrangement.spacedBy(if (shownColumns == 1) 20.dp else GridSidePadding),
        ) {
            sections.forEach { (title, entries) ->
                item(key = "h:$title", span = { GridItemSpan(maxLineSpan) }, contentType = "header") { AlbumSectionTitle(title) }
                items(entries, key = { it.key }, contentType = { if (shownColumns == 1) "row" else "tile" }) { entry ->
                    if (shownColumns == 1) {
                        AlbumListRow(entry, onClick = { onOpenFilter(entry.tile.filter) })
                    } else {
                        AlbumGridTile(entry, large = shownColumns == 2, onClick = { onOpenFilter(entry.tile.filter) })
                    }
                }
            }
        }
    }
}

/** Abschnittstitel wie „Alle Alben“: fett, linksbündig. */
@Composable
private fun AlbumSectionTitle(text: String) {
    Text(
        text,
        style = OneUiText.AlbumSection,
        color = OneUi.colors.onBackground,
        modifier = Modifier
            .fillMaxWidth()
            .padding(start = 2.dp, top = 18.dp, bottom = 6.dp)
            .semantics { heading() },
    )
}

/** Cover oder Platzhalter-Symbol. */
@Composable
private fun AlbumCover(entry: AlbumEntry, iconSize: Dp, modifier: Modifier = Modifier) {
    val colors = OneUi.colors
    Box(modifier.background(colors.placeholder), contentAlignment = Alignment.Center) {
        val cover = entry.tile.cover
        if (cover != null) {
            AsyncImage(
                model = cover,
                contentDescription = null,
                contentScale = ContentScale.Crop,
                modifier = Modifier.fillMaxSize(),
            )
        } else {
            Icon(entry.icon, contentDescription = null, tint = colors.secondary, modifier = Modifier.size(iconSize))
        }
    }
}

/** Listenansicht: abgerundetes Quadrat-Cover links (Personen rund), rechts Name groß und Anzahl grau darunter. */
@Composable
private fun AlbumListRow(entry: AlbumEntry, onClick: () -> Unit) {
    val colors = OneUi.colors
    Row(
        Modifier
            .fillMaxWidth()
            .clip(RoundedCornerShape(14.dp))
            .clickable(role = Role.Button, onClick = onClick),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        AlbumCover(
            entry,
            iconSize = 28.dp,
            modifier = Modifier
                .size(64.dp)
                .clip(if (entry.round) CircleShape else RoundedCornerShape(12.dp)),
        )
        Column(Modifier.weight(1f).padding(start = 14.dp, end = 8.dp)) {
            Text(
                entry.tile.title,
                fontSize = 19.sp,
                lineHeight = 24.sp,
                color = colors.onBackground,
                maxLines = 1,
                overflow = TextOverflow.Ellipsis,
            )
            Text(
                formatCount(entry.tile.count),
                fontSize = 14.sp,
                lineHeight = 18.sp,
                color = colors.secondary,
                modifier = Modifier.padding(top = 4.dp),
            )
        }
    }
}

/**
 * Rasteransicht: hochformatige Kachel mit runden Ecken; Name und Anzahl mittig unten auf dem Bild über einem
 * dunklen Verlauf (wie die Samsung Galerie). Personen ohne Cover zeigen ein Symbol.
 */
@Composable
private fun AlbumGridTile(entry: AlbumEntry, large: Boolean, onClick: () -> Unit) {
    val shape = RoundedCornerShape(OneUiDimens.AlbumRadius)
    Box(
        Modifier
            .fillMaxWidth()
            .aspectRatio(ALBUM_TILE_RATIO)
            .clip(shape)
            .clickable(role = Role.Button, onClick = onClick),
    ) {
        AlbumCover(entry, iconSize = if (large) 44.dp else 36.dp, modifier = Modifier.fillMaxSize())
        Box(
            Modifier
                .align(Alignment.BottomCenter)
                .fillMaxWidth()
                .fillMaxHeight(0.45f)
                .background(Brush.verticalGradient(listOf(Color.Transparent, Color(0x99000000)))),
        )
        Column(
            Modifier
                .align(Alignment.BottomCenter)
                .fillMaxWidth()
                .padding(start = 8.dp, end = 8.dp, bottom = if (large) 12.dp else 9.dp),
            horizontalAlignment = Alignment.CenterHorizontally,
        ) {
            Text(
                entry.tile.title,
                color = Color.White,
                fontSize = if (large) 17.sp else 15.sp,
                lineHeight = if (large) 22.sp else 20.sp,
                fontWeight = FontWeight.Medium,
                maxLines = 1,
                overflow = TextOverflow.Ellipsis,
                textAlign = TextAlign.Center,
                style = LocalTextStyle.current.copy(shadow = Shadow(Color(0x66000000), Offset(0f, 1f), 4f)),
            )
            Text(
                formatCount(entry.tile.count),
                color = Color(0xD9FFFFFF),
                fontSize = if (large) 14.sp else 13.sp,
                lineHeight = 17.sp,
                textAlign = TextAlign.Center,
                modifier = Modifier.padding(top = 2.dp),
            )
        }
    }
}

/** Inhalt eines Albums/einer Kategorie/Person/Favoriten/Videos/Archivs mit Pinch-Zoom und Auswahl. */
@Composable
fun AlbumDetailScreen(
    onBack: () -> Unit,
    onOpenViewer: (filter: GalleryFilter, key: String, indexHint: Int) -> Unit,
    lastViewedKey: String? = null,
    onLastViewedHandled: () -> Unit = {},
    /** false = Hauptziel der unteren Leiste (Videos, Favoriten): keine Zurück-Taste in der Kopfzeile. */
    showBack: Boolean = true,
    viewModel: AlbumDetailViewModel = hiltViewModel(),
) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val entriesFlow = remember(viewModel) {
        viewModel.items.map { data -> data.map<GalleryItem, TimelineEntry> { item -> TimelineEntry.Media(item) } }
    }
    val entries = entriesFlow.collectAsLazyPagingItems()
    val snackbar = remember { SnackbarHostState() }
    UiEventHandler(viewModel.events, snackbar, viewModel::onSystemRequestResult, { key -> onOpenViewer(GalleryFilter.Single(key), key, -1) })
    val colors = OneUi.colors
    val selection = state.selection
    val selectMode = state.selectMode
    BackHandler(enabled = selectMode) { viewModel.clearSelection() }
    val headerState = rememberOneUiHeaderState()
    val gridState = rememberLazyGridState()
    var columns by rememberSaveable { mutableStateOf(4) }
    var confirmTrash by remember { mutableStateOf(false) }
    // Unten Platz für die schwebende Auswahlleiste bzw. die Navigationsleiste des Systems
    val bottomInset = maxOf(LocalBottomBarPadding.current, WindowInsets.navigationBars.asPaddingValues().calculateBottomPadding())

    val labelShare = stringResource(R.string.action_share)
    val labelDelete = stringResource(R.string.action_delete)
    val labelMore = stringResource(R.string.action_more)
    val labelFavorite = stringResource(R.string.action_favorite)
    val labelUnfavorite = stringResource(R.string.action_unfavorite)
    val inArchive = state.filter == GalleryFilter.Archive
    val labelArchive = stringResource(if (inArchive) R.string.action_unarchive else R.string.action_archive)
    val labelSave = stringResource(R.string.action_save_to_device)
    val hasSelection = selection.active
    val allFavorite = selection.allFavorite
    val busy = state.busy
    val barActions = remember(selectMode, hasSelection, allFavorite, busy, labelShare, labelDelete, labelMore, labelFavorite, labelUnfavorite, labelArchive, labelSave) {
        if (!selectMode) {
            null
        } else {
            val enabled = hasSelection && !busy
            listOf(
                BarAction(Icons.Outlined.Share, labelShare, enabled = enabled, onClick = { viewModel.shareSelected() }),
                BarAction(Icons.Outlined.Delete, labelDelete, enabled = enabled, onClick = { confirmTrash = true }),
                BarAction(
                    Icons.Filled.MoreVert,
                    labelMore,
                    enabled = enabled,
                    menu = listOf(
                        BarMenuItem(if (allFavorite) labelUnfavorite else labelFavorite) { viewModel.favoriteSelected(!allFavorite) },
                        BarMenuItem(labelArchive) { viewModel.archiveSelected() },
                        BarMenuItem(labelSave) { viewModel.saveSelectedToDevice() },
                    ),
                ),
            )
        }
    }
    PublishSelectionBar(barActions)

    val baseTitle = state.title ?: when (state.filter) {
        GalleryFilter.Favorites -> stringResource(R.string.album_favorites)
        GalleryFilter.Videos -> stringResource(R.string.album_videos)
        GalleryFilter.Archive -> stringResource(R.string.album_archive)
        else -> stringResource(R.string.nav_albums)
    }
    val title = when {
        !selectMode -> baseTitle
        selection.count == 0 -> stringResource(R.string.select_items)
        else -> pluralString(R.plurals.selected_count, selection.count, selection.count)
    }
    val subtitle = if (selectMode) null else pluralString(R.plurals.count_items, state.count, formatCount(state.count))

    OneUiPage(
        title = title,
        compactTitle = title,
        subtitle = subtitle,
        onBack = if (selectMode || !showBack) null else onBack,
        background = colors.galleryBackground,
        headerState = headerState,
        navigation = if (selectMode) {
            {
                SelectAllToggle(
                    allSelected = state.count > 0 && selection.count >= state.count,
                    onToggle = { if (selection.count >= state.count) viewModel.deselectAll() else viewModel.selectAll() },
                )
            }
        } else {
            null
        },
        actions = {
            if (!selectMode) {
                OneUiOverflowMenu(
                    items = listOf(BarMenuItem(stringResource(R.string.action_select)) { viewModel.startSelection() }),
                    contentDescription = stringResource(R.string.cd_more_options),
                )
            }
        },
    ) {
        if (entries.itemCount == 0 && entries.loadState.refresh is androidx.paging.LoadState.NotLoading) {
            OneUiEmptyState(
                icon = Icons.Filled.Collections,
                title = stringResource(R.string.album_empty),
                modifier = Modifier.align(Alignment.Center),
            )
        } else {
            PinchZoomGrid(
                entries = entries,
                columns = columns,
                selection = selection,
                selectionMode = selectMode,
                gridState = gridState,
                headerLabel = { "" },
                onOpen = { item, index -> onOpenViewer(state.filter, item.key, index) },
                onToggle = viewModel::toggleSelection,
                onSelectItems = viewModel::select,
                onPinchStep = { direction -> columns = (columns + direction).coerceIn(2, 4) },
                modifier = Modifier.fillMaxSize(),
                contentPadding = PaddingValues(bottom = 8.dp + bottomInset),
                lastViewedKey = lastViewedKey,
                positionOf = viewModel::positionOf,
                onLastViewedHandled = onLastViewedHandled,
            )
        }
        if (busy) {
            LinearProgressIndicator(Modifier.fillMaxWidth().align(Alignment.TopCenter), color = colors.control, trackColor = colors.divider)
        }
        SnackbarHost(snackbar, Modifier.align(Alignment.BottomCenter).padding(bottom = bottomInset))
    }

    ShareDialogs(viewModel.actions)
    if (confirmTrash) {
        ConfirmTrashDialog(
            count = selection.count,
            onConfirm = {
                confirmTrash = false
                viewModel.trashSelected()
            },
            onDismiss = { confirmTrash = false },
        )
    }
}
