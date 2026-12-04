import { chooseLocale } from '../js/i18n.js';
chooseLocale('de'); // diese Tests prüfen deutsche Texte und Formate
// Tests: Betriebsdetails eines Servers – Befehlsbau (Quoting, Ablehnung verdächtiger Namen, Lösch-Befehle nur ohne
// aktive Nutzung), Sortierung/Filter und die Auswahl „nicht mehr überwachen“ (reine Logik).
import { test } from 'node:test';
import assert from 'node:assert/strict';

import { opsBadges } from '../js/dashboard.js';
import {
  LOAD_TAB, OPS_TABS, busyHours, cpuShare, formatCpu, formatInt, formatSecs, groupName, hourRange, instanceCounters, instanceLabel, kindLabel,
  shortTime, sortByLoad, sortPeaks, sortRunning, sortStatements, statementsHint,
  activeUses, applyIgnore, certDaysLeft, certLevel, certRemovalPlan, certSource, certWebServers, filterLog, filterUpdates, isCertbotName,
  isPackageName, isSafePath, isUnitName, logSources, mergeFailedUnits, newestFirst, shellQuote, sortCerts, sortTop, sortUpdates, tabForBadge, unitCommands,
  updateCommands, useLabel,
} from '../js/opsdetail.js';

const NOW = Date.parse('2026-11-08T12:00:00Z');
const FP = (c) => c.repeat(64);
const day = (n) => new Date(NOW + n * 86_400_000 + 3_600_000).toISOString();

const certbotCert = (over = {}) => ({
  names: ['old.example.org'], notAfter: day(3), issuer: 'R11', files: ['/etc/letsencrypt/live/old.example.org/cert.pem'],
  certbotName: 'old.example.org', usedBy: ['nginx'], usedIn: [], fingerprint: FP('a'), ...over,
});

test('Shell-Quoting: einfache Anführungszeichen, eingebettete Anführungszeichen sicher', () => {
  assert.equal(shellQuote('nginx.service'), "'nginx.service'");
  assert.equal(shellQuote("a'b"), "'a'\\''b'");
  assert.equal(shellQuote('$(id); rm -rf /'), "'$(id); rm -rf /'");
  assert.equal(shellQuote(''), "''");
});

test('Namensprüfung: verdächtige Namen werden abgelehnt', () => {
  assert.ok(isCertbotName('example.com'));
  assert.ok(isCertbotName('example.com-0001'));
  for (const bad of ['-example.com', 'a b', 'a;b', 'a$(id)', "a'b", 'a\nb', '../etc', 'a..b', '', null, 42]) assert.ok(!isCertbotName(bad), String(bad));
  assert.ok(isPackageName('openssl'));
  assert.ok(isPackageName('libssl3:amd64'));
  assert.ok(isPackageName('g++'));
  for (const bad of ['OpenSSL', '-y', 'a b', 'curl;id', 'a\n', '']) assert.ok(!isPackageName(bad), bad);
  assert.ok(isUnitName('certbot.service'));
  assert.ok(isUnitName('postgresql@17-main.service'));
  assert.ok(isUnitName('dev-disk-by\\x2duuid-1.device'));
  for (const bad of ['-.mount', 'nginx', 'a b.service', 'x;id.service', '--help.service', 'a\n.service']) assert.ok(!isUnitName(bad), bad);
  assert.ok(isSafePath('/etc/ssl/certs/site.pem'));
  for (const bad of ['etc/ssl/x.pem', '/etc/../shadow', '/etc/ssl/x pem', "/etc/ssl/x'.pem", '/etc/ssl/$(id).pem', '/etc//x', '/etc/', '/etc/x\n']) assert.ok(!isSafePath(bad), bad);
});

test('Zertifikate: Ablauf, Ampel, Quelle, Sortierung', () => {
  assert.equal(certDaysLeft({ notAfter: day(3) }, NOW), 3);
  assert.equal(certDaysLeft({ notAfter: day(-2) }, NOW), -2);
  assert.equal(certDaysLeft({ notAfter: 'kaputt' }, NOW), null);
  assert.equal(certLevel({ notAfter: day(-1) }, NOW), 'bad');
  assert.equal(certLevel({ notAfter: day(13) }, NOW), 'warn');
  assert.equal(certLevel({ notAfter: day(14) }, NOW), 'ok');
  assert.equal(certLevel({}, NOW), 'none');
  assert.equal(certSource(certbotCert()), 'certbot');
  assert.equal(certSource(certbotCert({ certbotName: 'x; rm' })), 'Datei');
  assert.equal(certSource({ certbotName: null }), 'Datei');
  const sorted = sortCerts([
    { names: ['c.example'], notAfter: day(30) }, { names: ['b.example'], notAfter: day(3) }, { names: ['a.example'] }, { names: ['a.example'], notAfter: day(3) },
  ]);
  assert.deepEqual(sorted.map((c) => c.names[0]), ['a.example', 'b.example', 'c.example', 'a.example']);
  assert.deepEqual(sortCerts(null), []);
});

test('Nutzende Seiten: aktive zuerst, fehlendes active gilt als aktiv', () => {
  const cert = { usedIn: [
    { server: 'apache2', config: '/etc/apache2/sites-available/alt.conf', serverNames: ['alt.example'], active: false },
    { server: 'nginx', config: '/etc/nginx/sites-enabled/shop', serverNames: ['shop.example'], active: true },
    { server: null, config: '/etc/nginx/conf.d/x.conf', serverNames: [] },
  ], usedBy: ['nginx'] };
  assert.deepEqual(activeUses(cert).map(useLabel), ['shop.example (nginx)', 'x.conf']);
  assert.deepEqual(certWebServers(cert), ['nginx', 'apache2']);
  assert.equal(useLabel({}), 'unbekannte Seite');
});

test('Entfernen: certbot mit Prüfung per grep, Neuladen erst nach Konfigurationstest, kein deploy-hook', () => {
  const plan = certRemovalPlan([certbotCert({ usedIn: [{ server: 'nginx', config: '/etc/nginx/sites-available/old', serverNames: ['old.example.org'], active: false }] })]);
  assert.deepEqual(plan.blocked, []);
  assert.deepEqual(plan.lines.filter((l) => !l.startsWith('#')), [
    "grep -rln '/etc/letsencrypt/live/old.example.org/' /etc/apache2 /etc/nginx",
    "certbot delete --cert-name 'old.example.org'",
    'nginx -t && systemctl reload nginx',
  ]);
  assert.ok(plan.lines.findIndex((l) => l.startsWith('grep')) < plan.lines.findIndex((l) => l.startsWith('certbot')));
  assert.ok(!plan.lines.some((l) => /deploy-hook|\brm\b/.test(l)));
  // Apache und nginx, jeweils Test vor Reload; Reload-Zeilen nur einmal
  const two = certRemovalPlan([certbotCert({ usedBy: ['apache2', 'nginx'] }), certbotCert({ certbotName: 'b.example', names: ['b.example'], usedBy: ['nginx'] })]);
  assert.deepEqual(two.lines.filter((l) => /reload/.test(l)), ['nginx -t && systemctl reload nginx', 'apachectl -t && systemctl reload apache2']);
  assert.equal(two.lines.filter((l) => l.startsWith('certbot delete')).length, 2);
});

test('Entfernen: Datei-Zertifikat nur verschieben, vorher grep auf jede Datei', () => {
  const plan = certRemovalPlan([{ names: ['files.example'], notAfter: day(30), certbotName: null, files: ['/etc/ssl/files.pem', '/etc/ssl/chain.pem'], usedBy: ['apache2'], usedIn: [] }]);
  assert.deepEqual(plan.lines.filter((l) => !l.startsWith('#')), [
    "grep -rln '/etc/ssl/files.pem' /etc/apache2 /etc/nginx",
    "grep -rln '/etc/ssl/chain.pem' /etc/apache2 /etc/nginx",
    "mv '/etc/ssl/files.pem' '/etc/ssl/files.pem.unbenutzt'",
    "mv '/etc/ssl/chain.pem' '/etc/ssl/chain.pem.unbenutzt'",
    'apachectl -t && systemctl reload apache2',
  ]);
});

test('Entfernen: kein Lösch-Befehl, solange eine aktive Seite das Zertifikat nutzt', () => {
  const used = certbotCert({ usedIn: [
    { server: 'nginx', config: '/etc/nginx/sites-enabled/shop', serverNames: ['shop.example'], active: true },
    { server: 'apache2', config: '/etc/apache2/sites-enabled/old.conf', serverNames: [] },
  ] });
  const plan = certRemovalPlan([used]);
  assert.deepEqual(plan.lines, []);
  assert.equal(plan.blocked.length, 1);
  assert.deepEqual(plan.blocked[0].sites, ['shop.example (nginx)', 'old.conf (apache2)']);
  // gemischt: das freie wird angeboten, das genutzte nicht
  const mixed = certRemovalPlan([used, certbotCert({ certbotName: 'frei.example', names: ['frei.example'] })]);
  assert.ok(mixed.lines.some((l) => l === "certbot delete --cert-name 'frei.example'"));
  assert.ok(!mixed.lines.some((l) => l.includes('old.example.org') && l.startsWith('certbot')));
});

test('Entfernen: verdächtige Namen und Pfade ergeben keinen Befehl', () => {
  const evil = certRemovalPlan([
    { names: ['x\nrm -rf /'], certbotName: null, files: ['/etc/ssl/$(id).pem'], usedIn: [] },
    { names: ['x'], certbotName: null, files: [], usedIn: [] },
  ]);
  assert.deepEqual(evil.lines, []);
  assert.equal(evil.skipped.length, 2);
  // ungültiger certbot-Name: als Datei behandelt; Name mit Zeilenumbruch erscheint nicht im Kommentar
  const odd = certRemovalPlan([{ names: ['a\nreboot'], certbotName: 'a; reboot', files: ['/etc/ssl/a.pem'], usedIn: [] }]);
  assert.ok(!odd.lines.some((l) => l.includes('reboot')));
  assert.ok(odd.lines.every((l) => !l.includes('\n')));
  assert.ok(odd.lines.includes("mv '/etc/ssl/a.pem' '/etc/ssl/a.pem.unbenutzt'"));
});

test('Auswahl „Behalten“/„Nicht mehr überwachen“', () => {
  assert.deepEqual(applyIgnore([], [FP('b'), FP('a'), FP('a')], 'ignore'), [FP('a'), FP('b')]);
  assert.deepEqual(applyIgnore([FP('a'), FP('b')], [FP('a')], 'keep'), [FP('b')]);
  assert.deepEqual(applyIgnore([FP('a')], [FP('A').toUpperCase(), 'kaputt', null], 'ignore'), [FP('a')]);
  assert.deepEqual(applyIgnore(['ungültig', FP('c')], [], 'keep'), [FP('c')]);
});

test('Updates: Filter, Suche, Sortierung und apt-Befehle', () => {
  const ups = [
    { package: 'curl', security: false, origin: 'Debian' },
    { package: 'openssl', security: true, origin: 'Debian-Security' },
    { package: 'libssl3:amd64', security: true, origin: 'Debian-Security' },
    { package: 'Bad;Name', security: false },
  ];
  assert.deepEqual(sortUpdates(ups).map((u) => u.package), ['libssl3:amd64', 'openssl', 'Bad;Name', 'curl']);
  assert.deepEqual(filterUpdates(ups, { securityOnly: true }).map((u) => u.package), ['openssl', 'libssl3:amd64']);
  assert.deepEqual(filterUpdates(ups, { query: 'SSL' }).map((u) => u.package), ['openssl', 'libssl3:amd64']);
  assert.deepEqual(filterUpdates(ups, { query: 'debian-sec', securityOnly: true }).length, 2);
  assert.deepEqual(updateCommands(ups, { all: true }).lines, ['apt update && apt upgrade']);
  const c = updateCommands(ups);
  assert.deepEqual(c.lines, ["apt update && apt install --only-upgrade 'curl' 'openssl' 'libssl3:amd64'"]);
  assert.deepEqual(c.skipped, ['Bad;Name']);
  assert.deepEqual(updateCommands([{ package: '-y' }]).lines, []);
});

test('Units: Befehle nur für gültige Namen, Deinstallation nur als Vorschlag', () => {
  const lines = unitCommands({ unit: 'certbot.service', packages: ['certbot', 'evil;pkg'] });
  assert.deepEqual(lines, [
    "systemctl status 'certbot.service'",
    "journalctl -u 'certbot.service' -n 50",
    "systemctl reset-failed 'certbot.service'",
    '# nur falls das Paket nicht mehr gebraucht wird:',
    "# apt purge 'certbot'",
  ]);
  assert.deepEqual(unitCommands({ unit: 'x.service; reboot' }), []);
  assert.deepEqual(unitCommands({ unit: '-.mount' }), []);
  assert.deepEqual(unitCommands({ unit: 'a.service', packages: [] }).length, 3);
});

test('HTTP-5xx und Fehlerprotokolle: Sortierung und Filter', () => {
  const top = sortTop([{ path: '/a', count: 3, lastAt: day(0) }, { path: '/b', count: 37 }, { path: '/c', count: 3, lastAt: day(1) }]);
  assert.deepEqual(top.map((t) => t.path), ['/b', '/c', '/a']);
  assert.deepEqual(newestFirst([{ at: day(-1) }, { at: day(0) }]).map((e) => e.at), [day(0), day(-1)]);
  const log = [{ at: day(-1), source: 'nginx' }, { at: day(0), source: 'php-fpm' }, { at: day(-2), source: 'nginx' }, { at: day(-3) }];
  assert.deepEqual(logSources(log), ['nginx', 'php-fpm']);
  assert.deepEqual(filterLog(log, 'nginx').map((e) => e.at), [day(-1), day(-2)]);
  assert.equal(filterLog(log).length, 4);
});

test('Kachel: Kennzeichen öffnen die passenden Reiter; alle ignoriert bleibt erreichbar', () => {
  assert.equal(tabForBadge('tls'), 'tls');
  assert.equal(tabForBadge('updates'), 'updates');
  assert.equal(tabForBadge('services'), 'units');
  assert.equal(tabForBadge('web'), 'http');
  assert.equal(tabForBadge('db'), 'db');
  assert.equal(tabForBadge('fpm'), 'procs');
  assert.equal(tabForBadge('reboot'), 'software');
  assert.equal(tabForBadge('avail'), 'avail');
  assert.equal(tabForBadge('cpu'), null);
  assert.equal(LOAD_TAB, 'procs');
  assert.ok(OPS_TABS.some((x) => x.key === LOAD_TAB));
  // das DB-Kennzeichen der Kachel führt in die Datenbank-Last
  assert.equal(tabForBadge(opsBadges({ databases: { connections: 7, queriesPerSecond: 16.4, slowQueriesPerMinute: 1 } })[0].key), 'db');
  const b = opsBadges({ tls: { certificates: 0, earliestExpiry: null, daysLeft: null, domain: null, ignored: 2 } });
  assert.deepEqual(b.map((x) => `${x.key}:${x.text}:${x.level}`), ['tls:TLS: 2 ignoriert:none']);
  const t = opsBadges({ tls: { certificates: 2, daysLeft: 30, ignored: 1 } })[0];
  assert.match(t.title, /1 Zertifikat wird nicht überwacht/);
  assert.deepEqual(opsBadges({ tls: { certificates: 0, daysLeft: null } }), []);
});

test('Datenbank-Last: Hinweise ohne aktive Quelle, Sortierung, Zähler und Zeiten', () => {
  assert.equal(statementsHint({ engine: 'mariadb', statements: { source: 'performance_schema', status: 'ok', top: [] } }), null);
  assert.equal(statementsHint({ engine: 'mariadb', statements: null }), null);
  const off = statementsHint({ engine: 'mariadb', statements: { source: 'performance_schema', status: 'off' } });
  assert.equal(off.level, 'info');
  assert.match(off.text, /performance_schema ist aus/);
  assert.match(off.text, /optional, vom Betreiber/);
  assert.match(statementsHint({ engine: 'postgresql', statements: { source: 'pg_stat_statements', status: 'not_loaded' } }).text, /shared_preload_libraries/);
  assert.match(statementsHint({ engine: 'postgresql', statements: { status: 'no_extension' } }).text, /CREATE EXTENSION pg_stat_statements/);
  assert.match(statementsHint({ engine: 'mysql', statements: { status: 'no_digests' } }).text, /statements_digest/);
  const acc = statementsHint({ engine: 'postgresql', statements: { status: 'no_access' } });
  assert.equal(acc.level, 'warn');
  assert.match(acc.text, /pg_stat_statements/);
  assert.match(statementsHint({ engine: 'mysql', statements: { status: 'kaputt' } }).text, /performance_schema war nicht lesbar/);

  const run = sortRunning([{ text: 'a', totalSeconds: 3, lastAt: day(0) }, { text: 'b', totalSeconds: 40 }, { text: 'c', totalSeconds: 3, lastAt: day(1) }, { totalSeconds: 99 }, null]);
  assert.deepEqual(run.map((e) => e.text), ['b', 'c', 'a']);
  assert.deepEqual(sortStatements([{ text: 'x', totalSeconds: 1, calls: 5 }, { text: 'y', totalSeconds: 1, calls: 50 }, { text: 'z', totalSeconds: 9 }]).map((e) => e.text), ['z', 'y', 'x']);

  const server = { ops: { databases: { items: [{ instance: 'mysql-default', engine: 'mariadb', connections: 7, queriesPerSecond: 16.4, slowQueriesPerMinute: 1 },
    { instance: 'pg', connections: 1200, queriesPerSecond: null, slowQueriesPerMinute: 0.25 }] } } };
  assert.equal(instanceCounters(server, 'mysql-default'), '7 Verb. · 16,4 q/s · 1 langsame Abfrage/Min.');
  assert.equal(instanceCounters(server, 'pg'), '1.200 Verb. · 0,25 langsame Abfragen/Min.');
  assert.equal(instanceCounters(server, 'fehlt'), '');
  assert.equal(instanceCounters(null, 'x'), '');
  assert.equal(instanceLabel({ instance: 'mysql-default', engine: 'mariadb' }), 'mysql-default · MariaDB');
  assert.equal(instanceLabel({ instance: 'x', engine: 'oracle' }), 'x');

  assert.equal(formatSecs(0.045), '45 ms');
  assert.equal(formatSecs(1.5), '1,5 s');
  assert.equal(formatSecs(48), '48 s');
  assert.equal(formatSecs(412), '6,9 Min.');
  assert.equal(formatSecs(5400.5), '1,5 Std.');
  assert.equal(formatSecs(null), '–');
  assert.equal(formatSecs(-1), '–');
  assert.equal(formatInt(120000), '120.000');
  assert.equal(formatInt('7'), '–');
});

test('Verursacher: Gruppen, Anteil am Server, Spitzen und Stunden', () => {
  assert.equal(kindLabel('pool'), 'PHP-FPM-Pool');
  assert.equal(kindLabel('unit'), 'Dienst');
  assert.equal(kindLabel('virus'), 'Programm');
  assert.equal(groupName('unit', 'mariadb.service'), 'mariadb');
  assert.equal(groupName('unit', 'session-3.scope'), 'session-3.scope');
  assert.equal(groupName('pool', 'shop.example.org'), 'shop.example.org');
  assert.equal(groupName('pool', null), '–');
  assert.equal(cpuShare(182.4, 4), 45.6);
  assert.equal(cpuShare(900, 4), 100);
  assert.equal(cpuShare(50, null), null);
  assert.equal(cpuShare(50, 0), null);
  assert.equal(formatCpu(182.4), '182 %');
  assert.equal(formatCpu(0.44), '0,4 %');
  assert.equal(formatCpu(undefined), '–');
  assert.deepEqual(sortByLoad([{ name: 'a', cpuPercent: 1, rssBytes: 10 }, { name: 'b', cpuPercent: 1, rssBytes: 99 }, { name: 'c', cpuPercent: 50 }, 7]).map((g) => g.name), ['c', 'b', 'a']);
  assert.deepEqual(sortPeaks([{ name: 'a', maxCpuPercent: 10, avgCpuPercent: 1 }, { name: 'b', maxCpuPercent: 10, avgCpuPercent: 5 }, { name: 'c', maxCpuPercent: 300 }, { maxCpuPercent: 999 }]).map((g) => g.name), ['c', 'b', 'a']);
  const hours = busyHours([{ hour: '2026-11-08T10:00:00Z', top: [{ name: 'x' }] }, { hour: '2026-11-08T12:00:00Z', top: [{ name: 'y' }] }, { hour: '2026-11-08T11:00:00Z', top: [] }, { hour: 'kaputt', top: [{}] }]);
  assert.deepEqual(hours.map((x) => x.hour), ['2026-11-08T12:00:00Z', '2026-11-08T10:00:00Z']);
  assert.equal(hourRange('2026-11-08T13:00:00Z', 60), '14–15 Uhr');
  assert.equal(hourRange('2026-11-08T23:00:00Z', 0), '23–00 Uhr');
  assert.equal(hourRange('kaputt', 0), '–');
  const n = Date.parse('2026-11-08T21:50:00Z');
  assert.equal(shortTime('2026-11-08T16:40:30Z', n, 60), '17:40');
  assert.equal(shortTime('2026-11-07T22:05:00Z', n, 60), '7.11. 23:05');
  assert.equal(shortTime('2026-11-08T23:30:00Z', n, 60), '9.11. 00:30');
  assert.equal(shortTime(null, n, 0), '–');
});

test('Dienste: fehlerhafte Units aus der Kachel sofort, Details haben Vorrang', () => {
  const details = [{ unit: 'certbot.service', result: 'exit-code', log: ['x'] }];
  const merged = mergeFailedUnits(details, ['certbot.service', 'backup.service', 'x; reboot', 'backup.service']);
  assert.deepEqual(merged.map((u) => u.unit), ['certbot.service', 'backup.service']);
  assert.equal(merged[0].pending, undefined);
  assert.deepEqual(merged[0].log, ['x']);
  assert.equal(merged[1].pending, true);
  assert.deepEqual(mergeFailedUnits(null, null), []);
  assert.deepEqual(mergeFailedUnits(undefined, ['a.service']).map((u) => u.unit), ['a.service']);
});
