package com.lumamedien.polder.data.pano

import androidx.datastore.preferences.core.PreferenceDataStoreFactory
import androidx.datastore.preferences.core.edit
import androidx.datastore.preferences.core.stringPreferencesKey
import com.lumamedien.polder.data.settings.SettingsRepository
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.rules.TemporaryFolder
import kotlin.math.PI

/** Darstellungen der 360°-Ansicht: gespeicherte Werte, Shader-Parameter und die Rechnung für Rohansicht/Flach. */
class PanoDisplayTest {

    @get:Rule
    val tmp = TemporaryFolder()

    private fun near(expected: Double, actual: Double, eps: Double = 1e-9) = assertEquals(expected, actual, eps)

    @Test
    fun idsAndShaderModesAreStable() {
        // gespeicherte Werte und Shader-Konstanten dürfen sich nicht ändern (DataStore, PanoShaders uDisplay)
        assertEquals(listOf("sphere", "raw", "flat", "planet"), PanoDisplay.entries.map { it.id })
        assertEquals(listOf(0, 1, 2, 3), PanoDisplay.entries.map { it.shaderMode })
        PanoDisplay.entries.forEach { assertEquals(it, PanoDisplay.fromId(it.id)) }
        assertEquals(PanoDisplay.SPHERE, PanoDisplay.fromId(null))
        assertEquals(PanoDisplay.SPHERE, PanoDisplay.fromId("cubemap"))
        assertEquals(PanoDisplay.SPHERE, PanoDisplay.DEFAULT)
    }

    @Test
    fun gesturesPerDisplay() {
        assertTrue(PanoDisplay.SPHERE.gyro && PanoDisplay.SPHERE.zoomable && PanoDisplay.SPHERE.draggable)
        assertTrue(PanoDisplay.PLANET.zoomable)
        assertFalse(PanoDisplay.PLANET.gyro)
        assertFalse(PanoDisplay.FLAT.zoomable)
        assertTrue(PanoDisplay.FLAT.draggable)
        assertFalse(PanoDisplay.RAW.draggable || PanoDisplay.RAW.zoomable || PanoDisplay.RAW.gyro)
    }

    @Test
    fun viewAnglesAndFovPerDisplay() {
        val v = SphereMath.View(yaw = 0.5, pitch = 0.3, fov = 1.2)
        assertEquals(listOf(0.5, 0.3), SphereMath.displayAngles(v).toList())
        assertEquals(listOf(0.5, -PI / 2), SphereMath.displayAngles(v.copy(display = PanoDisplay.PLANET)).toList())
        assertEquals(listOf(0.5, 0.0), SphereMath.displayAngles(v.copy(display = PanoDisplay.FLAT)).toList())
        assertEquals(listOf(0.0, 0.0), SphereMath.displayAngles(v.copy(display = PanoDisplay.RAW)).toList())
        near(1.2, SphereMath.displayFov(v))
        near(1.92, SphereMath.displayFov(v.copy(display = PanoDisplay.PLANET)))
        near(2.6, SphereMath.displayFov(v.copy(fov = 1.9, display = PanoDisplay.PLANET)))
        assertTrue(v.copy(display = PanoDisplay.PLANET).planet)
        assertFalse(v.planet)
    }

    @Test
    fun fitKeepsTheAspectWithBlackBars() {
        // Hochformat-Bildschirm (0,5) mit 2:1-Inhalt: volle Breite, oben/unten Rand
        val center = SphereMath.fitUv(0.0, 0.0, 0.5, 2.0)!!
        near(0.5, center[0])
        near(0.5, center[1])
        val right = SphereMath.fitUv(1.0, 0.0, 0.5, 2.0)!!
        near(1.0, right[0])
        // Inhalt nimmt 0,5/2 = 25 % der Höhe ein → ndc y = ±0,25 sind die Kanten (oben = v 0)
        near(0.0, SphereMath.fitUv(0.0, 0.25, 0.5, 2.0)!![1])
        near(1.0, SphereMath.fitUv(0.0, -0.25, 0.5, 2.0)!![1])
        assertNull(SphereMath.fitUv(0.0, 0.3, 0.5, 2.0))
        // Breiter Bildschirm (3:1) mit 2:1-Inhalt: Rand links/rechts
        near(0.0, SphereMath.fitUv(-2.0 / 3.0, 0.0, 3.0, 2.0)!![0])
        assertNull(SphereMath.fitUv(-0.9, 0.0, 3.0, 2.0))
        // ungültiges Seitenverhältnis → 2:1
        near(2.0, SphereMath.safeAspect(Double.NaN))
        near(2.0, SphereMath.safeAspect(0.0))
        near(1.5, SphereMath.safeAspect(1.5))
    }

    @Test
    fun flatIsTheInverseOfTheEquirectangularMapping() {
        for (u in listOf(0.05, 0.25, 0.5, 0.8, 0.95)) {
            for (v in listOf(0.1, 0.5, 0.7, 0.9)) {
                val uv = SphereMath.equirectUv(SphereMath.flatRay(u, v))
                near(u, uv[0], 1e-9)
                near(v, uv[1], 1e-9)
            }
        }
        // Bildmitte = geradeaus, oberer Rand = oben (y nach unten negativ)
        val ahead = SphereMath.flatRay(0.5, 0.5)
        near(1.0, ahead[2])
        near(-1.0, SphereMath.flatRay(0.5, 0.0)[1])
    }

    @Test
    fun flatDragFollowsTheFinger() {
        val v = SphereMath.View(display = PanoDisplay.FLAT)
        // eine halbe Panoramabreite nach rechts = 180° (Bild folgt dem Finger → Gieren nimmt ab)
        near(-PI, SphereMath.dragFlat(v, 500.0, 1000.0).yaw)
        near(-PI / 2, SphereMath.dragFlat(v, 250.0, 1000.0).yaw)
        // Panoramabreite: Hochformat = Bildschirmbreite, Querformat = 2 × Höhe
        near(1080.0, SphereMath.flatImageWidth(1080.0, 2400.0))
        near(2160.0, SphereMath.flatImageWidth(2400.0, 1080.0))
    }

    @Test
    fun displayIsRememberedInTheDataStore() = runTest {
        val scope = CoroutineScope(Dispatchers.IO + SupervisorJob())
        try {
            val store = PreferenceDataStoreFactory.create(scope = scope) { tmp.newFile("settings.preferences_pb").also { it.delete() } }
            val settings = SettingsRepository(store)
            assertEquals(PanoDisplay.SPHERE, settings.panoDisplay.first())
            settings.setPanoDisplay(PanoDisplay.PLANET)
            assertEquals(PanoDisplay.PLANET, settings.panoDisplay.first())
            settings.setPanoDisplay(PanoDisplay.RAW)
            assertEquals(PanoDisplay.RAW, settings.panoDisplay.first())
            // Wert einer künftigen Version → Standard
            store.edit { it[stringPreferencesKey("pano_display")] = "vr" }
            assertEquals(PanoDisplay.SPHERE, settings.panoDisplay.first())
        } finally {
            scope.cancel()
        }
    }
}
