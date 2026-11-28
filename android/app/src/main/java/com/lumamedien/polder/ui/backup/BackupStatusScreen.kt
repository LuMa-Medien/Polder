package com.lumamedien.polder.ui.backup

import android.Manifest
import android.content.ActivityNotFoundException
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.platform.LocalContext
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LifecycleEventEffect
import com.lumamedien.polder.ui.oneui.pluralString
import com.lumamedien.polder.ui.start.appSettingsIntent
import com.lumamedien.polder.ui.start.mediaLocationMissing
import com.lumamedien.polder.ui.start.notificationsMissing
import com.lumamedien.polder.ui.start.requiredPermissions
import androidx.compose.animation.core.animateFloatAsState
import androidx.compose.animation.core.tween
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Check
import androidx.compose.material.icons.filled.Warning
import androidx.compose.material3.Icon
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.hilt.navigation.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.lumamedien.polder.R
import com.lumamedien.polder.data.backup.BackupPhase
import com.lumamedien.polder.data.backup.BackupProgress
import com.lumamedien.polder.util.middleEllipsis
import coil3.compose.AsyncImage
import androidx.compose.ui.layout.ContentScale
import com.lumamedien.polder.data.backup.BatteryOptimization
import com.lumamedien.polder.ui.common.formatBytes
import com.lumamedien.polder.ui.folders.FolderBackupCard
import com.lumamedien.polder.ui.oneui.OneUi
import com.lumamedien.polder.ui.oneui.OneUiDivider
import com.lumamedien.polder.ui.oneui.OneUiListRow
import com.lumamedien.polder.ui.oneui.OneUiPage
import com.lumamedien.polder.ui.oneui.OneUiPrimaryButton
import com.lumamedien.polder.ui.oneui.OneUiProgressRing
import com.lumamedien.polder.ui.oneui.OneUiSectionTitle
import com.lumamedien.polder.ui.oneui.OneUiSwitchRow
import com.lumamedien.polder.ui.oneui.OneUiText
import com.lumamedien.polder.ui.oneui.OneUiTextButton
import com.lumamedien.polder.ui.oneui.RoundedListGroup
import com.lumamedien.polder.ui.oneui.formatCount
import java.text.DateFormat
import java.util.Date

/**
 * Sicherungsstatus: große Statuskarte (Fortschrittsring, „Gesichert: x von y“, aktuelle Datei, Restgröße),
 * Hinweise zu Berechtigungen, Fehlerliste mit „Erneut versuchen“ und Schalter für die Sicherung.
 */
@Composable
fun BackupStatusScreen(onBack: () -> Unit, viewModel: BackupStatusViewModel = hiltViewModel()) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val colors = OneUi.colors
    val progress = state.progress
    val running = progress.running
    val total = state.total
    // Live: zählt jede angekommene Datei (geprüft oder noch in Prüfung), nicht erst nach der Prüfung
    val fraction = if (total > 0) state.inCloud.toFloat() / total else 0f
    val animatedFraction by animateFloatAsState(fraction.coerceIn(0f, 1f), animationSpec = tween(400), label = "ring")
    val allDone = state.pending == 0 && !running
    val context = LocalContext.current

    // Berechtigungen bei jeder Rückkehr neu lesen (Einstellungen, System-Dialog)
    var permissionTick by remember { mutableIntStateOf(0) }
    LifecycleEventEffect(Lifecycle.Event.ON_RESUME) {
        viewModel.refreshPermissions()
        permissionTick++
    }
    val locationMissing = state.hasMediaPermission && remember(permissionTick) { mediaLocationMissing(context) }
    val notificationsOff = remember(permissionTick) { notificationsMissing(context) }
    // Akku-Optimierung beendet Hintergrundarbeit (Samsung zusätzlich „Ruhende Apps“) → Hinweis, bis ausgenommen
    val batteryRestricted = remember(permissionTick) { !BatteryOptimization.isIgnoring(context) }
    var askedLocation by rememberSaveable { mutableStateOf(false) }
    var askedNotifications by rememberSaveable { mutableStateOf(false) }
    var askedMedia by rememberSaveable { mutableStateOf(false) }
    val mediaLauncher = rememberLauncherForActivityResult(ActivityResultContracts.RequestMultiplePermissions()) {
        askedMedia = true
        viewModel.refreshPermissions()
        permissionTick++
    }
    val singleLauncher = rememberLauncherForActivityResult(ActivityResultContracts.RequestPermission()) {
        viewModel.refreshPermissions()
        permissionTick++
    }
    val openSettings = {
        try {
            context.startActivity(appSettingsIntent(context))
        } catch (_: ActivityNotFoundException) {
            // keine Einstellungs-App
        }
    }

    OneUiPage(
        title = stringResource(R.string.backup_status_title),
        onBack = onBack,
        background = colors.background,
    ) {
        Column(
            Modifier
                .fillMaxSize()
                .verticalScroll(rememberScrollState())
                .padding(horizontal = 16.dp)
                .padding(top = 8.dp)
                .navigationBarsPadding()
                .padding(bottom = 24.dp),
            verticalArrangement = Arrangement.spacedBy(12.dp),
        ) {
            // Statuskarte
            Column(
                Modifier
                    .fillMaxWidth()
                    .clip(RoundedCornerShape(26.dp))
                    .background(colors.card)
                    .padding(24.dp),
                horizontalAlignment = Alignment.CenterHorizontally,
            ) {
                ProgressRing(animatedFraction, allDone)
                Spacer(Modifier.height(18.dp))
                Text(
                    if (total == 0) stringResource(R.string.backup_all_done) else stringResource(R.string.backup_in_cloud_of, state.inCloud, total),
                    fontSize = 20.sp,
                    fontWeight = FontWeight.Medium,
                    textAlign = TextAlign.Center,
                )
                // Gesamtstand steht nur hier; die aktuelle Datei zeigt die Karte darunter
                val statusLine = when {
                    !state.settings.backupEnabled -> stringResource(R.string.backup_disabled)
                    running && state.pending > 0 -> pluralString(R.plurals.backup_remaining_open, state.pending, state.pending)
                    state.pending > 0 -> pluralString(R.plurals.backup_waiting, state.pending, state.pending)
                    else -> null
                }
                if (state.onServer > 0) {
                    Text(
                        pluralString(R.plurals.backup_verifying, state.onServer, state.onServer),
                        style = OneUiText.ListSecondary,
                        color = colors.secondary,
                        textAlign = TextAlign.Center,
                        modifier = Modifier.padding(top = 2.dp),
                    )
                }
                if (statusLine != null) {
                    Text(statusLine, style = OneUiText.ListSecondary, color = colors.secondary, textAlign = TextAlign.Center, modifier = Modifier.padding(top = 4.dp))
                }
                if (progress.videosDeferred && running) {
                    Text(
                        stringResource(R.string.backup_videos_deferred),
                        style = OneUiText.ListSecondary,
                        color = colors.secondary,
                        textAlign = TextAlign.Center,
                        modifier = Modifier.padding(top = 4.dp),
                    )
                }
                if (!running) {
                    Spacer(Modifier.height(18.dp))
                    OneUiPrimaryButton(
                        text = stringResource(R.string.backup_now),
                        onClick = viewModel::backupNow,
                        enabled = state.settings.backupEnabled,
                    )
                }
                val lastRun = state.lastRunAt ?: progress.lastRunAt
                if (lastRun != null && !running) {
                    Text(
                        stringResource(R.string.backup_last_run, DateFormat.getDateTimeInstance(DateFormat.MEDIUM, DateFormat.SHORT).format(Date(lastRun))),
                        style = OneUiText.Caption,
                        color = colors.secondary,
                        modifier = Modifier.padding(top = 12.dp),
                    )
                }
                val lastError = state.lastError ?: progress.lastError
                if (!lastError.isNullOrBlank() && !running) {
                    Text(
                        lastError,
                        style = OneUiText.Caption,
                        color = colors.danger,
                        textAlign = TextAlign.Center,
                        modifier = Modifier.padding(top = 4.dp),
                    )
                }
            }

            // Aktuelle Datei: Vorschau, Name, Größe, eigener Fortschritt und Geschwindigkeit
            val currentName = progress.currentName
            if (running && currentName != null) {
                CurrentFileCard(progress, currentName)
            }

            // Ordnersicherung (gewählte Ordner): Zähler, Fortschritt, „Jetzt sichern“
            FolderBackupCard()

            // Fehlgeschlagene
            if (state.failed.isNotEmpty()) {
                Row(
                    Modifier.fillMaxWidth().padding(start = 12.dp, end = 4.dp),
                    verticalAlignment = Alignment.CenterVertically,
                ) {
                    Text(
                        stringResource(R.string.backup_failed_title, state.failed.size),
                        style = OneUiText.Section,
                        color = colors.danger,
                        modifier = Modifier.weight(1f).padding(start = 12.dp),
                    )
                    OneUiTextButton(stringResource(R.string.retry), onClick = viewModel::retryFailed)
                }
                RoundedListGroup {
                    val shown = state.failed.take(30)
                    shown.forEachIndexed { index, item ->
                        if (index > 0) OneUiDivider()
                        OneUiListRow(
                            title = item.name,
                            subtitle = item.error?.takeIf { it.isNotBlank() } ?: stringResource(R.string.error_generic),
                        )
                    }
                    if (state.failed.size > shown.size) {
                        OneUiDivider()
                        OneUiListRow(title = stringResource(R.string.backup_more_failed, formatCount(state.failed.size - shown.size)))
                    }
                }
            }

            // Gleiche Datei liegt in der Cloud im Papierkorb (nicht verknüpft, lokal sichtbar) → „Wieder sichern“
            if (state.trashedInCloud.isNotEmpty()) {
                val resecuring by viewModel.resecuring.collectAsStateWithLifecycle()
                Row(
                    Modifier.fillMaxWidth().padding(start = 12.dp, end = 4.dp),
                    verticalAlignment = Alignment.CenterVertically,
                ) {
                    Text(
                        stringResource(R.string.backup_trashed_in_cloud_title, state.cloudCounts?.trashedInCloud ?: state.trashedInCloud.size),
                        style = OneUiText.Section,
                        color = colors.secondary,
                        modifier = Modifier.weight(1f).padding(start = 12.dp),
                    )
                    if (!resecuring) {
                        OneUiTextButton(stringResource(R.string.backup_resecure), onClick = { viewModel.resecureTrashedInCloud() })
                    }
                }
                RoundedListGroup {
                    state.trashedInCloud.take(30).forEachIndexed { index, item ->
                        if (index > 0) OneUiDivider()
                        OneUiListRow(title = item.name, subtitle = stringResource(R.string.backup_trashed_in_cloud_hint))
                    }
                }
            }

            // Akku: Sicherung soll im Hintergrund nicht beendet werden
            if (batteryRestricted && state.settings.backupEnabled) {
                BatteryHint(
                    onAllow = {
                        try {
                            context.startActivity(BatteryOptimization.requestIntent(context))
                        } catch (_: ActivityNotFoundException) {
                            try {
                                context.startActivity(BatteryOptimization.settingsIntent())
                            } catch (_: ActivityNotFoundException) {
                                // keine Einstellungs-App
                            }
                        }
                    },
                    onSamsung = if (BatteryOptimization.isSamsung) {
                        {
                            try {
                                context.startActivity(BatteryOptimization.appDetailsIntent(context))
                            } catch (_: ActivityNotFoundException) {
                                // keine Einstellungs-App
                            }
                        }
                    } else {
                        null
                    },
                )
            }

            // Hinweise
            if (!state.hasMediaPermission || state.partialAccess || locationMissing || notificationsOff || state.restorePending > 0) {
                RoundedListGroup {
                    var shown = 0
                    if (!state.hasMediaPermission) {
                        if (shown++ > 0) OneUiDivider()
                        NoticeRow(
                            text = stringResource(R.string.backup_no_permission),
                            actionLabel = stringResource(if (askedMedia) R.string.open_settings else R.string.permissions_grant),
                            onAction = { if (askedMedia) openSettings() else mediaLauncher.launch(requiredPermissions()) },
                        )
                    } else if (state.partialAccess) {
                        if (shown++ > 0) OneUiDivider()
                        NoticeRow(
                            text = stringResource(R.string.backup_partial_access),
                            actionLabel = stringResource(R.string.partial_access_button),
                            onAction = { mediaLauncher.launch(requiredPermissions()) },
                        )
                    }
                    if (locationMissing) {
                        if (shown++ > 0) OneUiDivider()
                        NoticeRow(
                            text = stringResource(R.string.notice_location),
                            actionLabel = stringResource(if (askedLocation) R.string.open_settings else R.string.permissions_grant),
                            onAction = {
                                if (askedLocation) {
                                    openSettings()
                                } else {
                                    askedLocation = true
                                    singleLauncher.launch(Manifest.permission.ACCESS_MEDIA_LOCATION)
                                }
                            },
                        )
                    }
                    if (notificationsOff) {
                        if (shown++ > 0) OneUiDivider()
                        NoticeRow(
                            text = stringResource(R.string.notice_notifications),
                            actionLabel = stringResource(if (askedNotifications) R.string.open_settings else R.string.permissions_grant),
                            onAction = {
                                if (askedNotifications) {
                                    openSettings()
                                } else {
                                    askedNotifications = true
                                    singleLauncher.launch(Manifest.permission.POST_NOTIFICATIONS)
                                }
                            },
                        )
                    }
                    if (state.restorePending > 0) {
                        if (shown++ > 0) OneUiDivider()
                        OneUiListRow(title = pluralString(R.plurals.restore_pending, state.restorePending, state.restorePending))
                    }
                }
            }

            // Einstellungen
            OneUiSectionTitle(stringResource(R.string.settings_section_backup))
            RoundedListGroup {
                OneUiSwitchRow(
                    title = stringResource(R.string.settings_backup_enabled),
                    checked = state.settings.backupEnabled,
                    onCheckedChange = viewModel::setBackupEnabled,
                )
                OneUiDivider()
                OneUiSwitchRow(
                    title = stringResource(R.string.settings_wifi_only),
                    subtitle = stringResource(R.string.settings_wifi_only_hint),
                    checked = state.settings.wifiOnly,
                    onCheckedChange = viewModel::setWifiOnly,
                )
                OneUiDivider()
                OneUiSwitchRow(
                    title = stringResource(R.string.settings_videos_charging),
                    subtitle = stringResource(R.string.settings_videos_charging_hint),
                    checked = state.settings.videosOnlyWhileCharging,
                    onCheckedChange = viewModel::setVideosOnlyWhileCharging,
                )
                OneUiDivider()
                OneUiListRow(
                    title = stringResource(R.string.backup_retry_all),
                    subtitle = stringResource(R.string.backup_retry_all_hint),
                    onClick = viewModel::retryAll,
                )
            }
        }
    }
}

/** Phase der aktuellen Datei in Worten: vorbereiten (Scannen, Prüfsumme, Abgleich), hochladen, abschließen. */
@Composable
private fun phaseLabel(phase: BackupPhase): String = stringResource(
    when (phase) {
        BackupPhase.UPLOADING -> R.string.backup_phase_upload
        BackupPhase.PREVIEWS -> R.string.backup_phase_finish
        else -> R.string.backup_phase_prepare
    },
)

/**
 * Karte der aktuellen Datei (One UI 7): Überschrift mit Phase, kleines Vorschaubild, Dateiname (Mitte gekürzt),
 * Dateigröße, eigener Fortschrittsbalken mit „3,2 MB von 8,4 MB“ und geglätteter Geschwindigkeit beim Hochladen.
 */
@Composable
private fun CurrentFileCard(progress: BackupProgress, name: String) {
    val colors = OneUi.colors
    val size = progress.currentSize
    val bytes = progress.currentBytes.coerceIn(0L, size.coerceAtLeast(0L))
    val target = if (size > 0) bytes.toFloat() / size else 0f
    val fraction by animateFloatAsState(target.coerceIn(0f, 1f), animationSpec = tween(250), label = "fileProgress")
    Column(
        Modifier
            .fillMaxWidth()
            .clip(RoundedCornerShape(26.dp))
            .background(colors.card)
            .padding(horizontal = 20.dp, vertical = 18.dp),
    ) {
        Text(phaseLabel(progress.phase), style = OneUiText.Section, color = colors.secondary)
        Row(Modifier.fillMaxWidth().padding(top = 12.dp), verticalAlignment = Alignment.CenterVertically) {
            Box(
                Modifier
                    .size(52.dp)
                    .clip(RoundedCornerShape(12.dp))
                    .background(colors.placeholder),
            ) {
                val thumb = progress.currentThumb
                if (thumb != null) {
                    AsyncImage(model = thumb, contentDescription = null, contentScale = ContentScale.Crop, modifier = Modifier.fillMaxSize())
                }
            }
            Column(Modifier.weight(1f).padding(start = 14.dp)) {
                Text(middleEllipsis(name, MAX_NAME_CHARS), style = OneUiText.ListTitle, maxLines = 1, overflow = TextOverflow.Ellipsis)
                if (size > 0) {
                    Text(formatBytes(size), style = OneUiText.ListSecondary, color = colors.secondary, modifier = Modifier.padding(top = 2.dp))
                }
            }
        }
        if (size > 0) {
            LinearProgressIndicator(
                progress = { fraction },
                modifier = Modifier.fillMaxWidth().padding(top = 14.dp).height(4.dp).clip(RoundedCornerShape(2.dp)),
                color = colors.control,
                trackColor = colors.divider,
                drawStopIndicator = {},
                gapSize = 0.dp,
            )
            Row(Modifier.fillMaxWidth().padding(top = 6.dp)) {
                Text(
                    stringResource(R.string.backup_file_progress, formatBytes(bytes), formatBytes(size)),
                    style = OneUiText.Caption,
                    color = colors.secondary,
                    modifier = Modifier.weight(1f),
                )
                if (progress.phase == BackupPhase.UPLOADING && progress.bytesPerSecond > 0) {
                    Text(
                        stringResource(R.string.backup_speed, formatBytes(progress.bytesPerSecond)),
                        style = OneUiText.Caption,
                        color = colors.secondary,
                    )
                }
            }
        }
    }
}

/** Längster angezeigter Dateiname (Zeichen), länger wird in der Mitte gekürzt. */
private const val MAX_NAME_CHARS = 34

/**
 * One-UI-Hinweiskarte: Akku-Optimierung ausschalten („Zulassen“ → Systemdialog); auf Samsung-Geräten zusätzlich
 * der Weg zu „Nicht eingeschränkt“ in den Akku-Einstellungen der App.
 */
@Composable
private fun BatteryHint(onAllow: () -> Unit, onSamsung: (() -> Unit)?) {
    val colors = OneUi.colors
    Column(
        Modifier
            .fillMaxWidth()
            .clip(RoundedCornerShape(26.dp))
            .background(colors.card)
            .padding(start = 20.dp, end = 12.dp, top = 16.dp, bottom = 8.dp),
    ) {
        Text(stringResource(R.string.battery_hint_title), style = OneUiText.ListTitle, fontWeight = FontWeight.Medium)
        Text(
            stringResource(R.string.battery_hint_text),
            style = OneUiText.ListSecondary,
            color = colors.secondary,
            modifier = Modifier.padding(top = 4.dp, end = 8.dp),
        )
        if (onSamsung != null) {
            Text(
                stringResource(R.string.battery_hint_samsung),
                style = OneUiText.ListSecondary,
                color = colors.secondary,
                modifier = Modifier.padding(top = 6.dp, end = 8.dp),
            )
        }
        Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.End) {
            if (onSamsung != null) OneUiTextButton(stringResource(R.string.battery_hint_samsung_action), onClick = onSamsung)
            OneUiTextButton(stringResource(R.string.battery_hint_action), onClick = onAllow)
        }
    }
}

/** Warnhinweis mit Symbol und Schaltfläche (Berechtigung erteilen bzw. Einstellungen öffnen). */
@Composable
private fun NoticeRow(text: String, actionLabel: String, onAction: () -> Unit) {
    OneUiListRow(
        title = text,
        leading = { Icon(Icons.Filled.Warning, contentDescription = null, tint = OneUi.colors.danger, modifier = Modifier.size(24.dp)) },
        trailing = { OneUiTextButton(actionLabel, onClick = onAction) },
    )
}

/** Fortschrittsring (gemeinsame Komponente [OneUiProgressRing]); bei vollständiger Sicherung mit Häkchen. */
@Composable
private fun ProgressRing(fraction: Float, done: Boolean) {
    val colors = OneUi.colors
    OneUiProgressRing(fraction = if (done) 1f else fraction, modifier = Modifier.size(120.dp), strokeWidth = 10.dp) {
        if (done) {
            Icon(Icons.Filled.Check, contentDescription = null, tint = colors.control, modifier = Modifier.size(48.dp))
        } else {
            Text(stringResource(R.string.percent_value, (fraction * 100).toInt()), fontSize = 26.sp, fontWeight = FontWeight.Light)
        }
    }
}
