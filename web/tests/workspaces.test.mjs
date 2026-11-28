import { chooseLocale } from '../js/i18n.js';
chooseLocale('de'); // diese Tests prüfen deutsche Texte und Formate
// Tests: Workspaces (öffentliche Links zu einem Ordner) – Routen, Formulare, Hinweise, Adressen,
// Unterordner beim Hochladen, Warteschlange und der Zugriff ohne Konto (reine Logik, ohne Browser).
import { test } from 'node:test';
import assert from 'node:assert/strict';

import { ApiError } from '../js/api.js';
import { parseRoute, routeToUrl, locationToRoute, workspaceRoute, workspacesRoute } from '../js/routes.js';
import { collectDropTree } from '../js/uploadcore.js';
import {
  accessHint, activityText, DEFAULT_FILE_BYTES, fromLocalInput, GIB, inlineUrl, isWorkspaceLinkUrl, linkLimits, linkState, linkStats,
  MIB, parseSize, parseStoredSession, previewKind, relativePathFor, safeDownloadUrl, sessionKey, splitSize, summarizeQueue,
  textError, toLocalInput, tooLarge, uploadErrorText, uploaderNameError, validateLinkForm, validateWorkspaceForm, wantsThumb,
} from '../js/workspaces.js';
import { WorkspaceClient } from '../js/wsclient.js';

const TOKEN = `lws_${'A'.repeat(20)}${'b_-'.repeat(7)}12`; // 43 Zeichen nach dem Präfix
const UUID = '12345678-1234-4234-8234-123456789abc';
const ORIGIN = 'https://cloud.test';

test('Routen: öffentliche Seite und Verwaltung', () => {
  assert.equal(TOKEN.length, 47);
  assert.deepEqual(parseRoute(locationToRoute({ pathname: '/', hash: `#/w/${TOKEN}` })), { name: 'workspace-public', token: TOKEN });
  assert.equal(routeToUrl(`/w/${TOKEN}`), `/#/w/${TOKEN}`);
  assert.equal(parseRoute(`/w/${TOKEN.slice(0, 30)}`), null);
  assert.equal(parseRoute(`/w/ldd_${TOKEN.slice(4)}`), null);
  assert.equal(parseRoute(`/w/${TOKEN}/x`), null);
  assert.equal(parseRoute('/w'), null);
  assert.deepEqual(parseRoute(workspacesRoute()), { name: 'workspaces' });
  assert.deepEqual(parseRoute(workspaceRoute(UUID.toUpperCase())), { name: 'workspace', id: UUID });
  assert.equal(parseRoute('/files/workspaces/kein-uuid'), null);
  assert.equal(routeToUrl(workspaceRoute(UUID)), `/#/files/workspaces/${UUID}`);
});

test('Workspace-Formular: Name und Zielordner', () => {
  assert.deepEqual(validateWorkspaceForm({ name: '  Hochzeit Anna & Ben ', target: 'new' }), { errors: {}, payload: { name: 'Hochzeit Anna & Ben', folderId: null } });
  assert.match(validateWorkspaceForm({ name: '', target: 'new' }).errors.name, /Namen/);
  assert.match(validateWorkspaceForm({ name: 'x'.repeat(101), target: 'new' }).errors.name, /100/);
  assert.ok(validateWorkspaceForm({ name: 'ä'.repeat(100), target: 'new' }).payload, '100 Zeichen (nicht Bytes) sind erlaubt');
  assert.match(validateWorkspaceForm({ name: 'a\u0007b', target: 'new' }).errors.name, /Steuerzeichen/);
  // neuer Ordner heißt wie der Workspace: „/“ geht nicht, bei vorhandenem Ordner schon
  assert.match(validateWorkspaceForm({ name: 'A/B', target: 'new' }).errors.name, /Ordnername/);
  assert.deepEqual(validateWorkspaceForm({ name: 'A/B', target: 'existing', folder: { id: UUID, name: 'X' } }).payload, { name: 'A/B', folderId: UUID });
  assert.match(validateWorkspaceForm({ name: 'A', target: 'existing', folder: null }).errors.folder, /wählen/);
  assert.match(validateWorkspaceForm({ name: 'A', target: 'existing', folder: { id: null, name: 'Meine Dateien' } }).errors.folder, /Meine Dateien/);
  assert.equal(uploaderNameError(''), null);
  assert.equal(uploaderNameError('Tante Erika'), null);
  assert.match(uploaderNameError('x'.repeat(101)), /100/);
  assert.equal(textError(' a ', { what: 'etwas', max: 1 }), null);
});

test('Größe: Formularwerte ↔ Bytes', () => {
  assert.deepEqual(splitSize(DEFAULT_FILE_BYTES), { value: '5', unit: 'GB' });
  assert.deepEqual(splitSize(1.5 * GIB), { value: '1,5', unit: 'GB' });
  assert.deepEqual(splitSize(200 * MIB), { value: '200', unit: 'MB' });
  assert.deepEqual(splitSize(null), { value: '5', unit: 'GB' });
  assert.equal(parseSize('1,5', 'GB'), 1.5 * GIB);
  assert.equal(parseSize('200', 'MB'), 200 * MIB);
  assert.ok(Number.isNaN(parseSize('abc', 'MB')));
  assert.ok(Number.isNaN(parseSize('-1', 'MB')));
  assert.ok(Number.isNaN(parseSize('1', 'TB')));
});

test('Ablaufdatum: datetime-local ↔ ISO (Browserzeit)', () => {
  const iso = new Date(2026, 10, 30, 18, 5).toISOString();
  assert.equal(toLocalInput(iso), '2026-11-30T18:05');
  assert.equal(fromLocalInput('2026-11-30T18:05'), iso);
  assert.equal(toLocalInput(null), '');
  assert.equal(fromLocalInput(''), null);
  assert.equal(fromLocalInput('morgen'), undefined);
});

const NOW = Date.parse('2026-11-01T12:00:00Z');
const FORM = { label: 'Gäste', canUpload: true, canView: false, protect: false, password: '', expires: '', maxSize: '5', maxUnit: 'GB' };

test('Link-Formular: Anlegen', () => {
  assert.deepEqual(validateLinkForm(FORM, { now: NOW }), { errors: {}, payload: { label: 'Gäste', canUpload: true, canView: false, expiresAt: null, maxFileBytes: 5 * GIB } });
  assert.match(validateLinkForm({ ...FORM, canUpload: false }, { now: NOW }).errors.access, /Mindestens/);
  // ohne Hochladen spielt die Größe keine Rolle
  const viewOnly = validateLinkForm({ ...FORM, canUpload: false, canView: true, maxSize: 'x' }, { now: NOW });
  assert.equal(viewOnly.payload.maxFileBytes, undefined);
  assert.match(validateLinkForm({ ...FORM, label: ' ' }, { now: NOW }).errors.label, /Bezeichnung/);
  assert.match(validateLinkForm({ ...FORM, protect: true }, { now: NOW }).errors.password, /mindestens 8/);
  assert.match(validateLinkForm({ ...FORM, protect: true, password: 'kurz' }, { now: NOW }).errors.password, /Mindestens 8/);
  assert.match(validateLinkForm({ ...FORM, protect: true, password: 'x'.repeat(201) }, { now: NOW }).errors.password, /200/);
  assert.equal(validateLinkForm({ ...FORM, protect: true, password: 'geheim123' }, { now: NOW }).payload.password, 'geheim123');
  assert.equal(validateLinkForm({ ...FORM, protect: false, password: 'geheim123' }, { now: NOW }).payload.password, undefined);
  const past = toLocalInput(new Date(NOW - 60_000).toISOString());
  assert.match(validateLinkForm({ ...FORM, expires: past }, { now: NOW }).errors.expires, /Zukunft/);
  const future = toLocalInput(new Date(NOW + 86_400_000).toISOString());
  assert.equal(validateLinkForm({ ...FORM, expires: future }, { now: NOW }).payload.expiresAt, fromLocalInput(future));
  assert.match(validateLinkForm({ ...FORM, maxSize: '0,5', maxUnit: 'MB' }, { now: NOW }).errors.maxSize, /1 MB bis 50 GB/);
  assert.match(validateLinkForm({ ...FORM, maxSize: '51', maxUnit: 'GB' }, { now: NOW }).errors.maxSize, /1 MB bis 50 GB/);
  assert.equal(validateLinkForm({ ...FORM, maxSize: '50', maxUnit: 'GB' }, { now: NOW }).payload.maxFileBytes, 50 * GIB);
});

test('Link-Formular: Bearbeiten schickt nur Änderungen, Passwort behalten/entfernen', () => {
  const link = { id: 'l1', label: 'Gäste', canUpload: true, canView: false, passwordProtected: true, expiresAt: '2026-10-01T10:00:00Z', maxFileBytes: 5 * GIB };
  const same = { ...FORM, protect: true, expires: toLocalInput(link.expiresAt) };
  // abgelaufener Link: unverändertes Datum wird nicht erneut geprüft
  assert.deepEqual(validateLinkForm(same, { now: NOW, link }), { errors: {}, payload: {} });
  assert.deepEqual(validateLinkForm({ ...same, protect: false }, { now: NOW, link }).payload, { password: null });
  assert.deepEqual(validateLinkForm({ ...same, password: 'neuesPasswort' }, { now: NOW, link }).payload, { password: 'neuesPasswort' });
  assert.deepEqual(validateLinkForm({ ...same, canView: true, label: 'Familie' }, { now: NOW, link }).payload, { label: 'Familie', canView: true });
  assert.deepEqual(validateLinkForm({ ...same, expires: '' }, { now: NOW, link }).payload, { expiresAt: null });
  assert.deepEqual(validateLinkForm({ ...same, maxSize: '1', maxUnit: 'GB' }, { now: NOW, link }).payload, { maxFileBytes: GIB });
  const open = { ...link, passwordProtected: false };
  assert.match(validateLinkForm({ ...same, protect: true }, { now: NOW, link: open }).errors.password, /Passwort/);
  assert.deepEqual(validateLinkForm({ ...same, protect: false }, { now: NOW, link: open }).payload, {});
});

test('Hinweise, Zustand und Statistik eines Links', () => {
  assert.match(accessHint(true, false), /hochladen, sehen aber nichts/);
  assert.match(accessHint(false, true), /aber nichts hochladen/);
  assert.match(accessHint(true, true), /hochladen und alles/);
  assert.match(accessHint(false, false), /Mindestens/);
  assert.equal(linkState({ revokedAt: '2026-10-01T00:00:00Z' }, NOW), 'revoked');
  assert.equal(linkState({ expiresAt: '2026-10-01T00:00:00Z' }, NOW), 'expired');
  assert.equal(linkState({ expiresAt: '2026-12-01T00:00:00Z' }, NOW), 'active');
  assert.equal(linkState({ expiresAt: null }, NOW), 'active');
  assert.equal(linkStats({ uploadCount: 0, lastUsedAt: null }, NOW), '0 Uploads · noch nie benutzt');
  assert.equal(linkStats({ uploadCount: 1, uploadBytes: 2048, lastUsedAt: new Date(NOW - 3 * 3600_000).toISOString() }, NOW), '1 Upload · 2 KB · zuletzt benutzt vor 3 Std.');
  assert.match(linkLimits({ canUpload: true, maxFileBytes: 5 * GIB, expiresAt: null }, NOW), /läuft nicht ab · höchstens 5 GB je Datei/);
  assert.match(linkLimits({ canUpload: false, maxFileBytes: 5 * GIB, expiresAt: '2026-10-01T00:00:00Z' }, NOW), /^abgelaufen /);
});

test('Aktivität: Text je Aktion, Namen bleiben reiner Text', () => {
  const evil = '<img src=x onerror=alert(1)>.jpg';
  const up = activityText({ at: new Date(NOW).toISOString(), linkLabel: 'Gäste', action: 'upload', name: evil, size: 2048, uploaderName: 'Erika' }, NOW);
  assert.equal(up.title, `„${evil}“ hochgeladen`);
  assert.equal(up.sub, 'gerade eben · Link „Gäste“ · von Erika · 2 KB');
  assert.equal(up.icon, 'upload');
  assert.equal(activityText({ action: 'zip', name: null }, NOW).title, 'Alles als ZIP heruntergeladen');
  const failed = activityText({ action: 'unlock_failed', linkLabel: 'Kunden' }, NOW);
  assert.equal(failed.title, 'Falsches Passwort eingegeben');
  assert.equal(failed.warn, true);
  assert.equal(activityText({ action: 'unbekannt' }, NOW).title, 'Zugriff');
});

test('Download-Adresse: nur eigener Ursprung und eigener Download-Pfad', () => {
  const ok = '/api/v1/public/workspace/dl/eyJhIjoxfQ.c2ln';
  assert.equal(safeDownloadUrl(ok, ORIGIN), ok);
  assert.equal(safeDownloadUrl(`${ok}?x=1`, ORIGIN), `${ok}?x=1`);
  assert.equal(safeDownloadUrl(`${ORIGIN}${ok}`, ORIGIN), ok);
  for (const bad of [
    null, '', 'https://evil.test/api/v1/public/workspace/dl/x', '//evil.test/api/v1/public/workspace/dl/x', 'javascript:alert(1)',
    '/api/v1/files/nodes/x/content', '/api/v1/public/workspace/dl/', '/api/v1/public/workspace/dl/../../../files/zip',
    '/api/v1/public/workspace/dl/%2e%2e/x', '/api/v1/public/workspace/dl/a\\b', '/api/v1/public/workspace/dl/a b',
    'api/v1/public/workspace/dl/x', `${ok}#frag`, 'http://cloud.test/api/v1/public/workspace/dl/x',
  ]) assert.equal(safeDownloadUrl(bad, ORIGIN), null, String(bad));
  assert.equal(inlineUrl(ok), `${ok}?inline=1`);
  assert.equal(inlineUrl(`${ok}?x=1`), `${ok}?x=1&inline=1`);
});

test('Link-Adresse aus der Verwaltung und Sitzungsschlüssel', () => {
  assert.equal(isWorkspaceLinkUrl(`https://polder.example.org/#/w/${TOKEN}`), true);
  assert.equal(isWorkspaceLinkUrl(`javascript:alert(1)//#/w/${TOKEN}`), false);
  assert.equal(isWorkspaceLinkUrl(`https://polder.example.org/#/display/${TOKEN}`), false);
  assert.equal(isWorkspaceLinkUrl(`https://u:p@polder.example.org/#/w/${TOKEN}`), false);
  assert.equal(isWorkspaceLinkUrl(null), false);
  const key = sessionKey(TOKEN);
  assert.match(key, /^polder\.ws\.[0-9a-f]{32}$/);
  assert.equal(key, sessionKey(TOKEN));
  assert.notEqual(key, sessionKey(`${TOKEN.slice(0, -1)}3`));
  assert.ok(!key.includes(TOKEN.slice(4, 14)), 'das Token selbst steht nicht im Schlüssel');
  assert.deepEqual(parseStoredSession(JSON.stringify({ session: 'lwss_abcdefgh12', expiresAt: '2026-11-02T00:00:00Z' }), NOW), { session: 'lwss_abcdefgh12', expiresAt: '2026-11-02T00:00:00Z' });
  assert.equal(parseStoredSession(JSON.stringify({ session: 'lwss_abcdefgh12', expiresAt: '2026-10-02T00:00:00Z' }), NOW), null);
  assert.equal(parseStoredSession(JSON.stringify({ session: 'x' }), NOW), null);
  assert.equal(parseStoredSession('{kaputt', NOW), null);
  assert.equal(parseStoredSession(null, NOW), null);
});

test('Vorschau und Vorschaubilder je Dateityp', () => {
  const f = (name, mimeType = '') => ({ kind: 'file', name, mimeType });
  assert.equal(previewKind(f('a.JPG')), 'image');
  assert.equal(previewKind(f('a.svg', 'image/svg+xml')), null, 'SVG nie als Vorschau (Skripte)');
  assert.equal(previewKind(f('clip.mp4')), 'video');
  assert.equal(previewKind(f('x', 'video/webm')), 'video');
  assert.equal(previewKind(f('Rechnung.pdf')), 'pdf');
  assert.equal(previewKind(f('a.docx')), null);
  assert.equal(previewKind({ kind: 'folder', name: 'a.jpg' }), null);
  assert.equal(wantsThumb(f('IMG_1.HEIC')), true);
  assert.equal(wantsThumb(f('x', 'video/mp4')), true);
  assert.equal(wantsThumb(f('a.txt')), false);
  assert.equal(wantsThumb({ kind: 'folder', name: 'Bilder' }), false);
});

/** Attrappen für DataTransfer und FileSystemEntry (webkitGetAsEntry). */
function fileEntry(name) {
  return { isFile: true, isDirectory: false, name, file: (ok) => ok({ name, size: 1 }) };
}
function dirEntry(name, children) {
  return {
    isFile: false, isDirectory: true, name,
    createReader() {
      let done = false;
      return { readEntries: (ok) => { ok(done ? [] : children); done = true; } };
    },
  };
}

test('Drag & Drop: Ordnerpfade werden zu relativePath (höchstens 10 Ebenen)', async () => {
  const dt = { items: [
    { kind: 'file', webkitGetAsEntry: () => fileEntry('lose.jpg') },
    { kind: 'file', webkitGetAsEntry: () => dirEntry('Urlaub', [fileEntry('a.jpg'), dirEntry('2024', [fileEntry('b.jpg')]), dirEntry('leer', [])]) },
  ], files: [] };
  const tree = await collectDropTree(dt);
  assert.deepEqual(tree.files.map((f) => [f.file.name, relativePathFor(f.dir).path]), [['lose.jpg', null], ['a.jpg', 'Urlaub'], ['b.jpg', 'Urlaub/2024']]);
  assert.deepEqual(tree.emptyDirs, ['Urlaub/leer']);
  // ohne webkitGetAsEntry: nur die Dateien, ohne Pfad
  const flat = await collectDropTree({ items: [{ kind: 'file' }], files: [{ name: 'x.txt' }] });
  assert.deepEqual(flat.files.map((f) => relativePathFor(f.dir).path), [null]);
  assert.deepEqual(relativePathFor('a/b/c/d/e/f/g/h/i/j'), { path: 'a/b/c/d/e/f/g/h/i/j', error: null });
  assert.match(relativePathFor('a/b/c/d/e/f/g/h/i/j/k').error, /10 Ordnerebenen/);
  assert.match(relativePathFor('a/../b').error, /nicht erlaubt/);
  assert.deepEqual(relativePathFor(' Fotos /Tag 1'), { path: 'Fotos/Tag 1', error: null });
  assert.deepEqual(relativePathFor(''), { path: null, error: null });
});

test('Hochladen: Größengrenze, Fehlermeldungen, Warteschlange', () => {
  assert.equal(tooLarge(6 * GIB, 5 * GIB), true);
  assert.equal(tooLarge(5 * GIB, 5 * GIB), false);
  assert.equal(tooLarge(1e15, null), false);
  assert.match(uploadErrorText(new ApiError(413, 'payload_too_large', 'x'), 5 * GIB), /höchstens 5 GB/);
  assert.match(uploadErrorText(new ApiError(429, 'rate_limited', 'x')), /später/);
  assert.match(uploadErrorText(new ApiError(507, 'insufficient_storage', 'x')), /kein Platz/);
  assert.match(uploadErrorText(new ApiError(404, 'not_found', 'x')), /nicht mehr gültig/);
  assert.match(uploadErrorText(new ApiError(401, 'unauthorized', 'x')), /Passwort/);
  assert.equal(uploadErrorText(new Error('Netz weg')), 'Netz weg');
  const s = summarizeQueue([
    { state: 'done', file: { name: 'a.jpg' }, finalName: 'a.jpg' },
    { state: 'done', file: { name: 'b.jpg' }, finalName: 'b (2).jpg' },
    { state: 'error', file: { name: 'c.jpg' } },
    { state: 'skipped', file: { name: 'd.jpg' } },
    { state: 'cancelled', file: { name: 'e.jpg' } },
    { state: 'uploading', file: { name: 'f.jpg' } },
  ]);
  assert.deepEqual(s, { total: 6, done: 2, failed: 1, skipped: 2, active: 1, renamed: [{ from: 'b.jpg', to: 'b (2).jpg' }] });
});

/** fetch-Attrappe: merkt sich die Anfragen, antwortet mit `reply(url, init)`. */
function fakeFetch(reply) {
  const calls = [];
  globalThis.fetch = async (url, init) => {
    calls.push({ url, init });
    const r = reply(url, init);
    return new Response(r.body === undefined ? null : JSON.stringify(r.body), { status: r.status || 200, headers: { 'Content-Type': 'application/json', ...(r.headers || {}) } });
  };
  return calls;
}

function memoryStorage() {
  const m = new Map();
  return { getItem: (k) => (m.has(k) ? m.get(k) : null), setItem: (k, v) => m.set(k, String(v)), removeItem: (k) => m.delete(k), map: m };
}

test('Zugriff ohne Konto: Token nur im Header, Sitzung in sessionStorage', async () => {
  const realFetch = globalThis.fetch;
  try {
    const storage = memoryStorage();
    let locked = 0;
    const calls = fakeFetch((url, init) => {
      if (url.endsWith('/unlock')) return JSON.parse(init.body).password === 'richtig123' ? { body: { session: 'lwss_sitzung1234', expiresAt: '2099-01-01T00:00:00Z' } } : { status: 403, body: { error: { code: 'forbidden', message: 'Falsch' } } };
      if (url.includes('/children')) return init.headers['X-Workspace-Session'] ? { body: { path: [], items: [], nextCursor: null } } : { status: 401, body: { error: { code: 'unauthorized', message: 'Passwort nötig', passwordRequired: true } } };
      if (url.includes('/download')) return { body: { url: url.includes('root') ? '/api/v1/public/workspace/dl/abc.def' : 'https://evil.test/x', expiresAt: '2099-01-01T00:00:00Z' } };
      return { body: { name: 'W', passwordRequired: true, unlocked: false } };
    });
    const c = new WorkspaceClient(TOKEN, { storage, origin: ORIGIN, onLocked: () => locked++ });
    await c.info();
    await assert.rejects(c.children('root'), (e) => e.status === 401 && e.extra.passwordRequired === true);
    assert.equal(locked, 1);
    await assert.rejects(c.unlock('falsch'), (e) => e.status === 403);
    await c.unlock('richtig123');
    assert.equal(c.session, 'lwss_sitzung1234');
    assert.deepEqual(JSON.parse(storage.getItem(sessionKey(TOKEN))), { session: 'lwss_sitzung1234', expiresAt: '2099-01-01T00:00:00Z' });
    await c.children(null, { sort: 'size', order: 'desc' });
    assert.equal(await c.downloadUrl('root'), '/api/v1/public/workspace/dl/abc.def');
    await assert.rejects(c.downloadUrl(UUID), /Ungültige Download-Adresse/);
    await assert.rejects(c.children('../../files'), (e) => e.status === 404);
    for (const { url, init } of calls) {
      assert.ok(url.startsWith('/api/v1/public/workspace'), url);
      assert.ok(!url.includes(TOKEN) && !url.includes('lwss_'), `kein Token in der Adresse: ${url}`);
      assert.equal(init.headers['X-Workspace-Token'], TOKEN);
      assert.equal(init.headers.Authorization, undefined, 'keine Anmeldung mitschicken');
      assert.equal(init.credentials, 'omit');
    }
    assert.ok(calls.some((x) => x.url === '/api/v1/public/workspace/folders/root/children?limit=200&sort=size&order=desc'));
    // Neuladen: die Sitzung kommt aus sessionStorage; 401 verwirft sie
    const again = new WorkspaceClient(TOKEN, { storage, origin: ORIGIN });
    assert.equal(again.headers()['X-Workspace-Session'], 'lwss_sitzung1234');
    fakeFetch(() => ({ status: 401, body: { error: { code: 'unauthorized', message: 'abgelaufen', passwordRequired: true } } }));
    await assert.rejects(again.children('root'));
    assert.equal(again.session, null);
    assert.equal(storage.getItem(sessionKey(TOKEN)), null);
    assert.deepEqual(again.uploadEndpoint(), { base: '/public/workspace/uploads', auth: false, headers: { 'X-Workspace-Token': TOKEN }, cancel: false });
  } finally {
    globalThis.fetch = realFetch;
  }
});

test('Passwort: 429 meldet die Wartezeit aus Retry-After', async () => {
  const realFetch = globalThis.fetch;
  try {
    fakeFetch(() => ({ status: 429, headers: { 'Retry-After': '600' }, body: { error: { code: 'rate_limited', message: 'zu viele' } } }));
    const c = new WorkspaceClient(TOKEN, { storage: memoryStorage(), origin: ORIGIN });
    await assert.rejects(c.unlock('irgendwas1'), (e) => e.status === 429 && e.retryAfter === 600);
  } finally {
    globalThis.fetch = realFetch;
  }
});
