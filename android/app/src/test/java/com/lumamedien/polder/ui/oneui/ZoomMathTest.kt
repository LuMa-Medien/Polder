package com.lumamedien.polder.ui.oneui

import androidx.compose.ui.geometry.Size
import org.junit.Assert.assertEquals
import org.junit.Test

class ZoomMathTest {

    private val portraitScreen = Size(1080f, 2340f)

    @Test
    fun landscapeVideoFitsScreenWidth() {
        val fitted = ZoomMath.fitted(portraitScreen, Size(1920f, 1080f))
        assertEquals(1080f, fitted.width, 0.01f)
        assertEquals(607.5f, fitted.height, 0.01f)
    }

    @Test
    fun unknownContentUsesContainer() {
        assertEquals(portraitScreen, ZoomMath.fitted(portraitScreen, Size.Zero))
    }

    @Test
    fun noPanAtOriginalSize() {
        val fitted = ZoomMath.fitted(portraitScreen, Size(1920f, 1080f))
        assertEquals(0f, ZoomMath.maxOffset(fitted.width, portraitScreen.width, 1f), 0f)
        assertEquals(0f, ZoomMath.maxOffset(fitted.height, portraitScreen.height, 1f), 0f)
    }

    @Test
    fun landscapeVideoZoomedPansHorizontallyOnlyUntilTallerThanScreen() {
        val fitted = ZoomMath.fitted(portraitScreen, Size(1920f, 1080f))
        // 2×: 2160 × 1215 → waagerecht ±540, senkrecht noch kein Spiel (schwarze Ränder bleiben)
        assertEquals(540f, ZoomMath.maxOffset(fitted.width, portraitScreen.width, 2f), 0.01f)
        assertEquals(0f, ZoomMath.maxOffset(fitted.height, portraitScreen.height, 2f), 0f)
        // 5×: 3037,5 hoch → senkrecht ±348,75
        assertEquals(348.75f, ZoomMath.maxOffset(fitted.height, portraitScreen.height, 5f), 0.01f)
    }

    @Test
    fun withoutContentSizeTheWholeContainerWouldPan() {
        // Darum braucht der Videozoom die echte Videogröße: sonst ließe sich ins Schwarze schieben
        val fitted = ZoomMath.fitted(portraitScreen, Size.Zero)
        assertEquals(1170f, ZoomMath.maxOffset(fitted.height, portraitScreen.height, 2f), 0.01f)
    }
}
