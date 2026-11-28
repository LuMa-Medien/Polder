// Tests zu „Backups schnell durchsuchen“: Ordnerbaum aus children, Vorausladen, Verwerfen: node --test web/tests
import { test } from 'node:test';
import assert from 'node:assert/strict';

import { BackupTreeCache, LS_DEPTH, lsUrl, PREFETCH_MAX, TreePrefetcher } from '../js/backuptree.js';

const dir = (path, children, extra = {}) => ({ name: path.split('/').pop(), type: 'dir', size: null, mtime: null, path, ...(children ? { children } : {}), ...extra });
const file = (path) => ({ name: path.split('/').pop(), type: 'file', size: 1, mtime: null, path });

/** Antwort wie `ls /` mit depth=2: /a mit Inhalt, /b abgeschnitten, /c leer. */
function rootResponse(cached = true) {
  return {
    path: '/', cached,
    entries: [
      dir('/a', [dir('/a/x'), file('/a/f.txt')]),
      dir('/b', undefined, { childrenTruncated: true }),
      dir('/c', []),
      file('/r.txt'),
    ],
  };
}

const tick = () => new Promise((r) => setImmediate(r));

test('ls-URL: depth=2 und kodierter Pfad', () => {
  assert.equal(LS_DEPTH, 2);
  assert.equal(lsUrl('d1', 'abcd1234', '/C/Users/Max & Co'), '/devices/d1/snapshots/abcd1234/ls?path=%2FC%2FUsers%2FMax%20%26%20Co&depth=2');
});

test('Baum aus children: bekannte Unterordner, abgeschnittene fehlen, Einträge ohne children', () => {
  const t = new BackupTreeCache();
  const scope = t.bind('d1', 's1', 'lbu_1');
  const list = t.ingest(scope, '/', rootResponse());
  assert.equal(list.length, 4);
  assert.ok(list.every((e) => !('children' in e) && !('childrenTruncated' in e)));
  assert.deepEqual(t.get('/a').map((e) => e.path), ['/a/x', '/a/f.txt']);
  assert.deepEqual(t.get('/c'), []);
  assert.equal(t.get('/b'), null); // childrenTruncated: einzeln anfragen
  assert.equal(t.get('/a/x'), null); // Tiefe erreicht
  assert.equal(t.serverCached, true);
});

test('Baum: tiefere children (depth 3) und normalisierter Pfad der Antwort', () => {
  const t = new BackupTreeCache();
  const scope = t.bind('d1', 's1', 'lbu_1');
  t.ingest(scope, '/a/', { path: '/a', cached: true, entries: [dir('/a/x', [dir('/a/x/y', [file('/a/x/y/z')])])] });
  assert.ok(t.has('/a/') && t.has('/a'));
  assert.deepEqual(t.get('/a/x/y').map((e) => e.name), ['z']);
});

test('Verwerfen: anderes Token, anderer Snapshot, anderes Gerät, Sperre', () => {
  const t = new BackupTreeCache();
  let scope = t.bind('d1', 's1', 'lbu_1');
  t.ingest(scope, '/', rootResponse());
  assert.equal(t.bind('d1', 's1', 'lbu_1'), scope);
  assert.ok(t.has('/'));
  t.bind('d1', 's1', 'lbu_2');
  assert.equal(t.has('/'), false);
  scope = t.bind('d1', 's1', 'lbu_2');
  t.ingest(scope, '/', rootResponse());
  t.bind('d1', 's2', 'lbu_2');
  assert.equal(t.has('/'), false);
  scope = t.bind('d1', 's2', 'lbu_2');
  t.ingest(scope, '/', rootResponse());
  t.bind('d2', 's2', 'lbu_2');
  assert.equal(t.has('/'), false);
  scope = t.bind('d2', 's2', 'lbu_2');
  t.ingest(scope, '/', rootResponse());
  assert.equal(t.bind('d2', 's2', null), null); // Freischaltung abgelaufen
  assert.equal(t.has('/'), false);
  assert.equal(t.serverCached, null);
  t.ingest(scope, '/', rootResponse()); // späte Antwort nach dem Sperren
  assert.equal(t.has('/'), false);
});

test('Späte Antwort eines alten Bereichs wird nicht übernommen', () => {
  const t = new BackupTreeCache();
  const old = t.bind('d1', 's1', 'lbu_1');
  t.bind('d1', 's2', 'lbu_1');
  const list = t.ingest(old, '/', rootResponse());
  assert.equal(list.length, 4); // die Antwort selbst ist nutzbar …
  assert.equal(t.has('/'), false); // … landet aber nicht im neuen Bereich
  assert.equal(t.has('/a'), false);
});

test('Speichergrenze: älteste Ordner fallen heraus, der neueste bleibt', () => {
  const t = new BackupTreeCache({ maxEntries: 3 });
  const scope = t.bind('d1', 's1', 'lbu_1');
  t.ingest(scope, '/p', { cached: true, entries: [file('/p/1'), file('/p/2')] });
  t.ingest(scope, '/q', { cached: true, entries: [file('/q/1'), file('/q/2')] });
  assert.equal(t.has('/p'), false);
  assert.ok(t.has('/q'));
  t.ingest(scope, '/big', { cached: true, entries: [file('/b/1'), file('/b/2'), file('/b/3'), file('/b/4')] });
  assert.ok(t.has('/big'));
  assert.equal(t.count, 4);
});

test('Vorausladen planen: nur unbekannte Ebenen, nur bei cached: true, Obergrenze', () => {
  const t = new BackupTreeCache();
  const scope = t.bind('d1', 's1', 'lbu_1');
  t.ingest(scope, '/', rootResponse(true));
  // /a bekannt, aber /a/x unbekannt → vorausladen; /b unbekannt → vorausladen; /c leer und bekannt → nicht
  assert.deepEqual(t.prefetchTargets(['/a', '/b', '/c']), ['/a', '/b']);
  assert.deepEqual(t.prefetchTargets(['/a', '/b', '/c'], 1), ['/a']);
  const many = Array.from({ length: PREFETCH_MAX + 10 }, (_, i) => `/n${i}`);
  assert.equal(t.prefetchTargets(many).length, PREFETCH_MAX);

  const u = new BackupTreeCache();
  const s2 = u.bind('d1', 's1', 'lbu_1');
  u.ingest(s2, '/', rootResponse(false));
  assert.deepEqual(u.prefetchTargets(['/a', '/b']), []); // cached: false
  const v = new BackupTreeCache();
  const s3 = v.bind('d1', 's1', 'lbu_1');
  v.ingest(s3, '/', { path: '/', entries: [dir('/a'), dir('/b')] }); // älterer Server ohne children/cached
  assert.deepEqual(v.prefetchTargets(['/a', '/b']), []);
  assert.ok(v.has('/'));
  assert.equal(v.has('/a'), false);
});

/** fetchDir-Attrappe: hält Anfragen offen, bis der Test sie beantwortet. */
function fakeFetch() {
  const calls = [];
  const fn = (path, signal) => new Promise((resolve, reject) => {
    const c = { path, signal, resolve, reject };
    calls.push(c);
    signal.addEventListener('abort', () => reject(Object.assign(new Error('abgebrochen'), { name: 'AbortError' })));
  });
  return { fn, calls, open: () => calls.filter((c) => !c.signal.aborted && !c.done) };
}

function answer(c, entries) {
  c.done = true;
  c.resolve({ path: c.path, cached: true, entries });
}

test('Vorausladen: höchstens 2 gleichzeitig, Ergebnisse landen im Baum', async () => {
  const t = new BackupTreeCache();
  const scope = t.bind('d1', 's1', 'lbu_1');
  t.ingest(scope, '/', { path: '/', cached: true, entries: ['/a', '/b', '/c', '/d'].map((p) => dir(p)) });
  const f = fakeFetch();
  const p = new TreePrefetcher(t, f.fn);
  const owner = {};
  p.schedule(scope, t.prefetchTargets(['/a', '/b', '/c', '/d']), owner);
  assert.deepEqual(f.calls.map((c) => c.path), ['/a', '/b']);
  answer(f.calls[0], [dir('/a/x', [])]);
  await tick();
  assert.deepEqual(f.calls.map((c) => c.path), ['/a', '/b', '/c']);
  assert.ok(t.has('/a') && t.has('/a/x'));
  assert.equal(f.open().length, 2);
  answer(f.calls[1], []);
  answer(f.calls[2], []);
  await tick();
  answer(f.calls[3], []);
  await tick();
  assert.equal(f.calls.length, 4);
  assert.equal(p.running.size, 0);
  assert.ok(['/a', '/b', '/c', '/d'].every((x) => t.has(x)));
});

test('Vorausladen: Verlassen bricht ab, beanspruchte Anfrage läuft weiter', async () => {
  const t = new BackupTreeCache();
  const scope = t.bind('d1', 's1', 'lbu_1');
  t.ingest(scope, '/', { path: '/', cached: true, entries: ['/a', '/b', '/c'].map((p) => dir(p)) });
  const f = fakeFetch();
  const p = new TreePrefetcher(t, f.fn);
  const owner = {};
  p.schedule(scope, ['/a', '/b', '/c'], owner);
  const pending = p.claim('/a', scope); // Nutzer öffnet /a, während es vorausgeladen wird
  assert.ok(pending);
  assert.equal(p.claim('/a', 'anderer Bereich'), null);
  p.cancel({}); // fremde Ansicht: nichts passiert
  assert.equal(f.open().length, 2);
  p.cancel(owner);
  assert.equal(f.calls[1].signal.aborted, true); // /b abgebrochen
  assert.equal(f.calls[0].signal.aborted, false); // /a beansprucht
  answer(f.calls[0], [file('/a/1')]);
  assert.deepEqual((await pending).map((e) => e.path), ['/a/1']);
  await tick();
  assert.equal(f.calls.length, 2); // /c wurde nicht mehr gestartet
});

test('Vorausladen: Sperren beendet alles, späte Antworten bleiben draußen', async () => {
  const t = new BackupTreeCache();
  const scope = t.bind('d1', 's1', 'lbu_1');
  t.ingest(scope, '/', { path: '/', cached: true, entries: ['/a', '/b', '/c'].map((p) => dir(p)) });
  const f = fakeFetch();
  const p = new TreePrefetcher(t, f.fn);
  p.schedule(scope, ['/a', '/b', '/c'], {});
  p.claim('/a', scope)?.catch(() => {});
  // Sperren: Baum verwerfen und alle Anfragen beenden (auch beanspruchte)
  t.clear();
  p.stop();
  assert.ok(f.calls.every((c) => c.signal.aborted));
  assert.equal(t.has('/'), false);
  // Neue Freischaltung: eine späte Antwort des alten Bereichs darf nicht hinein
  const fresh = t.bind('d1', 's1', 'lbu_2');
  assert.notEqual(fresh, scope);
  assert.deepEqual(t.ingest(scope, '/a', { cached: true, entries: [file('/a/1')] }).length, 1);
  assert.equal(t.has('/a'), false);
});

test('Vorausladen: Bereichswechsel leert die Warteschlange', async () => {
  const t = new BackupTreeCache();
  const scope = t.bind('d1', 's1', 'lbu_1');
  t.ingest(scope, '/', { path: '/', cached: true, entries: ['/a', '/b', '/c'].map((p) => dir(p)) });
  const f = fakeFetch();
  const p = new TreePrefetcher(t, f.fn);
  p.schedule(scope, ['/a', '/b', '/c'], {});
  t.bind('d1', 's2', 'lbu_1'); // anderer Stand
  answer(f.calls[0], []);
  await tick();
  assert.equal(f.calls.length, 2); // /c nicht mehr gestartet
  assert.equal(t.has('/a'), false);
});
