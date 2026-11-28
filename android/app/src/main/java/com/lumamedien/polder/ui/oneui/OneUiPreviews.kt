package com.lumamedien.polder.ui.oneui

import android.content.res.Configuration
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.Delete
import androidx.compose.material.icons.outlined.Settings
import androidx.compose.material.icons.outlined.Share
import androidx.compose.material.icons.filled.MoreVert
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.tooling.preview.Preview
import androidx.compose.ui.unit.dp
import com.lumamedien.polder.ui.theme.PolderTheme

/** Vorschauen der Kernkomponenten (Hell und Dunkel). */
@Composable
private fun PreviewSurface(content: @Composable () -> Unit) {
    PolderTheme {
        Column(Modifier.fillMaxWidth().background(OneUi.colors.background).padding(16.dp)) { content() }
    }
}

@Preview(name = "Tabs hell", showBackground = true)
@Preview(name = "Tabs dunkel", showBackground = true, uiMode = Configuration.UI_MODE_NIGHT_YES)
@Composable
private fun OneUiBottomTabsPreview() {
    PreviewSurface { OneUiBottomTabs(selected = OneUiTab.PICTURES, onSelect = {}) }
}

@Preview(name = "Auswahlleiste hell", showBackground = true)
@Preview(name = "Auswahlleiste dunkel", showBackground = true, uiMode = Configuration.UI_MODE_NIGHT_YES)
@Composable
private fun OneUiSelectionBarPreview() {
    PreviewSurface {
        OneUiSelectionBar(
            listOf(
                BarAction(Icons.Outlined.Share, "Teilen"),
                BarAction(Icons.Outlined.Delete, "Löschen"),
                BarAction(Icons.Filled.MoreVert, "Mehr"),
            ),
        )
    }
}

@Preview(name = "Liste hell", showBackground = true)
@Preview(name = "Liste dunkel", showBackground = true, uiMode = Configuration.UI_MODE_NIGHT_YES)
@Composable
private fun RoundedListGroupPreview() {
    PreviewSurface {
        RoundedListGroup {
            OneUiListRow(title = "Einstellungen", leading = { OneUiRowIcon(Icons.Outlined.Settings) })
            OneUiDivider(startIndent = 60.dp)
            OneUiSwitchRow(title = "Nur im WLAN", subtitle = "Keine Sicherung über mobile Daten", checked = true, onCheckedChange = {})
            OneUiDivider()
            OneUiSwitchRow(title = "Videos nur beim Laden", checked = false, onCheckedChange = {})
        }
    }
}

@Preview(name = "Auswahlkreise hell", showBackground = true)
@Preview(name = "Auswahlkreise dunkel", showBackground = true, uiMode = Configuration.UI_MODE_NIGHT_YES)
@Composable
private fun SelectionCirclePreview() {
    PreviewSurface {
        Row {
            SelectionCircle(selected = false, outline = OneUi.colors.secondary)
            SelectionCircle(selected = true, modifier = Modifier.padding(start = 12.dp))
        }
    }
}

@Preview(name = "Logo", showBackground = true)
@Composable
private fun PolderLogoPreview() {
    PreviewSurface { PolderLogo() }
}

@Preview(name = "Kopf hell", showBackground = true, heightDp = 320)
@Preview(name = "Kopf dunkel", showBackground = true, heightDp = 320, uiMode = Configuration.UI_MODE_NIGHT_YES)
@Composable
private fun CollapsingHeaderPreview() {
    PolderTheme {
        OneUiCollapsingHeader(
            state = OneUiHeaderState(),
            title = "Bilder",
            subtitle = "1.234 Bilder, 56 Videos",
        )
    }
}
