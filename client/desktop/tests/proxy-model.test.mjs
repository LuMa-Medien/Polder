import test from 'node:test';
import assert from 'node:assert/strict';
import { setLanguage } from '../frontend/js/i18n/index.js';

setLanguage('de');
import * as p from '../frontend/js/proxy-model.js';

test('validTime', () => {
  for (const ok of ['00:00', '7:30', '22:00', '23:59', '24:00']) assert.equal(p.validTime(ok), true, ok);
  for (const bad of ['', '24:01', '25:00', '12:60', '12', 'ab:cd', null, undefined]) assert.equal(p.validTime(bad), false, String(bad));
});

test('settingsPatch', () => {
  assert.deepEqual(p.settingsPatch({ enabled: true, useWindow: true, from: '22:00', to: ' 07:00', onlyOnAC: true }).body,
    { enabled: true, onlyOnAC: true, window: { from: '22:00', to: '07:00' } });
  assert.deepEqual(p.settingsPatch({ enabled: false, useWindow: false, onlyOnAC: false }).body,
    { enabled: false, onlyOnAC: false, window: { from: '', to: '' } });
  assert.ok(p.settingsPatch({ enabled: true, useWindow: true, from: '22:00', to: '' }).error);
  assert.ok(p.settingsPatch({ enabled: true, useWindow: true, from: '22:00', to: '22:00' }).error);
});

test('windowLabel und localSwitch', () => {
  assert.equal(p.windowLabel({ from: '22:00', to: '07:00' }), '22:00–07:00 Uhr');
  assert.equal(p.windowLabel(null), 'jederzeit');
  assert.equal(p.windowLabel({ from: '', to: '' }), 'jederzeit');
  assert.equal(p.localSwitch({ local: {} }), true);
  assert.equal(p.localSwitch({ local: { enabled: true } }), true);
  assert.equal(p.localSwitch({ local: { enabled: false } }), false);
});

test('describeStatus', () => {
  const w = p.describeStatus({ state: 'working', job: { name: 'VID_1.insv', size: 25 * 1024 ** 3, phase: 'encode', percent: 42.7, encoder: 'h264_nvenc' } });
  assert.equal(w.title, 'Abspielversion wird erzeugt – 42 %');
  assert.equal(w.percent, 42.7);
  assert.equal(w.showProgress, true);
  assert.match(w.text, /VID_1\.insv · 25 GB · Grafikkarte \(h264_nvenc\)/);
  assert.equal(p.describeStatus({ state: 'working', job: { phase: 'download' } }).title, 'Original wird geladen');
  assert.equal(p.describeStatus({ state: 'waiting', reason: 'wartet auf das Netzteil' }).text, 'wartet auf das Netzteil');
  assert.equal(p.describeStatus({ state: 'off', settings: { reason: 'Auf diesem PC ausgeschaltet' } }).text, 'Auf diesem PC ausgeschaltet');
  assert.equal(p.describeStatus({ state: 'error', reason: 'ffmpeg fehlt' }).tone, 'bad');
  assert.equal(p.describeStatus({ state: 'idle' }).tone, 'ok');
  assert.equal(p.describeStatus(null).title, 'Unbekannt');
});

test('webHint', () => {
  assert.match(p.webHint({ local: {}, server: { enabled: false } }), /im Web ein/);
  assert.equal(p.webHint({ local: {}, server: { enabled: true } }), null);
  assert.equal(p.webHint({ local: { enabled: false }, server: { enabled: false } }), null);
  assert.match(p.webHint({ local: {}, server: null }), /noch/);
});
