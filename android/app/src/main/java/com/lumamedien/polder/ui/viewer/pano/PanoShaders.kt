package com.lumamedien.polder.ui.viewer.pano

/**
 * GLSL-ES-2.0-Shader der 360°-Ansicht (wie web/js/sphere.js): je Bildpunkt Blickrichtung → Texturkoordinate
 * (equirectangular oder Dual-Fisheye mit weicher Naht). Mathematik und Tests: [com.lumamedien.polder.data.pano.SphereMath].
 * Zwei Varianten: Foto (sampler2D, Zeile 0 der Bitmap = oben) und Video (samplerExternalOES aus einer SurfaceTexture
 * mit deren Transformationsmatrix; dort liegt t = 0 unten, deshalb 1 − v).
 *
 * Darstellungen (uDisplay = [com.lumamedien.polder.data.pano.PanoDisplay.shaderMode]): 0 = Rundumsicht
 * (Zentralprojektion), 1 = Rohansicht (Textur wie gespeichert, eingepasst mit uContentAspect), 2 = Flach (Kugel als
 * 2:1-Panorama, eingepasst; SphereMath.fitUv/flatRay), 3 = Little Planet (stereografisch). Umschalten ändert nur
 * Uniforms – Textur und Player bleiben.
 */
internal object PanoShaders {

    const val VERTEX = """
attribute vec2 aPos;
varying vec2 vNdc;
void main() {
  vNdc = aPos;
  gl_Position = vec4(aPos, 0.0, 1.0);
}
"""

    private const val BODY = """
varying vec2 vNdc;
uniform mat3 uView;
uniform mat3 uParam;
uniform float uTanHalf;
uniform float uAspect;
uniform int uDisplay;
uniform float uContentAspect;
uniform int uMode;
uniform float uLensFov;
uniform float uBlend;
uniform vec4 uCrop;
uniform vec2 uStereo;
const float PI = 3.14159265358979;

vec2 fisheye(vec3 d, bool front, out float inside) {
  float z = front ? d.z : -d.z;
  float angle = acos(clamp(z, -1.0, 1.0));
  float theta = angle / PI;
  float h = length(d.xy);
  float lh = h > 0.0 ? h : 1.0;
  float r0 = uLensFov / (2.0 * PI);
  vec2 l = theta * (d.xy / lh) / r0;
  inside = (angle <= uLensFov * 0.5 + 0.0001) ? 1.0 : 0.0;
  vec2 ul = l * 0.5 + 0.5;
  return vec2(front ? 0.5 + ul.x * 0.5 : 0.5 * (1.0 - ul.x), ul.y);
}

vec2 fitUv(float content) {
  vec2 s = vec2(max(uAspect / content, 1.0), max(content / uAspect, 1.0));
  return vec2(vNdc.x * s.x, -vNdc.y * s.y) * 0.5 + 0.5;
}

bool outside(vec2 uv) {
  return uv.x < 0.0 || uv.x > 1.0 || uv.y < 0.0 || uv.y > 1.0;
}

void main() {
  if (uDisplay == 1) {
    vec2 raw = fitUv(uContentAspect);
    if (outside(raw)) { gl_FragColor = vec4(0.0, 0.0, 0.0, 1.0); return; }
    gl_FragColor = vec4(sampleTex(raw).rgb, 1.0);
    return;
  }
  vec3 r;
  if (uDisplay == 2) {
    vec2 f = fitUv(2.0);
    if (outside(f)) { gl_FragColor = vec4(0.0, 0.0, 0.0, 1.0); return; }
    float lon = (f.x - 0.5) * 2.0 * PI;
    float lat = (f.y - 0.5) * PI;
    r = vec3(cos(lat) * sin(lon), sin(lat), cos(lat) * cos(lon));
  } else {
    vec2 p = vec2(vNdc.x * uTanHalf * uAspect, -vNdc.y * uTanHalf);
    if (uDisplay == 3) {
      p *= 2.0;
      float r2 = dot(p, p);
      r = vec3(2.0 * p, 1.0 - r2) / (1.0 + r2);
    } else {
      r = normalize(vec3(p, 1.0));
    }
  }
  vec3 d = uParam * (uView * r);
  if (uMode == 1) {
    float a = acos(clamp(d.z, -1.0, 1.0));
    float b = max(0.0001, min(uBlend, uLensFov * 0.5 - PI * 0.5));
    float t = clamp((a - (PI * 0.5 - b)) / (2.0 * b), 0.0, 1.0);
    float w = 1.0 - t * t * (3.0 - 2.0 * t);
    float inF;
    float inB;
    vec2 uf = fisheye(d, true, inF);
    vec2 ub = fisheye(d, false, inB);
    float wf = w * inF;
    float wb = (1.0 - w) * inB;
    if (wf + wb <= 0.0) { wf = inF; wb = inB; }
    float sum = wf + wb;
    if (sum <= 0.0) { gl_FragColor = vec4(0.0, 0.0, 0.0, 1.0); return; }
    vec4 c = sampleTex(uf) * wf + sampleTex(ub) * wb;
    gl_FragColor = vec4(c.rgb / sum, 1.0);
  } else {
    float u = atan(d.x, d.z) / PI * 0.5 + 0.5;
    float v = asin(clamp(d.y, -1.0, 1.0)) / (PI * 0.5) * 0.5 + 0.5;
    vec2 uv = (vec2(u, v) - uCrop.xy) / uCrop.zw;
    if (uv.x < 0.0 || uv.x > 1.0 || uv.y < 0.0 || uv.y > 1.0) { gl_FragColor = vec4(0.0, 0.0, 0.0, 1.0); return; }
    gl_FragColor = vec4(sampleTex(uv * uStereo).rgb, 1.0);
  }
}
"""

    private const val HEADER = """
#ifdef GL_FRAGMENT_PRECISION_HIGH
precision highp float;
#else
precision mediump float;
#endif
"""

    /** Foto: Bitmap als GL_TEXTURE_2D. */
    const val FRAGMENT_IMAGE = HEADER + """
uniform sampler2D uTex;
vec4 sampleTex(vec2 uv) { return texture2D(uTex, uv); }
""" + BODY

    /** Video: SurfaceTexture als GL_TEXTURE_EXTERNAL_OES. */
    const val FRAGMENT_VIDEO = "#extension GL_OES_EGL_image_external : require\n" + HEADER + """
uniform samplerExternalOES uTex;
uniform mat4 uTexMatrix;
vec4 sampleTex(vec2 uv) { return texture2D(uTex, (uTexMatrix * vec4(uv.x, 1.0 - uv.y, 0.0, 1.0)).xy); }
""" + BODY
}
