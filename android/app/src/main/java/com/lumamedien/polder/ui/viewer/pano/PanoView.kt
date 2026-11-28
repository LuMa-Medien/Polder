package com.lumamedien.polder.ui.viewer.pano

import android.content.Context
import android.graphics.Bitmap
import android.hardware.Sensor
import android.hardware.SensorEvent
import android.hardware.SensorEventListener
import android.hardware.SensorManager
import android.opengl.GLSurfaceView
import android.view.Surface
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.gestures.detectTransformGestures
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalView
import androidx.compose.ui.viewinterop.AndroidView
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LifecycleEventEffect
import com.lumamedien.polder.data.pano.PanoDisplay
import com.lumamedien.polder.data.pano.SphereMath
import com.lumamedien.polder.data.remote.dto.ProjectionParamsDto

/**
 * Zustand einer 360°-Ansicht: Blickrichtung, Zoom, Darstellung ([PanoDisplay]), Bewegungssensor. Änderungen gehen
 * sofort an den Renderer (eigener GL-Thread, RENDERMODE_WHEN_DIRTY).
 */
@Stable
internal class PanoState(display: PanoDisplay = PanoDisplay.DEFAULT) {
    var view by mutableStateOf(SphereMath.View(display = display))
        private set
    var gyro by mutableStateOf(false)

    /** Seitenverhältnis des Inhalts (Rohansicht); 0 = noch unbekannt (Foto: aus der Bitmap). */
    private var contentAspect = 0f

    internal var renderer: PanoRenderer? = null
        set(value) {
            field = value
            value?.view = view
            if (value != null && contentAspect > 0f) value.contentAspect = contentAspect
        }

    val display: PanoDisplay get() = view.display

    /** Gieren aus Fingerbewegungen, während der Bewegungssensor aktiv ist (Sensor liefert den Rest). */
    internal var gyroYawOffset = 0.0

    fun update(v: SphereMath.View) {
        view = v
        renderer?.view = v
    }

    fun drag(dx: Float, dy: Float, width: Int, height: Int) {
        val next = when (view.display) {
            PanoDisplay.RAW -> return
            PanoDisplay.FLAT -> SphereMath.dragFlat(view, dx.toDouble(), SphereMath.flatImageWidth(width.toDouble(), height.toDouble()))
            else -> SphereMath.drag(view, dx.toDouble(), if (gyro) 0.0 else dy.toDouble(), height.toDouble())
        }
        if (gyro) gyroYawOffset += next.yaw - view.yaw
        update(next)
    }

    fun zoom(factor: Float) {
        if (view.display.zoomable) update(SphereMath.zoom(view, factor.toDouble()))
    }

    /** Blickrichtung und Zoom zurücksetzen; die Darstellung bleibt. */
    fun reset() {
        gyroYawOffset = 0.0
        update(SphereMath.View(display = view.display))
    }

    /** Darstellung wechseln (sofort, ohne Neuladen); der Bewegungssensor gilt nur in der Rundumsicht. */
    fun setDisplay(display: PanoDisplay) {
        if (display == view.display) return
        if (!display.gyro) gyro = false
        update(view.copy(display = display))
    }

    /** Seitenverhältnis des Inhalts (Video: aus dem Player bzw. den Metadaten der Quelle). */
    fun setContentSize(width: Int, height: Int) {
        if (width <= 0 || height <= 0) return
        contentAspect = width.toFloat() / height
        renderer?.contentAspect = contentAspect
    }
}

/**
 * GLSurfaceView mit [PanoRenderer] und Gesten: Ziehen dreht, Pinch zoomt, Doppeltipp setzt zurück, Tippen meldet
 * [onTap] (Leisten). [bitmap] = Foto (Video: [videoMode] = true, die Surface kommt über [onVideoSurface]).
 */
@Composable
internal fun PanoSurface(
    state: PanoState,
    projection: String,
    params: ProjectionParamsDto?,
    videoMode: Boolean,
    bitmap: Bitmap?,
    onVideoSurface: (Surface?) -> Unit,
    onTap: () -> Unit,
    modifier: Modifier = Modifier,
) {
    val latestSurface by rememberUpdatedState(onVideoSurface)
    val latestTap by rememberUpdatedState(onTap)
    var glView by remember { mutableStateOf<GLSurfaceView?>(null) }
    LaunchedEffect(glView, projection, params) {
        state.renderer?.setProjection(projection, params)
    }
    LaunchedEffect(glView, bitmap) {
        if (bitmap != null) state.renderer?.setBitmap(bitmap)
    }
    LifecycleEventEffect(Lifecycle.Event.ON_PAUSE) { glView?.onPause() }
    LifecycleEventEffect(Lifecycle.Event.ON_RESUME) { glView?.onResume() }
    GyroEffect(state)
    Box(
        modifier
            .fillMaxSize()
            .pointerInput(state) {
                detectTransformGestures { _, pan, zoom, _ ->
                    if (pan.x != 0f || pan.y != 0f) state.drag(pan.x, pan.y, size.width, size.height)
                    if (zoom != 1f && zoom > 0f) state.zoom(1f / zoom)
                }
            }
            .pointerInput(state) {
                detectTapGestures(onTap = { latestTap() }, onDoubleTap = { state.reset() })
            },
    ) {
        AndroidView(
            factory = { ctx ->
                GLSurfaceView(ctx).apply {
                    setEGLContextClientVersion(2)
                    preserveEGLContextOnPause = true
                    val r = PanoRenderer(this, videoMode) { s -> latestSurface(s) }
                    setRenderer(r)
                    renderMode = GLSurfaceView.RENDERMODE_WHEN_DIRTY
                    state.renderer = r
                    r.setProjection(projection, params)
                    if (bitmap != null) r.setBitmap(bitmap)
                    glView = this
                }
            },
            onRelease = { v ->
                val r = state.renderer
                state.renderer = null
                if (r != null) {
                    v.queueEvent { r.releaseGl() }
                    r.release()
                }
                v.onPause()
                glView = null
            },
            modifier = Modifier.fillMaxSize(),
        )
    }
}

/**
 * „Bewegen zum Umsehen“: Lagesensor (Game-Rotation-Vector ohne Kompass-Sprünge, sonst Rotation-Vector). Gieren
 * folgt der Drehung relativ zum Einschalten, Nicken der absoluten Neigung (Gerät senkrecht = Horizont).
 */
@Composable
private fun GyroEffect(state: PanoState) {
    val context = LocalContext.current
    val view = LocalView.current
    val enabled = state.gyro && state.display.gyro
    DisposableEffect(enabled) {
        if (!enabled) return@DisposableEffect onDispose { }
        val sm = context.getSystemService(Context.SENSOR_SERVICE) as? SensorManager
        val sensor = sm?.getDefaultSensor(Sensor.TYPE_GAME_ROTATION_VECTOR) ?: sm?.getDefaultSensor(Sensor.TYPE_ROTATION_VECTOR)
        if (sm == null || sensor == null) {
            state.gyro = false
            return@DisposableEffect onDispose { }
        }
        val raw = FloatArray(9)
        val remapped = FloatArray(9)
        var startYaw: Double? = null
        val baseYaw = state.view.yaw
        state.gyroYawOffset = 0.0
        val listener = object : SensorEventListener {
            override fun onSensorChanged(event: SensorEvent) {
                SensorManager.getRotationMatrixFromVector(raw, event.values)
                val (ax, ay) = when (view.display?.rotation ?: Surface.ROTATION_0) {
                    Surface.ROTATION_90 -> SensorManager.AXIS_Y to SensorManager.AXIS_MINUS_X
                    Surface.ROTATION_180 -> SensorManager.AXIS_MINUS_X to SensorManager.AXIS_MINUS_Y
                    Surface.ROTATION_270 -> SensorManager.AXIS_MINUS_Y to SensorManager.AXIS_X
                    else -> SensorManager.AXIS_X to SensorManager.AXIS_Y
                }
                SensorManager.remapCoordinateSystem(raw, ax, ay, remapped)
                val yp = SphereMath.deviceYawPitch(remapped)
                val first = startYaw ?: yp[0].also { startYaw = it }
                val yaw = SphereMath.wrapAngle(baseYaw + state.gyroYawOffset + (yp[0] - first))
                state.update(state.view.copy(yaw = yaw, pitch = SphereMath.clampPitch(yp[1])))
            }

            override fun onAccuracyChanged(sensor: Sensor?, accuracy: Int) = Unit
        }
        sm.registerListener(listener, sensor, SensorManager.SENSOR_DELAY_GAME)
        onDispose { sm.unregisterListener(listener) }
    }
}
