package com.lumamedien.polder.ui.settings

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import androidx.hilt.navigation.compose.hiltViewModel
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LifecycleEventEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.lumamedien.polder.R
import com.lumamedien.polder.core.AppLanguage
import com.lumamedien.polder.data.push.NotificationChannels
import androidx.compose.ui.platform.LocalContext
import com.lumamedien.polder.ui.common.UiEventHandler
import com.lumamedien.polder.ui.common.formatBytes
import com.lumamedien.polder.ui.folders.FolderBackupSection
import com.lumamedien.polder.ui.oneui.DialogAction
import com.lumamedien.polder.ui.oneui.OneUi
import com.lumamedien.polder.ui.oneui.OneUiChoiceRow
import com.lumamedien.polder.ui.oneui.OneUiDialog
import com.lumamedien.polder.ui.oneui.OneUiDivider
import com.lumamedien.polder.ui.oneui.OneUiListRow
import com.lumamedien.polder.ui.oneui.OneUiPage
import com.lumamedien.polder.ui.oneui.OneUiSectionTitle
import com.lumamedien.polder.ui.oneui.OneUiSwitchRow
import com.lumamedien.polder.ui.oneui.RoundedListGroup
import com.lumamedien.polder.ui.start.manageMediaIntent
import com.lumamedien.polder.ui.oneui.OneUiText
import com.lumamedien.polder.ui.oneui.pluralString
import com.lumamedien.polder.data.settings.AppSettings
import com.lumamedien.polder.data.folders.LocalStorage
import com.lumamedien.polder.data.freeup.FreeUpAutoPolicy
import android.content.ActivityNotFoundException
import androidx.compose.material3.Text
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalContext

/** Wählbare Cache-Größen (MB). */
private val CacheSizes = listOf(512, 1024, 2048, 4096, 8192)

@Composable
private fun freeUpLabel(days: Int): String = when {
    days < 0 -> stringResource(R.string.free_up_never)
    days == 0 -> stringResource(R.string.free_up_now_level)
    else -> stringResource(R.string.free_up_days, days)
}

/** Einstellungen im One-UI-Stil: Gruppen mit Schaltern, Auswahldialogen und Konto (Ansichten wählt der Pinch-Zoom). */
@Composable
fun SettingsScreen(onBack: () -> Unit, viewModel: SettingsViewModel = hiltViewModel()) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val colors = OneUi.colors
    val snackbar = remember { SnackbarHostState() }
    UiEventHandler(viewModel.events, snackbar, onSystemRequestResult = {})
    LifecycleEventEffect(Lifecycle.Event.ON_RESUME) { viewModel.refresh() }
    var showFreeUpDialog by remember { mutableStateOf(false) }
    val freeUpStats by viewModel.freeUpStats.collectAsStateWithLifecycle()
    val freeUpLevelStats by viewModel.freeUpLevelStats.collectAsStateWithLifecycle()
    val manageMedia by viewModel.manageMedia.collectAsStateWithLifecycle()
    val context = LocalContext.current
    var showCacheDialog by remember { mutableStateOf(false) }
    var showLanguageDialog by remember { mutableStateOf(false) }
    var confirmLogout by remember { mutableStateOf(false) }
    var confirmRestoreAll by remember { mutableStateOf(false) }
    var confirmClearCache by remember { mutableStateOf(false) }
    val settings = state.settings
    val freeUpHint = if (settings.freeUpPermanent) R.string.free_up_hint else R.string.free_up_hint_trash

    OneUiPage(
        title = stringResource(R.string.settings_title),
        onBack = onBack,
        background = colors.background,
    ) {
        Column(
            Modifier
                .fillMaxSize()
                .verticalScroll(rememberScrollState())
                .padding(horizontal = 16.dp)
                .navigationBarsPadding()
                .padding(bottom = 24.dp),
            verticalArrangement = Arrangement.spacedBy(0.dp),
        ) {
            OneUiSectionTitle(stringResource(R.string.settings_section_backup))
            RoundedListGroup {
                OneUiSwitchRow(
                    title = stringResource(R.string.settings_backup_enabled),
                    checked = settings.backupEnabled,
                    onCheckedChange = viewModel::setBackupEnabled,
                )
                OneUiDivider()
                OneUiSwitchRow(
                    title = stringResource(R.string.settings_wifi_only),
                    subtitle = stringResource(R.string.settings_wifi_only_hint),
                    checked = settings.wifiOnly,
                    onCheckedChange = viewModel::setWifiOnly,
                )
                OneUiDivider()
                OneUiSwitchRow(
                    title = stringResource(R.string.settings_videos_charging),
                    subtitle = stringResource(R.string.settings_videos_charging_hint),
                    checked = settings.videosOnlyWhileCharging,
                    onCheckedChange = viewModel::setVideosOnlyWhileCharging,
                )
            }

            // Ordner sichern: gewählte Ordner (Storage Access Framework) → Cloud „Geräte/<Gerät>/<Ordner>“
            FolderBackupSection(snackbar)

            OneUiSectionTitle(stringResource(R.string.settings_section_storage))
            RoundedListGroup {
                OneUiListRow(
                    title = stringResource(R.string.settings_cache_title),
                    subtitle = stringResource(R.string.settings_cache_value, settings.cacheSizeMb),
                    subtitleColor = colors.accent,
                    onClick = { showCacheDialog = true },
                )
                OneUiDivider()
                OneUiListRow(
                    title = stringResource(R.string.settings_clear_cache),
                    subtitle = stringResource(
                        R.string.settings_usage,
                        formatBytes(state.usage.thumbsBytes),
                        formatBytes(state.usage.imageCacheBytes + state.usage.videoCacheBytes),
                    ),
                    titleColor = colors.accent,
                    onClick = { confirmClearCache = true },
                )
                OneUiDivider()
                OneUiSwitchRow(
                    title = stringResource(R.string.delete_local_permanent),
                    subtitle = stringResource(R.string.delete_local_permanent_hint),
                    checked = settings.deleteLocalPermanent,
                    onCheckedChange = viewModel::setDeleteLocalPermanent,
                )
            }

            OneUiSectionTitle(stringResource(R.string.free_up_section))
            RoundedListGroup {
                OneUiListRow(
                    title = stringResource(R.string.free_up_title),
                    subtitle = freeUpLabel(settings.freeUpAfterDays),
                    subtitleColor = colors.accent,
                    onClick = {
                        viewModel.loadFreeUpLevelStats()
                        showFreeUpDialog = true
                    },
                )
                if (settings.freeUpAfterDays != AppSettings.FREE_UP_NEVER) {
                    OneUiDivider()
                    OneUiSwitchRow(
                        title = stringResource(R.string.free_up_favorites),
                        subtitle = stringResource(R.string.free_up_favorites_hint),
                        checked = settings.freeUpFavorites,
                        onCheckedChange = viewModel::setFreeUpFavorites,
                    )
                    OneUiDivider()
                    OneUiSwitchRow(
                        title = stringResource(R.string.free_up_permanent),
                        subtitle = stringResource(R.string.free_up_permanent_hint),
                        checked = settings.freeUpPermanent,
                        onCheckedChange = viewModel::setFreeUpPermanent,
                    )
                    OneUiDivider()
                    // Automatisch (ohne Rückfrage, auch im Hintergrund) nur mit „Zugriff auf alle Dateien“ + endgültig
                    val autoStatus = FreeUpAutoPolicy.status(settings.freeUpPermanent, settings.freeUpPermanentAsk, state.allFilesAccess)
                    OneUiListRow(
                        title = stringResource(R.string.free_up_auto),
                        subtitle = stringResource(
                            when (autoStatus) {
                                FreeUpAutoPolicy.Status.ACTIVE -> R.string.free_up_auto_active
                                FreeUpAutoPolicy.Status.NEEDS_ALL_FILES -> R.string.free_up_auto_needs_all_files
                                FreeUpAutoPolicy.Status.NEEDS_PERMANENT -> R.string.free_up_auto_needs_permanent
                                FreeUpAutoPolicy.Status.NEEDS_BOTH -> R.string.free_up_auto_needs_both
                            },
                        ),
                        subtitleColor = if (autoStatus == FreeUpAutoPolicy.Status.ACTIVE) colors.accent else Color.Unspecified,
                        onClick = { LocalStorage.openAllFilesAccessSettings(context) },
                    )
                    OneUiDivider()
                    val stats = freeUpStats
                    val available = stats != null && stats.itemCount > 0
                    OneUiListRow(
                        title = stringResource(R.string.free_up_run),
                        subtitle = if (available) {
                            pluralString(R.plurals.free_up_available, stats!!.itemCount, stats.itemCount, formatBytes(stats.totalBytes))
                        } else {
                            stringResource(R.string.free_up_nothing)
                        },
                        titleColor = if (available) colors.accent else Color.Unspecified,
                        enabled = available,
                        onClick = viewModel::freeUpNow,
                    )
                    val manageIntent = manageMediaIntent(context)
                    if (manageIntent != null && !manageMedia) {
                        OneUiDivider()
                        OneUiListRow(
                            title = stringResource(R.string.free_up_manage_media),
                            subtitle = stringResource(R.string.free_up_manage_media_hint),
                            onClick = {
                                try {
                                    context.startActivity(manageIntent)
                                } catch (_: ActivityNotFoundException) {
                                    // keine Einstellungs-App
                                }
                            },
                        )
                    }
                }
            }
            Text(
                stringResource(freeUpHint),
                style = OneUiText.ListSecondary,
                color = colors.secondary,
                modifier = Modifier.padding(start = 20.dp, end = 20.dp, top = 8.dp),
            )

            OneUiSectionTitle(stringResource(R.string.settings_section_restore))
            RoundedListGroup {
                OneUiListRow(
                    title = stringResource(R.string.settings_restore_all),
                    subtitle = stringResource(R.string.settings_restore_all_hint),
                    enabled = !state.busy,
                    trailing = if (state.busy) {
                        { CircularProgressIndicator(Modifier.size(22.dp), strokeWidth = 2.dp) }
                    } else {
                        null
                    },
                    onClick = { confirmRestoreAll = true },
                )
                OneUiDivider()
                OneUiListRow(
                    title = stringResource(R.string.settings_all_files),
                    subtitle = stringResource(if (state.allFilesAccess) R.string.settings_all_files_on else R.string.settings_all_files_off),
                    subtitleColor = colors.accent,
                    onClick = viewModel::requestAllFilesAccess,
                )
            }

            OneUiSectionTitle(stringResource(R.string.settings_section_language))
            RoundedListGroup {
                val appContext = LocalContext.current
                val choice = AppLanguage.choice(appContext)
                OneUiListRow(
                    title = stringResource(R.string.settings_language),
                    subtitle = languageLabel(choice),
                    subtitleColor = colors.accent,
                    onClick = { showLanguageDialog = true },
                )
                // Vorschlag aus dem Konto auf dem Server – nur ohne eigene Wahl und wenn sie abweicht
                val suggested = AppLanguage.fromServer(state.user?.locale)
                if (suggested != null && !AppLanguage.isExplicit(appContext) && suggested != AppLanguage.effective(appContext)) {
                    OneUiDivider()
                    OneUiListRow(
                        title = stringResource(R.string.settings_language_account, languageLabel(suggested)),
                        titleColor = colors.accent,
                        onClick = { applyLanguage(appContext, suggested) },
                    )
                }
            }

            OneUiSectionTitle(stringResource(R.string.settings_section_account))
            RoundedListGroup {
                val user = state.user
                if (user != null) {
                    OneUiListRow(
                        title = user.displayName?.takeIf { it.isNotBlank() } ?: user.email,
                        subtitle = if (user.displayName.isNullOrBlank()) null else user.email,
                    )
                    OneUiDivider()
                }
                OneUiListRow(
                    title = stringResource(R.string.settings_push),
                    subtitle = stringResource(if (state.pushEnabled) R.string.settings_push_on else R.string.settings_push_off),
                )
                OneUiDivider()
                OneUiListRow(
                    title = stringResource(R.string.logout),
                    titleColor = colors.danger,
                    onClick = { confirmLogout = true },
                )
            }
        }
        SnackbarHost(snackbar, Modifier.align(Alignment.BottomCenter).navigationBarsPadding())
    }

    if (confirmRestoreAll) {
        OneUiDialog(
            title = stringResource(R.string.restore_all_confirm_title),
            message = stringResource(R.string.restore_all_confirm_text),
            onDismissRequest = { confirmRestoreAll = false },
            actions = listOf(
                DialogAction(stringResource(R.string.cancel), { confirmRestoreAll = false }),
                DialogAction(stringResource(R.string.restore_all_confirm_action), { confirmRestoreAll = false; viewModel.restoreAll() }, emphasized = true),
            ),
        )
    }
    if (confirmClearCache) {
        OneUiDialog(
            title = stringResource(R.string.clear_cache_confirm_title),
            message = stringResource(R.string.clear_cache_confirm_text),
            onDismissRequest = { confirmClearCache = false },
            actions = listOf(
                DialogAction(stringResource(R.string.cancel), { confirmClearCache = false }),
                DialogAction(stringResource(R.string.clear_cache_confirm_action), { confirmClearCache = false; viewModel.clearCache() }, destructive = true),
            ),
        )
    }
    if (showFreeUpDialog) {
        OneUiDialog(
            title = stringResource(R.string.free_up_title),
            message = stringResource(freeUpHint),
            onDismissRequest = { showFreeUpDialog = false },
            actions = listOf(DialogAction(stringResource(R.string.cancel), { showFreeUpDialog = false })),
            content = {
                AppSettings.FREE_UP_LEVELS.forEach { days ->
                    OneUiChoiceRow(
                        label = freeUpLabel(days),
                        trailing = freeUpLevelStats[days]?.let { "≈ " + formatBytes(it.totalBytes) },
                        selected = days == settings.freeUpAfterDays,
                        onClick = {
                            showFreeUpDialog = false
                            viewModel.setFreeUpAfterDays(days)
                        },
                    )
                }
            },
        )
    }
    if (showLanguageDialog) {
        val appContext = LocalContext.current
        val current = AppLanguage.choice(appContext)
        OneUiDialog(
            title = stringResource(R.string.settings_language),
            onDismissRequest = { showLanguageDialog = false },
            actions = listOf(DialogAction(stringResource(R.string.cancel), { showLanguageDialog = false })),
            content = {
                listOf(AppLanguage.SYSTEM, AppLanguage.ENGLISH, AppLanguage.GERMAN).forEach { tag ->
                    OneUiChoiceRow(
                        label = languageLabel(tag),
                        selected = tag == current,
                        onClick = {
                            showLanguageDialog = false
                            applyLanguage(appContext, tag)
                        },
                    )
                }
            },
        )
    }
    if (showCacheDialog) {
        OneUiDialog(
            title = stringResource(R.string.settings_cache_title),
            message = stringResource(R.string.msg_cache_size_restart),
            onDismissRequest = { showCacheDialog = false },
            actions = listOf(DialogAction(stringResource(R.string.cancel), { showCacheDialog = false })),
            content = {
                CacheSizes.forEach { mb ->
                    OneUiChoiceRow(
                        label = stringResource(R.string.settings_cache_value, mb),
                        selected = mb == settings.cacheSizeMb,
                        onClick = {
                            showCacheDialog = false
                            viewModel.setCacheSizeMb(mb)
                        },
                    )
                }
            },
        )
    }
    if (confirmLogout) {
        OneUiDialog(
            title = stringResource(R.string.logout),
            message = stringResource(R.string.logout_text),
            onDismissRequest = { confirmLogout = false },
            actions = listOf(
                DialogAction(stringResource(R.string.logout_keep), { confirmLogout = false; viewModel.logout(true) }, emphasized = true),
                DialogAction(stringResource(R.string.logout_delete), { confirmLogout = false; viewModel.logout(false) }, destructive = true),
                DialogAction(stringResource(R.string.cancel), { confirmLogout = false }),
            ),
        )
    }
}

/** Anzeigename einer Sprachwahl (Sprachnamen stehen in ihrer eigenen Sprache). */
@Composable
private fun languageLabel(tag: String): String = stringResource(
    when (tag) {
        AppLanguage.ENGLISH -> R.string.settings_language_english
        AppLanguage.GERMAN -> R.string.settings_language_german
        else -> R.string.settings_language_system
    },
)

/** Sprache setzen (die Activity wird dabei neu aufgebaut) und die Benachrichtigungskanäle neu beschriften. */
private fun applyLanguage(context: android.content.Context, tag: String) {
    AppLanguage.set(context, tag)
    NotificationChannels.createAll(AppLanguage.wrap(context.applicationContext))
}
