// Tests: Mehrfachauswahl, Download-Dateiname, Entsperr-Token der Backups (reine Logik, ohne Browser).
import { test } from 'node:test';
import assert from 'node:assert/strict';

import { clickSelect, pruneSelection, stepFocus } from '../js/selection.js';
import { filenameFromDisposition } from '../js/names.js';
import { clearUnlock, isUnlocked, unlock, unlockHeaders, unlockToken } from '../js/unlock.js';

test('Auswahl: Klick, Strg, Umschalt', () => {
  const ids = ['a', 'b', 'c', 'd', 'e'];
  let st = { selected: new Set(), anchor: null };
  st = clickSelect(st, ids, 'b');
  assert.deepEqual([...st.selected], ['b']);
  st = clickSelect(st, ids, 'd', { toggle: true });
  assert.deepEqual([...st.selected].sort(), ['b', 'd']);
  st = clickSelect(st, ids, 'b', { toggle: true });
  assert.deepEqual([...st.selected], ['d']);
  st = clickSelect({ selected: new Set(['b']), anchor: 'b' }, ids, 'e', { shift: true });
  assert.deepEqual([...st.selected], ['b', 'c', 'd', 'e']);
  assert.equal(st.anchor, 'b');
  st = clickSelect(st, ids, 'a', { shift: true }); // Bereich ersetzt die Auswahl, der Anker bleibt
  assert.deepEqual([...st.selected].sort(), ['a', 'b']);
  st = clickSelect({ selected: new Set(['a']), anchor: 'a' }, ids, 'c', { shift: true, toggle: true });
  assert.deepEqual([...st.selected].sort(), ['a', 'b', 'c']);
  st = clickSelect(st, ids, 'unbekannt');
  assert.deepEqual([...st.selected].sort(), ['a', 'b', 'c']);
  assert.deepEqual([...pruneSelection(new Set(['a', 'x']), ids)], ['a']);
  assert.equal(stepFocus(ids, 'c', 1), 'd');
  assert.equal(stepFocus(ids, 'e', 1), 'e');
  assert.equal(stepFocus(ids, 'a', -1), 'a');
  assert.equal(stepFocus(ids, null, 1), 'a');
  assert.equal(stepFocus([], null, 1), null);
});

test('Download: Dateiname aus Content-Disposition', () => {
  assert.equal(filenameFromDisposition("attachment; filename*=UTF-8''Rechnung%20M%C3%A4rz.pdf"), 'Rechnung März.pdf');
  assert.equal(filenameFromDisposition('attachment; filename="a b.txt"'), 'a b.txt');
  assert.equal(filenameFromDisposition('attachment; filename=plain.txt'), 'plain.txt');
  assert.equal(filenameFromDisposition("attachment; filename=\"x.txt\"; filename*=UTF-8''y%20z.txt"), 'y z.txt');
  assert.equal(filenameFromDisposition("attachment; filename*=UTF-8''..%2F..%2Fetc%2Fpasswd"), 'passwd');
  assert.equal(filenameFromDisposition(null, 'fallback.zip'), 'fallback.zip');
  assert.equal(filenameFromDisposition('attachment'), 'download');
});

test('Entsperr-Token: nur im Speicher, als Header, verfällt', async () => {
  const realFetch = globalThis.fetch;
  const calls = [];
  const reply = (status, body) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
  globalThis.fetch = async (url, init) => {
    calls.push({ url, init });
    const body = JSON.parse(init.body);
    if (body.password !== 'richtig-richtig') return reply(403, { error: { code: 'backup_password_wrong', message: 'falsch' } });
    return reply(200, { unlockToken: 'lbu_abc123', expiresAt: new Date(Date.now() + 15 * 60_000).toISOString() });
  };
  try {
    clearUnlock();
    assert.equal(isUnlocked(), false);
    assert.deepEqual(unlockHeaders(), {});
    await assert.rejects(() => unlock('falsch'), (e) => e.code === 'backup_password_wrong');
    assert.equal(isUnlocked(), false);
    await unlock('richtig-richtig');
    assert.equal(calls.at(-1).url, '/api/v1/backup/unlock');
    assert.equal(unlockToken(), 'lbu_abc123');
    assert.deepEqual(unlockHeaders(), { 'X-Backup-Unlock': 'lbu_abc123' });
    clearUnlock();
    assert.equal(unlockToken(), null);
    // Ein fast abgelaufenes Token wird nicht mehr verwendet (Downloads über den Service Worker könnten sonst scheitern)
    globalThis.fetch = async () => reply(200, { unlockToken: 'lbu_alt', expiresAt: new Date(Date.now() + 5_000).toISOString() });
    await unlock('richtig-richtig');
    assert.equal(isUnlocked(), false);
  } finally {
    globalThis.fetch = realFetch;
    clearUnlock();
  }
});
