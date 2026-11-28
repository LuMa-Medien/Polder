// Hinweis auf eine neuere Polder-Version (GET /admin/update): reine Auswertung.
import assert from 'node:assert/strict';
import test from 'node:test';

Object.defineProperty(globalThis, 'navigator', { value: { languages: [] }, configurable: true });
const { updateHint } = await import('../js/updatecheck.js');

const status = (over = {}) => ({
  enabled: true,
  installed: '0.1.0',
  latest: { version: '0.2.0', url: 'https://github.com/LuMa-Medien/polder/releases/tag/v0.2.0', name: 'Polder 0.2.0', publishedAt: '2026-11-20T10:00:00Z' },
  checkedAt: '2026-11-25T06:40:00Z',
  updateAvailable: true,
  command: 'polder-update',
  ...over,
});

test('Hinweis nur bei neuerer Version', () => {
  assert.deepEqual(updateHint(status()), {
    version: '0.2.0', installed: '0.1.0', url: 'https://github.com/LuMa-Medien/polder/releases/tag/v0.2.0', command: 'polder-update',
  });
  assert.equal(updateHint(status({ updateAvailable: false })), null);
  assert.equal(updateHint(status({ enabled: false })), null);
  assert.equal(updateHint(status({ latest: null })), null);
  assert.equal(updateHint(null), null);
  assert.equal(updateHint(undefined), null);
});

test('nur https-Links, Befehl mit Rückfall', () => {
  assert.equal(updateHint(status({ latest: { version: '0.2.0', url: 'javascript:alert(1)' } })).url, null);
  assert.equal(updateHint(status({ latest: { version: '0.2.0', url: null } })).url, null);
  assert.equal(updateHint(status({ command: undefined })).command, 'polder-update');
  assert.equal(updateHint(status({ installed: null })).installed, null);
});
