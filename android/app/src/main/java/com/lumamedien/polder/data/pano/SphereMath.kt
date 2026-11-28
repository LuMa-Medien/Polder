package com.lumamedien.polder.data.pano

import com.lumamedien.polder.data.remote.dto.ProjectionParamsDto
import kotlin.math.PI
import kotlin.math.acos
import kotlin.math.asin
import kotlin.math.atan2
import kotlin.math.cos
import kotlin.math.hypot
import kotlin.math.max
import kotlin.math.min
import kotlin.math.sin
import kotlin.math.sqrt
import kotlin.math.tan

/**
 * 360°-Mathematik, identisch mit web/js/sphere.js und dem Shader ([PanoShaders]); Konzept: docs/KONZEPT-360.md.
 *
 * Koordinaten wie ffmpeg v360: x nach rechts, y nach UNTEN, z nach vorn. Drehung der Projektionsparameter =
 * ffmpeg yaw/pitch/roll (Reihenfolge ypr): R = Ry(yaw)·Rx(pitch)·Rz(roll). Dual-Fisheye: rechte Bildhälfte =
 * vordere Linse (+z), linke = hintere (gespiegelt), äquidistant, Kreisrand bei fovDeg/2; weiche Naht um 90°.
 * Matrizen sind zeilenweise DoubleArray(9).
 */
object SphereMath {
    const val DEG = PI / 180.0
    val FOV_MIN = 30 * DEG
    val FOV_MAX = 110 * DEG
    val FOV_DEFAULT = 75 * DEG
    val PITCH_LIMIT = 89.5 * DEG
    val SEAM_BLEND = 4 * DEG
    const val DEFAULT_LENS_FOV_DEG = 190.0

    fun mul(a: DoubleArray, b: DoubleArray): DoubleArray {
        val o = DoubleArray(9)
        for (r in 0..2) for (c in 0..2) o[r * 3 + c] = a[r * 3] * b[c] + a[r * 3 + 1] * b[3 + c] + a[r * 3 + 2] * b[6 + c]
        return o
    }

    fun apply(m: DoubleArray, v: DoubleArray): DoubleArray = doubleArrayOf(
        m[0] * v[0] + m[1] * v[1] + m[2] * v[2],
        m[3] * v[0] + m[4] * v[1] + m[5] * v[2],
        m[6] * v[0] + m[7] * v[1] + m[8] * v[2],
    )

    fun rotY(a: Double): DoubleArray = doubleArrayOf(cos(a), 0.0, sin(a), 0.0, 1.0, 0.0, -sin(a), 0.0, cos(a))
    fun rotX(a: Double): DoubleArray = doubleArrayOf(1.0, 0.0, 0.0, 0.0, cos(a), -sin(a), 0.0, sin(a), cos(a))
    fun rotZ(a: Double): DoubleArray = doubleArrayOf(cos(a), -sin(a), 0.0, sin(a), cos(a), 0.0, 0.0, 0.0, 1.0)

    /** Drehung aus den Projektionsparametern (Grad, ffmpeg-Semantik). */
    fun paramRotation(p: ProjectionParamsDto?): DoubleArray {
        val yaw = finite(p?.yawDeg) * DEG
        val pitch = finite(p?.pitchDeg) * DEG
        val roll = finite(p?.rollDeg) * DEG
        return mul(mul(rotY(yaw), rotX(pitch)), rotZ(roll))
    }

    /** Blickrichtung: Gieren (rechts positiv), Nicken (oben positiv). */
    fun viewRotation(yaw: Double, pitch: Double): DoubleArray = mul(rotY(yaw), rotX(pitch))

    /** Strahl durch einen Bildschirmpunkt (ndc −1…1, y nach oben); planet = stereografisch („kleiner Planet“). */
    fun screenRay(ndcX: Double, ndcY: Double, fovY: Double, aspect: Double, planet: Boolean = false): DoubleArray {
        val t = tan(fovY / 2)
        if (!planet) {
            val x = ndcX * t * aspect
            val y = -ndcY * t
            val l = sqrt(x * x + y * y + 1)
            return doubleArrayOf(x / l, y / l, 1 / l)
        }
        val px = ndcX * t * aspect * 2
        val py = -ndcY * t * 2
        val r2 = px * px + py * py
        return doubleArrayOf(2 * px / (1 + r2), 2 * py / (1 + r2), (1 - r2) / (1 + r2))
    }

    fun equirectUv(d: DoubleArray): DoubleArray {
        val phi = atan2(d[0], d[2])
        val theta = asin(d[1].coerceIn(-1.0, 1.0))
        return doubleArrayOf(phi / PI * 0.5 + 0.5, theta / (PI / 2) * 0.5 + 0.5)
    }

    /** Texturkoordinate einer Linse oder null außerhalb des Bildkreises (ffmpeg xyz_to_dfisheye). */
    fun fisheyeUv(d: DoubleArray, lensFov: Double, front: Boolean): DoubleArray? {
        val z = if (front) d[2] else -d[2]
        val angle = acos(z.coerceIn(-1.0, 1.0))
        if (angle > lensFov / 2 + 1e-9) return null
        val theta = angle / PI
        val h = hypot(d[0], d[1])
        val lh = if (h > 0) h else 1.0
        val r0 = lensFov / (2 * PI)
        val lx = theta * (d[0] / lh) / r0
        val ly = theta * (d[1] / lh) / r0
        val ul = lx * 0.5 + 0.5
        val v = ly * 0.5 + 0.5
        return doubleArrayOf(if (front) 0.5 + ul * 0.5 else 0.5 * (1 - ul), v)
    }

    /** Gewicht der vorderen Linse mit weicher Naht um 90° von der Linsenachse. */
    fun frontWeight(d: DoubleArray, lensFov: Double): Double {
        val a = acos(d[2].coerceIn(-1.0, 1.0))
        val b = max(0.0001, min(SEAM_BLEND, lensFov / 2 - PI / 2))
        val t = ((a - (PI / 2 - b)) / (2 * b)).coerceIn(0.0, 1.0)
        return 1 - t * t * (3 - 2 * t)
    }

    /** Eine Probe im Bild: Texturkoordinate (0…1) und Gewicht. */
    data class Sample(val u: Double, val v: Double, val weight: Double)

    /** Was zeigt die Blickrichtung? Dieselbe Rechnung wie der Fragment-Shader – Grundlage der JVM-Tests. */
    fun sampleFor(dirView: DoubleArray, projection: String, params: ProjectionParamsDto?): List<Sample> {
        val d = apply(paramRotation(params), dirView)
        if (projection == Projections.DUAL_FISHEYE) {
            val fov = lensFovRad(params)
            val w = frontWeight(d, fov)
            val f = if (w > 0) fisheyeUv(d, fov, true) else null
            val b = if (w < 1) fisheyeUv(d, fov, false) else null
            return when {
                f != null && b != null -> listOf(Sample(f[0], f[1], w), Sample(b[0], b[1], 1 - w))
                f != null -> listOf(Sample(f[0], f[1], 1.0))
                b != null -> listOf(Sample(b[0], b[1], 1.0))
                else -> emptyList()
            }
        }
        val uv = equirectUv(d)
        var u = uv[0]
        var v = uv[1]
        val c = params?.crop
        if (c != null && c.fullWidth > 0 && c.fullHeight > 0 && c.width > 0 && c.height > 0) {
            u = (u * c.fullWidth - c.left) / c.width
            v = (v * c.fullHeight - c.top) / c.height
            if (u < 0 || u > 1 || v < 0 || v > 1) return emptyList()
        }
        when (params?.stereo) {
            "top_bottom" -> v *= 0.5
            "left_right" -> u *= 0.5
        }
        return listOf(Sample(u, v, 1.0))
    }

    fun lensFovRad(params: ProjectionParamsDto?): Double = (params?.fovDeg?.takeIf { it.isFinite() } ?: DEFAULT_LENS_FOV_DEG) * DEG

    /** Werte für die Uniforms des Shaders. */
    class Uniforms(
        val mode: Int,
        val lensFov: Float,
        val blend: Float,
        /** links, oben, Breite, Höhe des Ausschnitts im Vollpanorama (0…1) */
        val crop: FloatArray,
        val stereo: FloatArray,
        /** Parameter-Drehung, spaltenweise für glUniformMatrix3fv */
        val param: FloatArray,
    )

    fun uniforms(projection: String, params: ProjectionParamsDto?): Uniforms {
        val c = params?.crop
        val crop = if (c != null && c.fullWidth > 0 && c.fullHeight > 0 && c.width > 0 && c.height > 0) {
            floatArrayOf(c.left.toFloat() / c.fullWidth, c.top.toFloat() / c.fullHeight, c.width.toFloat() / c.fullWidth, c.height.toFloat() / c.fullHeight)
        } else {
            floatArrayOf(0f, 0f, 1f, 1f)
        }
        val stereo = when (params?.stereo) {
            "top_bottom" -> floatArrayOf(1f, 0.5f)
            "left_right" -> floatArrayOf(0.5f, 1f)
            else -> floatArrayOf(1f, 1f)
        }
        return Uniforms(
            mode = if (projection == Projections.DUAL_FISHEYE) 1 else 0,
            lensFov = lensFovRad(params).toFloat(),
            blend = SEAM_BLEND.toFloat(),
            crop = crop,
            stereo = stereo,
            param = columnMajor(paramRotation(params)),
        )
    }

    fun columnMajor(m: DoubleArray): FloatArray = floatArrayOf(
        m[0].toFloat(), m[3].toFloat(), m[6].toFloat(),
        m[1].toFloat(), m[4].toFloat(), m[7].toFloat(),
        m[2].toFloat(), m[5].toFloat(), m[8].toFloat(),
    )

    // ---- Bedienung ----

    data class View(
        val yaw: Double = 0.0,
        val pitch: Double = 0.0,
        val fov: Double = FOV_DEFAULT,
        val display: PanoDisplay = PanoDisplay.DEFAULT,
    ) {
        val planet: Boolean get() = display == PanoDisplay.PLANET
    }

    // ---- Darstellungen „Rohansicht“ und „Flach“ (wie der Shader) ----

    /** Seitenverhältnis der Darstellung „Flach“ (equirektangular). */
    const val FLAT_ASPECT = 2.0

    /**
     * Eingepasster Inhalt mit Seitenverhältnis [contentAspect] auf einem Bildschirm mit [screenAspect]: Texturkoordinate
     * (0…1, v nach unten) des Bildschirmpunkts (ndc −1…1, y nach oben); null = schwarzer Rand.
     */
    fun fitUv(ndcX: Double, ndcY: Double, screenAspect: Double, contentAspect: Double): DoubleArray? {
        val c = safeAspect(contentAspect)
        val sx = max(screenAspect / c, 1.0)
        val sy = max(c / screenAspect, 1.0)
        val u = ndcX * sx * 0.5 + 0.5
        val v = -ndcY * sy * 0.5 + 0.5
        return if (u < 0 || u > 1 || v < 0 || v > 1) null else doubleArrayOf(u, v)
    }

    /** Seitenverhältnis für den Shader: unbekannt bzw. ungültig → 2:1. */
    fun safeAspect(aspect: Double): Double = if (aspect.isFinite() && aspect > 0) aspect else FLAT_ASPECT

    /** „Flach“: Blickrichtung zu einer Stelle (u, v) des 2:1-Panoramas – Umkehrung von [equirectUv]. */
    fun flatRay(u: Double, v: Double): DoubleArray {
        val lon = (u - 0.5) * 2 * PI
        val lat = (v - 0.5) * PI
        return doubleArrayOf(cos(lat) * sin(lon), sin(lat), cos(lat) * cos(lon))
    }

    /** Sichtbare Breite des eingepassten 2:1-Panoramas in Pixeln. */
    fun flatImageWidth(width: Double, height: Double): Double = min(width, height * FLAT_ASPECT)

    /** Waagerechtes Ziehen in „Flach“ um [dx] Pixel bei Panoramabreite [imageWidth]: das Bild folgt dem Finger. */
    fun dragFlat(view: View, dx: Double, imageWidth: Double): View =
        view.copy(yaw = wrapAngle(view.yaw - dx * 2 * PI / max(1.0, imageWidth)))

    /**
     * Blickdrehung je Darstellung (Gieren, Nicken): Rundumsicht wie eingestellt, Little Planet blickt senkrecht nach
     * unten, Flach nur gegiert (Horizont bleibt waagerecht), Rohansicht ohne Drehung (der Shader nutzt sie nicht).
     */
    fun displayAngles(view: View): DoubleArray = when (view.display) {
        PanoDisplay.SPHERE -> doubleArrayOf(view.yaw, view.pitch)
        PanoDisplay.PLANET -> doubleArrayOf(view.yaw, -PI / 2)
        PanoDisplay.FLAT -> doubleArrayOf(view.yaw, 0.0)
        PanoDisplay.RAW -> doubleArrayOf(0.0, 0.0)
    }

    /** Sichtfeld für den Shader: Little Planet weiter (stereografisch), sonst wie eingestellt. */
    fun displayFov(view: View): Double = if (view.planet) min(view.fov * 1.6, 2.6) else view.fov

    fun clampPitch(p: Double): Double = p.coerceIn(-PITCH_LIMIT, PITCH_LIMIT)
    fun clampFov(f: Double): Double = f.coerceIn(FOV_MIN, FOV_MAX)

    fun wrapAngle(a: Double): Double {
        val t = 2 * PI
        return ((a + PI) % t + t) % t - PI
    }

    /** Ziehen um (dx, dy) Pixel bei Höhe h: das Bild folgt dem Finger. */
    fun drag(view: View, dx: Double, dy: Double, h: Double): View {
        val k = view.fov / max(1.0, h)
        return view.copy(yaw = wrapAngle(view.yaw - dx * k), pitch = clampPitch(view.pitch + dy * k))
    }

    fun zoom(view: View, factor: Double): View = view.copy(fov = clampFov(view.fov * factor))

    /**
     * Blickrichtung des Geräts aus der Drehmatrix von SensorManager.getRotationMatrixFromVector (Gerät → Welt
     * Ost/Nord/Oben, zeilenweise 3×3): die Rückseite (−z des Geräts) zeigt dorthin. Ergebnis: Gieren (Kompass,
     * rechts positiv) und Nicken (oben positiv), Bogenmaß.
     */
    fun deviceYawPitch(r: FloatArray): DoubleArray {
        val east = -r[2].toDouble()
        val north = -r[5].toDouble()
        val up = -r[8].toDouble()
        val yaw = atan2(east, north)
        val pitch = asin(up.coerceIn(-1.0, 1.0))
        return doubleArrayOf(yaw, pitch)
    }

    private fun finite(v: Double?): Double = if (v != null && v.isFinite()) v else 0.0
}
