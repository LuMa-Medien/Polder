// WebGL-Viewer für 360°-Fotos und -Videos (ohne Bibliothek, ohne Build-Schritt; CSP-konform: keine Inline-Skripte,
// kein eval, Shader als Zeichenketten aus sphere.js). Ein Vollbild-Dreieckspaar, der Fragment-Shader rechnet je
// Bildpunkt die Blickrichtung in eine Texturkoordinate um (equirectangular oder Dual-Fisheye mit weicher Naht).
//
// Bedienung: Ziehen (Maus/Touch) dreht, Mausrad/Pinch zoomt, Doppelklick setzt die Ansicht zurück; Tastatur
// (wenn die Ansicht den Fokus hat): Pfeile drehen, +/− zoomen, P = kleiner Planet, 0 = zurücksetzen.
//
// Darstellungen (setDisplay, sphere.js DISPLAY_MODES): 360°, Rohansicht, Flach, Little Planet – nur Uniforms ändern
// sich, Textur und Video bleiben (kein Neuladen, kein Zeitsprung). Quellen: Foto (setImage), <video> (setVideo) oder
// eine Bildquelle mit je Linse einem VideoFrame (setFrameSource, dualtrack.js: takeFrames() → [Spur 0, Spur 1]).

import {
  FOV_DEFAULT, FRAGMENT_SHADER, VERTEX_SHADER, clampFov, clampPitch, displayAspect, displayUniforms, dragView, fitScale,
  normalizeDisplay, toColumnMajor, uniformsFor, viewRotation, wrapAngle,
} from './sphere.js';
import { t } from './i18n.js';

const KEY_STEP = 5 * (Math.PI / 180);

export class PanoViewer {
  /**
   * @param {HTMLElement} container
   * @param {{onError?: (msg: string) => void, display?: string, onDisplay?: (mode: string) => void}} [o]
   */
  constructor(container, o = {}) {
    this.o = o;
    this.canvas = document.createElement('canvas');
    this.canvas.className = 'v-pano';
    this.canvas.tabIndex = 0;
    this.canvas.setAttribute('aria-label', t('photos.panoviewer.label'));
    container.appendChild(this.canvas);
    const opts = { antialias: false, depth: false, stencil: false, premultipliedAlpha: false, preserveDrawingBuffer: false };
    const gl = this.canvas.getContext('webgl2', opts) || this.canvas.getContext('webgl', opts);
    if (!gl) {
      this.canvas.remove();
      throw new Error(t('photos.panoviewer.no_webgl'));
    }
    this.gl = gl;
    this.maxTexture = gl.getParameter(gl.MAX_TEXTURE_SIZE) || 4096;
    this.view = { yaw: 0, pitch: 0, fov: FOV_DEFAULT };
    this.display = normalizeDisplay(o.display);
    this.projection = 'equirectangular';
    this.params = {};
    this.source = null;
    this.video = null;
    this.frameSource = null;
    this.twoTex = false;
    this.contentSize = [0, 0]; // gespeicherte Größe der Quelle (Rohansicht; bei zwei Spuren je Spur)
    this.dirty = true;
    this.destroyed = false;
    this.setupGl();
    this.setupInput();
    this.resizeObs = new ResizeObserver(() => this.resize());
    this.resizeObs.observe(this.canvas);
    this.resize();
    this.frame = requestAnimationFrame(() => this.loop());
  }

  setupGl() {
    const gl = this.gl;
    const compile = (type, src) => {
      const s = gl.createShader(type);
      gl.shaderSource(s, src);
      gl.compileShader(s);
      if (!gl.getShaderParameter(s, gl.COMPILE_STATUS)) throw new Error(`Shader: ${gl.getShaderInfoLog(s)}`);
      return s;
    };
    const prog = gl.createProgram();
    gl.attachShader(prog, compile(gl.VERTEX_SHADER, VERTEX_SHADER));
    gl.attachShader(prog, compile(gl.FRAGMENT_SHADER, FRAGMENT_SHADER));
    gl.linkProgram(prog);
    if (!gl.getProgramParameter(prog, gl.LINK_STATUS)) throw new Error(`Shader: ${gl.getProgramInfoLog(prog)}`);
    gl.useProgram(prog);
    this.prog = prog;
    const buf = gl.createBuffer();
    gl.bindBuffer(gl.ARRAY_BUFFER, buf);
    gl.bufferData(gl.ARRAY_BUFFER, new Float32Array([-1, -1, 1, -1, -1, 1, -1, 1, 1, -1, 1, 1]), gl.STATIC_DRAW);
    const loc = gl.getAttribLocation(prog, 'aPos');
    gl.enableVertexAttribArray(loc);
    gl.vertexAttribPointer(loc, 2, gl.FLOAT, false, 0, 0);
    this.u = {};
    for (const n of ['uTex', 'uTex2', 'uTwoTex', 'uView', 'uParam', 'uTanHalf', 'uAspect', 'uPlanet', 'uDisplay', 'uFit', 'uMode', 'uLensFov', 'uBlend', 'uCrop', 'uStereo']) {
      this.u[n] = gl.getUniformLocation(prog, n);
    }
    const texture = (unit) => {
      const t = gl.createTexture();
      gl.activeTexture(gl.TEXTURE0 + unit);
      gl.bindTexture(gl.TEXTURE_2D, t);
      gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MIN_FILTER, gl.LINEAR);
      gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MAG_FILTER, gl.LINEAR);
      gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_S, gl.CLAMP_TO_EDGE);
      gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_T, gl.CLAMP_TO_EDGE);
      return t;
    };
    // Einheit 1 = hintere Linse bei getrennten Spuren (sonst ungenutzt, aber mit 1×1 belegt)
    this.tex2 = texture(1);
    gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGB, 1, 1, 0, gl.RGB, gl.UNSIGNED_BYTE, new Uint8Array(3));
    this.tex = texture(0);
    gl.uniform1i(this.u.uTex, 0);
    gl.uniform1i(this.u.uTex2, 1);
    gl.uniform1i(this.u.uTwoTex, 0);
  }

  /** Bild in die Textur der Einheit 0 (Bild/vordere Linse) bzw. 1 (hintere Linse) laden. */
  upload(unit, src) {
    const gl = this.gl;
    gl.activeTexture(gl.TEXTURE0 + unit);
    gl.bindTexture(gl.TEXTURE_2D, unit ? this.tex2 : this.tex);
    try {
      gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGB, gl.RGB, gl.UNSIGNED_BYTE, src);
    } finally {
      gl.activeTexture(gl.TEXTURE0);
    }
  }

  setTwoTex(on) {
    this.twoTex = !!on;
    this.gl.uniform1i(this.u.uTwoTex, this.twoTex ? 1 : 0);
  }

  /** Projektion und Parameter (aus dem Media-Objekt) setzen. */
  setProjection(projection, params = {}) {
    this.projection = projection;
    this.params = params || {};
    const u = uniformsFor(projection, this.params);
    const gl = this.gl;
    gl.uniform1i(this.u.uMode, u.mode);
    gl.uniform1f(this.u.uLensFov, u.lensFov);
    gl.uniform1f(this.u.uBlend, u.blend);
    gl.uniform4fv(this.u.uCrop, u.crop);
    gl.uniform2fv(this.u.uStereo, u.stereo);
    gl.uniformMatrix3fv(this.u.uParam, false, toColumnMajor(u.param));
    this.dirty = true;
  }

  /** Foto (ImageBitmap/HTMLImageElement, höchstens maxTexture groß). */
  setImage(img, projection, params) {
    this.video = null;
    this.frameSource = null;
    this.setTwoTex(false);
    this.setProjection(projection, params);
    this.gl.pixelStorei(this.gl.UNPACK_FLIP_Y_WEBGL, false);
    this.upload(0, img);
    this.contentSize = [img.naturalWidth || img.width || 0, img.naturalHeight || img.height || 0];
    this.source = img;
    this.dirty = true;
  }

  /** Video als Textur; jedes neue Bild wird hochgeladen, solange es läuft. */
  setVideo(video, projection, params) {
    this.frameSource = null;
    this.setTwoTex(false);
    this.setProjection(projection, params);
    this.video = video;
    this.source = video;
    this.dirty = true;
  }

  /**
   * Bildquelle mit VideoFrames (Original im Browser, dualtrack.js). src.takeFrames() liefert je Darstellungsschritt
   * die neuen Bilder ([Spur 0] bzw. [Spur 0, Spur 1]) oder null; hochgeladene Bilder schließt die Ansicht.
   * @param {{takeFrames: () => (VideoFrame[]|null), tracks: number}} src
   */
  setFrameSource(src, projection, params) {
    this.video = null;
    this.setTwoTex(src.tracks > 1);
    this.setProjection(projection, params);
    this.frameSource = src;
    this.source = src;
    this.dirty = true;
  }

  /** Darstellung umschalten (360°, Rohansicht, Flach, Little Planet) – an derselben Stelle, ohne Neuladen. */
  setDisplay(mode) {
    const m = normalizeDisplay(mode);
    if (m === this.display) return;
    this.display = m;
    this.dirty = true;
    this.o.onDisplay?.(m);
  }

  /** Lässt sich in der aktuellen Darstellung umsehen (Ziehen/Zoomen)? */
  get rotatable() {
    return this.display === 'sphere' || this.display === 'planet';
  }

  get hasContent() {
    return !!this.source;
  }

  uploadVideoFrame() {
    const v = this.video;
    if (!v || v.readyState < 2 || !v.videoWidth) return false;
    try {
      this.upload(0, v);
    } catch (e) {
      this.o.onError?.(e?.message || t('photos.panoviewer.frame_unreadable'));
      this.video = null;
      return false;
    }
    this.contentSize = [v.videoWidth, v.videoHeight];
    return true;
  }

  /** Neue Bilder der Bildquelle hochladen und schließen (die Textur behält sie). */
  uploadFrames() {
    let frames = null;
    try {
      frames = this.frameSource.takeFrames();
    } catch {
      frames = null;
    }
    if (!frames?.length) return false;
    let ok = true;
    frames.forEach((f, i) => {
      if (!f) return;
      try {
        if (ok) {
          this.upload(i, f);
          if (i === 0) this.contentSize = [f.displayWidth || f.codedWidth || 0, f.displayHeight || f.codedHeight || 0];
        }
      } catch (e) {
        ok = false;
        this.o.onError?.(e?.message || t('photos.panoviewer.frame_unreadable'));
      } finally {
        f.close?.();
      }
    });
    if (!ok) this.frameSource = null;
    return ok;
  }

  loop() {
    if (this.destroyed) return;
    let draw = this.dirty;
    if (this.frameSource) draw = this.uploadFrames() || draw;
    else if (this.video && !this.video.paused) draw = this.uploadVideoFrame() || draw;
    else if (this.video && this.dirty) this.uploadVideoFrame();
    if (draw && this.source) this.render();
    this.dirty = false;
    this.frame = requestAnimationFrame(() => this.loop());
  }

  render() {
    const gl = this.gl;
    const w = this.canvas.width;
    const h = this.canvas.height;
    gl.viewport(0, 0, w, h);
    const v = this.view;
    const d = displayUniforms(this.display);
    const planet = d.planet === 1;
    const aspect = w / Math.max(1, h);
    gl.uniformMatrix3fv(this.u.uView, false, toColumnMajor(viewRotation(v.yaw, planet ? -Math.PI / 2 : v.pitch)));
    gl.uniform1f(this.u.uTanHalf, Math.tan((planet ? Math.min(v.fov * 1.6, 2.6) : v.fov) / 2));
    gl.uniform1f(this.u.uAspect, aspect);
    gl.uniform1i(this.u.uPlanet, d.planet);
    gl.uniform1i(this.u.uDisplay, d.display);
    const [cw, ch] = this.contentSize;
    gl.uniform2fv(this.u.uFit, fitScale(aspect, displayAspect(this.display, cw, ch, this.twoTex) || aspect));
    gl.drawArrays(gl.TRIANGLES, 0, 6);
  }

  resize() {
    const dpr = Math.min(2, window.devicePixelRatio || 1);
    const w = Math.max(1, Math.round(this.canvas.clientWidth * dpr));
    const h = Math.max(1, Math.round(this.canvas.clientHeight * dpr));
    if (this.canvas.width !== w || this.canvas.height !== h) {
      this.canvas.width = w;
      this.canvas.height = h;
      this.dirty = true;
    }
  }

  // --- Bedienung ---------------------------------------------------------------------

  setView(patch) {
    const v = { ...this.view, ...patch };
    v.yaw = wrapAngle(v.yaw);
    v.pitch = clampPitch(v.pitch);
    v.fov = clampFov(v.fov);
    this.view = v;
    this.dirty = true;
  }

  zoom(factor) {
    this.setView({ fov: this.view.fov * factor });
  }

  /** P: zwischen Little Planet und 360° wechseln. @returns {boolean} jetzt Planet */
  togglePlanet() {
    this.setDisplay(this.display === 'planet' ? 'sphere' : 'planet');
    return this.display === 'planet';
  }

  /** Blickrichtung und Zoom zurücksetzen (die gewählte Darstellung bleibt). */
  reset() {
    this.setView({ yaw: 0, pitch: 0, fov: FOV_DEFAULT });
  }

  setupInput() {
    const c = this.canvas;
    const pointers = new Map();
    let pinch = null;
    c.addEventListener('pointerdown', (e) => {
      if (e.button !== 0 && e.pointerType === 'mouse') return;
      c.focus({ preventScroll: true });
      c.setPointerCapture(e.pointerId);
      pointers.set(e.pointerId, { x: e.clientX, y: e.clientY });
      if (pointers.size === 2) {
        const [a, b] = [...pointers.values()];
        pinch = { d: Math.hypot(a.x - b.x, a.y - b.y), fov: this.view.fov };
      }
      c.classList.add('dragging');
      e.preventDefault();
    });
    c.addEventListener('pointermove', (e) => {
      const p = pointers.get(e.pointerId);
      if (!p) return;
      const dx = e.clientX - p.x;
      const dy = e.clientY - p.y;
      p.x = e.clientX;
      p.y = e.clientY;
      if (!this.rotatable) return;
      if (pointers.size >= 2 && pinch) {
        const [a, b] = [...pointers.values()];
        const d = Math.hypot(a.x - b.x, a.y - b.y);
        if (d > 0 && pinch.d > 0) this.setView({ fov: pinch.fov * (pinch.d / d) });
        return;
      }
      this.view = dragView(this.view, dx, dy, c.clientHeight);
      this.dirty = true;
    });
    const end = (e) => {
      pointers.delete(e.pointerId);
      if (pointers.size < 2) pinch = null;
      if (!pointers.size) c.classList.remove('dragging');
    };
    c.addEventListener('pointerup', end);
    c.addEventListener('pointercancel', end);
    c.addEventListener('wheel', (e) => {
      e.preventDefault();
      e.stopPropagation();
      if (this.rotatable) this.zoom(Math.exp(e.deltaY * (e.deltaMode === 1 ? 0.05 : 0.0015)));
    }, { passive: false });
    c.addEventListener('dblclick', (e) => {
      e.stopPropagation();
      this.reset();
    });
  }

  /** Tastatur (vom Viewer weitergereicht, wenn die Ansicht den Fokus hat). @returns {boolean} behandelt */
  key(e) {
    if (!this.rotatable && /^(Arrow(Left|Right|Up|Down)|[+=-])$/.test(e.key)) return true; // Flach/Roh: nichts zu drehen
    switch (e.key) {
      case 'ArrowLeft':
        this.setView({ yaw: this.view.yaw - KEY_STEP });
        return true;
      case 'ArrowRight':
        this.setView({ yaw: this.view.yaw + KEY_STEP });
        return true;
      case 'ArrowUp':
        this.setView({ pitch: this.view.pitch + KEY_STEP });
        return true;
      case 'ArrowDown':
        this.setView({ pitch: this.view.pitch - KEY_STEP });
        return true;
      case '+':
      case '=':
        this.zoom(1 / 1.15);
        return true;
      case '-':
        this.zoom(1.15);
        return true;
      case 'p':
      case 'P':
        this.togglePlanet();
        return true;
      case '0':
        this.reset();
        return true;
      default:
        return false;
    }
  }

  destroy() {
    this.destroyed = true;
    cancelAnimationFrame(this.frame);
    this.resizeObs.disconnect();
    this.video = null;
    this.frameSource = null;
    this.source = null;
    const gl = this.gl;
    gl.deleteTexture(this.tex);
    gl.deleteTexture(this.tex2);
    gl.deleteProgram(this.prog);
    // Grafikspeicher sofort freigeben (große Texturen)
    gl.getExtension('WEBGL_lose_context')?.loseContext();
    this.canvas.remove();
  }
}
