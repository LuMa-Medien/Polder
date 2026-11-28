// Polder – Service Worker. Einzige Aufgabe: Videos und Downloads streamen, ohne dass
// das Token in einer URL steht. Die Seite vergibt je Anfrage eine zufällige Marke („Ticket“) und
// verwendet /_sw/stream/<marke> bzw. /_sw/download/<marke> als Quelle. Der Service Worker fragt die
// eigene Seite nach der API-Anfrage und dem Token (MessageChannel), setzt den Authorization-Header
// und reicht Range-Anfragen unverändert durch. So kann der Browser Videos mit Spulen abspielen
// und große Dateien direkt in den Download-Manager streamen.
//
// Erlaubt sind nur diese API-Anfragen (alles andere ergibt 404, auch wenn die Seite es verlangt):
//   Medien-Original ............ GET  /api/v1/media/<id>/original   (Streaming und Download)
//   Datei einer Freigabe/Cloud . GET  /api/v1/files/nodes/<id>/content[?version=<id>]   (Streaming von Videos und Download)
//   360°-Abspielversion ........ GET  /api/v1/media/<id>/playback/<id>,
//                                GET  /api/v1/files/nodes/<id>/playback/<id>            (nur Streaming)
//   Ordner als ZIP ............. GET  /api/v1/files/nodes/<id>/zip                       (Download)
//   Mehrere Knoten als ZIP ..... POST /api/v1/files/zip                                  (Download)
//   Datei/Ordner aus Backup .... GET  /api/v1/devices/<id>/snapshots/<snap>/download?path=…
//                                (mit Header X-Backup-Unlock, den die Seite mitgibt)
// Fremde Seiten kennen keine Marke; unbekannte Marken ergeben 404. Sonst wird nichts abgefangen
// und nichts zwischengespeichert. Fehlgeschlagene Downloads meldet der Service Worker an die Seite
// (polder-download-failed), weil das unsichtbare iframe sie nicht anzeigen kann.

const PATH = /^\/_sw\/(stream|download)\/([A-Za-z0-9_-]{20,64})$/;
const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';
const ALLOWED = [
  { method: 'GET', kinds: ['stream', 'download'], re: new RegExp(`^/api/v1/media/${UUID}/original$`, 'i') },
  { method: 'GET', kinds: ['stream', 'download'], re: new RegExp(`^/api/v1/files/nodes/${UUID}/content$`, 'i') },
  { method: 'GET', kinds: ['stream'], re: new RegExp(`^/api/v1/media/${UUID}/playback/${UUID}$`, 'i') },
  { method: 'GET', kinds: ['stream'], re: new RegExp(`^/api/v1/files/nodes/${UUID}/playback/${UUID}$`, 'i') },
  { method: 'GET', kinds: ['download'], re: new RegExp(`^/api/v1/files/nodes/${UUID}/zip$`, 'i') },
  { method: 'POST', kinds: ['download'], re: /^\/api\/v1\/files\/zip$/ },
  { method: 'GET', kinds: ['download'], re: new RegExp(`^/api/v1/devices/${UUID}/snapshots/[0-9a-zA-Z]{6,128}/download$`, 'i') },
];
const tickets = new Map(); // Marke → { path, kind, method, body, token, unlockToken }

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));

self.addEventListener('message', (event) => {
  if (event.origin && event.origin !== self.location.origin) return;
  if (event.data?.type === 'polder-forget') tickets.clear();
});

self.addEventListener('fetch', (event) => {
  const url = new URL(event.request.url);
  if (url.origin !== self.location.origin) return;
  const m = PATH.exec(url.pathname);
  if (!m || event.request.method !== 'GET') return;
  event.respondWith(handle(event, m[1], m[2]));
});

function ask(client, nonce) {
  return new Promise((resolve) => {
    const channel = new MessageChannel();
    const timer = setTimeout(() => resolve(null), 3000);
    channel.port1.onmessage = (e) => {
      clearTimeout(timer);
      resolve(e.data || null);
    };
    client.postMessage({ type: 'polder-resolve', nonce }, [channel.port2]);
  });
}

/** Antwort der Seite normalisieren (ältere Seiten schicken nur mediaId). */
function normalize(t) {
  if (!t || !t.token) return null;
  const path = t.path || (t.mediaId ? `/api/v1/media/${t.mediaId}/original` : null);
  if (!path) return null;
  return { path, kind: t.kind, method: t.method || 'GET', body: typeof t.body === 'string' ? t.body : undefined, token: t.token, unlockToken: t.unlockToken || null };
}

async function resolve(event, nonce) {
  const known = tickets.get(nonce);
  if (known) return known;
  const candidates = [];
  if (event.clientId) {
    const c = await self.clients.get(event.clientId);
    if (c) candidates.push(c);
  }
  for (const c of await self.clients.matchAll({ type: 'window' })) {
    if (!candidates.includes(c)) candidates.push(c);
  }
  for (const c of candidates) {
    const t = normalize(await ask(c, nonce));
    if (t) {
      t.clientId = c.id; // der Tab, der die Marke vergeben hat (nur er bekommt Fehlermeldungen)
      tickets.set(nonce, t);
      return t;
    }
  }
  return null;
}

async function tellPage(res, clientId) {
  let code = null;
  let message = null;
  try {
    const e = (await res.clone().json())?.error;
    code = typeof e?.code === 'string' ? e.code : null;
    message = typeof e?.message === 'string' ? e.message.slice(0, 200) : null;
  } catch {
    /* kein JSON (z. B. Fehlerseite von nginx) */
  }
  const target = clientId ? await self.clients.get(clientId) : null;
  for (const c of target ? [target] : await self.clients.matchAll({ type: 'window' })) c.postMessage({ type: 'polder-download-failed', status: res.status, code, message });
}

function notFound() {
  return new Response('Nicht gefunden', { status: 404, headers: { 'Content-Type': 'text/plain; charset=utf-8' } });
}

async function handle(event, kind, nonce) {
  const t = await resolve(event, nonce);
  if (!t || t.kind !== kind) return notFound();
  let target;
  try {
    target = new URL(t.path, self.location.origin);
  } catch {
    return notFound();
  }
  const rule = ALLOWED.find((a) => a.method === t.method && a.kinds.includes(kind) && a.re.test(target.pathname));
  if (target.origin !== self.location.origin || !rule) return notFound();
  const headers = new Headers({ Authorization: `Bearer ${t.token}` });
  if (t.unlockToken && /^[A-Za-z0-9_-]{8,200}$/.test(t.unlockToken)) headers.set('X-Backup-Unlock', t.unlockToken);
  if (t.method === 'POST') headers.set('Content-Type', 'application/json');
  const range = event.request.headers.get('Range');
  if (range && kind === 'stream') headers.set('Range', range);
  if (kind === 'download') tickets.delete(nonce); // Download-Marken gelten einmal
  let res;
  try {
    res = await fetch(target.pathname + target.search, {
      method: t.method,
      headers,
      body: t.method === 'POST' ? t.body : undefined,
      credentials: 'omit',
      redirect: 'error',
      referrerPolicy: 'no-referrer',
      cache: kind === 'stream' ? 'default' : 'no-store',
    });
  } catch {
    return new Response('Keine Verbindung', { status: 502, headers: { 'Content-Type': 'text/plain; charset=utf-8' } });
  }
  // Schlägt ein Download fehl (Box offline, Freischaltung abgelaufen, Datei weg), zeigt das unsichtbare
  // iframe nichts an: Die Seite bekommt den Grund gemeldet und zeigt ihn als Hinweis.
  if (kind === 'download' && !res.ok) tellPage(res, t.clientId);
  // Nur die nötigen Header weiterreichen (Downloads laufen über ein unsichtbares iframe;
  // X-Frame-Options der API würde dort stören, und mehr braucht der Browser nicht).
  // Die Antwort entsteht hier und trägt keinen Header von nginx: eigene CSP mit „sandbox“, damit der Inhalt selbst dann
  // keinen Skriptzugriff auf den Ursprung der Oberfläche bekäme, wenn ein Tab die Adresse als Seite öffnet.
  const out = new Headers({ 'X-Content-Type-Options': 'nosniff', 'Cache-Control': 'no-store', 'Content-Security-Policy': "default-src 'none'; sandbox" });
  for (const k of ['Content-Type', 'Content-Length', 'Content-Range', 'Accept-Ranges', 'Content-Disposition', 'ETag', 'Last-Modified']) {
    const v = res.headers.get(k);
    if (v) out.set(k, v);
  }
  // Ein Download ist immer ein Anhang (auch wenn der Server „inline“ meldet): Der Inhalt soll nie als Seite im Ursprung der
  // Oberfläche erscheinen.
  if (kind === 'download' && res.ok) {
    const cd = out.get('Content-Disposition');
    if (!cd) out.set('Content-Disposition', 'attachment');
    else if (!/^\s*attachment\s*(;|$)/i.test(cd)) out.set('Content-Disposition', /^\s*[A-Za-z-]+/.test(cd) ? cd.replace(/^\s*[A-Za-z-]+/, 'attachment') : `attachment; ${cd}`);
  }
  return new Response(res.body, { status: res.status, statusText: res.statusText, headers: out });
}
