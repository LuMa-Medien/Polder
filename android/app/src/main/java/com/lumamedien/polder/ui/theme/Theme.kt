package com.lumamedien.polder.ui.theme

import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.LocalContentColor
import androidx.compose.material3.LocalRippleConfiguration
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.RippleConfiguration
import androidx.compose.material3.Shapes
import androidx.compose.material3.Typography
import androidx.compose.material3.darkColorScheme
import androidx.compose.material3.lightColorScheme
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.lumamedien.polder.ui.oneui.DarkOneUiColors
import com.lumamedien.polder.ui.oneui.LightOneUiColors
import com.lumamedien.polder.ui.oneui.LocalOneUiColors

/** Farben für Statussymbole auf Kacheln. */
object PolderColors {
    val Favorite = Color(0xFFFF4D5E)
    val Overlay = Color(0x66000000)
    val Selected = Color(0xFF0381FE)
}

/** Dezente graue Ripple wie in One UI (nie in der Akzentfarbe). */
private val LightRipple = Color(0xFF000000)
private val DarkRipple = Color(0xFFFFFFFF)

private val LightScheme = lightColorScheme(
    primary = LightOneUiColors.accent,
    onPrimary = LightOneUiColors.onAccent,
    primaryContainer = Color(0xFFD6E8FF),
    onPrimaryContainer = Color(0xFF00305F),
    secondary = LightOneUiColors.secondary,
    onSecondary = Color.White,
    background = LightOneUiColors.background,
    onBackground = LightOneUiColors.onBackground,
    surface = LightOneUiColors.card,
    onSurface = LightOneUiColors.onBackground,
    surfaceVariant = LightOneUiColors.placeholder,
    onSurfaceVariant = LightOneUiColors.secondary,
    surfaceContainerLowest = LightOneUiColors.card,
    surfaceContainerLow = LightOneUiColors.card,
    surfaceContainer = LightOneUiColors.cardElevated,
    surfaceContainerHigh = LightOneUiColors.cardElevated,
    surfaceContainerHighest = LightOneUiColors.cardElevated,
    outline = LightOneUiColors.secondary,
    outlineVariant = LightOneUiColors.divider,
    error = LightOneUiColors.danger,
    onError = Color.White,
    inverseSurface = Color(0xFF2B2B2B),
    inverseOnSurface = Color(0xFFF4F4F4),
    inversePrimary = Color(0xFF8CBCFF),
)

private val DarkScheme = darkColorScheme(
    primary = DarkOneUiColors.accent,
    onPrimary = DarkOneUiColors.onAccent,
    primaryContainer = Color(0xFF0B3A73),
    onPrimaryContainer = Color(0xFFD6E8FF),
    secondary = DarkOneUiColors.secondary,
    onSecondary = Color.Black,
    background = DarkOneUiColors.background,
    onBackground = DarkOneUiColors.onBackground,
    surface = DarkOneUiColors.card,
    onSurface = DarkOneUiColors.onBackground,
    surfaceVariant = DarkOneUiColors.placeholder,
    onSurfaceVariant = DarkOneUiColors.secondary,
    surfaceContainerLowest = DarkOneUiColors.card,
    surfaceContainerLow = DarkOneUiColors.card,
    surfaceContainer = DarkOneUiColors.cardElevated,
    surfaceContainerHigh = DarkOneUiColors.cardElevated,
    surfaceContainerHighest = DarkOneUiColors.cardElevated,
    outline = DarkOneUiColors.secondary,
    outlineVariant = DarkOneUiColors.divider,
    error = DarkOneUiColors.danger,
    onError = Color.Black,
    inverseSurface = Color(0xFF3A3A3C),
    inverseOnSurface = Color(0xFFF4F4F4),
    inversePrimary = Color(0xFF0A6FE0),
)

/** System-Schrift; Größen nach One UI (Liste 17 sp, Sekundärtext 14 sp, große Titel leicht). */
private val PolderTypography = Typography(
    displayLarge = TextStyle(fontSize = 40.sp, lineHeight = 46.sp, fontWeight = FontWeight.Light),
    displayMedium = TextStyle(fontSize = 36.sp, lineHeight = 42.sp, fontWeight = FontWeight.Light),
    displaySmall = TextStyle(fontSize = 32.sp, lineHeight = 38.sp, fontWeight = FontWeight.Light),
    headlineLarge = TextStyle(fontSize = 30.sp, lineHeight = 36.sp, fontWeight = FontWeight.Normal),
    headlineMedium = TextStyle(fontSize = 26.sp, lineHeight = 32.sp, fontWeight = FontWeight.Normal),
    headlineSmall = TextStyle(fontSize = 22.sp, lineHeight = 28.sp, fontWeight = FontWeight.Normal),
    titleLarge = TextStyle(fontSize = 20.sp, lineHeight = 26.sp, fontWeight = FontWeight.Medium),
    titleMedium = TextStyle(fontSize = 17.sp, lineHeight = 22.sp, fontWeight = FontWeight.Medium),
    titleSmall = TextStyle(fontSize = 15.sp, lineHeight = 20.sp, fontWeight = FontWeight.Medium),
    bodyLarge = TextStyle(fontSize = 17.sp, lineHeight = 22.sp, fontWeight = FontWeight.Normal),
    bodyMedium = TextStyle(fontSize = 15.sp, lineHeight = 20.sp, fontWeight = FontWeight.Normal),
    bodySmall = TextStyle(fontSize = 14.sp, lineHeight = 19.sp, fontWeight = FontWeight.Normal),
    labelLarge = TextStyle(fontSize = 16.sp, lineHeight = 20.sp, fontWeight = FontWeight.Medium),
    labelMedium = TextStyle(fontSize = 13.sp, lineHeight = 17.sp, fontWeight = FontWeight.Medium),
    labelSmall = TextStyle(fontSize = 12.sp, lineHeight = 16.sp, fontWeight = FontWeight.Medium),
)

/** Stark abgerundete Formen (Pop-up-Menüs und Snackbars wie in One UI, Karten). */
private val PolderShapes = Shapes(
    extraSmall = RoundedCornerShape(20.dp),
    small = RoundedCornerShape(18.dp),
    medium = RoundedCornerShape(22.dp),
    large = RoundedCornerShape(26.dp),
    extraLarge = RoundedCornerShape(30.dp),
)

/** Eigenes One-UI-Theme (Hell/Dunkel nach System, dynamische Farben bewusst aus, neutrale Ripple). */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun PolderTheme(darkTheme: Boolean = isSystemInDarkTheme(), content: @Composable () -> Unit) {
    val tokens = if (darkTheme) DarkOneUiColors else LightOneUiColors
    MaterialTheme(
        colorScheme = if (darkTheme) DarkScheme else LightScheme,
        typography = PolderTypography,
        shapes = PolderShapes,
    ) {
        CompositionLocalProvider(
            LocalOneUiColors provides tokens,
            LocalContentColor provides tokens.onBackground,
            LocalRippleConfiguration provides RippleConfiguration(color = if (darkTheme) DarkRipple else LightRipple),
            content = content,
        )
    }
}
