package com.lumamedien.polder.ui.oneui

import androidx.compose.runtime.Composable
import androidx.compose.runtime.Immutable
import androidx.compose.runtime.ReadOnlyComposable
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp

/** Farb-Tokens im One-UI-Stil (eigenes Schema, keine dynamischen Farben). */
@Immutable
class OneUiColors(
    val dark: Boolean,
    /** Seitenhintergrund für Listen/Einstellungen. */
    val background: Color,
    /** Seitenhintergrund für Bilder/Alben (Galerie). */
    val galleryBackground: Color,
    /** Karten und gruppierte Listen. */
    val card: Color,
    /** Dialoge, Menüs, Sheets. */
    val cardElevated: Color,
    val onBackground: Color,
    val secondary: Color,
    /** Akzent für Text (Textbuttons, Werte in Listen). */
    val accent: Color,
    val onAccent: Color,
    /** One-UI-Blau für Bedienelemente (Schalter, Auswahlkreise, Fortschritt). */
    val control: Color,
    /** Inaktive Reiter und deaktivierte Symbole. */
    val inactive: Color,
    /** Datums- und Abschnittsüberschriften (dunkelgrau). */
    val subheader: Color,
    val divider: Color,
    /** Platzhalter hinter Kacheln. */
    val placeholder: Color,
    val danger: Color,
    val switchOff: Color,
    /** Schwebende Navigationspille und Menü-Blatt. */
    val floatingBar: Color,
    /** Hinterlegung des aktiven Eintrags in der Pille. */
    val floatingActive: Color,
    /** Menü-Blatt (Karte über abgedunkeltem Inhalt) und seine runden Symbolflächen. */
    val sheet: Color,
    val sheetButton: Color,
)

val LightOneUiColors = OneUiColors(
    dark = false,
    background = Color(0xFFF4F4F4),
    galleryBackground = Color(0xFFFCFCFC),
    card = Color(0xFFFFFFFF),
    cardElevated = Color(0xFFFFFFFF),
    onBackground = Color(0xFF252525),
    // So hell wie möglich (One UI ≈ #8A8A8A), aber noch Kontrast ≥ 4,5 : 1 auf Weiß (WCAG AA für 14-sp-Text)
    secondary = Color(0xFF767676),
    accent = Color(0xFF0A6FE0),
    onAccent = Color(0xFFFFFFFF),
    control = Color(0xFF0381FE),
    inactive = Color(0xFF8A8A8A),
    subheader = Color(0xFF3D3D3D),
    divider = Color(0xFFE6E6E6),
    placeholder = Color(0xFFE4E4E4),
    danger = Color(0xFFE5353B),
    switchOff = Color(0xFFC6C6C6),
    floatingBar = Color(0xF2F7F7F7),
    floatingActive = Color(0x17000000),
    sheet = Color(0xFFF7F7F7),
    sheetButton = Color(0xFFE6E6E6),
)

val DarkOneUiColors = OneUiColors(
    dark = true,
    background = Color(0xFF000000),
    galleryBackground = Color(0xFF000000),
    card = Color(0xFF171717),
    cardElevated = Color(0xFF1E1E1E),
    onBackground = Color(0xFFFAFAFA),
    secondary = Color(0xFFA0A0A0),
    accent = Color(0xFF3E91FF),
    onAccent = Color(0xFF00112B),
    control = Color(0xFF3E91FF),
    inactive = Color(0xFF8C8C8C),
    subheader = Color(0xFFD2D2D2),
    divider = Color(0xFF2C2C2C),
    placeholder = Color(0xFF262626),
    danger = Color(0xFFFF6B6B),
    switchOff = Color(0xFF4A4A4A),
    floatingBar = Color(0xE6303030),
    floatingActive = Color(0x24FFFFFF),
    sheet = Color(0xFF383838),
    sheetButton = Color(0xFF585858),
)

val LocalOneUiColors = staticCompositionLocalOf { LightOneUiColors }

/** Zugriff auf die Tokens: `OneUi.colors.accent`. */
object OneUi {
    val colors: OneUiColors
        @Composable
        @ReadOnlyComposable
        get() = LocalOneUiColors.current
}

/** Maße. */
object OneUiDimens {
    val GroupRadius = 26.dp
    val AlbumRadius = 12.dp
    val DialogRadius = 26.dp
    val PopupRadius = 20.dp
    val PageGutter = 16.dp
    val RowMinHeight = 56.dp
    val CompactBarHeight = 56.dp
    val TouchTarget = 48.dp

    /** Untere Leiste (Tabs und Auswahl-Aktionen gleich hoch, damit das Raster beim Umschalten nicht springt). */
    val BottomBarHeight = 60.dp
}

/** Textstile (System-Schrift; Farbe kommt aus dem Kontext). */
object OneUiText {
    /** Großer One-UI-Titel: groß, aber regulär (nicht fett). */
    val LargeTitle = TextStyle(fontSize = 38.sp, lineHeight = 44.sp, fontWeight = FontWeight.Normal)
    val CompactTitle = TextStyle(fontSize = 20.sp, lineHeight = 26.sp, fontWeight = FontWeight.SemiBold)
    val ListTitle = TextStyle(fontSize = 17.sp, lineHeight = 22.sp, fontWeight = FontWeight.Normal)
    val ListSecondary = TextStyle(fontSize = 14.sp, lineHeight = 19.sp, fontWeight = FontWeight.Normal)
    val Section = TextStyle(fontSize = 14.sp, lineHeight = 18.sp, fontWeight = FontWeight.SemiBold)
    /** Datumsüberschrift im Raster (One UI 7: groß und fett, z. B. „Gestern“, „14. Okt.“, „Okt. 2026“). */
    val DateHeader = TextStyle(fontSize = 18.sp, lineHeight = 24.sp, fontWeight = FontWeight.Bold)
    /** Abschnittstitel in den Alben („Alle Alben“). */
    val AlbumSection = TextStyle(fontSize = 17.sp, lineHeight = 22.sp, fontWeight = FontWeight.Bold)
    val Tab = TextStyle(fontSize = 16.sp, lineHeight = 20.sp, fontWeight = FontWeight.Normal)
    val BarLabel = TextStyle(fontSize = 12.sp, lineHeight = 15.sp, fontWeight = FontWeight.Normal)
    val MenuItem = TextStyle(fontSize = 16.sp, lineHeight = 21.sp, fontWeight = FontWeight.Normal)
    val Button = TextStyle(fontSize = 16.sp, lineHeight = 20.sp, fontWeight = FontWeight.Medium)
    val Caption = TextStyle(fontSize = 12.sp, lineHeight = 16.sp, fontWeight = FontWeight.Normal)
    val DialogTitle = TextStyle(fontSize = 19.sp, lineHeight = 25.sp, fontWeight = FontWeight.Bold)
    val DialogMessage = TextStyle(fontSize = 16.sp, lineHeight = 22.sp, fontWeight = FontWeight.Normal)
}
