package com.lumamedien.polder.data.pano

import com.lumamedien.polder.data.remote.dto.PanoCropDto
import com.lumamedien.polder.data.remote.dto.ProjectionParamsDto
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import kotlin.math.PI
import kotlin.math.cos
import kotlin.math.sin
import kotlin.math.sqrt

/**
 * Projektions-Mathematik der App = web/js/sphere.js = ffmpeg v360 (Server-Vorschau). Die Referenzwerte unten stammen
 * aus ffmpeg (Koordinaten-Testbild, siehe docs/KONZEPT-360.md „Gegenprobe“).
 */
class SphereMathTest {

    private fun near(expected: Double, actual: Double, eps: Double = 1e-9) = assertEquals(expected, actual, eps)
    private fun nearV(expected: DoubleArray, actual: DoubleArray, eps: Double = 1e-9) =
        expected.indices.forEach { near(expected[it], actual[it], eps) }

    private fun dir(x: Double, y: Double, z: Double) = doubleArrayOf(x, y, z)

    @Test
    fun rotationsFollowFfmpegConventions() {
        nearV(dir(-1.0, 0.0, 0.0), SphereMath.apply(SphereMath.paramRotation(ProjectionParamsDto(rollDeg = 180.0)), dir(1.0, 0.0, 0.0)))
        nearV(dir(1.0, 0.0, 0.0), SphereMath.apply(SphereMath.paramRotation(ProjectionParamsDto(yawDeg = 90.0)), dir(0.0, 0.0, 1.0)))
        nearV(dir(0.0, -1.0, 0.0), SphereMath.apply(SphereMath.paramRotation(ProjectionParamsDto(pitchDeg = 90.0)), dir(0.0, 0.0, 1.0)))
        val m = SphereMath.paramRotation(ProjectionParamsDto(yawDeg = 33.0, pitchDeg = -12.0, rollDeg = 71.0))
        for (v in listOf(dir(1.0, 0.0, 0.0), dir(0.0, 1.0, 0.0), dir(0.0, 0.0, 1.0))) {
            val r = SphereMath.apply(m, v)
            near(1.0, sqrt(r[0] * r[0] + r[1] * r[1] + r[2] * r[2]), 1e-12)
        }
        nearV(dir(1.0, 0.0, 0.0), SphereMath.apply(SphereMath.viewRotation(PI / 2, 0.0), dir(0.0, 0.0, 1.0)))
        nearV(dir(0.0, -1.0, 0.0), SphereMath.apply(SphereMath.viewRotation(0.0, PI / 2), dir(0.0, 0.0, 1.0)))
        val col = SphereMath.columnMajor(doubleArrayOf(1.0, 2.0, 3.0, 4.0, 5.0, 6.0, 7.0, 8.0, 9.0))
        assertEquals(listOf(1f, 4f, 7f, 2f, 5f, 8f, 3f, 6f, 9f), col.toList())
    }

    @Test
    fun equirectangularMapping() {
        nearV(doubleArrayOf(0.5, 0.5), SphereMath.equirectUv(dir(0.0, 0.0, 1.0)))
        nearV(doubleArrayOf(0.5, 0.0), SphereMath.equirectUv(dir(0.0, -1.0, 0.0)))
        nearV(doubleArrayOf(0.75, 0.5), SphereMath.equirectUv(dir(1.0, 0.0, 0.0)))
        val tb = SphereMath.sampleFor(dir(0.0, 0.0, 1.0), Projections.EQUIRECTANGULAR, ProjectionParamsDto(stereo = "top_bottom")).single()
        near(0.25, tb.v)
        val crop = ProjectionParamsDto(crop = PanoCropDto(8000, 4000, 2000, 1000, 4000, 2000))
        val c = SphereMath.sampleFor(dir(0.0, 0.0, 1.0), Projections.EQUIRECTANGULAR, crop).single()
        near(0.5, c.u)
        near(0.5, c.v)
        assertTrue(SphereMath.sampleFor(dir(0.0, 0.0, -1.0), Projections.EQUIRECTANGULAR, crop).isEmpty())
    }

    @Test
    fun dualFisheyeFrontRightBackLeftWithSoftSeam() {
        val p = ProjectionParamsDto(fovDeg = 190.0)
        val front = SphereMath.sampleFor(dir(0.0, 0.0, 1.0), Projections.DUAL_FISHEYE, p).single()
        near(0.75, front.u)
        near(0.5, front.v)
        val back = SphereMath.sampleFor(dir(0.0, 0.0, -1.0), Projections.DUAL_FISHEYE, p).single()
        near(0.25, back.u)
        val side = SphereMath.sampleFor(dir(1.0, 0.0, 0.0), Projections.DUAL_FISHEYE, p)
        assertEquals(2, side.size)
        near(0.5, side[0].weight)
        near(0.5, side[1].weight)
        val r = 0.5 / (190.0 / 360.0)
        near(0.5 + (r * 0.5 + 0.5) * 0.5, side[0].u)
        near(0.5 * (1 - (r * 0.5 + 0.5)), side[1].u)
        val a = 80 * PI / 180
        assertEquals(1, SphereMath.sampleFor(dir(sin(a), 0.0, cos(a)), Projections.DUAL_FISHEYE, p).size)
        assertNull(SphereMath.fisheyeUv(dir(0.0, 0.0, -1.0), 190 * PI / 180, true))
        // 180° ohne Überlappung: nie NaN
        val hard = SphereMath.sampleFor(dir(1.0, 0.0, 0.0), Projections.DUAL_FISHEYE, ProjectionParamsDto(fovDeg = 180.0))
        assertTrue(hard.isNotEmpty() && hard.all { it.u.isFinite() && it.v.isFinite() })
        // Rollen um 180° dreht beide Linsen
        val rolled = SphereMath.sampleFor(dir(0.0, -0.5, sqrt(0.75)), Projections.DUAL_FISHEYE, ProjectionParamsDto(fovDeg = 190.0, rollDeg = 180.0)).single()
        val plain = SphereMath.sampleFor(dir(0.0, 0.5, sqrt(0.75)), Projections.DUAL_FISHEYE, ProjectionParamsDto(fovDeg = 190.0)).single()
        near(plain.u, rolled.u)
        near(plain.v, rolled.v)
    }

    @Test
    fun matchesFfmpegReferencePoints() {
        // ffmpeg 6.1 „v360=…:output=e:w=1440:h=720:interp=near“ auf einem Koordinatenbild (R = u, G = v, 8 Bit):
        // Ausgabepixel (i, j) → Farbe = Stelle in der Quelle. Toleranz: 8-Bit-Rundung + Nachbarpixel.
        data class Ref(val params: ProjectionParamsDto, val projection: String, val i: Int, val j: Int, val u: Double, val v: Double)
        val dfe = ProjectionParamsDto(fovDeg = 200.0, yawDeg = 30.0, pitchDeg = -20.0, rollDeg = 90.0)
        val dfe190 = ProjectionParamsDto(fovDeg = 190.0)
        val equi = ProjectionParamsDto(yawDeg = -40.0, pitchDeg = 15.0, rollDeg = 10.0)
        val refs = listOf(
            Ref(dfe, Projections.DUAL_FISHEYE, 900, 240, 0.8824, 0.8392),
            Ref(dfe, Projections.DUAL_FISHEYE, 300, 500, 0.6627, 0.2000),
            Ref(dfe, Projections.DUAL_FISHEYE, 1300, 100, 0.1608, 0.5333),
            Ref(dfe190, Projections.DUAL_FISHEYE, 900, 240, 0.8588, 0.3255),
            Ref(dfe190, Projections.DUAL_FISHEYE, 1300, 100, 0.2039, 0.1490),
            Ref(equi, Projections.EQUIRECTANGULAR, 900, 240, 0.5412, 0.3216),
            Ref(equi, Projections.EQUIRECTANGULAR, 300, 500, 0.1216, 0.6549),
            Ref(equi, Projections.EQUIRECTANGULAR, 1300, 100, 0.7922, 0.2392),
        )
        for (r in refs) {
            val phi = ((2.0 * r.i + 1) / 1440 - 1) * PI
            val theta = ((2.0 * r.j + 1) / 720 - 1) * PI / 2
            val d = dir(cos(theta) * sin(phi), sin(theta), cos(theta) * cos(phi))
            val s = SphereMath.sampleFor(d, r.projection, r.params).maxByOrNull { it.weight }!!
            near(r.u, s.u, 0.006)
            near(r.v, s.v, 0.006)
        }
    }

    @Test
    fun screenRayPlanetAndGestures() {
        nearV(dir(0.0, 0.0, 1.0), SphereMath.screenRay(0.0, 0.0, SphereMath.FOV_DEFAULT, 1.5))
        assertTrue(SphereMath.screenRay(0.0, 1.0, PI / 2, 1.0)[1] < 0)
        nearV(dir(0.0, 0.0, 1.0), SphereMath.screenRay(0.0, 0.0, 1.0, 1.0, planet = true))
        val pr = SphereMath.screenRay(0.7, -0.3, 1.2, 1.6, planet = true)
        near(1.0, sqrt(pr[0] * pr[0] + pr[1] * pr[1] + pr[2] * pr[2]), 1e-12)
        val v = SphereMath.drag(SphereMath.View(fov = 1.0), 100.0, 0.0, 1000.0)
        near(-0.1, v.yaw)
        near(SphereMath.PITCH_LIMIT, SphereMath.drag(SphereMath.View(pitch = 1.5, fov = 1.0), 0.0, 10_000.0, 100.0).pitch)
        near(SphereMath.FOV_MIN, SphereMath.zoom(SphereMath.View(), 0.01).fov)
        near(PI, kotlin.math.abs(SphereMath.wrapAngle(3 * PI)))
        val u = SphereMath.uniforms(Projections.DUAL_FISHEYE, ProjectionParamsDto(fovDeg = 200.0))
        assertEquals(1, u.mode)
        near(200 * PI / 180, u.lensFov.toDouble(), 1e-6)
        assertEquals(listOf(1f, 0.5f), SphereMath.uniforms(Projections.EQUIRECTANGULAR, ProjectionParamsDto(stereo = "top_bottom")).stereo.toList())
    }

    @Test
    fun deviceOrientationFromRotationMatrix() {
        // Gerät aufrecht, Rückseite nach Norden: Geräte-z zeigt nach Süden → Blick nach Norden, Horizont
        val upright = floatArrayOf(1f, 0f, 0f, 0f, 0f, -1f, 0f, 1f, 0f)
        val yp = SphereMath.deviceYawPitch(upright)
        near(0.0, yp[0], 1e-6)
        near(0.0, yp[1], 1e-6)
        // flach auf dem Tisch (Bildschirm oben): Rückseite zeigt nach unten
        val flat = floatArrayOf(1f, 0f, 0f, 0f, 1f, 0f, 0f, 0f, 1f)
        near(-PI / 2, SphereMath.deviceYawPitch(flat)[1], 1e-6)
        // aufrecht, nach Osten gedreht
        val east = floatArrayOf(0f, 0f, -1f, -1f, 0f, 0f, 0f, 1f, 0f)
        near(PI / 2, SphereMath.deviceYawPitch(east)[0], 1e-6)
    }
}
