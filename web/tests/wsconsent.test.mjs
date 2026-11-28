import { chooseLocale } from '../js/i18n.js';
chooseLocale('de'); // diese Tests prüfen deutsche Texte und Formate
// Tests: Urhebernennung und Nutzungsrechte bei Workspace-Link-Uploads (reine Logik, ohne Browser).
import { test } from 'node:test';
import assert from 'node:assert/strict';

import { ApiError } from '../js/api.js';
import {
  activityConsent, cleanHandle, consentFormState, consentRequirements, consentSummary, creditLine, defaultUsageText, handleError,
  isConsentRejected, linkConsentPayload, normalizeUsageText, socialLinks, textParagraphs, usageTextError, workspaceCsvName,
  workspaceCsvPath, workspaceUploadInfo,
} from '../js/wsconsent.js';

const TEXT = 'Ich räume Max ein einfaches Nutzungsrecht ein.\nFür eigene Kanäle.';
const TEXT_ID = 'a'.repeat(64);
const INFO = { canUpload: true, attributionEnabled: true, usageRights: { enabled: true, text: TEXT, textId: TEXT_ID } };
const UUID = '12345678-1234-4234-8234-123456789abc';

test('Vorgabetext mit Eigentümername, Textprüfung', () => {
  const t = defaultUsageText('Max');
  assert.match(t, /Ich räume Max unentgeltlich ein einfaches/);
  assert.match(t, /für eigene Kanäle und Veröffentlichungen/);
  assert.equal(usageTextError(t), null);
  assert.match(defaultUsageText(''), /dem Eigentümer dieses Links/);
  assert.match(usageTextError('kurz'), /Mindestens 20/);
  assert.match(usageTextError('x'.repeat(4001)), /Höchstens 4\.000/);
  assert.match(usageTextError('Text mit <b>Fett</b> und genug Zeichen'), /HTML/);
  assert.match(usageTextError('Text mit Steuerzeichen \u0007 und genug Zeichen'), /Steuerzeichen/);
  assert.equal(usageTextError('Zeile eins mit Text\n\tZeile zwei 3 < 4'), null);
  assert.equal(normalizeUsageText('  a\r\nb\rc  '), 'a\nb\nc');
});

test('Benutzernamen: @ entfernen, Regeln je Netzwerk', () => {
  assert.equal(cleanHandle('  @max.mtb '), 'max.mtb');
  assert.equal(cleanHandle('@'), '');
  assert.equal(handleError('instagram', '@max.mtb'), null);
  assert.equal(handleError('instagram', ''), null);
  assert.ok(handleError('instagram', 'max mtb'));
  assert.ok(handleError('instagram', 'a'.repeat(31)));
  assert.equal(handleError('instagram', 'a'.repeat(30)), null);
  assert.ok(handleError('tiktok', 'x'));
  assert.ok(handleError('tiktok', 'ä_ö'));
  assert.equal(handleError('tiktok', 'max_rides'), null);
  assert.equal(handleError('other', 'Max Muster'), null);
  assert.ok(handleError('other', 'b'.repeat(51)));
  assert.ok(handleError('other', 'Max\tMuster'));
});

test('Formular der Upload-Seite: Sperre ohne Bestätigung, Urhebernennung, Angaben für die Auswahl', () => {
  const req = consentRequirements(INFO);
  assert.deepEqual(req, { attribution: true, usage: true, text: TEXT, textId: TEXT_ID });
  assert.deepEqual(consentRequirements({ attributionEnabled: false, usageRights: { enabled: false, text: null, textId: null } }),
    { attribution: false, usage: false, text: null, textId: null });

  let s = consentFormState({ name: '' }, req);
  assert.equal(s.ready, false);
  assert.match(s.blocked, /Nutzungsrecht bestätigen/);
  assert.equal(s.payload, null);

  s = consentFormState({ name: ' Max ', accepted: true }, req);
  assert.equal(s.ready, true);
  assert.deepEqual(s.payload, { uploaderName: 'Max', attribution: null, usageRightsAccepted: TEXT_ID });

  s = consentFormState({ credit: true, accepted: true, instagram: '@', tiktok: ' ' }, req);
  assert.equal(s.ready, false);
  assert.match(s.errors.credit, /Namen oder mindestens einen Benutzernamen/);
  s = consentFormState({ credit: true, accepted: true, instagram: '@max.mtb', other: 'Max M' }, req);
  assert.deepEqual(s.payload, { uploaderName: null, attribution: { creditRequired: true, instagram: 'max.mtb', tiktok: null, other: 'Max M' }, usageRightsAccepted: TEXT_ID });
  s = consentFormState({ accepted: true, tiktok: 'x' }, req);
  assert.equal(s.ready, false);
  assert.ok(s.errors.tiktok);
  assert.match(s.blocked, /markierten Angaben/);

  // ohne Abfragen: nur der Name, keine weiteren Felder im Body
  const none = consentRequirements({ attributionEnabled: false });
  assert.deepEqual(consentFormState({ name: 'Erika', credit: true, instagram: 'egal' }, none), { errors: {}, ready: true, blocked: null, payload: { uploaderName: 'Erika' } });
  assert.match(consentFormState({ name: 'x'.repeat(101) }, none).errors.name, /100/);
});

test('422 wegen geändertem Text wird erkannt', () => {
  assert.equal(isConsentRejected(new ApiError(422, 'validation_failed', 'x', { fields: { usageRightsAccepted: 'geändert' } })), true);
  assert.equal(isConsentRejected(new ApiError(422, 'validation_failed', 'x', { fields: { name: 'x' } })), false);
  assert.equal(isConsentRejected(new Error('x')), false);
});

test('Text anzeigen: Absätze und Zeilen (nur Text, kein HTML)', () => {
  assert.deepEqual(textParagraphs('Absatz eins\nZeile zwei\n\n\nAbsatz <b>zwei</b>  '), [['Absatz eins', 'Zeile zwei'], ['Absatz <b>zwei</b>']]);
  assert.deepEqual(textParagraphs(''), []);
});

test('Link-Dialog: nur Änderungen, Text nur wenn eingeschaltet', () => {
  assert.deepEqual(linkConsentPayload({ attribution: true, usage: true, text: ` ${TEXT} ` }), {
    errors: {}, payload: { attributionEnabled: true, usageRights: { enabled: true, text: TEXT } },
  });
  assert.deepEqual(linkConsentPayload({ attribution: false, usage: false, text: '' }), { errors: {}, payload: { attributionEnabled: false, usageRights: { enabled: false } } });
  assert.match(linkConsentPayload({ usage: true, text: 'kurz' }).errors.usageText, /20/);
  const link = { attributionEnabled: true, usageRights: { enabled: true, text: TEXT } };
  assert.deepEqual(linkConsentPayload({ attribution: true, usage: true, text: TEXT }, link).payload, {});
  assert.deepEqual(linkConsentPayload({ attribution: true, usage: true, text: `${TEXT} Neu.` }, link).payload, { usageRights: { text: `${TEXT} Neu.` } });
  assert.deepEqual(linkConsentPayload({ attribution: false, usage: false, text: 'kurz' }, link), { errors: {}, payload: { attributionEnabled: false, usageRights: { enabled: false } } });
  assert.equal(consentSummary({ canUpload: true, attributionEnabled: true, usageRights: { enabled: true } }), 'Urhebernennung wird abgefragt · Nutzungsrecht wird eingeholt');
  assert.equal(consentSummary({ canUpload: false, attributionEnabled: true }), '');
});

test('CSV-Link und Dateiname', () => {
  assert.equal(workspaceCsvPath(UUID.toUpperCase()), `/workspaces/${UUID}/uploads.csv`);
  assert.equal(workspaceCsvPath('../x'), null);
  assert.equal(workspaceCsvPath(null), null);
  assert.equal(workspaceCsvName('Fotos/2026: "Tour"'), 'Uploads Fotos-2026- -Tour-.csv');
  assert.equal(workspaceCsvName(''), 'Uploads Workspace.csv');
});

test('Anzeige: Profil-Links nur aus gültigen Namen, Aktivität, Details', () => {
  assert.deepEqual(socialLinks({ instagram: 'max.mtb', tiktok: 'max_rides', other: 'Max M' }), [
    { kind: 'instagram', label: 'Instagram', text: '@max.mtb', href: 'https://www.instagram.com/max.mtb/' },
    { kind: 'tiktok', label: 'TikTok', text: '@max_rides', href: 'https://www.tiktok.com/@max_rides' },
    { kind: 'other', label: 'Weitere Plattform', text: 'Max M', href: null },
  ]);
  assert.equal(socialLinks({ instagram: 'javascript:alert(1)' })[0].href, null);
  assert.equal(socialLinks({ tiktok: '../../x' })[0].href, null);
  assert.deepEqual(socialLinks(null), []);

  assert.equal(creditLine({ creditRequired: true, instagram: 'max' }, 'Max'), 'Veröffentlichung nur mit Urhebernennung: Max · Instagram @max');
  assert.equal(creditLine({ creditRequired: false }, 'Erika'), 'Von Erika');
  assert.equal(creditLine(null, null), '');

  assert.equal(activityConsent({ action: 'upload', attribution: { creditRequired: true, instagram: 'max' }, usageRightsAccepted: true }), 'Urhebernennung: Instagram @max · Nutzungsrecht bestätigt');
  assert.equal(activityConsent({ action: 'upload', attribution: null, usageRightsAccepted: false }), '');
  assert.equal(activityConsent({ action: 'download' }), '');

  const info = workspaceUploadInfo({
    at: '2026-11-02T10:00:00Z', workspaceId: UUID, linkLabel: 'Community', uploaderName: null,
    attribution: { creditRequired: true, instagram: 'max', tiktok: null, other: null }, usageRights: { accepted: true, textId: TEXT_ID },
  });
  assert.deepEqual(info.rows.map((r) => r.label), ['Hochgeladen', 'Link', 'Name', 'Urhebernennung', 'Nutzungsrecht']);
  assert.equal(info.rows[1].value, '„Community“');
  assert.equal(info.rows[2].value, 'nicht angegeben');
  assert.match(info.rows[3].value, /nur mit Urhebernennung/);
  assert.equal(info.rows[4].value, 'Bestätigt');
  assert.equal(info.textId, TEXT_ID);
  assert.equal(info.socials[0].href, 'https://www.instagram.com/max/');
  assert.equal(workspaceUploadInfo(null), null);
  assert.equal(workspaceUploadInfo({ usageRights: { accepted: false } }).accepted, false);
});
