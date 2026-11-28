<?php

declare(strict_types=1);

namespace Polder\Tests\Backup;

use Polder\Backup\BackupScheduleHandler;

/** Einstellungen, Heartbeat/Befehle, Läufe, Repository anlegen, Entfernen, Überwachung. */
final class DeviceApiTest extends BackupTestCase
{
    /** @return array<string, mixed> */
    private static function validSettings(): array
    {
        return [
            'paused' => false, 'intervalHours' => 12, 'window' => ['from' => '01:00', 'to' => '06:00'],
            'uploadLimitKBps' => 2048, 'downloadLimitKBps' => 0, 'onlyOnAC' => true, 'scope' => 'folders',
            'includePaths' => ['C:\\Users\\Max\\Documents', '/home/max'], 'excludePatterns' => ['*.iso'],
            'excludePaths' => ['C:\\Users\\Max\\Documents\\Alt'], 'excludeLargerThanMB' => 4096,
            'databases' => ['enabled' => false, 'defaultMode' => 'full', 'instances' => ['mysql-default' => ['enabled' => true]],
                            'rules' => [['instance' => 'mysql-default', 'database' => 'logs', 'table' => null, 'mode' => 'full', 'contentEveryDays' => 7]]],
            'retention' => ['keepWithinDays' => 7, 'dailyDays' => 30, 'weeklyDays' => 180, 'monthlyDays' => 730],
            'syncFolders' => [['id' => '7f0c1d2e-0000-4000-8000-000000000001', 'localPath' => 'C:\\Users\\Max\\Projekte',
                               'remoteFolderId' => '7f0c1d2e-0000-4000-8000-000000000002', 'paused' => false]],
        ];
    }

    public function testSettingsValidation(): void
    {
        $user = $this->login($this->createUser());
        $this->setBackupPassword($user);
        $pc = $this->pairAgent($user);
        $id = $pc['device'];
        // Sync-Ordner legt das Gerät an (Agent-Token), die kürzere Aufbewahrung braucht die Freischaltung
        self::assertSame(200, $this->request('PATCH', "/devices/$id", ['settings' => ['syncFolders' => self::validSettings()['syncFolders']]], [], $pc['token'])->getStatusCode());
        $unlock = $this->unlockHeaders($user);

        $res = $this->request('PATCH', "/devices/$id", ['name' => 'Büro-PC', 'settings' => self::validSettings()], $unlock, $user);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $d = $this->json($res);
        self::assertSame('Büro-PC', $d['name']);
        // ohne proxyJobs (ältere Clients): gespeicherter Stand bzw. Standard bleibt
        self::assertSame(self::validSettings() + ['proxyJobs' => \Polder\Backup\DeviceSettings::proxyJobDefaults()], $d['settings']);
        self::assertSame(3, $d['settingsVersion']);
        // nur der Name: Einstellungen und Version bleiben
        $d = $this->json($this->request('PATCH', "/devices/$id", ['name' => 'PC'], [], $user));
        self::assertSame(3, $d['settingsVersion']);

        $bad = self::validSettings();
        $bad['intervalHours'] = 0;
        $bad['window'] = ['from' => '25:00', 'to' => '06:00'];
        $bad['uploadLimitKBps'] = -1;
        $bad['scope'] = 'alles';
        $bad['includePaths'] = ['relativ/pfad'];
        $bad['excludePatterns'] = ["a\nb"];
        $bad['retention'] = ['keepWithinDays' => 0, 'dailyDays' => 'viel', 'weeklyDays' => 1, 'extra' => 1];
        $bad['syncFolders'] = [['id' => 'x', 'localPath' => 'C:\\a', 'remoteFolderId' => '7f0c1d2e-0000-4000-8000-000000000002', 'paused' => 'nein']];
        $bad['unbekannt'] = true;
        unset($bad['onlyOnAC']);
        $res = $this->request('PATCH', "/devices/$id", ['settings' => $bad, 'name' => ''], [], $user);
        $this->assertError($res, 422, 'validation_failed');
        $fields = $this->json($res)['error']['fields'];
        foreach ([
            'name', 'settings.intervalHours', 'settings.window.from', 'settings.uploadLimitKBps', 'settings.scope',
            'settings.includePaths.0', 'settings.excludePatterns.0', 'settings.retention.keepWithinDays',
            'settings.retention.dailyDays', 'settings.retention.monthlyDays', 'settings.retention.extra',
            'settings.syncFolders.0.id', 'settings.syncFolders.0.paused', 'settings.unbekannt', 'settings.onlyOnAC',
        ] as $f) {
            self::assertArrayHasKey($f, $fields, json_encode($fields, JSON_THROW_ON_ERROR));
        }
        // nichts geändert
        self::assertSame(3, $this->json($this->request('GET', "/devices/$id", null, [], $user))['settingsVersion']);
        // scope=folders ohne Pfade
        $s = self::validSettings();
        $s['includePaths'] = [];
        $res = $this->request('PATCH', "/devices/$id", ['settings' => $s], [], $user);
        self::assertArrayHasKey('settings.includePaths', $this->json($res)['error']['fields']);
        $this->assertError($this->request('PATCH', "/devices/$id", ['settings' => 'x'], [], $user), 422, 'validation_failed');
    }

    public function testAgentMayOnlySetOwnSyncFolders(): void
    {
        $user = $this->login($this->createUser());
        $pc = $this->pairAgent($user, 'PC');
        $other = $this->pairAgent($user, 'Laptop');
        $folders = [['id' => '7f0c1d2e-0000-4000-8000-0000000000aa', 'localPath' => '/home/max/Sync',
                     'remoteFolderId' => '7f0c1d2e-0000-4000-8000-0000000000bb', 'paused' => true]];
        $settings = ['intervalHours' => 1, 'paused' => true, 'syncFolders' => $folders];
        $res = $this->request('PATCH', '/devices/' . $pc['device'], ['name' => 'Gehackt', 'settings' => $settings], [], $pc['token']);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $d = $this->json($res);
        self::assertSame('PC', $d['name']);
        self::assertSame(24, $d['settings']['intervalHours']);
        self::assertFalse($d['settings']['paused']);
        self::assertSame($folders, $d['settings']['syncFolders']);
        self::assertSame(2, $d['settingsVersion']);

        $this->assertError($this->request('PATCH', '/devices/' . $other['device'], ['settings' => $settings], [], $pc['token']), 404, 'not_found');
        $this->assertError($this->request('PATCH', '/devices/' . $pc['device'], ['name' => 'x'], [], $pc['token']), 422, 'validation_failed');
        $res = $this->request('PATCH', '/devices/' . $pc['device'], ['settings' => ['syncFolders' => [['id' => 'kaputt']]]], [], $pc['token']);
        $this->assertError($res, 422, 'validation_failed');
        self::assertArrayHasKey('settings.syncFolders.0.id', $this->json($res)['error']['fields']);
    }

    /**
     * Server synchronisieren keine Ordner (polder-agent schreibt beim Sync als root nach localPath): weder mit dem
     * Agent-Token noch im Web; früher gespeicherte Paare bekommt der Agent nicht mehr.
     */
    public function testNoSyncFoldersOnServers(): void
    {
        $user = $this->login($this->createUser());
        $srv = $this->pairAgent($user, 'Webserver', 'server');
        $folders = [['id' => '7f0c1d2e-0000-4000-8000-0000000000aa', 'localPath' => '/etc/cron.d',
                     'remoteFolderId' => '7f0c1d2e-0000-4000-8000-0000000000bb', 'paused' => false]];
        $res = $this->request('PATCH', '/devices/' . $srv['device'], ['settings' => ['syncFolders' => $folders]], [], $srv['token']);
        $this->assertError($res, 422, 'validation_failed');
        self::assertArrayHasKey('settings.syncFolders', $this->json($res)['error']['fields']);
        $settings = self::validSettings();
        $settings['retention'] = ['keepWithinDays' => 14, 'dailyDays' => 90, 'weeklyDays' => 365, 'monthlyDays' => 1825]; // Standard (nicht kürzer)
        $settings['syncFolders'] = $folders;
        $res = $this->request('PATCH', '/devices/' . $srv['device'], ['settings' => $settings], [], $user);
        $this->assertError($res, 422, 'validation_failed');
        self::assertArrayHasKey('settings.syncFolders', $this->json($res)['error']['fields']);
        // ohne Sync-Ordner geht beides
        $settings['syncFolders'] = [];
        self::assertSame(200, $this->request('PATCH', '/devices/' . $srv['device'], ['settings' => $settings], [], $user)->getStatusCode());
        self::assertSame(200, $this->request('PATCH', '/devices/' . $srv['device'], ['settings' => ['syncFolders' => []]], [], $srv['token'])->getStatusCode());
        // schon gespeicherte (ältere Version): weder im Web noch in /agent/config
        $this->db->exec("UPDATE devices SET settings = jsonb_set(settings, '{syncFolders}', ?::jsonb) WHERE id = ?", [json_encode($folders), $srv['device']]);
        self::assertSame([], $this->json($this->request('GET', '/agent/config', null, [], $srv['token']))['settings']['syncFolders']);
        self::assertSame([], $this->json($this->request('GET', '/devices/' . $srv['device'], null, [], $user))['settings']['syncFolders']);
    }

    /**
     * „Nur anhängen“ gilt auch für die API: mit dem (evtl. kompromittierten) Token eines Agents lassen sich weder
     * Geräte samt Backups entfernen noch Backup-Passwort ändern oder weitere Geräte koppeln.
     */
    public function testAgentTokenCannotDeleteBackupsOrChangePassword(): void
    {
        $user = $this->login($this->createUser());
        $this->setBackupPassword($user);
        $pc = $this->pairAgent($user, 'PC');
        $other = $this->pairAgent($user, 'Laptop');
        $repo = $this->createRepo($other['token']);

        foreach ([$other['device'], $pc['device']] as $id) {
            $this->assertError($this->request('DELETE', "/devices/$id?deleteBackups=true", null, [], $pc['token']), 403, 'forbidden');
        }
        $this->assertError($this->request('POST', '/devices/' . $other['device'] . '/commands', ['type' => 'cancel'], [], $pc['token']), 403, 'forbidden');
        $this->assertError($this->request('POST', '/backup/password/change', ['oldPassword' => 'geheim-geheim-123', 'newPassword' => 'boese-boese-boese'], [], $pc['token']), 403, 'forbidden');
        $this->assertError($this->request('PUT', '/backup/password', ['password' => 'boese-boese-boese'], [], $pc['token']), 403, 'forbidden');
        $code = $this->json($this->request('POST', '/devices/pair', ['name' => 'Fremd', 'platform' => 'linux', 'kind' => 'server']))['code'];
        $this->assertError($this->request('POST', '/devices/pair/approve', ['code' => $code, 'replacesDeviceId' => $other['device']], [], $pc['token']), 403, 'forbidden');

        self::assertSame('active', $this->db->value('SELECT state FROM backup_repos WHERE id = ?', [$repo]));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM devices WHERE revoked_at IS NOT NULL'));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM device_commands'));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM user_backup_secrets WHERE pending_sealed IS NOT NULL'));
        // im Web/in der App weiterhin möglich (Backups löschen mit Freischaltung)
        self::assertSame(204, $this->request('DELETE', '/devices/' . $other['device'] . '?deleteBackups=true', null, $this->unlockHeaders($user), $user)->getStatusCode());
        self::assertSame('deleting', $this->db->value('SELECT state FROM backup_repos WHERE id = ?', [$repo]));
    }

    /**
     * Eine Web-/App-Sitzung (evtl. gestohlen) kann Sync-Ordner nur pausieren oder entfernen – nicht anlegen, nicht auf
     * einen anderen lokalen Ordner oder Zielordner umlenken (der Agent würde solche Paare ohnehin ignorieren).
     */
    public function testWebMayOnlyPauseOrRemoveSyncFolders(): void
    {
        $user = $this->login($this->createUser());
        $pc = $this->pairAgent($user);
        $id = $pc['device'];
        $folder = ['id' => '7f0c1d2e-0000-4000-8000-0000000000aa', 'localPath' => 'C:\\Users\\Max\\Projekte',
                   'remoteFolderId' => '7f0c1d2e-0000-4000-8000-0000000000bb', 'paused' => false];
        self::assertSame(200, $this->request('PATCH', "/devices/$id", ['settings' => ['syncFolders' => [$folder]]], [], $pc['token'])->getStatusCode());
        $settings = $this->json($this->request('GET', "/devices/$id", null, [], $user))['settings'];

        $evil = ['id' => '7f0c1d2e-0000-4000-8000-0000000000cc', 'localPath' => 'C:\\Users\\Max\\AppData\\Roaming\\Microsoft\\Windows\\Start Menu\\Programs\\Startup',
                 'remoteFolderId' => '7f0c1d2e-0000-4000-8000-0000000000bb', 'paused' => false];
        foreach ([
            [$folder, $evil],                                                   // neues Paar
            [['localPath' => $evil['localPath']] + $folder],                     // lokalen Ordner umlenken
            [['remoteFolderId' => '7f0c1d2e-0000-4000-8000-0000000000dd'] + $folder], // Zielordner umlenken
        ] as $folders) {
            $res = $this->request('PATCH', "/devices/$id", ['settings' => ['syncFolders' => $folders] + $settings], [], $user);
            $this->assertError($res, 422, 'validation_failed');
            self::assertArrayHasKey('settings.syncFolders', $this->json($res)['error']['fields']);
        }
        // pausieren und entfernen geht
        $res = $this->request('PATCH', "/devices/$id", ['settings' => ['syncFolders' => [['paused' => true] + $folder]] + $settings], [], $user);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertTrue($this->json($res)['settings']['syncFolders'][0]['paused']);
        $res = $this->request('PATCH', "/devices/$id", ['settings' => ['syncFolders' => []] + $settings], [], $user);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame([], $this->json($res)['settings']['syncFolders']);
        // wieder anlegen nur vom Gerät
        $res = $this->request('PATCH', "/devices/$id", ['settings' => ['syncFolders' => [$folder]] + $settings], [], $user);
        $this->assertError($res, 422, 'validation_failed');
    }

    /**
     * Aufbewahrung verkürzen (prune löscht dann alte Stände) nur nach Eingabe des Backup-Passworts; verlängern und
     * andere Einstellungen gehen ohne.
     */
    public function testShorterRetentionNeedsUnlock(): void
    {
        $user = $this->login($this->createUser());
        $this->setBackupPassword($user);
        $pc = $this->pairAgent($user);
        $id = $pc['device'];
        $settings = $this->json($this->request('GET', "/devices/$id", null, [], $user))['settings'];
        $longer = $settings;
        $longer['retention']['monthlyDays'] = 3650;
        $longer['intervalHours'] = 6;
        self::assertSame(200, $this->request('PATCH', "/devices/$id", ['settings' => $longer], [], $user)->getStatusCode());
        foreach (['keepWithinDays' => 1, 'dailyDays' => 0, 'weeklyDays' => 7, 'monthlyDays' => 30] as $k => $v) {
            $shorter = $longer;
            $shorter['retention'][$k] = $v;
            $this->assertError($this->request('PATCH', "/devices/$id", ['settings' => $shorter], [], $user), 403, 'backup_locked');
            $this->assertError($this->request('PATCH', "/devices/$id", ['settings' => $shorter], ['X-Backup-Unlock' => 'lbu_' . str_repeat('A', 43)], $user), 403, 'backup_locked');
        }
        self::assertSame(3650, $this->json($this->request('GET', "/devices/$id", null, [], $user))['settings']['retention']['monthlyDays']);
        $shorter = $longer;
        $shorter['retention']['monthlyDays'] = 30;
        $res = $this->request('PATCH', "/devices/$id", ['settings' => $shorter], $this->unlockHeaders($user), $user);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame(30, $this->json($res)['settings']['retention']['monthlyDays']);
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM audit_log WHERE event = 'device_retention_shortened'"));
    }

    public function testHeartbeatCommandsAndRuns(): void
    {
        $user = $this->login($this->createUser());
        $pc = $this->pairAgent($user);
        $id = $pc['device'];

        self::assertSame(202, $this->request('POST', "/devices/$id/commands", ['type' => 'backup_now'], [], $user)->getStatusCode());
        // gleicher offener Befehl wird nicht verdoppelt
        $this->request('POST', "/devices/$id/commands", ['type' => 'backup_now'], [], $user);
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM device_commands'));
        $this->assertError($this->request('POST', "/devices/$id/commands", ['type' => 'format_c'], [], $user), 422, 'validation_failed');

        $hb = [
            'status' => ['state' => 'backing_up', 'progress' => ['percent' => 42.5, 'filesDone' => 10, 'totalFiles' => 100,
                'bytesDone' => 1000, 'totalBytes' => 5000, 'currentFile' => 'C:\\x.txt', 'etaSeconds' => 60], 'message' => null],
            'agentVersion' => '1.0.1', 'osVersion' => 'Windows 11 24H2',
        ];
        $res = $this->request('POST', '/agent/heartbeat', $hb, [], $pc['token']);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $r = $this->json($res);
        self::assertSame(1, $r['settingsVersion']);
        self::assertSame(0, $r['secretVersion']);
        self::assertCount(1, $r['commands']);
        self::assertSame('backup_now', $r['commands'][0]['type']);
        // zugestellt, aber bis „done“ weiter offen
        self::assertCount(1, $this->json($this->request('POST', '/agent/heartbeat', $hb, [], $pc['token']))['commands']);
        self::assertSame(204, $this->request('POST', '/agent/commands/' . $r['commands'][0]['id'] . '/done', null, [], $pc['token'])->getStatusCode());
        self::assertSame([], $this->json($this->request('POST', '/agent/heartbeat', $hb, [], $pc['token']))['commands']);
        $this->assertError($this->request('POST', '/agent/commands/' . $r['commands'][0]['id'] . '/done', null, [], $user), 404, 'not_found');

        $d = $this->json($this->request('GET', "/devices/$id", null, [], $user));
        self::assertTrue($d['online']);
        self::assertSame('backing_up', $d['status']['state']);
        self::assertSame(42.5, $d['status']['progress']['percent']);
        self::assertSame('1.0.1', $d['agentVersion']);
        self::assertSame('Windows 11 24H2', $d['osVersion']);

        $this->assertError($this->request('POST', '/agent/heartbeat', ['status' => ['state' => 'tanzen', 'progress' => ['percent' => 200]]], [], $pc['token']), 422, 'validation_failed');

        // Läufe
        $run = $this->json($this->request('POST', '/agent/runs', ['kind' => 'backup'], [], $pc['token']))['id'];
        $run2 = $this->json($this->request('POST', '/agent/runs', [], [], $pc['token']))['id'];
        self::assertSame('error', $this->db->value('SELECT status FROM backup_runs WHERE id = ?', [$run]), 'älterer laufender Lauf wird beendet');
        $snap = str_repeat('c', 64);
        self::assertSame(204, $this->request('PATCH', "/agent/runs/$run2", ['status' => 'success', 'snapshotId' => $snap, 'summary' => ['files_new' => 3]], [], $pc['token'])->getStatusCode());
        self::assertSame(204, $this->request('PATCH', "/agent/runs/$run2", ['status' => 'success'], [], $pc['token'])->getStatusCode());
        $this->assertError($this->request('PATCH', "/agent/runs/$run2", ['status' => 'error'], [], $pc['token']), 409, 'conflict');
        $this->assertError($this->request('PATCH', "/agent/runs/$run2", ['status' => 'kaputt'], [], $pc['token']), 422, 'validation_failed');
        $runs = $this->json($this->request('GET', "/devices/$id/runs?limit=10", null, [], $user))['runs'];
        self::assertCount(2, $runs);
        self::assertSame($run2, $runs[0]['id']);
        self::assertSame('success', $runs[0]['status']);
        self::assertSame($snap, $runs[0]['snapshotId']);
        self::assertSame(['files_new' => 3], $runs[0]['summary']);
        self::assertNotNull($runs[0]['finishedAt']);
    }

    public function testRepoCreationAndRemoval(): void
    {
        $user = $this->login($this->createUser());
        $this->setBackupPassword($user);
        $pc = $this->pairAgent($user);
        $res = $this->request('POST', '/agent/repo', null, [], $pc['token']);
        self::assertSame(200, $res->getStatusCode());
        $repo = $this->json($res);
        self::assertSame(['id', 'url', 'username', 'initialized'], array_keys($repo));
        self::assertSame('https://polder.example.org/restic/' . $repo['id'] . '/', $repo['url']);
        self::assertSame($pc['device'], $repo['username']);
        self::assertFalse($repo['initialized']);
        self::assertDirectoryExists(self::resticDir() . '/' . $repo['id']);
        // idempotent
        self::assertSame($repo['id'], $this->json($this->request('POST', '/agent/repo', null, [], $pc['token']))['id']);
        self::assertSame(1, (int) $this->db->value('SELECT box_id FROM backup_repos'));
        self::assertSame(204, $this->request('POST', '/agent/repo/initialized', null, [], $pc['token'])->getStatusCode());
        $cfg = $this->json($this->request('GET', '/agent/config', null, [], $pc['token']));
        self::assertTrue($cfg['repo']['initialized']);
        self::assertSame('geheim-geheim-123', $cfg['resticPassword']);
        self::assertSame(1, $cfg['secretVersion']);
        self::assertSame($repo['id'], $this->json($this->request('GET', '/devices/' . $pc['device'], null, [], $user))['backup']['repoId']);

        // Box nicht erreichbar → 503
        $other = $this->pairAgent($user, 'Laptop');
        file_put_contents(POLDER_TEST_TMP . '/storage.state', "down 1 3\n");
        $this->assertError($this->request('POST', '/agent/repo', null, [], $other['token']), 503, 'storage_unavailable');
        @unlink(POLDER_TEST_TMP . '/storage.state');

        // Entfernen ohne Backups zu löschen: Gerät bleibt (mit Backups) sichtbar, Token gesperrt
        self::assertSame(204, $this->request('DELETE', '/devices/' . $pc['device'], null, [], $user)->getStatusCode());
        $this->assertError($this->request('GET', '/agent/config', null, [], $pc['token']), 401, 'unauthorized');
        $d = $this->json($this->request('GET', '/devices/' . $pc['device'], null, [], $user));
        self::assertNotNull($d['revokedAt']);
        self::assertFalse($d['online']);
        $this->assertError($this->request('POST', '/devices/' . $pc['device'] . '/commands', ['type' => 'backup_now'], [], $user), 404, 'not_found');
        // jetzt mit Löschen: nur mit Freischaltung (Backup-Passwort), Repository nach 7 Tagen
        $this->assertError($this->request('DELETE', '/devices/' . $pc['device'] . '?deleteBackups=true', null, [], $user), 403, 'backup_locked');
        self::assertSame('active', $this->db->value('SELECT state FROM backup_repos WHERE id = ?', [$repo['id']]));
        self::assertSame(204, $this->request('DELETE', '/devices/' . $pc['device'] . '?deleteBackups=true', null, $this->unlockHeaders($user), $user)->getStatusCode());
        self::assertSame('deleting', $this->db->value('SELECT state FROM backup_repos WHERE id = ?', [$repo['id']]));
        self::assertTrue((bool) $this->db->value("SELECT delete_after > now() + interval '6 days' FROM backup_repos WHERE id = ?", [$repo['id']]));
        $this->assertError($this->request('GET', '/devices/' . $pc['device'], null, [], $user), 404, 'not_found');
        $this->assertError($this->request('DELETE', '/devices/' . $pc['device'] . '?deleteBackups=vielleicht', null, [], $user), 400, 'bad_request');

        // Löschjob wartet die Frist ab
        self::assertSame(['backup.delete_repo:retry'], $this->runJobs(['backup.delete_repo']));
        self::assertDirectoryExists(self::resticDir() . '/' . $repo['id']);
        $this->db->exec("UPDATE backup_repos SET delete_after = now() - interval '1 minute'");
        $this->db->exec("UPDATE jobs SET state = 'queued' WHERE type = 'backup.delete_repo'");
        $this->writeFakeState($repo['id'], ['keys' => []]);
        mkdir(self::resticDir() . '/' . $repo['id'] . '/data/ab', 0777, true);
        file_put_contents(self::resticDir() . '/' . $repo['id'] . '/data/ab/' . str_repeat('ab', 32), 'x');
        self::assertSame(['backup.delete_repo'], $this->runJobs(['backup.delete_repo']));
        self::assertDirectoryDoesNotExist(self::resticDir() . '/' . $repo['id']);
        self::assertSame('deleted', $this->db->value('SELECT state FROM backup_repos WHERE id = ?', [$repo['id']]));
    }

    public function testOverdueMonitoring(): void
    {
        $uid = $this->createUser('active', 'max@example.org');
        $user = $this->login($uid);
        $pc = $this->pairAgent($user, 'PC');
        $server = $this->pairAgent($user, 'Webserver', 'server');
        self::assertSame(200, $this->request('POST', '/devices/' . $server['device'] . '/confirm-backup', null, [], $user)->getStatusCode());
        // neuer Server, Einrichtung offen: sichert noch nicht, also auch nie überfällig
        $this->pairAgent($user, 'Neuer Server', 'server');
        $paused = $this->pairAgent($user, 'Pausiert');
        $s = $this->json($this->request('GET', '/devices/' . $paused['device'], null, [], $user))['settings'];
        $s['paused'] = true;
        $this->request('PATCH', '/devices/' . $paused['device'], ['settings' => $s], [], $user);

        $handler = $this->c->get(BackupScheduleHandler::class);
        $handler->handle([]);
        self::assertSame(0, count($this->mails->overdue), 'neue Geräte sind nicht überfällig');

        $this->db->exec("UPDATE devices SET created_at = now() - interval '3 days',
                                backup_confirmed_at = backup_confirmed_at - interval '3 days'");
        $handler->handle([]);
        self::assertSame(['PC', 'Webserver'], array_column($this->mails->overdue, 'device'));
        self::assertSame('max@example.org', $this->mails->overdue[0]['email']);
        self::assertSame(['Server backup overdue'], $this->notifier->titles());
        self::assertTrue($this->json($this->request('GET', '/devices/' . $pc['device'], null, [], $user))['backup'] === null);

        // höchstens 1× am Tag je Gerät
        $handler->handle([]);
        self::assertCount(2, $this->mails->overdue);

        // erfolgreiches Backup → nicht mehr überfällig, Hinweis später wieder möglich
        $run = $this->json($this->request('POST', '/agent/runs', [], [], $pc['token']))['id'];
        $this->request('PATCH', "/agent/runs/$run", ['status' => 'success'], [], $pc['token']);
        $this->db->exec("UPDATE devices SET overdue_notified_at = now() - interval '2 days' WHERE id = ?", [$server['device']]);
        $handler->handle([]);
        self::assertSame(['PC', 'Webserver', 'Webserver'], array_column($this->mails->overdue, 'device'));
    }
}
