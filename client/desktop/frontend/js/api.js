import { t } from './i18n/index.js';

// Brücke zur Go-Seite (Wails). Die Webansicht hat keinen Netzwerkzugriff: Alles läuft über die
// gebundenen Methoden von App (app.go) – insbesondere `Call` für die lokale Schnittstelle des Dienstes
// (docs/AGENT-LOCAL-API.md). Erwartbare Zustände (Dienst aus, Backups gesperrt …) sind Fehlerklassen.

/** Fehler des Dienstes (HTTP ≥ 400). */
export class ApiError extends Error {
  constructor(status, code, message, retryAfter = 0) {
    super(message || t('api.errorStatus', { status }));
    this.name = 'ApiError';
    this.status = status;
    this.code = code || '';
    this.retryAfter = retryAfter;
  }
}

/** Der Dienst ist nicht erreichbar bzw. nicht nutzbar (Fehlerseite). */
export class ServiceUnavailable extends Error {
  constructor(info) {
    super(info?.message || t('api.unavailable'));
    this.name = 'ServiceUnavailable';
    this.info = info;
  }
}

/** Gibt es die Wails-Brücke? (Nicht, wenn index.html in einem normalen Browser geöffnet wird.) */
export function hasBridge() {
  return Boolean(window.go?.main?.App);
}

function app() {
  const a = window.go?.main?.App;
  if (!a) throw new Error(t('api.onlyInApp'));
  return a;
}

/**
 * Ruft die lokale Schnittstelle auf und liefert den JSON-Inhalt (null bei 204).
 * @throws {ApiError|ServiceUnavailable}
 */
export async function call(method, path, body = undefined) {
  const res = await app().Call(method, path, body === undefined ? '' : JSON.stringify(body));
  if (res.unavailable) throw new ServiceUnavailable(res.unavailable);
  if (res.status >= 400 || res.status === 0) throw new ApiError(res.status, res.code, res.message, res.retryAfter);
  return res.data ?? null;
}

export const get = (path) => call('GET', path);
export const post = (path, body) => call('POST', path, body ?? {});
export const del = (path) => call('DELETE', path);

/** Pfadteil sicher codieren (IDs, Dateinamen). */
export const seg = (s) => encodeURIComponent(String(s));

/** Native Funktionen der Oberfläche. */
export const native = {
  getState: () => app().GetState(),
  refresh: () => app().Refresh(),
  info: () => app().Info(),
  pickFolder: (title, startDir = '') => app().PickFolder(title, startDir),
  openUrl: (url) => app().OpenURL(url),
  copy: (text) => app().CopyText(text),
  getAutostart: () => app().GetAutostart(),
  setAutostart: (on) => app().SetAutostart(on),
  openFullDiskAccess: () => app().OpenFullDiskAccessSettings(),
  hideWindow: () => app().HideWindow(),
  getLanguage: () => app().GetLanguage(),
  setLanguage: (pref) => app().SetLanguage(pref),
  quit: () => app().Quit(),
};

/** Auf Zustandsmeldungen der Go-Seite hören; liefert die Abmeldefunktion. */
export function onState(cb) {
  const rt = window.runtime;
  if (!rt?.EventsOn) return () => {};
  const off = rt.EventsOn('state', cb);
  return typeof off === 'function' ? off : () => rt.EventsOff?.('state');
}

/** Lesbare Meldung zu einem Fehler. */
export function errorText(e) {
  if (e instanceof ApiError) {
    if (e.code === 'rate_limited' && e.retryAfter) return t('api.rateLimited', { n: Math.ceil(e.retryAfter / 60) });
    return e.message;
  }
  if (e instanceof ServiceUnavailable) return e.message;
  return e?.message || String(e);
}
