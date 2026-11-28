import { chooseLocale } from '../js/i18n.js';
chooseLocale('de'); // diese Tests prüfen deutsche Texte und Formate
// Tests: Kennzeichnung „Urhebernennung erforderlich“ in Listen und Einzelansicht (reine Logik, ohne Browser).
import { test } from 'node:test';
import assert from 'node:assert/strict';

import {
  anyCreditRequired, creditBar, creditFilterSummary, creditMark, creditText, filterCreditRequired, nodeCredit,
} from '../js/wsconsent.js';

// Angemeldet: FileNode mit workspaceUpload
const OWN = {
  id: 'a', kind: 'file', name: 'Sprung.jpg',
  workspaceUpload: { uploaderName: ' Max ', attribution: { creditRequired: true, instagram: 'max.mtb', tiktok: '@max_rides', other: 'Max M' } },
};
// Öffentlich (Ansehen-Link): children[].attribution
const PUB = { id: 'b', kind: 'file', name: 'Drop.mp4', attribution: { creditRequired: true, uploaderName: null, instagram: null, tiktok: 'max_rides', other: null } };
const INFO_ONLY = { id: 'c', kind: 'file', name: 'Trail.jpg', workspaceUpload: { uploaderName: 'Lena', attribution: null } };
const PLAIN = { id: 'd', kind: 'file', name: 'Beleg.pdf', workspaceUpload: null };
const FOLDER = { id: 'e', kind: 'folder', name: 'Tour', attribution: { creditRequired: true, instagram: 'x' } };

test('nodeCredit: angemeldet aus workspaceUpload, öffentlich aus attribution', () => {
  const own = nodeCredit(OWN);
  assert.equal(own.required, true);
  assert.equal(own.name, 'Max');
  assert.deepEqual(own.socials.map((s) => s.text), ['@max.mtb', '@max_rides', 'Max M']);
  assert.equal(own.socials[0].href, 'https://www.instagram.com/max.mtb/');
  assert.equal(own.socials[1].href, 'https://www.tiktok.com/@max_rides');
  assert.equal(own.socials[2].href, null); // weitere Plattform ohne Link

  const pub = nodeCredit(PUB);
  assert.equal(pub.required, true);
  assert.equal(pub.name, null);
  assert.deepEqual(pub.socials.map((s) => s.kind), ['tiktok']);

  assert.deepEqual(nodeCredit(INFO_ONLY), { required: false, name: 'Lena', socials: [] });
  assert.equal(nodeCredit(PLAIN), null);
  assert.equal(nodeCredit(FOLDER), null);
  assert.equal(nodeCredit(null), null);
  assert.equal(nodeCredit({ kind: 'file', attribution: { creditRequired: false } }), null);
  assert.equal(nodeCredit({ kind: 'file', attribution: 'kaputt' }), null);
});

test('nodeCredit: Profil-Links nur für gültige Benutzernamen, Steuerzeichen im Namen entfernt', () => {
  const c = nodeCredit({ kind: 'file', attribution: { creditRequired: true, uploaderName: 'Ma\u0007x', instagram: 'evil.com/../x', tiktok: 'a"><script>' } });
  assert.equal(c.name, 'Max');
  assert.deepEqual(c.socials.map((s) => s.href), [null, null]);
  assert.equal(c.socials[0].text, '@evil.com/../x'); // angezeigt wird es (als Text), verlinkt nicht
});

test('creditMark: Pflicht deutlich, sonst dezent „von …“', () => {
  assert.deepEqual(creditMark(nodeCredit(OWN)), {
    required: true,
    text: 'Nennung: @max.mtb',
    label: 'Veröffentlichung nur mit Urhebernennung: Max · Instagram @max.mtb · TikTok @max_rides · Weitere Plattform Max M',
  });
  assert.equal(creditMark(nodeCredit(PUB)).text, 'Nennung: @max_rides');
  assert.deepEqual(creditMark(nodeCredit(INFO_ONLY)), { required: false, text: 'von Lena', label: 'Von Lena' });
  // Pflicht nur mit Name
  assert.equal(creditMark(nodeCredit({ kind: 'file', attribution: { creditRequired: true, uploaderName: 'Ben' } })).text, 'Nennung: Ben');
  // Pflicht ohne jede Angabe (Altbestand)
  assert.deepEqual(creditMark(nodeCredit({ kind: 'file', attribution: { creditRequired: true } })),
    { required: true, text: 'Nennung erforderlich', label: 'Veröffentlichung nur mit Urhebernennung' });
  // Angaben ohne Pflicht, ohne Name: erster Benutzername
  assert.equal(creditMark(nodeCredit({ kind: 'file', attribution: { creditRequired: false, instagram: 'lena' } })).text, 'von @lena');
  assert.equal(creditMark(null), null);
});

test('creditText: nur angegebene Benutzernamen, sonst der Name', () => {
  assert.equal(creditText(nodeCredit(OWN)), '📷 @max.mtb (Instagram) · @max_rides (TikTok) · Max M (Weitere Plattform)');
  assert.equal(creditText(nodeCredit(PUB)), '📷 @max_rides (TikTok)');
  assert.equal(creditText(nodeCredit(INFO_ONLY)), '📷 Lena');
  assert.equal(creditText(nodeCredit({ kind: 'file', attribution: { creditRequired: true } })), '');
  assert.equal(creditText(null), '');
});

test('creditBar: Überschrift, Teile mit Links, Kopiertext', () => {
  const bar = creditBar(nodeCredit(OWN));
  assert.equal(bar.required, true);
  assert.equal(bar.heading, 'Veröffentlichung nur mit Urhebernennung');
  assert.deepEqual(bar.parts, [
    { label: null, text: 'Max', href: null },
    { label: 'Instagram', text: '@max.mtb', href: 'https://www.instagram.com/max.mtb/' },
    { label: 'TikTok', text: '@max_rides', href: 'https://www.tiktok.com/@max_rides' },
    { label: 'Weitere Plattform', text: 'Max M', href: null },
  ]);
  assert.equal(bar.copy, creditText(nodeCredit(OWN)));
  const info = creditBar(nodeCredit(INFO_ONLY));
  assert.equal(info.required, false);
  assert.equal(info.heading, 'Hochgeladen von');
  assert.equal(creditBar(null), null);
  assert.deepEqual(creditBar(nodeCredit({ kind: 'file', attribution: { creditRequired: true } })).parts, []);
});

test('Filter „Nur mit Urhebernennung“ und Zählzeile', () => {
  const items = [FOLDER, PLAIN, OWN, INFO_ONLY, PUB];
  assert.deepEqual(filterCreditRequired(items).map((n) => n.id), ['a', 'b']);
  assert.deepEqual(filterCreditRequired(null), []);
  assert.equal(anyCreditRequired(items), true);
  assert.equal(anyCreditRequired([PLAIN, INFO_ONLY, FOLDER]), false);
  assert.equal(anyCreditRequired(undefined), false);
  assert.equal(creditFilterSummary(1), '1 Datei mit Urhebernennung');
  assert.equal(creditFilterSummary(1200), '1.200 Dateien mit Urhebernennung');
  assert.equal(creditFilterSummary(0, true), '0 Dateien mit Urhebernennung unter den bisher geladenen Einträgen');
});
