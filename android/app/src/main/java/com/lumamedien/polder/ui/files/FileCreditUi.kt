package com.lumamedien.polder.ui.files

import android.widget.Toast
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.selection.toggleable
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.Check
import androidx.compose.material.icons.outlined.ContentCopy
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalUriHandler
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.text.LinkAnnotation
import androidx.compose.ui.text.SpanStyle
import androidx.compose.ui.text.TextLinkStyles
import androidx.compose.ui.text.buildAnnotatedString
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextDecoration
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.text.withLink
import androidx.compose.ui.text.withStyle
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.lumamedien.polder.R
import com.lumamedien.polder.data.files.FileCredit
import com.lumamedien.polder.data.files.FileCreditMark
import com.lumamedien.polder.data.files.FileCredits
import com.lumamedien.polder.data.files.FileItem
import com.lumamedien.polder.data.workspaces.CreatorHandle
import com.lumamedien.polder.ui.oneui.OneUi
import com.lumamedien.polder.ui.oneui.OneUiText

// Kennzeichnung „Urhebernennung erforderlich“ (Logik: data/files/FileCredits.kt): Kennzeichen in Liste und Raster,
// Filter-Chip „Nur mit Urhebernennung“ und Leiste der Einzelansicht mit „Credit kopieren“ und Profil-Links. Namen
// stammen von Fremden: nur als Text, Links nur aus geprüften Benutzernamen (CreatorHandle.url).

/** Bernstein für „Nennung erforderlich“ (hell/dunkel): Text und Hinterlegung. */
private val CreditInkLight = Color(0xFF8A5300)
private val CreditInkDark = Color(0xFFFFC46B)
private val CreditTintLight = Color(0x29F29900)
private val CreditTintDark = Color(0x29FFB84D)

/** Kennzeichen auf Vorschaubildern: kräftig, damit es auf jedem Bild lesbar bleibt. */
private val CreditBadgeFill = Color(0xF2FFB84D)
private val CreditBadgeInk = Color(0xFF2B1A00)

/** Text des Kennzeichens und vollständige Angaben (Screenreader). */
private data class CreditTexts(val text: String, val label: String)

@Composable
private fun creditTexts(credit: FileCredit, mark: FileCreditMark): CreditTexts {
    val who = FileCredits.who(credit)
    return if (mark.required) {
        CreditTexts(
            text = mark.primary?.let { stringResource(R.string.files_credit_required, it) } ?: stringResource(R.string.files_credit_required_plain),
            label = if (who.isNotEmpty()) stringResource(R.string.files_credit_label_required, who) else stringResource(R.string.files_credit_label_required_plain),
        )
    } else {
        CreditTexts(
            text = stringResource(R.string.files_credit_from, mark.primary.orEmpty()),
            label = stringResource(R.string.files_credit_label_from, who),
        )
    }
}

/** Zeile unter dem Namen in der Dateiliste: „© Nennung: @max.mtb“ (Pflicht) bzw. dezent „von Max“. */
@Composable
internal fun FileCreditLine(item: FileItem, modifier: Modifier = Modifier) {
    val credit = remember(item) { FileCredits.of(item) } ?: return
    val mark = FileCredits.mark(credit) ?: return
    val texts = creditTexts(credit, mark)
    val colors = OneUi.colors
    val semantics = Modifier.clearAndSetSemantics { contentDescription = texts.label }
    if (mark.required) {
        Text(
            "© " + texts.text,
            style = OneUiText.Caption,
            fontWeight = FontWeight.SemiBold,
            color = if (colors.dark) CreditInkDark else CreditInkLight,
            maxLines = 1,
            overflow = TextOverflow.Ellipsis,
            modifier = modifier
                .then(semantics)
                .clip(RoundedCornerShape(9.dp))
                .background(if (colors.dark) CreditTintDark else CreditTintLight)
                .padding(horizontal = 8.dp, vertical = 1.dp),
        )
    } else {
        Text(texts.text, style = OneUiText.Caption, color = colors.secondary, maxLines = 1, overflow = TextOverflow.Ellipsis, modifier = modifier.then(semantics))
    }
}

/** Kennzeichen „© Nennung“ oben rechts auf einer Kachel des Rasters (nur bei Pflicht). */
@Composable
internal fun BoxScope.FileCreditTileBadge(item: FileItem) {
    val credit = remember(item) { FileCredits.of(item) } ?: return
    val mark = FileCredits.mark(credit)?.takeIf { it.required } ?: return
    val texts = creditTexts(credit, mark)
    Text(
        "© " + stringResource(R.string.files_credit_badge),
        color = CreditBadgeInk,
        fontSize = 10.sp,
        fontWeight = FontWeight.Bold,
        maxLines = 1,
        modifier = Modifier
            .align(Alignment.TopEnd)
            .padding(5.dp)
            .clearAndSetSemantics { contentDescription = texts.label }
            .clip(RoundedCornerShape(8.dp))
            .background(CreditBadgeFill)
            .padding(horizontal = 6.dp, vertical = 1.dp),
    )
}

/** Filter-Chip „Nur mit Urhebernennung“ über der Liste. */
@Composable
internal fun CreditFilterChip(active: Boolean, onToggle: (Boolean) -> Unit) {
    val colors = OneUi.colors
    val ink = if (colors.dark) CreditInkDark else CreditInkLight
    Row(
        Modifier.fillMaxWidth().padding(horizontal = 16.dp, vertical = 4.dp),
        horizontalArrangement = Arrangement.Start,
    ) {
        Row(
            Modifier
                .clip(CircleShape)
                .background(if (active) (if (colors.dark) CreditTintDark else CreditTintLight) else colors.card)
                .toggleable(value = active, role = Role.Checkbox, onValueChange = onToggle)
                .defaultMinSize(minHeight = 40.dp)
                .padding(horizontal = 14.dp, vertical = 8.dp),
            verticalAlignment = Alignment.CenterVertically,
        ) {
            if (active) {
                Icon(Icons.Outlined.Check, contentDescription = null, tint = ink, modifier = Modifier.size(18.dp))
            } else {
                Text("©", style = OneUiText.Button, fontWeight = FontWeight.Bold, color = ink)
            }
            Spacer(Modifier.width(6.dp))
            Text(
                stringResource(R.string.files_credit_filter),
                style = OneUiText.Button,
                color = if (active) ink else colors.onBackground,
            )
        }
    }
}

/**
 * Leiste der Einzelansicht: „Veröffentlichung nur mit Urhebernennung: Max · Instagram @max.mtb · …“ mit antippbaren
 * Profil-Links (nur geprüfte Benutzernamen) und „Credit kopieren“.
 */
@Composable
internal fun FileCreditBar(
    item: FileItem,
    pillColor: Color,
    contentColor: Color,
    linkColor: Color,
    /** Dunkle Leiste (weiße Schrift) – bestimmt die Farbe des ©. */
    darkBar: Boolean,
    onCopy: (String) -> Unit,
    modifier: Modifier = Modifier,
) {
    val credit = remember(item) { FileCredits.of(item) } ?: return
    val copy = remember(credit) { FileCredits.copyText(credit) }
    val uriHandler = LocalUriHandler.current
    val context = LocalContext.current
    val failed = stringResource(R.string.workspace_upload_open_profile_failed)
    val heading = stringResource(if (credit.required) R.string.files_credit_label_required_plain else R.string.files_credit_uploaded_by)
    val linkStyles = TextLinkStyles(SpanStyle(color = linkColor, textDecoration = TextDecoration.Underline))
    val text = buildAnnotatedString {
        withStyle(SpanStyle(fontWeight = FontWeight.SemiBold)) { append(heading) }
        // Name als Text, danach die Benutzernamen (Instagram/TikTok mit gültigem Namen als Link)
        val parts: List<Pair<CreatorHandle?, String>> = listOfNotNull(credit.name?.let { Pair<CreatorHandle?, String>(null, it) }) +
            credit.handles.map { Pair<CreatorHandle?, String>(it, it.display) }
        if (parts.isNotEmpty()) append(": ")
        parts.forEachIndexed { index, (handle, display) ->
            if (index > 0) append(" · ")
            if (handle != null) append(FileCredits.networkName(handle.network) + " ")
            val url = handle?.url
            if (url != null) {
                withLink(
                    LinkAnnotation.Url(url, linkStyles) {
                        runCatching { uriHandler.openUri(url) }.onFailure { Toast.makeText(context, failed, Toast.LENGTH_SHORT).show() }
                    },
                ) { append(display) }
            } else {
                append(display)
            }
        }
    }
    Column(
        modifier
            .widthIn(max = 560.dp)
            .fillMaxWidth()
            .clip(RoundedCornerShape(18.dp))
            .background(pillColor)
            .padding(start = 14.dp, end = 6.dp, top = 8.dp, bottom = 6.dp),
    ) {
        Row(verticalAlignment = Alignment.Top) {
            if (credit.required) {
                Text("©", color = if (darkBar) CreditInkDark else CreditInkLight, fontSize = 15.sp, fontWeight = FontWeight.Bold)
                Spacer(Modifier.width(8.dp))
            }
            Text(text, color = contentColor, fontSize = 13.sp, lineHeight = 18.sp, modifier = Modifier.weight(1f).padding(end = 8.dp))
        }
        if (copy != null) {
            Row(
                Modifier
                    .align(Alignment.End)
                    .padding(top = 4.dp)
                    .height(36.dp)
                    .clip(CircleShape)
                    .clickable(role = Role.Button) { onCopy(copy) }
                    .padding(horizontal = 12.dp),
                verticalAlignment = Alignment.CenterVertically,
            ) {
                Icon(Icons.Outlined.ContentCopy, contentDescription = null, tint = contentColor, modifier = Modifier.size(18.dp))
                Spacer(Modifier.width(6.dp))
                Text(stringResource(R.string.files_credit_copy), color = contentColor, fontSize = 13.sp, fontWeight = FontWeight.Medium)
            }
        }
    }
}
