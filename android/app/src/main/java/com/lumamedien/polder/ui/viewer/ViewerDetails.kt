package com.lumamedien.polder.ui.viewer

import android.content.ActivityNotFoundException
import android.content.Intent
import android.net.Uri
import androidx.compose.foundation.background
import androidx.compose.foundation.gestures.detectVerticalDragGestures
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.BasicTextField
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.Cloud
import androidx.compose.material.icons.outlined.Edit
import androidx.compose.material.icons.outlined.Folder
import androidx.compose.material.icons.outlined.Image
import androidx.compose.material.icons.outlined.PhoneAndroid
import androidx.compose.material.icons.outlined.Person
import androidx.compose.material.icons.outlined.PhotoLibrary
import androidx.compose.material.icons.outlined.Place
import androidx.compose.material.icons.outlined.Schedule
import androidx.compose.material.icons.outlined.Warning
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.graphics.SolidColor
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.lumamedien.polder.R
import com.lumamedien.polder.data.model.ItemState
import com.lumamedien.polder.data.model.MediaDetails
import com.lumamedien.polder.data.model.MediaKind
import com.lumamedien.polder.ui.common.formatBytes
import com.lumamedien.polder.ui.common.formatDuration
import com.lumamedien.polder.ui.oneui.DialogAction
import com.lumamedien.polder.ui.oneui.OneUi
import com.lumamedien.polder.ui.oneui.OneUiDialog
import com.lumamedien.polder.ui.oneui.OneUiDivider
import com.lumamedien.polder.ui.oneui.OneUiListRow
import com.lumamedien.polder.ui.oneui.OneUiRowIcon
import com.lumamedien.polder.ui.oneui.OneUiSecondaryButton
import com.lumamedien.polder.ui.oneui.RoundedListGroup
import com.lumamedien.polder.util.DateLabels
import java.util.Locale
import kotlin.math.abs

/** „+02:00“-Anzeige des Zeitzonen-Offsets (null = Gerätezeitzone angenommen, nichts anzeigen). */
private fun offsetLabel(min: Int?): String? {
    if (min == null) return null
    val sign = if (min < 0) "-" else "+"
    val a = abs(min)
    return String.format(Locale.ROOT, "UTC%s%02d:%02d", sign, a / 60, a % 60)
}

private fun coordinateLabel(lat: Double, lon: Double, locale: Locale = Locale.getDefault()): String =
    String.format(
        locale,
        "%.5f° %s · %.5f° %s",
        abs(lat), if (lat >= 0) "N" else "S",
        abs(lon), if (lon >= 0) (if (locale.language == "de") "O" else "E") else "W",
    )

/**
 * Details der Einzelansicht (Hochwischen) im One-UI-Stil: Datum und Uhrzeit (Ortszeit), Beschreibung,
 * Datei, Herkunft, Größe/Auflösung, Ort, Personen, Alben und Sicherungsstatus in abgerundeten Gruppen.
 */
@Composable
internal fun DetailsPanel(
    details: MediaDetails,
    canEditDescription: Boolean,
    onEditDescription: () -> Unit,
    onClose: () -> Unit,
    modifier: Modifier = Modifier,
) {
    val colors = OneUi.colors
    val context = LocalContext.current
    var dragged by remember { mutableFloatStateOf(0f) }
    val closeDistance = with(LocalDensity.current) { 24.dp.toPx() }
    Column(
        modifier
            .fillMaxWidth()
            .fillMaxHeight(0.62f)
            .clip(RoundedCornerShape(topStart = 26.dp, topEnd = 26.dp))
            .background(colors.background),
    ) {
        // Griff: nach unten ziehen schließt
        Box(
            Modifier
                .fillMaxWidth()
                .height(32.dp)
                .pointerInput(Unit) {
                    detectVerticalDragGestures(
                        onDragStart = { dragged = 0f },
                        onDragEnd = { if (dragged > closeDistance) onClose() },
                        onVerticalDrag = { change, amount ->
                            change.consume()
                            dragged += amount
                        },
                    )
                },
            contentAlignment = Alignment.Center,
        ) {
            Box(Modifier.width(40.dp).height(4.dp).clip(CircleShape).background(colors.secondary))
        }
        Column(
            Modifier
                .weight(1f)
                .verticalScroll(rememberScrollState())
                .padding(horizontal = 16.dp)
                .navigationBarsPadding()
                .padding(bottom = 24.dp),
            verticalArrangement = Arrangement.spacedBy(12.dp),
        ) {
            // Datum und Uhrzeit in Ortszeit
            val date = details.takenAtLocal.toLocalDate()
            val time = String.format(Locale.ROOT, "%02d:%02d", details.takenAtLocal.hour, details.takenAtLocal.minute)
            RoundedListGroup {
                OneUiListRow(
                    title = DateLabels.fullDate(date),
                    subtitle = listOfNotNull(time, offsetLabel(details.offsetMin)).joinToString(" · "),
                    leading = { OneUiRowIcon(Icons.Outlined.Schedule) },
                )
            }

            // Beschreibung (bearbeitbar; ohne Beschreibung und ohne Bearbeitungsrecht entfällt die Zeile)
            val description = details.description
            if (canEditDescription || !description.isNullOrBlank()) {
                RoundedListGroup {
                    OneUiListRow(
                        title = if (description.isNullOrBlank()) stringResource(R.string.details_add_description) else description,
                        subtitle = if (description.isNullOrBlank()) null else stringResource(R.string.details_description),
                        titleColor = if (description.isNullOrBlank()) colors.secondary else androidx.compose.ui.graphics.Color.Unspecified,
                        leading = { OneUiRowIcon(Icons.Outlined.Edit) },
                        onClick = if (canEditDescription) onEditDescription else null,
                    )
                }
            }

            // Datei, Herkunft, Größe
            RoundedListGroup {
                val fileName = details.fileName
                if (!fileName.isNullOrBlank()) {
                    OneUiListRow(
                        title = fileName,
                        subtitle = sizeLine(details),
                        leading = { OneUiRowIcon(Icons.Outlined.Image) },
                    )
                    OneUiDivider(startIndent = 60.dp)
                }
                val origin = listOfNotNull(details.categoryLabel.takeIf { it.isNotBlank() }, details.folder?.takeIf { it.isNotBlank() })
                    .joinToString(" · ")
                OneUiListRow(
                    title = stringResource(R.string.details_origin),
                    subtitle = origin.ifBlank { "–" },
                    leading = { OneUiRowIcon(Icons.Outlined.Folder) },
                )
                if (!details.deviceName.isNullOrBlank()) {
                    OneUiDivider(startIndent = 60.dp)
                    OneUiListRow(
                        title = stringResource(R.string.details_device),
                        subtitle = details.deviceName,
                        leading = { OneUiRowIcon(Icons.Outlined.PhoneAndroid) },
                    )
                }
            }

            // Ort
            val lat = details.latitude
            val lon = details.longitude
            if (lat != null && lon != null) {
                RoundedListGroup {
                    OneUiListRow(
                        title = stringResource(R.string.details_location),
                        subtitle = coordinateLabel(lat, lon),
                        leading = { OneUiRowIcon(Icons.Outlined.Place) },
                    )
                    Row(Modifier.fillMaxWidth().padding(start = 60.dp, end = 20.dp, bottom = 14.dp)) {
                        OneUiSecondaryButton(
                            text = stringResource(R.string.details_open_map),
                            onClick = {
                                val uri = Uri.parse(String.format(Locale.ROOT, "geo:%.6f,%.6f?q=%.6f,%.6f", lat, lon, lat, lon))
                                try {
                                    context.startActivity(Intent(Intent.ACTION_VIEW, uri))
                                } catch (_: ActivityNotFoundException) {
                                    // keine Karten-App installiert
                                }
                            },
                        )
                    }
                }
            }

            // Personen und Alben
            if (details.people.isNotEmpty() || details.albums.isNotEmpty()) {
                RoundedListGroup {
                    if (details.people.isNotEmpty()) {
                        OneUiListRow(
                            title = stringResource(R.string.details_people),
                            subtitle = details.people.joinToString(", ") { it.name },
                            leading = { OneUiRowIcon(Icons.Outlined.Person) },
                        )
                    }
                    if (details.people.isNotEmpty() && details.albums.isNotEmpty()) OneUiDivider(startIndent = 60.dp)
                    if (details.albums.isNotEmpty()) {
                        OneUiListRow(
                            title = stringResource(R.string.details_albums),
                            subtitle = details.albums.joinToString(", ") { it.name },
                            leading = { OneUiRowIcon(Icons.Outlined.PhotoLibrary) },
                        )
                    }
                }
            }

            // Sicherung
            RoundedListGroup {
                OneUiListRow(
                    title = stringResource(R.string.details_backup),
                    subtitle = when (details.state) {
                        ItemState.LOCAL_ONLY -> stringResource(R.string.state_local_only)
                        ItemState.UPLOADING -> stringResource(R.string.state_uploading)
                        ItemState.PENDING_SERVER -> stringResource(R.string.state_pending_server)
                        ItemState.BACKED_UP -> stringResource(R.string.state_backed_up)
                        ItemState.CLOUD_ONLY -> stringResource(R.string.state_cloud_only)
                    },
                    leading = { OneUiRowIcon(Icons.Outlined.Cloud) },
                )
                val error = details.lastError
                if (!error.isNullOrBlank()) {
                    OneUiDivider(startIndent = 60.dp)
                    OneUiListRow(
                        title = stringResource(R.string.details_error),
                        subtitle = error,
                        titleColor = colors.danger,
                        leading = { OneUiRowIcon(Icons.Outlined.Warning, colors.danger) },
                    )
                }
            }
            Spacer(Modifier.height(4.dp))
        }
    }
}

/** „3,2 MB · 12,0 MP · 4000 × 3000 · 0:42“ */
private fun sizeLine(d: MediaDetails): String {
    val parts = ArrayList<String>()
    d.sizeBytes?.let { parts.add(formatBytes(it)) }
    val w = d.width
    val h = d.height
    if (w != null && h != null && w > 0 && h > 0) {
        parts.add(String.format(Locale.getDefault(), "%.1f MP", w.toLong() * h.toLong() / 1_000_000.0))
        parts.add("$w × $h")
    }
    if (d.mediaType == MediaKind.VIDEO) {
        val duration = formatDuration(d.durationMs)
        if (duration.isNotEmpty()) parts.add(duration)
    }
    if (d.isRaw) parts.add("RAW")
    return parts.joinToString(" · ")
}

/** Beschreibung bearbeiten (One-UI-Dialog mit Textfeld). */
@Composable
internal fun DescriptionDialog(initial: String, onDismiss: () -> Unit, onSave: (String?) -> Unit) {
    val colors = OneUi.colors
    var text by rememberSaveable { mutableStateOf(initial) }
    val focus = remember { FocusRequester() }
    LaunchedEffect(Unit) {
        try {
            focus.requestFocus()
        } catch (_: IllegalStateException) {
            // Fenster noch nicht bereit – Tastatur dann per Tippen
        }
    }
    OneUiDialog(
        title = stringResource(R.string.action_edit_description),
        onDismissRequest = onDismiss,
        actions = listOf(
            DialogAction(stringResource(R.string.cancel), onDismiss),
            DialogAction(stringResource(R.string.save), { onSave(text.trim().ifEmpty { null }) }, emphasized = true),
        ),
        content = {
            BasicTextField(
                value = text,
                onValueChange = { text = it },
                textStyle = TextStyle(color = colors.onBackground, fontSize = 16.sp),
                cursorBrush = SolidColor(colors.accent),
                modifier = Modifier
                    .fillMaxWidth()
                    .heightIn(min = 96.dp)
                    .clip(RoundedCornerShape(16.dp))
                    .background(colors.background)
                    .padding(14.dp)
                    .focusRequester(focus),
            )
        },
    )
}
