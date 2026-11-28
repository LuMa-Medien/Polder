// Import aus google-services.json (Verwaltung → Einstellungen → Push): reine Auswertung im Browser.
import assert from 'node:assert/strict';
import test from 'node:test';

import { parseGoogleServices, POLDER_PACKAGE } from '../js/gservices.js';

const sample = (clients) => JSON.stringify({
  project_info: { project_number: '123456789012', project_id: 'polder-test', storage_bucket: 'polder-test.appspot.com' },
  client: clients,
  configuration_version: '1',
});
const client = (pkg, appId, key) => ({
  client_info: { mobilesdk_app_id: appId, android_client_info: { package_name: pkg } },
  oauth_client: [],
  api_key: key === undefined ? [] : [{ current_key: key }],
});

test('google-services.json: Werte des Eintrags com.lumamedien.polder', () => {
  const res = parseGoogleServices(sample([
    client('com.example.other', '1:123456789012:android:aaaa', 'KEY-OTHER'),
    client(POLDER_PACKAGE, '1:123456789012:android:bbbb', 'KEY-POLDER'),
  ]));
  assert.equal(res.ok, true);
  assert.deepEqual(res.values, {
    FCM_PROJECT_ID: 'polder-test',
    FCM_SENDER_ID: '123456789012',
    FCM_ANDROID_APP_ID: '1:123456789012:android:bbbb',
    FCM_ANDROID_API_KEY: 'KEY-POLDER',
  });
  assert.deepEqual(res.missing, []);
});

test('google-services.json: Projektnummer als Zahl, BOM, fehlender API-Schlüssel', () => {
  const text = '﻿' + JSON.stringify({ project_info: { project_number: 42, project_id: 'p' }, client: [client(POLDER_PACKAGE, '1:42:android:cc')] });
  const res = parseGoogleServices(text);
  assert.equal(res.ok, true);
  assert.equal(res.values.FCM_SENDER_ID, '42');
  assert.deepEqual(res.missing, ['FCM_ANDROID_API_KEY']);
  assert.ok(!('FCM_ANDROID_API_KEY' in res.values));
});

test('google-services.json: ohne Eintrag für Polder → enthaltene Pakete', () => {
  const res = parseGoogleServices(sample([client('com.example.a', 'x', 'k'), client('com.example.b', 'y', 'k')]));
  assert.deepEqual(res, { ok: false, error: 'no_client', packages: ['com.example.a', 'com.example.b'] });
  assert.deepEqual(parseGoogleServices(JSON.stringify({ project_info: {} })), { ok: false, error: 'no_client', packages: [] });
});

test('google-services.json: ungültiges JSON', () => {
  for (const text of ['', '{', 'nicht json', '[]', 'null', '42']) {
    assert.deepEqual(parseGoogleServices(text), { ok: false, error: 'invalid_json', packages: [] }, JSON.stringify(text));
  }
});
