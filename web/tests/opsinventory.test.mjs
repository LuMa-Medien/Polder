import { chooseLocale } from '../js/i18n.js';
chooseLocale('de'); // diese Tests prüfen deutsche Texte und Formate
// Tests: Betriebsdetails – Dienste/Ports/Container, Software, HTTP-Statistik und Verfügbarkeit (reine Logik).
import { test } from 'node:test';
import assert from 'node:assert/strict';

import {
  ageText, availabilityLevel, bindLabel, causeLabel, connectivityInfo, containerState, extensionsByDatabase, failureKinds, failureKindLabel,
  filterList, formatAvailability, formatDuration, formatPct, httpSummary, matchesQuery, notablePlugins, phpExtensionSummary, sinceText,
  sortContainers, sortHosts, sortPorts, unitLabel,
} from '../js/opsdetail.js';

const NOW = Date.parse('2026-11-08T12:00:00Z');
const ago = (s) => new Date(NOW - s * 1000).toISOString();

test('Suche: alle Wörter, ohne Groß-/Kleinschreibung, auch Zahlen', () => {
  const p = { proto: 'tcp', address: '0.0.0.0', port: 443, process: 'nginx', group: 'nginx.service' };
  assert.ok(matchesQuery(p, ['proto', 'port', 'process'], ''));
  assert.ok(matchesQuery(p, ['proto', 'port', 'process'], 'NGINX 443'));
  assert.ok(!matchesQuery(p, ['proto', 'port', 'process'], 'nginx 80 x'));
  assert.ok(!matchesQuery(p, ['proto'], 'nginx'), 'nur die angegebenen Felder');
  assert.deepEqual(filterList([p, null, 'x', { process: 'sshd', port: 22 }], ['process', 'port'], '22').map((x) => x.process), ['sshd']);
});

test('Dauer und „seit“', () => {
  assert.equal(formatDuration(45), '45 s');
  assert.equal(formatDuration(720), '12 Min.');
  assert.equal(formatDuration(4800), '1 Std. 20 Min.');
  assert.equal(formatDuration(3 * 86400 + 4 * 3600 + 59), '3 Tage 4 Std.');
  assert.equal(formatDuration(86400), '1 Tag');
  assert.equal(formatDuration(null), '–');
  assert.equal(formatDuration(-1), '–');
  assert.equal(sinceText(ago(30), NOW), 'seit gerade eben');
  assert.equal(sinceText(ago(720), NOW), 'seit 12 Min.');
  assert.equal(sinceText(ago(5 * 3600), NOW), 'seit 5 Std.');
  assert.equal(sinceText(ago(86400), NOW), 'seit 1 Tag');
  assert.equal(sinceText(ago(3 * 86400 + 10), NOW), 'seit 3 Tagen');
  assert.equal(sinceText('kaputt', NOW), '');
  assert.equal(ageText(ago(4800), NOW), '1 Std. 20 Min.');
});

test('Dienste, Ports und Container', () => {
  assert.equal(unitLabel('nginx.service'), 'nginx');
  assert.equal(unitLabel('certbot.timer'), 'certbot');
  assert.equal(bindLabel('0.0.0.0'), 'alle (0.0.0.0)');
  assert.equal(bindLabel('::'), 'alle (::)');
  assert.equal(bindLabel('127.0.0.53'), 'nur lokal (127.0.0.53)');
  assert.equal(bindLabel('::1'), 'nur lokal (::1)');
  assert.equal(bindLabel('203.0.113.7'), '203.0.113.7');
  assert.deepEqual(sortPorts([{ port: 443, proto: 'tcp', address: '::' }, { port: 22, proto: 'tcp' }, { port: 443, proto: 'tcp', address: '0.0.0.0' }, null])
    .map((p) => `${p.port}/${p.address || ''}`), ['22/', '443/0.0.0.0', '443/::']);
  assert.deepEqual(sortContainers([{ name: 'b', state: 'exited' }, { name: 'z', state: 'running' }, { name: 'a', state: 'running' }]).map((c) => c.name), ['a', 'z', 'b']);
  assert.deepEqual(containerState({ state: 'running' }), { text: 'läuft', level: 'ok' });
  assert.deepEqual(containerState({ state: 'running', health: 'unhealthy' }), { text: 'läuft, unhealthy', level: 'bad' });
  assert.deepEqual(containerState({ state: 'exited', exitCode: 137 }), { text: 'beendet (Code 137)', level: 'warn' });
  assert.deepEqual(containerState({ state: 'exited', exitCode: 0 }), { text: 'beendet', level: 'none' });
  assert.equal(containerState({ state: '???' }).text, 'unbekannt');
});

test('Software: PHP-Erweiterungen je SAPI, Plugins und Erweiterungen der Datenbanken', () => {
  const s = phpExtensionSummary({ sapis: [{ name: 'cli', extensions: ['mysqli', 'opcache', 'xdebug'] }, { name: 'fpm', extensions: ['mysqli', 'opcache', 'redis'] }] });
  assert.deepEqual(s.common, ['mysqli', 'opcache']);
  assert.deepEqual(s.only, [{ sapi: 'cli', extensions: ['xdebug'] }, { sapi: 'fpm', extensions: ['redis'] }]);
  assert.deepEqual(phpExtensionSummary({ sapis: [{ name: 'cli/fpm', extensions: ['imagick'] }] }), { common: ['imagick'], only: [] });
  assert.deepEqual(phpExtensionSummary(null), { common: [], only: [] });
  assert.deepEqual(notablePlugins([{ name: 'InnoDB' }, { name: 'server_audit', type: 'AUDIT' }, { name: 'unix_socket' }, { x: 1 }]).map((p) => p.name), ['server_audit']);
  assert.deepEqual(extensionsByDatabase([{ database: 'shop', name: 'postgis', version: '3.5.0' }, { database: 'app', name: 'pg_trgm', version: '1.6' },
    { database: 'shop', name: 'plpgsql', version: '1.0' }, { database: 'shop', name: 'hstore', version: '1.8' }]),
  [{ database: 'app', items: [{ name: 'pg_trgm', version: '1.6' }] }, { database: 'shop', items: [{ name: 'postgis', version: '3.5.0' }, { name: 'hstore', version: '1.8' }] }]);
});

test('HTTP-Statistik: Summen, Anteile, Hosts nach Fehlern', () => {
  const counts = { '2xx': 9000, '3xx': 500, 404: 300, '401_403': 20, 429: 5, 499: 7, '4xx': 3, 500: 2, 502: 4, 503: 1, 504: 6, '5xx': 0 };
  const s = httpSummary(counts);
  assert.equal(s.total, 9848);
  assert.equal(s.err4xx, 335);
  assert.equal(s.err5xx, 13);
  assert.equal(s.timeouts, 13);
  assert.ok(Math.abs(s.pct5xx - 13 / 9848 * 100) < 1e-9);
  assert.equal(httpSummary(null).pct4xx, null);
  assert.equal(formatPct(0.132), '0,13 %');
  assert.equal(formatPct(12.6), '13 %');
  assert.equal(formatPct(0.001), '< 0,01 %');
  assert.equal(formatPct(0), '0 %');
  assert.equal(formatPct(null), '–');
  const hosts = sortHosts([{ host: 'a', total: 1000, counts: { '2xx': 1000 } }, { host: 'b', total: 10, counts: { 502: 1, '2xx': 9 } },
    { host: 'c', total: 50, counts: { 404: 5, '2xx': 45 } }]);
  assert.deepEqual(hosts.map((x) => x.host), ['b', 'c', 'a']);
});

test('Verfügbarkeit: Ursachen, Arten der Fehlschläge, Prozent und Stufen', () => {
  assert.equal(causeLabel({ cause: 'reboot' }), 'Neustart');
  assert.equal(causeLabel({ cause: 'agent_restart' }), 'Agent neu gestartet');
  assert.equal(causeLabel({ cause: 'network' }), 'Verbindung unterbrochen');
  assert.equal(causeLabel({ cause: null, ongoing: true }), 'läuft noch');
  assert.equal(causeLabel({ cause: '<script>' }), 'unbekannt');
  assert.equal(failureKindLabel('dns'), 'DNS-Fehler');
  assert.equal(failureKindLabel('x'), 'sonstiger Fehler');
  assert.deepEqual(failureKinds({ byKind: { timeout: 3, dns: 1, refused: 0, reset: 3 } }).map((k) => `${k.kind}:${k.count}`), ['reset:3', 'timeout:3', 'dns:1']);
  assert.deepEqual(failureKinds(null), []);
  assert.equal(formatAvailability(100), '100 %');
  assert.equal(formatAvailability(99.9537), '99,953 %');
  assert.equal(formatAvailability(99.99999), '99,999 %', 'nie auf 100 % aufrunden');
  assert.equal(formatAvailability(98.884), '98,88 %');
  assert.equal(formatAvailability(null), '–');
  assert.equal(availabilityLevel(99.95), 'ok');
  assert.equal(availabilityLevel(99.5), 'warn');
  assert.equal(availabilityLevel(97), 'bad');
  assert.equal(availabilityLevel(null), 'none');
});

test('Kachel: „online seit“ und Kennzeichen bei Ausfällen in 24 h', () => {
  assert.equal(connectivityInfo(null), null, 'Displays: kein connectivity → wie bisher');
  const quiet = connectivityInfo({ onlineSince: ago(3 * 86400), sinceTrackingStart: true, outages24h: 0, lastOutage: null }, NOW);
  assert.equal(quiet.since, 'mind. seit 3 Tagen');
  assert.equal(quiet.badge, null);
  const flaky = connectivityInfo({
    onlineSince: ago(1800), sinceTrackingStart: false, outages24h: 2, downtime24hSeconds: 900, availability24h: 98.958,
    lastOutage: { startedAt: ago(2700), endedAt: ago(1800), durationSeconds: 900, cause: 'reboot', ongoing: false },
  }, NOW);
  assert.equal(flaky.since, 'seit 30 Min.');
  assert.equal(flaky.badge.key, 'avail');
  assert.equal(flaky.badge.level, 'warn');
  assert.equal(flaky.badge.text, '2 Ausfälle 24 h');
  assert.match(flaky.badge.title, /15 Min\./);
  assert.match(flaky.title, /Neustart/);
  const off = connectivityInfo({ onlineSince: null, offlineSince: ago(600), outages24h: 1, lastOutage: { startedAt: ago(600), ongoing: true, durationSeconds: 600 } }, NOW);
  assert.equal(off.since, '');
  assert.equal(off.badge.text, '1 Ausfall 24 h');
});
