package com.lumamedien.polder.ui.navigation

import androidx.activity.compose.BackHandler
import androidx.compose.animation.AnimatedVisibility
import androidx.compose.animation.slideInVertically
import androidx.compose.animation.slideOutVertically
import androidx.compose.animation.fadeIn
import androidx.compose.animation.fadeOut
import androidx.compose.animation.core.tween
import androidx.compose.animation.scaleIn
import androidx.compose.animation.scaleOut
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.WindowInsetsSides
import androidx.compose.foundation.layout.displayCutout
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.navigationBars
import androidx.compose.foundation.layout.only
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.union
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.ui.Alignment
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.unit.dp
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.hilt.navigation.compose.hiltViewModel
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LifecycleEventEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.navigation.NavDestination
import androidx.navigation.NavDestination.Companion.hasRoute
import androidx.navigation.NavDestination.Companion.hierarchy
import androidx.navigation.NavGraph.Companion.findStartDestination
import androidx.navigation.NavHostController
import androidx.navigation.compose.NavHost
import androidx.navigation.compose.composable
import androidx.navigation.compose.currentBackStackEntryAsState
import androidx.navigation.compose.rememberNavController
import com.lumamedien.polder.data.model.GalleryFilter
import com.lumamedien.polder.ui.albums.AlbumDetailScreen
import com.lumamedien.polder.ui.albums.AlbumsScreen
import com.lumamedien.polder.ui.backup.BackupStatusScreen
import com.lumamedien.polder.ui.common.FreeUpHost
import com.lumamedien.polder.ui.backups.BackupBrowserScreen
import com.lumamedien.polder.ui.files.FileViewerScreen
import com.lumamedien.polder.ui.files.FilesScreen
import com.lumamedien.polder.ui.files.InvitationsScreen
import com.lumamedien.polder.ui.files.MenuBadgeViewModel
import com.lumamedien.polder.ui.files.PairDeviceScreen
import com.lumamedien.polder.ui.files.WorkspaceDetailScreen
import com.lumamedien.polder.ui.files.WorkspacesScreen
import com.lumamedien.polder.ui.menu.MenuSheet
import com.lumamedien.polder.ui.oneui.BottomBarController
import com.lumamedien.polder.ui.oneui.FloatingBarGap
import com.lumamedien.polder.ui.oneui.FloatingBarHeight
import com.lumamedien.polder.ui.oneui.LocalBottomBarPadding
import com.lumamedien.polder.ui.oneui.LocalBottomBarController
import com.lumamedien.polder.ui.oneui.OneUi
import com.lumamedien.polder.ui.oneui.OneUiBottomTabs
import com.lumamedien.polder.ui.oneui.OneUiSelectionBar
import com.lumamedien.polder.ui.oneui.OneUiTab
import com.lumamedien.polder.ui.sessions.SessionsScreen
import com.lumamedien.polder.ui.settings.SettingsScreen
import com.lumamedien.polder.ui.start.BlockedScreen
import com.lumamedien.polder.ui.start.LoadingScreen
import com.lumamedien.polder.ui.start.LoginScreen
import com.lumamedien.polder.ui.start.ManageMediaRequiredScreen
import com.lumamedien.polder.ui.start.PendingScreen
import com.lumamedien.polder.ui.start.PermissionScreen
import com.lumamedien.polder.ui.start.StartDestination
import com.lumamedien.polder.ui.start.StartViewModel
import com.lumamedien.polder.ui.timeline.TimelineScreen
import com.lumamedien.polder.ui.trash.TrashScreen
import com.lumamedien.polder.ui.viewer.ViewerScreen

/** Wurzel: Anmeldezustand entscheidet über Login / Warten / Gesperrt / Berechtigungen / „Medien verwalten“ / Hauptbereich. */
@Composable
fun PolderRoot(
    openBackupStatus: Boolean = false,
    onOpenBackupStatusHandled: () -> Unit = {},
    startViewModel: StartViewModel = hiltViewModel(),
) {
    val state by startViewModel.state.collectAsStateWithLifecycle()
    val context = LocalContext.current
    // „Medien verwalten“ bei jedem Start/Zurückkehren neu prüfen (Sperre bis erteilt; auch nachträglich entzogen)
    LifecycleEventEffect(Lifecycle.Event.ON_RESUME) { startViewModel.refreshManageMedia() }
    // Benachrichtigung angetippt, aber nicht angemeldet: normal starten und die Anfrage verwerfen
    LaunchedEffect(openBackupStatus, state.destination) {
        if (openBackupStatus && state.destination in listOf(StartDestination.LOGIN, StartDestination.PENDING, StartDestination.BLOCKED)) {
            onOpenBackupStatusHandled()
        }
    }
    when (state.destination) {
        StartDestination.LOADING -> LoadingScreen()
        StartDestination.LOGIN -> LoginScreen(
            state = state,
            onConnect = startViewModel::connect,
            onPassword = startViewModel::signInWithPassword,
            onRegister = startViewModel::register,
            onGoogle = { startViewModel.signIn(context) },
            onChangeServer = startViewModel::changeServer,
            onDismissError = startViewModel::dismissError,
        )
        StartDestination.PENDING -> PendingScreen(
            state = state,
            onRecheck = { startViewModel.recheck(context) },
            onOtherAccount = startViewModel::backToLogin,
        )
        StartDestination.BLOCKED -> BlockedScreen(state = state, onOtherAccount = startViewModel::backToLogin)
        StartDestination.PERMISSIONS -> PermissionScreen(onDone = startViewModel::onPermissionsHandled)
        // Blockiert alles außer Abmelden, bis die Berechtigung erteilt ist (Prüfung in onResume)
        StartDestination.MANAGE_MEDIA_REQUIRED -> ManageMediaRequiredScreen(
            busy = state.busy,
            onLogout = startViewModel::logout,
        )
        // Abmelden liegt in den Einstellungen (SettingsViewModel)
        StartDestination.MAIN -> MainNavHost(openBackupStatus, onOpenBackupStatusHandled)
    }
}

/** Gehört das Ziel zum Tab [route]? */
private fun NavDestination.isTab(tab: OneUiTab): Boolean = when (tab) {
    OneUiTab.PICTURES -> hasRoute(Route.Timeline::class)
    OneUiTab.VIDEOS -> hasRoute(Route.Videos::class)
    OneUiTab.ALBUMS -> hasRoute(Route.Albums::class)
    OneUiTab.FAVORITES -> hasRoute(Route.Favorites::class)
    OneUiTab.FILES -> hasRoute(Route.Files::class)
    OneUiTab.MENU -> false
}

/** Seite eines Tabs (Menü hat keine eigene Seite, es öffnet das Menü-Blatt). */
private fun OneUiTab.route(): Route? = when (this) {
    OneUiTab.PICTURES -> Route.Timeline
    OneUiTab.VIDEOS -> Route.Videos(VIDEOS_FILTER)
    OneUiTab.ALBUMS -> Route.Albums
    OneUiTab.FAVORITES -> Route.Favorites(FAVORITES_FILTER)
    OneUiTab.FILES -> Route.Files
    OneUiTab.MENU -> null
}

private fun NavHostController.switchTab(route: Route) {
    navigate(route) {
        popUpTo(graph.findStartDestination().id) { saveState = true }
        launchSingleTop = true
        restoreState = true
    }
}

/**
 * Zurück-Geste auf einem Hauptziel ≠ Bilder. Wird vor den Handlern des Bildschirms registriert (diese haben Vorrang,
 * z. B. Auswahlmodus) und nach dem Zurück-Handler des NavHost (dieser hat den geringsten Vorrang).
 */
@Composable
private fun TabBackHandler(onBack: () -> Unit) {
    BackHandler(enabled = true, onBack = onBack)
}

/** Sanfte Übergänge: Überblenden mit leichtem Skalieren, keine harten Slides. */
private const val FADE_IN_MS = 220
private const val FADE_OUT_MS = 160

/** Schlüssel im SavedStateHandle des Rasters: zuletzt in der Einzelansicht gezeigtes Medium. */
private const val LAST_VIEWED_KEY = "last_viewed_key"

/**
 * Hauptbereich wie in der Samsung Galerie (One UI 7): unten eine schwebende Pille (Bilder · Alben · Menü), hinter der
 * der Inhalt durchscrollt; bei Mehrfachauswahl zeigt dieselbe Pille die Aktionen. „Menü“ öffnet ein Blatt über dem
 * aktuellen Tab. Die Pille fährt weich ein und aus (Einzelansicht, Unterseiten).
 */
@Composable
fun MainNavHost(openBackupStatus: Boolean = false, onOpenBackupStatusHandled: () -> Unit = {}) {
    val nav = rememberNavController()
    val backStack by nav.currentBackStackEntryAsState()
    val destination = backStack?.destination
    val selectedTab: OneUiTab? = OneUiTab.entries.firstOrNull { tab ->
        tab.route() != null && destination?.hierarchy?.any { it.isTab(tab) } == true
    }
    val bottomBar = remember { BottomBarController() }
    // Zähler offener Einladungen im Menü (beim Start und bei jedem Öffnen des Menüs neu geladen)
    val badge: MenuBadgeViewModel = hiltViewModel()
    val invitationCount by badge.invitationCount.collectAsStateWithLifecycle()
    // Aktive Module des Servers (Verwaltung → Module): nicht aktivierte Bereiche blenden Tabs und Menüeinträge aus
    val modules by badge.modules.collectAsStateWithLifecycle()
    // Startziel nur beim ersten Aufbau festlegen (ein Wechsel würde den Rückstapel zurücksetzen)
    val startRoute: Route = remember { if (modules.photos || !modules.drive) Route.Timeline else Route.Files }
    val colors = OneUi.colors
    val density = LocalDensity.current
    var lastTab by remember { mutableStateOf(OneUiTab.PICTURES) }
    var menuOpen by rememberSaveable { mutableStateOf(false) }
    LaunchedEffect(selectedTab) {
        if (selectedTab != null) lastTab = selectedTab
    }
    // Wird „Fotos“ abgeschaltet, während ein Foto-Tab offen ist: zu „Dateien“ (falls aktiv) wechseln
    LaunchedEffect(modules.photos, modules.drive) {
        val onPhotoTab = selectedTab == OneUiTab.PICTURES || selectedTab == OneUiTab.VIDEOS ||
            selectedTab == OneUiTab.ALBUMS || selectedTab == OneUiTab.FAVORITES
        if (!modules.photos && onPhotoTab && modules.drive) nav.switchTab(Route.Files)
        if (!modules.drive && selectedTab == OneUiTab.FILES && modules.photos) nav.switchTab(Route.Timeline)
    }
    // Beim Start und beim Öffnen/Schließen des Menüs die offenen Einladungen neu zählen
    LaunchedEffect(menuOpen) {
        badge.refresh()
    }
    // Querformat: Display-Ausschnitt und seitliche Navigationsleiste dürfen Inhalt und Schnell-Scrollleiste nicht verdecken
    val sideInsets = WindowInsets.displayCutout.union(WindowInsets.navigationBars).only(WindowInsetsSides.Horizontal)
    val actions = bottomBar.selectionActions
    val barVisible = actions != null || selectedTab != null
    // Platz unter dem Inhalt: Pille + Abstand + Systemleiste (Inhalt scrollt hinter der halbtransparenten Pille durch)
    val navInset = with(density) { WindowInsets.navigationBars.getBottom(this).toDp() }
    val bottomPadding = if (barVisible) FloatingBarHeight + FloatingBarGap * 2 + navInset else 0.dp
    // Aus der Sicherungs-Benachrichtigung: Sicherungsseite öffnen (einmal, dann verbraucht)
    LaunchedEffect(openBackupStatus) {
        if (openBackupStatus) {
            menuOpen = false
            if (nav.currentDestination?.hasRoute(Route.BackupStatus::class) != true) {
                nav.navigate(Route.BackupStatus) { launchSingleTop = true }
            }
            onOpenBackupStatusHandled()
        }
    }
    val openFilter: (GalleryFilter) -> Unit = { filter ->
        when (filter) {
            GalleryFilter.Trash -> nav.navigate(Route.Trash)
            // Videos und Favoriten sind Hauptziele der unteren Leiste (Zustand je Tab bleibt erhalten)
            GalleryFilter.Videos -> nav.switchTab(Route.Videos(VIDEOS_FILTER))
            GalleryFilter.Favorites -> nav.switchTab(Route.Favorites(FAVORITES_FILTER))
            else -> nav.navigate(Route.AlbumDetail(filter))
        }
    }
    // Zurück-Geste auf einem Hauptziel ≠ Bilder springt zu Bilder (Zustand des Tabs bleibt erhalten)
    val toPictures: () -> Unit = { nav.switchTab(Route.Timeline) }

    CompositionLocalProvider(
        LocalBottomBarController provides bottomBar,
        LocalBottomBarPadding provides bottomPadding,
    ) {
        Box(Modifier.fillMaxSize().background(colors.galleryBackground)) {
            NavHost(
                navController = nav,
                startDestination = startRoute,
                modifier = Modifier.fillMaxSize(),
                enterTransition = { fadeIn(tween(FADE_IN_MS)) + scaleIn(initialScale = 0.96f, animationSpec = tween(FADE_IN_MS)) },
                exitTransition = { fadeOut(tween(FADE_OUT_MS)) },
                popEnterTransition = { fadeIn(tween(FADE_IN_MS)) },
                popExitTransition = { fadeOut(tween(FADE_OUT_MS)) + scaleOut(targetScale = 0.96f, animationSpec = tween(FADE_OUT_MS)) },
            ) {
                composable<Route.Timeline> { entry ->
                    val lastViewed by entry.savedStateHandle.getStateFlow<String?>(LAST_VIEWED_KEY, null).collectAsStateWithLifecycle()
                    Box(Modifier.fillMaxSize().windowInsetsPadding(sideInsets)) {
                        TimelineScreen(
                            onOpenViewer = { key, index -> nav.navigate(Route.Viewer(GalleryFilter.Timeline, key, index)) },
                            onOpenBackupStatus = { nav.navigate(Route.BackupStatus) },
                            lastViewedKey = lastViewed,
                            onLastViewedHandled = { entry.savedStateHandle[LAST_VIEWED_KEY] = null },
                        )
                    }
                }
                composable<Route.Albums> {
                    TabBackHandler(toPictures)
                    Box(Modifier.fillMaxSize().windowInsetsPadding(sideInsets)) {
                        AlbumsScreen(onOpenFilter = openFilter)
                    }
                }
                composable<Route.Videos> { entry ->
                    TabBackHandler(toPictures)
                    val lastViewed by entry.savedStateHandle.getStateFlow<String?>(LAST_VIEWED_KEY, null).collectAsStateWithLifecycle()
                    Box(Modifier.fillMaxSize().windowInsetsPadding(sideInsets)) {
                        AlbumDetailScreen(
                            onBack = toPictures,
                            showBack = false,
                            onOpenViewer = { filter, key, index -> nav.navigate(Route.Viewer(filter, key, index)) },
                            lastViewedKey = lastViewed,
                            onLastViewedHandled = { entry.savedStateHandle[LAST_VIEWED_KEY] = null },
                        )
                    }
                }
                composable<Route.Favorites> { entry ->
                    TabBackHandler(toPictures)
                    val lastViewed by entry.savedStateHandle.getStateFlow<String?>(LAST_VIEWED_KEY, null).collectAsStateWithLifecycle()
                    Box(Modifier.fillMaxSize().windowInsetsPadding(sideInsets)) {
                        AlbumDetailScreen(
                            onBack = toPictures,
                            showBack = false,
                            onOpenViewer = { filter, key, index -> nav.navigate(Route.Viewer(filter, key, index)) },
                            lastViewedKey = lastViewed,
                            onLastViewedHandled = { entry.savedStateHandle[LAST_VIEWED_KEY] = null },
                        )
                    }
                }
                composable<Route.AlbumDetail> { entry ->
                    val lastViewed by entry.savedStateHandle.getStateFlow<String?>(LAST_VIEWED_KEY, null).collectAsStateWithLifecycle()
                    Box(Modifier.fillMaxSize().windowInsetsPadding(sideInsets)) {
                        AlbumDetailScreen(
                            onBack = { nav.popBackStack() },
                            onOpenViewer = { filter, key, index -> nav.navigate(Route.Viewer(filter, key, index)) },
                            lastViewedKey = lastViewed,
                            onLastViewedHandled = { entry.savedStateHandle[LAST_VIEWED_KEY] = null },
                        )
                    }
                }
                // Raster → Einzelansicht: nur Überblenden (ein Skalieren würde im Hellmodus den hellen Hintergrund durchscheinen lassen)
                composable<Route.Viewer>(
                    enterTransition = { fadeIn(tween(FADE_IN_MS)) },
                    exitTransition = { fadeOut(tween(FADE_OUT_MS)) },
                    popEnterTransition = { fadeIn(tween(FADE_IN_MS)) },
                    popExitTransition = { fadeOut(tween(200)) },
                ) {
                    ViewerScreen(
                        onBack = { nav.popBackStack() },
                        onOpenViewer = { key -> nav.navigate(Route.Viewer(GalleryFilter.Single(key), key)) },
                        onViewed = { key -> nav.previousBackStackEntry?.savedStateHandle?.set(LAST_VIEWED_KEY, key) },
                    )
                }
                composable<Route.Trash> {
                    Box(Modifier.fillMaxSize().windowInsetsPadding(sideInsets)) {
                        TrashScreen(
                            onBack = { nav.popBackStack() },
                            onOpenViewer = { key, index -> nav.navigate(Route.Viewer(GalleryFilter.Trash, key, index)) },
                        )
                    }
                }
                composable<Route.BackupStatus> { Box(Modifier.fillMaxSize().windowInsetsPadding(sideInsets)) { BackupStatusScreen(onBack = { nav.popBackStack() }) } }
                composable<Route.Settings> { Box(Modifier.fillMaxSize().windowInsetsPadding(sideInsets)) { SettingsScreen(onBack = { nav.popBackStack() }) } }
                composable<Route.Sessions> { Box(Modifier.fillMaxSize().windowInsetsPadding(sideInsets)) { SessionsScreen(onBack = { nav.popBackStack() }) } }
                // Hauptziel: keine Zurück-Taste; die Zurück-Geste geht erst Ordner hoch (FilesViewModel), dann zu Bilder
                composable<Route.Files> {
                    Box(Modifier.fillMaxSize().windowInsetsPadding(sideInsets)) {
                        FilesScreen(
                            onBack = toPictures,
                            showBack = false,
                            onOpenWorkspaces = { nav.navigate(Route.Workspaces()) },
                            onShareAsWorkspace = { folder -> nav.navigate(Route.Workspaces(folder.id, folder.name)) },
                            onOpenFile = { route -> nav.navigate(route) },
                        )
                    }
                }
                // Dateiliste → Einzelansicht: nur Überblenden wie bei Medien
                composable<Route.FileViewer>(
                    enterTransition = { fadeIn(tween(FADE_IN_MS)) },
                    exitTransition = { fadeOut(tween(FADE_OUT_MS)) },
                    popEnterTransition = { fadeIn(tween(FADE_IN_MS)) },
                    popExitTransition = { fadeOut(tween(200)) },
                ) {
                    FileViewerScreen(onBack = { nav.popBackStack() })
                }
                composable<Route.Workspaces> {
                    Box(Modifier.fillMaxSize().windowInsetsPadding(sideInsets)) {
                        WorkspacesScreen(
                            onBack = { nav.popBackStack() },
                            onOpenWorkspace = { id -> nav.navigate(Route.WorkspaceDetail(id)) },
                        )
                    }
                }
                composable<Route.WorkspaceDetail> {
                    Box(Modifier.fillMaxSize().windowInsetsPadding(sideInsets)) { WorkspaceDetailScreen(onBack = { nav.popBackStack() }) }
                }
                composable<Route.Invitations> { Box(Modifier.fillMaxSize().windowInsetsPadding(sideInsets)) { InvitationsScreen(onBack = { nav.popBackStack() }) } }
                composable<Route.PairDevice> { Box(Modifier.fillMaxSize().windowInsetsPadding(sideInsets)) { PairDeviceScreen(onBack = { nav.popBackStack() }) } }
                composable<Route.DeviceBackups> { Box(Modifier.fillMaxSize().windowInsetsPadding(sideInsets)) { BackupBrowserScreen(onBack = { nav.popBackStack() }) } }
            }

            // Schwebende Pille über dem Inhalt
            AnimatedVisibility(
                visible = barVisible,
                modifier = Modifier.align(Alignment.BottomCenter),
                enter = slideInVertically(tween(FADE_IN_MS)) { it } + fadeIn(tween(FADE_IN_MS)),
                exit = slideOutVertically(tween(FADE_OUT_MS)) { it } + fadeOut(tween(FADE_OUT_MS)),
            ) {
                if (actions != null) {
                    OneUiSelectionBar(actions)
                } else {
                    OneUiBottomTabs(
                        selected = if (menuOpen) OneUiTab.MENU else selectedTab ?: lastTab,
                        photos = modules.photos,
                        drive = modules.drive,
                        onSelect = { tab ->
                            val route = tab.route()
                            if (route == null) menuOpen = true else nav.switchTab(route)
                        },
                    )
                }
            }

            // „Speicher freigeben“: startet die MediaStore-Anfragen, wenn angestoßen
            FreeUpHost()

            MenuSheet(
                visible = menuOpen,
                onDismiss = { menuOpen = false },
                onOpenFilter = openFilter,
                onOpenTrash = { nav.navigate(Route.Trash) },
                onOpenBackupStatus = { nav.navigate(Route.BackupStatus) },
                onOpenSettings = { nav.navigate(Route.Settings) },
                onOpenSessions = { nav.navigate(Route.Sessions) },
                onOpenInvitations = { nav.navigate(Route.Invitations) },
                onOpenDeviceBackups = { nav.navigate(Route.DeviceBackups) },
                onOpenPairDevice = { nav.navigate(Route.PairDevice) },
                invitationCount = invitationCount,
                modules = modules,
            )
        }
    }
}
