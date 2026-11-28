@file:OptIn(androidx.compose.foundation.layout.ExperimentalLayoutApi::class)

package com.lumamedien.polder.ui.oneui

import androidx.compose.animation.core.animate
import androidx.compose.animation.core.tween
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.RowScope
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.statusBarsIgnoringVisibility
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.LocalContentColor
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.SideEffect
import androidx.compose.runtime.derivedStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.saveable.Saver
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.input.nestedscroll.NestedScrollConnection
import androidx.compose.ui.input.nestedscroll.NestedScrollSource
import androidx.compose.ui.input.nestedscroll.nestedScroll
import androidx.compose.ui.layout.layout
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.Velocity
import androidx.compose.ui.unit.dp
import com.lumamedien.polder.R
import kotlin.math.roundToInt

/**
 * Zustand der einklappenden One-UI-Kopfzeile („Expandable App Bar“).
 * [offsetPx] läuft von 0 (ganz offen) bis -[collapsiblePx] (kompakt). Die Liste scrollt erst,
 * wenn der Kopf eingeklappt ist; ganz oben fährt der Kopf wieder aus.
 */
@Stable
class OneUiHeaderState(initialOffset: Float = 0f) {
    var offsetPx by mutableFloatStateOf(initialOffset)
    var collapsiblePx by mutableFloatStateOf(0f)

    /** 0 = ganz offen, 1 = kompakt. */
    val fraction: Float
        get() {
            val max = collapsiblePx
            return if (max <= 0f) 0f else (-offsetPx / max).coerceIn(0f, 1f)
        }

    /** Rastet nach dem Scrollen am nächsten Ende ein. */
    suspend fun settle() {
        val f = fraction
        if (f <= 0f || f >= 1f) return
        val target = if (f < 0.5f) 0f else -collapsiblePx
        animate(initialValue = offsetPx, targetValue = target, animationSpec = tween(180)) { value, _ -> offsetPx = value }
    }

    val nestedScrollConnection: NestedScrollConnection = object : NestedScrollConnection {
        override fun onPreScroll(available: Offset, source: NestedScrollSource): Offset {
            val dy = available.y
            if (dy < 0f && offsetPx > -collapsiblePx) {
                val target = (offsetPx + dy).coerceIn(-collapsiblePx, 0f)
                val used = target - offsetPx
                offsetPx = target
                return Offset(0f, used)
            }
            return Offset.Zero
        }

        override fun onPostScroll(consumed: Offset, available: Offset, source: NestedScrollSource): Offset {
            val dy = available.y
            if (dy > 0f && offsetPx < 0f) {
                val target = (offsetPx + dy).coerceIn(-collapsiblePx, 0f)
                val used = target - offsetPx
                offsetPx = target
                return Offset(0f, used)
            }
            return Offset.Zero
        }

        override suspend fun onPostFling(consumed: Velocity, available: Velocity): Velocity {
            settle()
            return Velocity.Zero
        }
    }
}

private val HeaderStateSaver = Saver<OneUiHeaderState, Float>(
    save = { it.offsetPx },
    restore = { OneUiHeaderState(it) },
)

@Composable
fun rememberOneUiHeaderState(): OneUiHeaderState = rememberSaveable(saver = HeaderStateSaver) { OneUiHeaderState() }

/** Runder Icon-Button mit 48 dp Touch-Ziel. */
@Composable
fun OneUiIconButton(
    icon: ImageVector,
    contentDescription: String?,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
    tint: Color = LocalContentColor.current,
    enabled: Boolean = true,
) {
    IconButton(onClick = onClick, modifier = modifier, enabled = enabled) {
        Icon(icon, contentDescription = contentDescription, tint = tint)
    }
}

/**
 * Einklappende Kopfzeile: oben großer, zentrierter Titel (ca. 36 % der Bildschirmhöhe), beim Scrollen
 * bleibt eine kompakte Leiste mit kleinem Titel links und Aktionen rechts.
 * Verbindung zur Liste: `Modifier.nestedScroll(state.nestedScrollConnection)` am Listen-Container.
 */
@Composable
fun OneUiCollapsingHeader(
    state: OneUiHeaderState,
    title: String,
    modifier: Modifier = Modifier,
    compactTitle: String = title,
    subtitle: String? = null,
    extraLine: (@Composable () -> Unit)? = null,
    expandedFraction: Float = 0.36f,
    background: Color = OneUi.colors.galleryBackground,
    hasNavigation: Boolean = false,
    navigation: @Composable RowScope.() -> Unit = {},
    actions: @Composable RowScope.() -> Unit = {},
) {
    val density = LocalDensity.current
    val configuration = LocalConfiguration.current
    // Ohne Sichtbarkeit: bei ausgeblendeten Systemleisten (Rückkehr aus der Einzelansicht) bleibt die Höhe stabil
    val statusTopPx = WindowInsets.statusBarsIgnoringVisibility.getTop(density)
    val compactPx = statusTopPx + with(density) { OneUiDimens.CompactBarHeight.toPx() }
    val screenPx = with(density) { configuration.screenHeightDp.dp.toPx() }
    val expandedPx = maxOf(screenPx * expandedFraction, compactPx + with(density) { 132.dp.toPx() })
    SideEffect { state.collapsiblePx = expandedPx - compactPx }
    val colors = OneUi.colors
    val largeVisible by remember(state) { derivedStateOf { state.fraction < 0.75f } }

    Box(
        modifier
            .fillMaxWidth()
            .background(background)
            .layout { measurable, constraints ->
                val height = (expandedPx + state.offsetPx).roundToInt()
                    .coerceIn(compactPx.roundToInt(), expandedPx.roundToInt())
                val placeable = measurable.measure(Constraints.fixed(constraints.maxWidth, height))
                layout(placeable.width, placeable.height) { placeable.place(0, 0) }
            },
    ) {
        // Großer Titelbereich: blendet beim Einklappen aus (und nimmt danach keine Berührungen mehr an)
        if (largeVisible) {
            Column(
                Modifier
                    .align(Alignment.BottomCenter)
                    .fillMaxWidth()
                    .padding(start = 24.dp, end = 24.dp, bottom = 22.dp)
                    .graphicsLayer { alpha = (1f - state.fraction * 1.7f).coerceIn(0f, 1f) },
                horizontalAlignment = Alignment.CenterHorizontally,
            ) {
                Text(
                    title,
                    style = OneUiText.LargeTitle,
                    textAlign = TextAlign.Center,
                    maxLines = 2,
                    overflow = TextOverflow.Ellipsis,
                    modifier = Modifier.semantics { heading() },
                )
                if (subtitle != null) {
                    Text(
                        subtitle,
                        style = OneUiText.ListSecondary,
                        color = colors.secondary,
                        textAlign = TextAlign.Center,
                        maxLines = 2,
                        overflow = TextOverflow.Ellipsis,
                        modifier = Modifier.padding(top = 6.dp),
                    )
                }
                if (extraLine != null) {
                    Box(Modifier.padding(top = 12.dp)) { extraLine() }
                }
            }
        }
        // Kompakte Leiste: immer sichtbar, kleiner Titel erscheint beim Einklappen
        Row(
            Modifier
                .align(Alignment.TopStart)
                .fillMaxWidth()
                .windowInsetsPadding(WindowInsets.statusBarsIgnoringVisibility)
                .height(OneUiDimens.CompactBarHeight)
                .padding(start = if (hasNavigation) 4.dp else 20.dp, end = 4.dp),
            verticalAlignment = Alignment.CenterVertically,
        ) {
            navigation()
            Text(
                compactTitle,
                style = OneUiText.CompactTitle,
                maxLines = 1,
                overflow = TextOverflow.Ellipsis,
                modifier = Modifier
                    .weight(1f)
                    .padding(start = if (hasNavigation) 4.dp else 0.dp)
                    .graphicsLayer { alpha = ((state.fraction - 0.55f) / 0.45f).coerceIn(0f, 1f) },
            )
            actions()
        }
    }
}

/**
 * Seite mit einklappender Kopfzeile und Inhalt darunter. Der Inhalt-Container hängt am
 * NestedScroll der Kopfzeile; Listen darin müssen nur `fillMaxSize()` verwenden.
 */
@Composable
fun OneUiPage(
    title: String,
    modifier: Modifier = Modifier,
    onBack: (() -> Unit)? = null,
    compactTitle: String = title,
    subtitle: String? = null,
    extraLine: (@Composable () -> Unit)? = null,
    // 0 = nur so hoch wie nötig (kompakte Leiste + Titelbereich), statt eines Drittels des Bildschirms als Leerraum
    expandedFraction: Float = 0f,
    background: Color = OneUi.colors.background,
    headerState: OneUiHeaderState = rememberOneUiHeaderState(),
    navigation: (@Composable RowScope.() -> Unit)? = null,
    actions: @Composable RowScope.() -> Unit = {},
    content: @Composable BoxScope.() -> Unit,
) {
    Column(modifier.fillMaxSize().background(background)) {
        OneUiCollapsingHeader(
            state = headerState,
            title = title,
            compactTitle = compactTitle,
            subtitle = subtitle,
            extraLine = extraLine,
            expandedFraction = expandedFraction,
            background = background,
            hasNavigation = navigation != null || onBack != null,
            navigation = {
                when {
                    navigation != null -> navigation()
                    onBack != null -> OneUiIconButton(
                        Icons.AutoMirrored.Filled.ArrowBack,
                        contentDescription = stringResource(R.string.back),
                        onClick = onBack,
                    )
                }
            },
            actions = actions,
        )
        Box(
            Modifier
                .weight(1f)
                .fillMaxWidth()
                .nestedScroll(headerState.nestedScrollConnection),
            content = content,
        )
    }
}

/**
 * Obere Leiste der Galerie-Tabs wie in der Samsung Galerie (One UI 7): kein großer Titel, nur Symbole rechts
 * (etwas tiefer als die Statusleiste). Im Auswahlmodus links „Alle“ und der Titel („2 ausgewählt“).
 */
@Composable
fun OneUiTopBar(
    modifier: Modifier = Modifier,
    title: String? = null,
    background: Color = OneUi.colors.galleryBackground,
    navigation: (@Composable RowScope.() -> Unit)? = null,
    actions: @Composable RowScope.() -> Unit = {},
) {
    Row(
        modifier
            .fillMaxWidth()
            .background(background)
            .windowInsetsPadding(WindowInsets.statusBarsIgnoringVisibility)
            .padding(top = 12.dp)
            .height(OneUiDimens.CompactBarHeight)
            .padding(start = if (navigation != null) 4.dp else 20.dp, end = 6.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        navigation?.invoke(this)
        if (title != null) {
            Text(
                title,
                style = OneUiText.CompactTitle,
                maxLines = 1,
                overflow = TextOverflow.Ellipsis,
                modifier = Modifier
                    .weight(1f)
                    .padding(start = 4.dp)
                    .semantics { heading() },
            )
        } else {
            Box(Modifier.weight(1f))
        }
        actions()
    }
}

/**
 * Abstand unter der Statusleiste für Seiten ohne Kopfleiste (Bilder, Alben): Statusleiste (auch wenn sie gerade
 * ausgeblendet ist, damit nichts springt) plus [extra].
 */
@Composable
fun OneUiStatusBarSpace(modifier: Modifier = Modifier, background: Color = OneUi.colors.galleryBackground, extra: Dp = 8.dp) {
    Box(
        modifier
            .fillMaxWidth()
            .background(background)
            .windowInsetsPadding(WindowInsets.statusBarsIgnoringVisibility)
            .height(extra),
    )
}
