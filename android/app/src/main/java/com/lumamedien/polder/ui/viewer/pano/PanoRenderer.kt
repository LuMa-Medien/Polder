package com.lumamedien.polder.ui.viewer.pano

import android.graphics.Bitmap
import android.graphics.SurfaceTexture
import android.opengl.GLES11Ext
import android.opengl.GLES20
import android.opengl.GLSurfaceView
import android.opengl.GLUtils
import android.os.Handler
import android.os.Looper
import android.util.Log
import android.view.Surface
import com.lumamedien.polder.data.pano.SphereMath
import com.lumamedien.polder.data.remote.dto.ProjectionParamsDto
import java.nio.ByteBuffer
import java.nio.ByteOrder
import java.nio.FloatBuffer
import java.util.concurrent.atomic.AtomicBoolean
import javax.microedition.khronos.egl.EGLConfig
import javax.microedition.khronos.opengles.GL10
import kotlin.math.tan

/**
 * OpenGL-ES-2.0-Renderer der 360°-Ansicht (GLSurfaceView, RENDERMODE_WHEN_DIRTY). Ein Vollbild-Dreieckspaar;
 * der Fragment-Shader ([PanoShaders]) rechnet je Bildpunkt die Blickrichtung in eine Texturkoordinate um.
 *
 * Foto: [setBitmap] (Software-Bitmap, höchstens [maxTextureSize]); die Bitmap bleibt bis [release] referenziert,
 * damit sie nach einem Verlust des GL-Kontexts erneut hochgeladen werden kann.
 * Video: [videoMode] = true → eine SurfaceTexture (GL_TEXTURE_EXTERNAL_OES) entsteht auf dem GL-Thread, ihre
 * Surface wird über [onVideoSurface] auf dem Main-Thread gemeldet (→ ExoPlayer.setVideoSurface). Dual-Fisheye-Videos
 * mit getrennten Linsenspuren kann ein Player nicht liefern – die Quellenwahl ([com.lumamedien.polder.data.pano.PanoSources])
 * nimmt dann das Proxy-Video (LRV).
 *
 * Ansicht ([view], samt Darstellung) und Projektion werden vom Main-Thread gesetzt (@Volatile) und beim nächsten Bild
 * übernommen – ein Wechsel der Darstellung lässt Textur, Surface und Player unberührt.
 */
internal class PanoRenderer(
    private val glView: GLSurfaceView,
    private val videoMode: Boolean,
    private val onVideoSurface: (Surface?) -> Unit = {},
) : GLSurfaceView.Renderer {

    @Volatile var view: SphereMath.View = SphereMath.View()
        set(value) {
            field = value
            glView.requestRender()
        }

    /** Seitenverhältnis des Inhalts (Breite/Höhe) für die Rohansicht: Foto aus der Bitmap, Video aus dem Player. */
    @Volatile var contentAspect: Float = SphereMath.FLAT_ASPECT.toFloat()
        set(value) {
            field = SphereMath.safeAspect(value.toDouble()).toFloat()
            glView.requestRender()
        }

    @Volatile private var uniforms: SphereMath.Uniforms? = null
    @Volatile private var pendingBitmap: Bitmap? = null
    @Volatile var maxTextureSize: Int = 4096
        private set

    private var bitmap: Bitmap? = null
    private var program = 0
    private var texture = 0
    private var surfaceTexture: SurfaceTexture? = null
    private var surface: Surface? = null
    private val frameAvailable = AtomicBoolean(false)
    private val texMatrix = FloatArray(16)
    private var width = 1
    private var height = 1
    private val main = Handler(Looper.getMainLooper())
    private val quad: FloatBuffer = ByteBuffer.allocateDirect(12 * 4).order(ByteOrder.nativeOrder()).asFloatBuffer().apply {
        put(floatArrayOf(-1f, -1f, 1f, -1f, -1f, 1f, -1f, 1f, 1f, -1f, 1f, 1f))
        position(0)
    }
    private val loc = HashMap<String, Int>()

    fun setProjection(projection: String, params: ProjectionParamsDto?) {
        uniforms = SphereMath.uniforms(projection, params)
        glView.requestRender()
    }

    /** Foto übernehmen (Upload auf dem GL-Thread). */
    fun setBitmap(b: Bitmap) {
        pendingBitmap = b
        if (b.width > 0 && b.height > 0) contentAspect = b.width.toFloat() / b.height
        glView.requestRender()
    }

    override fun onSurfaceCreated(gl: GL10?, config: EGLConfig?) {
        // Neuer Kontext (auch nach Verlust): alles neu anlegen
        val max = IntArray(1)
        GLES20.glGetIntegerv(GLES20.GL_MAX_TEXTURE_SIZE, max, 0)
        if (max[0] > 0) maxTextureSize = max[0]
        program = buildProgram(PanoShaders.VERTEX, if (videoMode) PanoShaders.FRAGMENT_VIDEO else PanoShaders.FRAGMENT_IMAGE)
        loc.clear()
        val tex = IntArray(1)
        GLES20.glGenTextures(1, tex, 0)
        texture = tex[0]
        val target = if (videoMode) GLES11Ext.GL_TEXTURE_EXTERNAL_OES else GLES20.GL_TEXTURE_2D
        GLES20.glBindTexture(target, texture)
        GLES20.glTexParameteri(target, GLES20.GL_TEXTURE_MIN_FILTER, GLES20.GL_LINEAR)
        GLES20.glTexParameteri(target, GLES20.GL_TEXTURE_MAG_FILTER, GLES20.GL_LINEAR)
        GLES20.glTexParameteri(target, GLES20.GL_TEXTURE_WRAP_S, GLES20.GL_CLAMP_TO_EDGE)
        GLES20.glTexParameteri(target, GLES20.GL_TEXTURE_WRAP_T, GLES20.GL_CLAMP_TO_EDGE)
        if (videoMode) {
            releaseVideoSurface()
            val st = SurfaceTexture(texture)
            st.setOnFrameAvailableListener {
                frameAvailable.set(true)
                glView.requestRender()
            }
            val s = Surface(st)
            surfaceTexture = st
            surface = s
            main.post { onVideoSurface(s) }
        } else {
            // nach Kontextverlust die gemerkte Bitmap erneut hochladen
            if (pendingBitmap == null) pendingBitmap = bitmap
        }
    }

    override fun onSurfaceChanged(gl: GL10?, w: Int, h: Int) {
        width = w.coerceAtLeast(1)
        height = h.coerceAtLeast(1)
        GLES20.glViewport(0, 0, width, height)
    }

    override fun onDrawFrame(gl: GL10?) {
        GLES20.glClearColor(0f, 0f, 0f, 1f)
        GLES20.glClear(GLES20.GL_COLOR_BUFFER_BIT)
        if (program == 0) return
        GLES20.glUseProgram(program)
        GLES20.glActiveTexture(GLES20.GL_TEXTURE0)
        if (videoMode) {
            val st = surfaceTexture ?: return
            GLES20.glBindTexture(GLES11Ext.GL_TEXTURE_EXTERNAL_OES, texture)
            if (frameAvailable.getAndSet(false)) {
                try {
                    st.updateTexImage()
                } catch (e: RuntimeException) {
                    Log.w(TAG, "Videobild nicht übernommen", e)
                }
            }
            st.getTransformMatrix(texMatrix)
            GLES20.glUniformMatrix4fv(u("uTexMatrix"), 1, false, texMatrix, 0)
        } else {
            GLES20.glBindTexture(GLES20.GL_TEXTURE_2D, texture)
            val b = pendingBitmap
            if (b != null && !b.isRecycled) {
                pendingBitmap = null
                GLUtils.texImage2D(GLES20.GL_TEXTURE_2D, 0, b, 0)
                bitmap = b
            }
            if (bitmap == null) return
        }
        val un = uniforms ?: return
        val v = view
        GLES20.glUniform1i(u("uTex"), 0)
        val angles = SphereMath.displayAngles(v)
        GLES20.glUniformMatrix3fv(u("uView"), 1, false, SphereMath.columnMajor(SphereMath.viewRotation(angles[0], angles[1])), 0)
        GLES20.glUniformMatrix3fv(u("uParam"), 1, false, un.param, 0)
        GLES20.glUniform1f(u("uTanHalf"), tan(SphereMath.displayFov(v) / 2).toFloat())
        GLES20.glUniform1f(u("uAspect"), width.toFloat() / height)
        GLES20.glUniform1i(u("uDisplay"), v.display.shaderMode)
        GLES20.glUniform1f(u("uContentAspect"), contentAspect)
        GLES20.glUniform1i(u("uMode"), un.mode)
        GLES20.glUniform1f(u("uLensFov"), un.lensFov)
        GLES20.glUniform1f(u("uBlend"), un.blend)
        GLES20.glUniform4fv(u("uCrop"), 1, un.crop, 0)
        GLES20.glUniform2fv(u("uStereo"), 1, un.stereo, 0)
        val pos = GLES20.glGetAttribLocation(program, "aPos")
        GLES20.glEnableVertexAttribArray(pos)
        GLES20.glVertexAttribPointer(pos, 2, GLES20.GL_FLOAT, false, 0, quad)
        GLES20.glDrawArrays(GLES20.GL_TRIANGLES, 0, 6)
        GLES20.glDisableVertexAttribArray(pos)
    }

    private fun u(name: String): Int = loc.getOrPut(name) { GLES20.glGetUniformLocation(program, name) }

    private fun buildProgram(vs: String, fs: String): Int {
        val v = compile(GLES20.GL_VERTEX_SHADER, vs)
        val f = compile(GLES20.GL_FRAGMENT_SHADER, fs)
        if (v == 0 || f == 0) return 0
        val p = GLES20.glCreateProgram()
        GLES20.glAttachShader(p, v)
        GLES20.glAttachShader(p, f)
        GLES20.glLinkProgram(p)
        val ok = IntArray(1)
        GLES20.glGetProgramiv(p, GLES20.GL_LINK_STATUS, ok, 0)
        GLES20.glDeleteShader(v)
        GLES20.glDeleteShader(f)
        if (ok[0] == 0) {
            Log.w(TAG, "Shader-Programm: ${GLES20.glGetProgramInfoLog(p)}")
            GLES20.glDeleteProgram(p)
            return 0
        }
        return p
    }

    private fun compile(type: Int, src: String): Int {
        val s = GLES20.glCreateShader(type)
        GLES20.glShaderSource(s, src)
        GLES20.glCompileShader(s)
        val ok = IntArray(1)
        GLES20.glGetShaderiv(s, GLES20.GL_COMPILE_STATUS, ok, 0)
        if (ok[0] == 0) {
            Log.w(TAG, "Shader: ${GLES20.glGetShaderInfoLog(s)}")
            GLES20.glDeleteShader(s)
            return 0
        }
        return s
    }

    private fun releaseVideoSurface() {
        val s = surface
        val st = surfaceTexture
        surface = null
        surfaceTexture = null
        if (s != null) {
            main.post { onVideoSurface(null) }
            s.release()
        }
        st?.release()
    }

    /** Auf dem GL-Thread aufräumen (GLSurfaceView.queueEvent) – vor dem Entfernen der Ansicht. */
    fun releaseGl() {
        if (texture != 0) GLES20.glDeleteTextures(1, intArrayOf(texture), 0)
        if (program != 0) GLES20.glDeleteProgram(program)
        texture = 0
        program = 0
        releaseVideoSurface()
    }

    /** Referenzen freigeben (Main-Thread). Die Bitmap gehört Coil/dem Aufrufer und wird nicht recycelt. */
    fun release() {
        bitmap = null
        pendingBitmap = null
    }

    private companion object {
        const val TAG = "PanoRenderer"
    }
}
