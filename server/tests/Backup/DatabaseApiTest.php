<?php

declare(strict_types=1);

namespace Polder\Tests\Backup;

use Polder\Backup\DbCredentials;
use Polder\Backup\DbInventory;
use Polder\Crypto\KeyRing;
use Polder\Storage\KeyRotator;

/** Datenbank-Dumps (docs/API.md „Datenbanken“): Einstellungen, Bestand, Zugangsdaten, Läufe, Dumps, Zugriffsregeln. */
final class DatabaseApiTest extends BackupTestCase
{
    private const SNAP_FILES = '1111111111111111111111111111111111111111111111111111111111111111';
    private const SNAP_WP = '2222222222222222222222222222222222222222222222222222222222222222';
    private const SNAP_GLOBALS = '3333333333333333333333333333333333333333333333333333333333333333';
    private const SNAP_OLD = '4444444444444444444444444444444444444444444444444444444444444444';

    /** @return array<string, mixed> */
    private static function inventory(): array
    {
        return [
            'scannedAt' => '2026-10-17T08:00:00Z',
            'instances' => [
                [
                    'id' => 'mysql-default', 'engine' => 'mariadb', 'version' => '10.11.6', 'endpoint' => '/run/mysqld/mysqld.sock',
                    'credentialSource' => 'socket', 'error' => null,
                    'databases' => [
                        ['name' => 'wordpress', 'sizeBytes' => 4096, 'tables' => [
                            ['name' => 'wp_posts', 'kind' => 'table', 'engine' => 'InnoDB', 'rows' => 1234, 'sizeBytes' => 456],
                            ['name' => 'wp_view', 'kind' => 'view', 'engine' => null, 'rows' => null, 'sizeBytes' => null],
                        ]],
                        ['name' => 'mysql', 'sizeBytes' => 100, 'system' => true, 'tables' => []],
                    ],
                ],
                [
                    'id' => 'postgresql-5432', 'engine' => 'postgresql', 'version' => '16.4', 'endpoint' => '/var/run/postgresql/.s.PGSQL.5432',
                    'credentialSource' => 'none', 'error' => 'Anmeldung fehlgeschlagen', 'databases' => [],
                ],
            ],
        ];
    }

    public function testSettingsDefaultsLegacyAndValidation(): void
    {
        $user = $this->login($this->createUser());
        $server = $this->pairAgent($user, 'Server', 'server');
        $pc = $this->pairAgent($user, 'PC');
        $res = $this->request('GET', '/devices/' . $server['device'], null, [], $user);
        self::assertStringContainsString('"databases":{"enabled":true,"defaultMode":"full","instances":{},"rules":[]}', (string) $res->getBody());
        self::assertArrayNotHasKey('databaseDumps', $this->json($res)['settings']);
        $s = $this->json($this->request('GET', '/devices/' . $pc['device'], null, [], $user))['settings'];
        self::assertFalse($s['databases']['enabled']);

        // Regeln speichern
        $s = $this->json($res)['settings'];
        $s['databases'] = ['enabled' => true, 'defaultMode' => 'structure', 'instances' => ['mysql-default' => ['enabled' => false]],
            'rules' => [
                ['instance' => 'mysql-default', 'database' => 'logs', 'table' => null, 'mode' => 'full', 'contentEveryDays' => 7.0],
                ['instance' => 'mysql-default', 'database' => 'logs', 'table' => 'big', 'mode' => 'skip'],
            ]];
        $d = $this->json($this->request('PATCH', '/devices/' . $server['device'], ['settings' => $s], [], $user));
        self::assertSame('structure', $d['settings']['databases']['defaultMode']);
        self::assertSame(['mysql-default' => ['enabled' => false]], $d['settings']['databases']['instances']);
        self::assertSame(['instance' => 'mysql-default', 'database' => 'logs', 'table' => 'big', 'mode' => 'skip', 'contentEveryDays' => null], $d['settings']['databases']['rules'][1]);
        self::assertSame(7, $d['settings']['databases']['rules'][0]['contentEveryDays']);

        // Älterer Client: databaseDumps statt databases → nur Ein/Aus, Regeln bleiben
        $legacy = $d['settings'];
        unset($legacy['databases']);
        $legacy['databaseDumps'] = false;
        $d2 = $this->json($this->request('PATCH', '/devices/' . $server['device'], ['settings' => $legacy], [], $user));
        self::assertFalse($d2['settings']['databases']['enabled']);
        self::assertCount(2, $d2['settings']['databases']['rules']);
        // ohne beides: alles bleibt; beide gesetzt: databases gilt
        unset($legacy['databaseDumps']);
        self::assertSame($d2['settings']['databases'], $this->json($this->request('PATCH', '/devices/' . $server['device'], ['settings' => $legacy], [], $user))['settings']['databases']);
        $both = $d['settings'];
        $both['databaseDumps'] = false;
        self::assertTrue($this->json($this->request('PATCH', '/devices/' . $server['device'], ['settings' => $both], [], $user))['settings']['databases']['enabled']);

        // Gespeicherter Altstand (vor Migration 0012) wird gelesen
        $this->db->exec("UPDATE devices SET settings = (settings - 'databases') || '{\"databaseDumps\": false}'::jsonb WHERE id = ?", [$pc['device']]);
        $old = $this->json($this->request('GET', '/devices/' . $pc['device'], null, [], $user))['settings'];
        self::assertSame(['enabled' => false, 'defaultMode' => 'full', 'instances' => [], 'rules' => []], $old['databases']);

        $bad = $d['settings'];
        $bad['databaseDumps'] = 'ja';
        $bad['databases'] = ['enabled' => 'ja', 'defaultMode' => 'alles', 'extra' => 1, 'instances' => ['Mysql Default' => ['enabled' => true], 'pg-1' => true],
            'rules' => [
                ['instance' => 'mysql-default', 'database' => 'a', 'table' => null, 'mode' => 'structure', 'contentEveryDays' => 3],
                ['instance' => 'mysql-default', 'database' => 'a', 'table' => null, 'mode' => 'full', 'contentEveryDays' => 400],
                ['instance' => 'mysql-default', 'database' => 'b', 'table' => null, 'mode' => 'full'],
                ['instance' => 'mysql-default', 'database' => 'b', 'table' => null, 'mode' => 'skip'],
                ['instance' => '-x', 'database' => '', 'table' => "a\nb", 'mode' => 'x', 'foo' => 1],
                'kaputt',
            ]];
        $res = $this->request('PATCH', '/devices/' . $server['device'], ['settings' => $bad], [], $user);
        $this->assertError($res, 422, 'validation_failed');
        $fields = $this->json($res)['error']['fields'];
        foreach ([
            'settings.databaseDumps', 'settings.databases.enabled', 'settings.databases.defaultMode', 'settings.databases.extra',
            'settings.databases.instances.Mysql Default', 'settings.databases.instances.pg-1', 'settings.databases.rules.0.contentEveryDays',
            'settings.databases.rules.1.contentEveryDays', 'settings.databases.rules.3', 'settings.databases.rules.4.instance',
            'settings.databases.rules.4.database', 'settings.databases.rules.4.table', 'settings.databases.rules.4.mode',
            'settings.databases.rules.4.foo', 'settings.databases.rules.5',
        ] as $f) {
            self::assertArrayHasKey($f, $fields, json_encode($fields, JSON_THROW_ON_ERROR));
        }
        // Tabellen-Intervall: null oder Vielfaches des Datenbank-Intervalls D, größer D (ohne Intervall/nicht full: D = 1)
        $rule = static fn (string $db, ?string $table, string $mode, ?int $every): array => ['instance' => 'mysql-default', 'database' => $db, 'table' => $table, 'mode' => $mode, 'contentEveryDays' => $every];
        $ok = $d['settings'];
        $ok['databases'] = ['enabled' => true, 'defaultMode' => 'full', 'instances' => [], 'rules' => [
            $rule('a', null, 'full', 7), $rule('a', 't1', 'full', 14), $rule('a', 't2', 'full', null), $rule('a', 't3', 'structure', null),
            $rule('b', 't1', 'full', 2), $rule('c', null, 'structure', null), $rule('c', 't1', 'full', 3), $rule('d', null, 'full', null), $rule('d', 't', 'full', 5),
        ]];
        self::assertSame(200, $this->request('PATCH', '/devices/' . $server['device'], ['settings' => $ok], [], $user)->getStatusCode());
        $ok['databases']['rules'] = [
            $rule('a', null, 'full', 7), $rule('a', 't1', 'full', 10), $rule('a', 't2', 'full', 7), $rule('a', 't3', 'full', 3),
            $rule('b', 't1', 'full', 1), $rule('c', null, 'skip', null), $rule('c', 't1', 'full', 1), $rule('a', 't4', 'full', 371),
        ];
        $res = $this->request('PATCH', '/devices/' . $server['device'], ['settings' => $ok], [], $user);
        $this->assertError($res, 422, 'validation_failed');
        self::assertEqualsCanonicalizing(['settings.databases.rules.1.contentEveryDays', 'settings.databases.rules.2.contentEveryDays', 'settings.databases.rules.3.contentEveryDays',
            'settings.databases.rules.4.contentEveryDays', 'settings.databases.rules.6.contentEveryDays', 'settings.databases.rules.7.contentEveryDays'],
            array_keys($this->json($res)['error']['fields']));

        $bad['databases'] = ['enabled' => true, 'defaultMode' => 'full', 'rules' => array_fill(0, 2001, ['instance' => 'a', 'database' => 'b', 'mode' => 'full'])];
        unset($bad['databaseDumps']);
        $res = $this->request('PATCH', '/devices/' . $server['device'], ['settings' => $bad], [], $user);
        self::assertArrayHasKey('settings.databases.rules', $this->json($res)['error']['fields']);
    }

    public function testInventoryReportAndAccessRules(): void
    {
        $user = $this->login($this->createUser());
        $agent = $this->pairAgent($user, 'Server', 'server');
        $id = $agent['device'];

        // vor der ersten Meldung
        $g = $this->json($this->request('GET', "/devices/$id/databases", null, [], $user));
        self::assertNull($g['inventory']);
        self::assertSame([], $g['lastContentDump']);
        self::assertTrue($g['settings']['enabled']);

        self::assertSame(204, $this->request('PUT', '/agent/databases', self::inventory(), [], $agent['token'])->getStatusCode());
        $res = $this->request('GET', "/devices/$id/databases", null, [], $user);
        self::assertStringContainsString('"lastContentDump":{}', (string) $res->getBody());
        $inv = $this->json($res)['inventory'];
        self::assertSame('2026-10-17T08:00:00Z', $inv['scannedAt']);
        self::assertSame(['mysql-default', 'postgresql-5432'], array_column($inv['instances'], 'id'));
        self::assertSame(['id', 'engine', 'version', 'endpoint', 'credentialSource', 'error', 'databases'], array_keys($inv['instances'][0]));
        self::assertSame(['name' => 'wp_posts', 'kind' => 'table', 'engine' => 'InnoDB', 'rows' => 1234, 'sizeBytes' => 456], $inv['instances'][0]['databases'][0]['tables'][0]);
        self::assertFalse($inv['instances'][0]['databases'][0]['system']);
        self::assertTrue($inv['instances'][0]['databases'][1]['system']);

        // ungültig → 422 mit Feldern, Bestand bleibt
        $bad = self::inventory();
        $bad['instances'][0]['engine'] = 'oracle';
        $bad['instances'][0]['databases'][0]['tables'][0]['kind'] = 'index';
        $bad['instances'][0]['databases'][0]['tables'][0]['rows'] = 'viele';
        $bad['instances'][1]['id'] = 'mysql-default';
        $bad['instances'][1]['extra'] = true;
        unset($bad['scannedAt']);
        $res = $this->request('PUT', '/agent/databases', $bad, [], $agent['token']);
        $this->assertError($res, 422, 'validation_failed');
        $fields = $this->json($res)['error']['fields'];
        foreach (['scannedAt', 'instances.0.engine', 'instances.0.databases.0.tables.0.kind', 'instances.0.databases.0.tables.0.rows', 'instances.1.id', 'instances.1.extra'] as $f) {
            self::assertArrayHasKey($f, $fields, json_encode($fields, JSON_THROW_ON_ERROR));
        }
        $this->assertError($this->request('PUT', '/agent/databases', ['instances' => 'x'], [], $agent['token']), 422, 'validation_failed');
        // negative Schätzwerte (reltuples = -1) → null
        $neg = self::inventory();
        $neg['instances'][0]['databases'][0]['tables'][0]['rows'] = -1;
        self::assertSame(204, $this->request('PUT', '/agent/databases', $neg, [], $agent['token'])->getStatusCode());
        self::assertNull($this->json($this->request('GET', "/devices/$id/databases", null, [], $user))['inventory']['instances'][0]['databases'][0]['tables'][0]['rows']);

        // Nutzer-Sitzung darf nicht melden (kein Agent) → 404; Agent darf keine Nutzer-Endpunkte
        $this->assertError($this->request('PUT', '/agent/databases', self::inventory(), [], $user), 404, 'not_found');
        foreach ([
            ['GET', "/devices/$id/databases", null],
            ['POST', "/devices/$id/databases/scan", null],
            ['PUT', "/devices/$id/databases/credentials", ['instance' => 'mysql-default', 'user' => 'backup', 'password' => 'geheim']],
            ['DELETE', "/devices/$id/databases/credentials?instance=mysql-default", null],
            ['GET', "/devices/$id/database-dumps", null],
        ] as [$m, $p, $b]) {
            $this->assertError($this->request($m, $p, $b, [], $agent['token']), 403, 'forbidden');
        }
        // fremder Nutzer → 404
        $other = $this->login($this->createUser('active', 'fremd@example.com'));
        foreach ([['GET', "/devices/$id/databases"], ['POST', "/devices/$id/databases/scan"], ['DELETE', "/devices/$id/databases/credentials?instance=mysql-default"]] as [$m, $p]) {
            $this->assertError($this->request($m, $p, null, [], $other), 404, 'not_found');
        }
        $this->assertError($this->request('PUT', "/devices/$id/databases/credentials", ['instance' => 'mysql-default', 'user' => 'u', 'password' => 'p'], [], $other), 404, 'not_found');

        // db_scan: nur online (sonst 409 device_offline), Befehl im Heartbeat, nicht verdoppelt
        $this->assertError($this->request('POST', "/devices/$id/databases/scan", null, [], $user), 409, 'device_offline');
        $this->request('POST', '/agent/heartbeat', ['status' => ['state' => 'idle']], [], $agent['token']);
        $r1 = $this->request('POST', "/devices/$id/databases/scan", null, [], $user);
        self::assertSame(202, $r1->getStatusCode());
        self::assertSame('db_scan', $this->json($r1)['type']);
        self::assertSame($this->json($r1)['id'], $this->json($this->request('POST', "/devices/$id/databases/scan", null, [], $user))['id']);
        $hb = $this->json($this->request('POST', '/agent/heartbeat', ['status' => ['state' => 'idle']], [], $agent['token']));
        self::assertSame([['id' => $this->json($r1)['id'], 'type' => 'db_scan']], $hb['commands']);

        // entferntes Gerät: Bestand lesbar, aber kein Scan
        $repo = $this->createRepo($agent['token']);
        self::assertNotSame('', $repo);
        self::assertSame(204, $this->request('DELETE', "/devices/$id", null, [], $user)->getStatusCode());
        self::assertSame(200, $this->request('GET', "/devices/$id/databases", null, [], $user)->getStatusCode());
        $this->assertError($this->request('POST', "/devices/$id/databases/scan", null, [], $user), 404, 'not_found');
    }

    public function testCredentialsEncryptedAndOnlyForOwnAgent(): void
    {
        $user = $this->login($this->createUser());
        $agent = $this->pairAgent($user, 'Server', 'server');
        $id = $agent['device'];
        $cfg = $this->json($this->request('GET', '/agent/config', null, [], $agent['token']));
        self::assertSame([], $cfg['dbCredentials']);
        self::assertSame([], $cfg['lastContentDump']);
        self::assertTrue($cfg['settings']['databaseDumps'], 'für ältere Agents');

        $res = $this->request('PUT', "/devices/$id/databases/credentials", ['instance' => 'mysql-default', 'user' => 'backup', 'password' => 'Sehr$geheim"\\'], [], $user);
        self::assertSame(204, $res->getStatusCode(), (string) $res->getBody());
        $raw = $this->db->one('SELECT user_name, encode(sealed, \'escape\') AS sealed, kek_version FROM device_db_credentials');
        self::assertSame('backup', $raw['user_name']);
        self::assertStringNotContainsString('Sehr$geheim', (string) $raw['sealed']);
        // Agent bekommt das Passwort, das Web nicht
        $cfg = $this->json($this->request('GET', '/agent/config', null, [], $agent['token']));
        self::assertSame([['instance' => 'mysql-default', 'user' => 'backup', 'password' => 'Sehr$geheim"\\']], $cfg['dbCredentials']);
        $g = $this->request('GET', "/devices/$id/databases", null, [], $user);
        self::assertStringNotContainsString('geheim', (string) $g->getBody());
        self::assertSame('backup', $this->json($g)['credentials'][0]['user']);
        // nach dem Speichern wird neu gescannt
        $hb = $this->json($this->request('POST', '/agent/heartbeat', ['status' => ['state' => 'idle']], [], $agent['token']));
        self::assertSame(['db_scan'], array_column($hb['commands'], 'type'));

        // ein anderes Gerät desselben Nutzers sieht sie nicht
        $other = $this->pairAgent($user, 'Zweiter Server', 'server');
        self::assertSame([], $this->json($this->request('GET', '/agent/config', null, [], $other['token']))['dbCredentials']);
        // Eintrag lässt sich keinem anderen Gerät unterschieben (AD enthält die Geräte-ID)
        $this->db->exec('UPDATE device_db_credentials SET device_id = ?', [$other['device']]);
        self::assertCount(0, $this->json($this->request('GET', '/agent/config', null, [], $other['token']))['dbCredentials']);
        $this->db->exec('UPDATE device_db_credentials SET device_id = ?', [$id]);

        $res = $this->request('PUT', "/devices/$id/databases/credentials", ['instance' => 'Böse ID', 'user' => '', 'password' => "a\nb"], [], $user);
        $this->assertError($res, 422, 'validation_failed');
        self::assertSame(['instance', 'user', 'password'], array_keys($this->json($res)['error']['fields']));
        $this->assertError($this->request('DELETE', "/devices/$id/databases/credentials", null, [], $user), 422, 'validation_failed');

        // Schlüsselwechsel schlüsselt die Zugangsdaten um
        $created = !is_file(POLDER_TEST_TMP . '/keys/kek-2');
        if ($created) {
            KeyRing::generate(POLDER_TEST_TMP . '/keys', 2);
        }
        try {
            $r = $this->c->get(KeyRotator::class)->rotate(2);
            self::assertSame(1, $r['dbCredentials']);
            self::assertSame(2, (int) $this->db->value('SELECT kek_version FROM device_db_credentials'));
            $creds = new DbCredentials($this->db, new KeyRing(POLDER_TEST_TMP . '/keys', 2));
            self::assertSame('Sehr$geheim"\\', $creds->forAgent($id)[0]['password']);
            self::assertSame(0, $this->c->get(KeyRotator::class)->rotate(2)['dbCredentials']);
        } finally {
            if ($created) {
                @unlink(POLDER_TEST_TMP . '/keys/kek-2');
            }
        }

        foreach (['entfernt', 'schon weg'] as $case) {
            self::assertSame(204, $this->request('DELETE', "/devices/$id/databases/credentials?instance=mysql-default", null, [], $user)->getStatusCode(), $case);
        }
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM device_db_credentials'));
    }

    public function testRunSummaryRecordsContentDumps(): void
    {
        $user = $this->login($this->createUser());
        $agent = $this->pairAgent($user, 'Server', 'server');
        $id = $agent['device'];
        $this->setBackupPassword($user);
        $this->createRepo($agent['token']);
        // manuell (polder-agent backup): geht auch, solange die Einstellungen im Web nicht bestätigt sind
        $run = (string) $this->json($this->request('POST', '/agent/runs', ['kind' => 'backup', 'trigger' => 'manual'], [], $agent['token']))['id'];
        $summary = ['filesNew' => 1, 'databases' => [
            ['instance' => 'mysql-default', 'database' => 'wordpress', 'bytes' => 1000, 'tablesFull' => ['wp_posts', 'wp_users'],
             'tablesStructure' => ['wp_log'], 'skipped' => [], 'error' => null],
            ['instance' => 'mysql-default', 'database' => 'kaputt', 'bytes' => 0, 'tablesFull' => ['t'], 'tablesStructure' => [], 'skipped' => [], 'error' => 'Zugriff verweigert'],
            ['instance' => 'postgresql-5432', 'database' => 'app', 'bytes' => 10, 'tablesFull' => ['public.users'], 'tablesStructure' => [], 'skipped' => ['public.cache'], 'error' => null],
        ]];
        self::assertSame(204, $this->request('PATCH', "/agent/runs/$run", ['status' => 'warning', 'summary' => $summary, 'error' => 'Datenbank kaputt'], [], $agent['token'])->getStatusCode());
        $started = (string) $this->db->value('SELECT started_at FROM backup_runs WHERE id = ?', [$run]);
        $last = $this->json($this->request('GET', "/devices/$id/databases", null, [], $user))['lastContentDump'];
        self::assertSame(['mysql-default/wordpress/wp_posts', 'mysql-default/wordpress/wp_users', 'postgresql-5432/app/public.users'], array_keys($last));
        self::assertSame(\Polder\Http\Time::iso($started), $last['mysql-default/wordpress/wp_posts']);
        self::assertSame($last, $this->json($this->request('GET', '/agent/config', null, [], $agent['token']))['lastContentDump']);

        // fehlgeschlagener Lauf zählt nicht; ein späterer Lauf ersetzt die Zeitpunkte
        $run2 = (string) $this->json($this->request('POST', '/agent/runs', ['kind' => 'backup', 'trigger' => 'manual'], [], $agent['token']))['id'];
        $this->request('PATCH', "/agent/runs/$run2", ['status' => 'error', 'summary' => ['databases' => [['instance' => 'mysql-default', 'database' => 'x', 'tablesFull' => ['y'], 'error' => null]]]], [], $agent['token']);
        self::assertSame(3, (int) $this->db->value('SELECT count(*) FROM device_db_content_dumps'));
        $this->db->exec("UPDATE device_db_content_dumps SET dumped_at = dumped_at - interval '10 days'");
        $run3 = (string) $this->json($this->request('POST', '/agent/runs', ['kind' => 'backup', 'trigger' => 'manual'], [], $agent['token']))['id'];
        $this->request('PATCH', "/agent/runs/$run3", ['status' => 'success', 'summary' => ['databases' => [['instance' => 'mysql-default', 'database' => 'wordpress', 'tablesFull' => ['wp_posts'], 'error' => null]]]], [], $agent['token']);
        $last2 = $this->json($this->request('GET', "/devices/$id/databases", null, [], $user))['lastContentDump'];
        self::assertGreaterThan(strtotime($last2['mysql-default/wordpress/wp_users']) + 9 * 86400, strtotime($last2['mysql-default/wordpress/wp_posts']));

        // Ersatzgerät übernimmt die Zeitpunkte und die Auswahl
        $s = $this->json($this->request('GET', "/devices/$id", null, [], $user))['settings'];
        $s['databases']['rules'] = [['instance' => 'mysql-default', 'database' => 'wordpress', 'table' => null, 'mode' => 'full', 'contentEveryDays' => 3]];
        $this->request('PATCH', "/devices/$id", ['settings' => $s], [], $user);
        $new = $this->pairAgent($user, 'Neuer Server', 'server', null, $id);
        self::assertSame($last2, $this->json($this->request('GET', '/devices/' . $new['device'] . '/databases', null, [], $user))['lastContentDump']);
        self::assertSame($s['databases']['rules'], $this->json($this->request('GET', '/devices/' . $new['device'], null, [], $user))['settings']['databases']['rules']);
    }

    public function testDumpListSnapshotKindsAndDownload(): void
    {
        $user = $this->login($this->createUser());
        $this->setBackupPassword($user);
        $agent = $this->pairAgent($user, 'Server', 'server');
        $id = $agent['device'];
        $db = static fn (string $snap, string $time, string $path, string $tag, int $bytes): array => [
            'time' => $time, 'tree' => str_repeat('a', 64), 'paths' => [$path], 'hostname' => 'Server', 'username' => 'root',
            'tags' => ['luma-db', $tag], 'id' => $snap, 'short_id' => substr($snap, 0, 8),
            'summary' => ['files_new' => 1, 'files_changed' => 0, 'data_added' => 10, 'total_files_processed' => 1, 'total_bytes_processed' => $bytes],
        ];
        $this->createRepo($agent['token'], [
            'snapshots' => [
                self::snapshotJson(self::SNAP_FILES, '2026-10-02T10:00:00Z', 'Server'),
                $db(self::SNAP_WP, '2026-10-02T10:01:00Z', '/luma-db/mysql-default/word%2Cpress.sql', 'db:mysql-default/word%2Cpress', 5000),
                $db(self::SNAP_GLOBALS, '2026-10-02T10:02:00Z', '/luma-db/mysql-default/_globals.sql', 'db:mysql-default/_globals', 300),
                // restic 0.18.0: Agent weicht auf einen Dateinamen ohne Ordner aus
                $db(self::SNAP_OLD, '2026-10-01T10:01:00Z', '/luma-db_mysql-default_word%2Cpress.sql', 'db:mysql-default/word%2Cpress', 4000),
            ],
            'files' => [
                '/luma-db_mysql-default_word%2Cpress.sql' => ['type' => 'file', 'size' => 9, 'content' => 'DUMP-ALT;'],
                '/luma-db' => ['type' => 'dir'],
                '/luma-db/mysql-default' => ['type' => 'dir'],
                '/luma-db/mysql-default/word%2Cpress.sql' => ['type' => 'file', 'size' => 5, 'content' => 'DUMP;'],
            ],
        ]);
        $this->runJobs(['backup.refresh']);
        $this->assertError($this->request('GET', "/devices/$id/database-dumps", null, [], $user), 403, 'backup_locked');
        $unlock = ['X-Backup-Unlock' => $this->json($this->request('POST', '/backup/unlock', ['password' => 'geheim-geheim-123'], [], $user))['unlockToken']];
        $dumps = $this->json($this->request('GET', "/devices/$id/database-dumps", null, $unlock, $user))['dumps'];
        self::assertSame([self::SNAP_GLOBALS, self::SNAP_WP, self::SNAP_OLD], array_column($dumps, 'snapshotId'));
        self::assertSame(['instance' => 'mysql-default', 'database' => 'word,press', 'kind' => 'database', 'snapshotId' => self::SNAP_WP,
            'time' => '2026-10-02T10:01:00Z', 'bytes' => 5000, 'path' => '/luma-db/mysql-default/word%2Cpress.sql'], $dumps[1]);
        self::assertSame(['_globals', 'globals'], [$dumps[0]['database'], $dumps[0]['kind']]);
        self::assertSame('/luma-db_mysql-default_word%2Cpress.sql', $dumps[2]['path']);

        $snaps = $this->json($this->request('GET', "/devices/$id/snapshots", null, $unlock, $user))['snapshots'];
        self::assertSame(['database', 'database', 'files', 'database'], array_column($snaps, 'kind'));
        self::assertSame([self::SNAP_FILES], array_column($this->json($this->request('GET', "/devices/$id/snapshots?kind=files", null, $unlock, $user))['snapshots'], 'id'));
        self::assertCount(3, $this->json($this->request('GET', "/devices/$id/snapshots?kind=database", null, $unlock, $user))['snapshots']);
        $this->assertError($this->request('GET', "/devices/$id/snapshots?kind=alles", null, $unlock, $user), 400, 'bad_request');

        $res = $this->request('GET', "/devices/$id/snapshots/" . self::SNAP_WP . '/download?path=' . rawurlencode('/luma-db/mysql-default/word%2Cpress.sql'), null, $unlock, $user);
        self::assertSame('DUMP;', (string) $res->getBody());
        // dokumentierter Pfad für den Ausweich-Snapshot → echter Pfad, Dateiname wie dokumentiert
        $res = $this->request('GET', "/devices/$id/snapshots/" . substr(self::SNAP_OLD, 0, 8) . '/download?path=' . rawurlencode('/luma-db/mysql-default/word%2Cpress.sql'), null, $unlock, $user);
        self::assertSame(200, $res->getStatusCode());
        self::assertSame('DUMP-ALT;', (string) $res->getBody());
        self::assertSame("attachment; filename*=UTF-8''word%2Cpress.sql", $res->getHeaderLine('Content-Disposition'));
        // so bildet das Web den Pfad (Name unkodiert): auch das führt zum Dump
        $res = $this->request('GET', "/devices/$id/snapshots/" . self::SNAP_WP . '/download?path=' . rawurlencode('/luma-db/mysql-default/word,press.sql'), null, $unlock, $user);
        self::assertSame('DUMP;', (string) $res->getBody());
        $res = $this->request('GET', "/devices/$id/snapshots/" . self::SNAP_OLD . '/download?path=' . rawurlencode('/luma-db/mysql-default/word,press.sql'), null, $unlock, $user);
        self::assertSame('DUMP-ALT;', (string) $res->getBody());
        // ein anderer Pfad wird nicht umgelenkt
        $this->assertError($this->request('GET', "/devices/$id/snapshots/" . self::SNAP_OLD . '/download?path=' . rawurlencode('/luma-db/mysql-default/anders.sql'), null, $unlock, $user), 404, 'not_found');

        // fremder Nutzer → 404 nach der Freischaltung
        $other = $this->login($this->createUser('active', 'fremd@example.com'));
        $this->setBackupPassword($other);
        $u2 = ['X-Backup-Unlock' => $this->json($this->request('POST', '/backup/unlock', ['password' => 'geheim-geheim-123'], [], $other))['unlockToken']];
        $this->assertError($this->request('GET', "/devices/$id/database-dumps", null, $u2, $other), 404, 'not_found');
    }

    public function testDumpTargetDecodesNames(): void
    {
        self::assertSame(['instance' => 'postgresql-5432', 'database' => 'a/b%c', 'globals' => false, 'path' => '/luma-db/postgresql-5432/a%2Fb%25c.sql'],
            DbInventory::dumpTarget(['luma-db', 'db:postgresql-5432/a%2Fb%25c']));
        $t = DbInventory::dumpTarget(['luma-db', 'db:mysql-default/%5Fglobals']);
        self::assertNotNull($t);
        self::assertSame(['_globals', false], [$t['database'], $t['globals']]);
        self::assertNull(DbInventory::dumpTarget(['polder', 'db:mysql-default/x']));
    }
}
