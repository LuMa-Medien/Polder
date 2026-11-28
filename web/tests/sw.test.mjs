// Service Worker (sw.js): nur erlaubte API-Pfade, nie fremde Ursprünge, Token nur im Header,
// Antworten mit eigener CSP. Der Worker wird ohne Browser in einem vm-Kontext mit Attrappen geladen.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const SRC = readFileSync(new URL('../sw.js', import.meta.url), 'utf8');
const ORIGIN = 'https://cloud.test';
const ID = '12345678-1234-4234-8234-123456789abc';
const SNAP = 'abcdef123456';

/** Lädt sw.js; `tickets` = was die Seite auf „polder-resolve“ antwortet (Marke → Ticket). */
function loadWorker(tickets, serverResponse = () => new Response('inhalt', { status: 200, headers: { 'Content-Type': 'text/html' } })) {
  const listeners = {};
  const fetched = [];
  class FakeChannel {
    constructor() {
      this.port1 = {};
      this.port2 = { postMessage: (d) => this.port1.onmessage?.({ data: d }) };
    }
  }
  const client = {
    id: 'c1',
    postMessage: (msg, ports) => {
      if (msg.type === 'polder-resolve') ports[0].postMessage(tickets[msg.nonce] ?? null);
    },
  };
  const self = {
    location: { origin: ORIGIN },
    addEventListener: (type, fn) => { listeners[type] = fn; },
    skipWaiting() {},
    clients: { get: async () => client, matchAll: async () => [client], claim: async () => {} },
  };
  const context = vm.createContext({
    self, URL, Headers, Response, MessageChannel: FakeChannel, setTimeout, clearTimeout,
    fetch: async (url, init) => { fetched.push({ url, init }); return serverResponse(url, init); },
  });
  vm.runInContext(SRC, context);
  /** Navigation/Ladevorgang auf /_sw/<kind>/<nonce> auslösen. */
  async function request(kind, nonce, headers = {}) {
    let answer = null;
    listeners.fetch({
      clientId: 'c1',
      request: { url: `${ORIGIN}/_sw/${kind}/${nonce}`, method: 'GET', headers: new Headers(headers) },
      respondWith: (p) => { answer = p; },
    });
    return answer ? await answer : null;
  }
  return { request, fetched };
}

const N1 = 'AAAAAAAAAAAAAAAAAAAAAAAA';
const N2 = 'BBBBBBBBBBBBBBBBBBBBBBBB';

test('erlaubte Anfrage: Bearer-Token nur im Header, ohne Cookies, Antwort mit CSP und nosniff', async () => {
  const t = { path: `/api/v1/media/${ID}/original`, kind: 'stream', method: 'GET', token: 'lmc_geheim' };
  const sw = loadWorker({ [N1]: t });
  const res = await sw.request('stream', N1, { Range: 'bytes=0-9' });
  assert.equal(res.status, 200);
  assert.equal(sw.fetched.length, 1);
  const { url, init } = sw.fetched[0];
  assert.equal(url, `/api/v1/media/${ID}/original`);
  assert.equal(init.headers.get('Authorization'), 'Bearer lmc_geheim');
  assert.equal(init.headers.get('Range'), 'bytes=0-9');
  assert.equal(init.credentials, 'omit');
  assert.equal(init.redirect, 'error');
  assert.match(res.headers.get('Content-Security-Policy'), /sandbox/);
  assert.match(res.headers.get('Content-Security-Policy'), /default-src 'none'/);
  assert.equal(res.headers.get('X-Content-Type-Options'), 'nosniff');
});

test('Download ohne Content-Disposition vom Server wird zum Anhang', async () => {
  const t = { path: `/api/v1/files/nodes/${ID}/content`, kind: 'download', method: 'GET', token: 'lmc_x' };
  const sw = loadWorker({ [N1]: t });
  const res = await sw.request('download', N1);
  assert.equal(res.headers.get('Content-Disposition'), 'attachment');
});

test('Backup-Download reicht das Entsperr-Token nur in gültiger Form weiter', async () => {
  const path = `/api/v1/devices/${ID}/snapshots/${SNAP}/download?path=%2Fetc%2Fpasswd`;
  const ok = loadWorker({ [N1]: { path, kind: 'download', method: 'GET', token: 'lmc_x', unlockToken: 'lbu_abcdefgh12345678' } });
  await ok.request('download', N1);
  assert.equal(ok.fetched[0].init.headers.get('X-Backup-Unlock'), 'lbu_abcdefgh12345678');
  const bad = loadWorker({ [N1]: { path, kind: 'download', method: 'GET', token: 'lmc_x', unlockToken: 'x\r\nX-Evil: 1' } });
  await bad.request('download', N1);
  assert.equal(bad.fetched[0].init.headers.get('X-Backup-Unlock'), null);
});

test('alles außerhalb der Erlaubnisliste ergibt 404, ohne dass der Server angefragt wird', async () => {
  const cases = [
    ['/api/v1/me', 'GET'],
    ['/api/v1/auth/logout', 'POST'],
    ['/api/v1/sessions', 'GET'],
    [`/api/v1/media/${ID}`, 'GET'],
    [`/api/v1/media/${ID}/original/../../../me`, 'GET'],
    [`/api/v1/media/${ID}/original/%2e%2e/%2e%2e/%2e%2e/me`, 'GET'],
    [`/api/v1/media/${ID}/original/extra`, 'GET'],
    [`/api/v1/media/${ID}/original`, 'POST'],
    [`/api/v1/files/nodes/${ID}`, 'GET'],
    [`/api/v1/files/nodes/${ID}/content`, 'DELETE'],
    [`/api/v1/devices/${ID}/commands`, 'POST'],
    [`/api/v1/devices/${ID}`, 'DELETE'],
    [`/api/v1/devices/${ID}/snapshots/${SNAP}/ls?path=/`, 'GET'],
    [`//evil.example/api/v1/media/${ID}/original`, 'GET'],
    [`https://evil.example/api/v1/media/${ID}/original`, 'GET'],
    [`/\\evil.example/api/v1/media/${ID}/original`, 'GET'],
    [`/api/v1/media/${ID}/original`.replace('/api', '/x/api'), 'GET'],
    ['/_sw/download/' + N1, 'GET'],
  ];
  for (const [path, method] of cases) {
    for (const kind of ['stream', 'download']) {
      const sw = loadWorker({ [N1]: { path, kind, method, token: 'lmc_x' } });
      const res = await sw.request(kind, N1);
      assert.equal(res.status, 404, `${method} ${path} (${kind})`);
      assert.equal(sw.fetched.length, 0, `${method} ${path} (${kind}) darf den Server nicht erreichen`);
    }
  }
});

test('Streaming-Marken dürfen nur streamen, nicht herunterladen (Art muss zur Marke passen)', async () => {
  const sw = loadWorker({ [N1]: { path: `/api/v1/files/nodes/${ID}/content`, kind: 'download', method: 'GET', token: 'lmc_x' } });
  assert.equal((await sw.request('stream', N1)).status, 404);
  assert.equal(sw.fetched.length, 0);
});

test('unbekannte Marke oder fehlendes Token ergibt 404; Download-Marken gelten einmal', async () => {
  const sw = loadWorker({ [N1]: { path: `/api/v1/media/${ID}/original`, kind: 'download', method: 'GET', token: 'lmc_x' }, [N2]: { path: `/api/v1/media/${ID}/original`, kind: 'download', method: 'GET' } });
  assert.equal((await sw.request('download', 'CCCCCCCCCCCCCCCCCCCCCCCC')).status, 404);
  assert.equal((await sw.request('download', N2)).status, 404);
  assert.equal((await sw.request('download', N1)).status, 200);
  assert.equal(sw.fetched.length, 1);
});

test('Anfragen mit ungültiger Marke (zu kurz) fängt der Worker gar nicht erst ab', async () => {
  const sw = loadWorker({});
  assert.equal(await sw.request('stream', 'kurz'), null);
  assert.equal(sw.fetched.length, 0);
});

test('meldet der Server „inline“, wird der Download trotzdem zum Anhang (Dateiname bleibt)', async () => {
  for (const [given, expected] of [
    ["inline; filename*=UTF-8''a.html", "attachment; filename*=UTF-8''a.html"],
    ['INLINE', 'attachment'],
    ['  inline ;filename="a.html"', 'attachment ;filename="a.html"'],
    ["attachment; filename*=UTF-8''a.html", "attachment; filename*=UTF-8''a.html"],
    [';filename=a.html', 'attachment; ;filename=a.html'],
  ]) {
    const t = { path: `/api/v1/files/nodes/${ID}/content`, kind: 'download', method: 'GET', token: 'lmc_x' };
    const sw = loadWorker({ [N1]: t }, () => new Response('x', { status: 200, headers: { 'Content-Type': 'text/html', 'Content-Disposition': given } }));
    const res = await sw.request('download', N1);
    assert.equal(res.headers.get('Content-Disposition'), expected, given);
    assert.match(res.headers.get('Content-Security-Policy'), /sandbox/);
  }
});

test('Videos aus „Dateien“: Inhalt darf gestreamt werden (Range, mit Version), ZIP nicht', async () => {
  const path = `/api/v1/files/nodes/${ID}/content?version=${ID}`;
  const sw = loadWorker({ [N1]: { path, kind: 'stream', method: 'GET', token: 'lmc_x' } }, () => new Response('teil', { status: 206, headers: { 'Content-Range': 'bytes 0-3/10', 'Content-Disposition': 'attachment; filename="a.mp4"' } }));
  const res = await sw.request('stream', N1, { Range: 'bytes=0-3' });
  assert.equal(res.status, 206);
  assert.equal(sw.fetched[0].url, path);
  assert.equal(sw.fetched[0].init.headers.get('Range'), 'bytes=0-3');
  assert.equal(res.headers.get('Content-Range'), 'bytes 0-3/10');
  assert.match(res.headers.get('Content-Security-Policy'), /sandbox/);
  // Streaming-Marken bleiben gültig (Spulen = weitere Range-Anfragen)
  assert.equal((await sw.request('stream', N1, { Range: 'bytes=4-9' })).status, 206);
  const zip = loadWorker({ [N1]: { path: `/api/v1/files/nodes/${ID}/zip`, kind: 'stream', method: 'GET', token: 'lmc_x' } });
  assert.equal((await zip.request('stream', N1)).status, 404);
  assert.equal(zip.fetched.length, 0);
  const post = loadWorker({ [N1]: { path: '/api/v1/files/zip', kind: 'stream', method: 'POST', token: 'lmc_x' } });
  assert.equal((await post.request('stream', N1)).status, 404);
});

test('360°-Abspielversionen (Mediathek und Dateien) dürfen gestreamt, aber nicht heruntergeladen werden', async () => {
  const PID = '87654321-4321-4321-8321-cba987654321';
  for (const path of [`/api/v1/media/${ID}/playback/${PID}`, `/api/v1/files/nodes/${ID}/playback/${PID}`]) {
    const sw = loadWorker({ [N1]: { path, kind: 'stream', method: 'GET', token: 'lmc_x' } }, () => new Response('teil', { status: 206, headers: { 'Content-Range': 'bytes 0-3/10' } }));
    const res = await sw.request('stream', N1, { Range: 'bytes=0-3' });
    assert.equal(res.status, 206, path);
    assert.equal(sw.fetched[0].url, path);
    assert.equal(sw.fetched[0].init.headers.get('Authorization'), 'Bearer lmc_x');
    const dl = loadWorker({ [N1]: { path, kind: 'download', method: 'GET', token: 'lmc_x' } });
    assert.equal((await dl.request('download', N1)).status, 404);
    assert.equal(dl.fetched.length, 0);
  }
  // keine anderen Pfade unter playback (ohne gültige ID, mit Unterpfad, ohne ID)
  for (const path of [`/api/v1/media/${ID}/playback/x`, `/api/v1/files/nodes/${ID}/playback/${PID}/meta`, `/api/v1/media/${ID}/playback`]) {
    const sw = loadWorker({ [N1]: { path, kind: 'stream', method: 'GET', token: 'lmc_x' } });
    assert.equal((await sw.request('stream', N1)).status, 404, path);
    assert.equal(sw.fetched.length, 0);
  }
});
