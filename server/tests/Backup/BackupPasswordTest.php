<?php

declare(strict_types=1);

namespace Polder\Tests\Backup;

use Polder\Backup\BackupScheduleHandler;
use Polder\Backup\BackupSecrets;
use Polder\Crypto\KeyRing;
use Polder\Jobs\JobQueue;
use Polder\Storage\KeyRotator;

/** Backup-Passwort: festlegen, Status, Freischaltung, Wechsel (Job mit Fake-restic), Schlüsselrotation. */
final class BackupPasswordTest extends BackupTestCase
{
    public function testSetAndStatus(): void
    {
        $uid = $this->createUser();
        $user = $this->login($uid);
        self::assertSame(['set' => false, 'updatedAt' => null, 'changing' => false], $this->json($this->request('GET', '/backup/password', null, [], $user)));
        $res = $this->request('PUT', '/backup/password', ['password' => 'kurz'], [], $user);
        $this->assertError($res, 422, 'validation_failed');
        self::assertArrayHasKey('password', $this->json($res)['error']['fields']);
        $this->assertError($this->request('PUT', '/backup/password', ['password' => ' mit Leerzeichen am Anfang'], [], $user), 422, 'validation_failed');
        $this->setBackupPassword($user, 'Pferd Batterie Heftklammer');
        $this->assertError($this->request('PUT', '/backup/password', ['password' => 'noch-ein-passwort'], [], $user), 409, 'conflict');
        $st = $this->json($this->request('GET', '/backup/password', null, [], $user));
        self::assertTrue($st['set']);
        self::assertNotNull($st['updatedAt']);

        // verschlüsselt gespeichert (Envelope mit KEK-Version), nicht im Klartext
        $row = $this->db->one('SELECT sealed, kek_version FROM user_backup_secrets WHERE user_id = ?', [$uid]);
        self::assertSame(1, $row['kek_version']);
        self::assertStringNotContainsString('Pferd', (string) $row['sealed']);
        self::assertSame('Pferd Batterie Heftklammer', $this->c->get(BackupSecrets::class)->password($uid));
        // „anzeigen“ gibt es nicht mehr
        $this->assertError($this->request('POST', '/backup/password/reveal', [], [], $user), 404, 'not_found');
    }

    public function testUnlockRequiredForBrowsing(): void
    {
        $uid = $this->createUser();
        $user = $this->login($uid);
        $pc = $this->pairAgent($user);
        $id = $pc['device'];
        $this->assertError($this->request('POST', '/backup/unlock', ['password' => 'irgendwas-123'], [], $user), 409, 'conflict');
        $this->setBackupPassword($user);

        $this->assertError($this->request('GET', "/devices/$id/snapshots", null, [], $user), 403, 'backup_locked');
        $this->assertError($this->request('GET', "/devices/$id/snapshots", null, ['X-Backup-Unlock' => 'lbu_' . str_repeat('A', 43)], $user), 403, 'backup_locked');
        $this->assertError($this->request('POST', '/backup/unlock', ['password' => 'falsch-falsch-falsch'], [], $user), 403, 'backup_password_wrong');

        $res = $this->request('POST', '/backup/unlock', ['password' => 'geheim-geheim-123'], [], $user);
        self::assertSame(200, $res->getStatusCode());
        $u = $this->json($res);
        self::assertMatchesRegularExpression('/^lbu_[A-Za-z0-9_-]{43}$/', $u['unlockToken']);
        self::assertNotNull($u['expiresAt']);
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM backup_unlocks WHERE token_hash = ?', [$u['unlockToken']]));
        $h = ['X-Backup-Unlock' => $u['unlockToken']];
        self::assertSame(['snapshots' => []], $this->json($this->request('GET', "/devices/$id/snapshots", null, $h, $user)));

        // an die Sitzung gebunden
        $other = $this->login($uid, 'Anderes Gerät');
        $this->assertError($this->request('GET', "/devices/$id/snapshots", null, $h, $other), 403, 'backup_locked');
        // abgelaufen → gesperrt; Nutzung verlängert
        $this->db->exec("UPDATE backup_unlocks SET expires_at = now() + interval '1 minute'");
        $this->request('GET', "/devices/$id/snapshots", null, $h, $user);
        self::assertTrue((bool) $this->db->value("SELECT expires_at > now() + interval '14 minutes' FROM backup_unlocks"));
        $this->db->exec("UPDATE backup_unlocks SET expires_at = now() - interval '1 second'");
        $this->assertError($this->request('GET', "/devices/$id/snapshots", null, $h, $user), 403, 'backup_locked');
        // fremdes Gerät bleibt 404, auch freigeschaltet
        $stranger = $this->login($this->createUser('active', 'b@example.org'));
        $this->setBackupPassword($stranger, 'fremdes-passwort-1');
        $su = $this->json($this->request('POST', '/backup/unlock', ['password' => 'fremdes-passwort-1'], [], $stranger))['unlockToken'];
        $this->assertError($this->request('GET', "/devices/$id/snapshots", null, ['X-Backup-Unlock' => $su], $stranger), 404, 'not_found');
        $this->assertError($this->request('GET', "/devices/$id/snapshots/abcdef12/ls?path=/", null, ['X-Backup-Unlock' => $su], $stranger), 404, 'not_found');

        // Rate-Limit je Nutzer: nach 5 Fehlversuchen in einer Minute 429
        for ($i = 0; $i < 4; $i++) {
            $this->assertError($this->request('POST', '/backup/unlock', ['password' => "falsch-$i-xxxxxxx"], [], $user), 403, 'backup_password_wrong');
        }
        $res = $this->request('POST', '/backup/unlock', ['password' => 'geheim-geheim-123'], [], $user);
        $this->assertError($res, 429, 'rate_limited');
        self::assertSame('60', $res->getHeaderLine('Retry-After'));
    }

    public function testPasswordChangeAcrossRepos(): void
    {
        $uid = $this->createUser();
        $user = $this->login($uid);
        $this->setBackupPassword($user, 'altes-passwort-123');
        $pc = $this->pairAgent($user, 'PC');
        $laptop = $this->pairAgent($user, 'Laptop');
        $snap = str_repeat('a', 64);
        $repoPc = $this->createRepo($pc['token'], [
            'snapshots' => [self::snapshotJson($snap, '2026-10-01T10:00:00Z', 'PC')],
            'files' => ['/C' => ['type' => 'dir'], '/C/notiz.txt' => ['type' => 'file', 'size' => 5, 'content' => 'Hallo']],
        ], 'altes-passwort-123');
        $repoLaptop = $this->createRepo($laptop['token'], ['locks' => ['f' . str_repeat('0', 63) => gmdate('Y-m-d\TH:i:s\Z')]], 'altes-passwort-123');
        $hb = fn (string $token): int => $this->json($this->request('POST', '/agent/heartbeat', ['status' => ['state' => 'idle']], [], $token))['secretVersion'];
        self::assertSame(1, $hb($pc['token']));

        $res = $this->request('POST', '/backup/password/change', ['oldPassword' => 'falsch-falsch-123', 'newPassword' => 'neues-passwort-456'], [], $user);
        $this->assertError($res, 403, 'backup_password_wrong');
        $res = $this->request('POST', '/backup/password/change', ['oldPassword' => 'altes-passwort-123', 'newPassword' => 'kurz'], [], $user);
        $this->assertError($res, 422, 'validation_failed');
        $res = $this->request('POST', '/backup/password/change', ['oldPassword' => 'altes-passwort-123', 'newPassword' => 'neues-passwort-456'], [], $user);
        self::assertSame(202, $res->getStatusCode(), (string) $res->getBody());
        $this->assertError($this->request('POST', '/backup/password/change', ['oldPassword' => 'altes-passwort-123', 'newPassword' => 'drittes-passwort-789'], [], $user), 409, 'conflict');
        self::assertTrue($this->json($this->request('GET', '/backup/password', null, [], $user))['changing']);
        // bis zur Umstellung: altes Passwort gilt
        self::assertSame('altes-passwort-123', $this->json($this->request('GET', '/agent/config', null, [], $pc['token']))['resticPassword']);
        // während des Wechsels entstehende Repositories bekommen gleich das neue Passwort
        $newPc = $this->pairAgent($user, 'Neuer PC');
        $cfg = $this->json($this->request('GET', '/agent/config', null, [], $newPc['token']));
        self::assertSame('neues-passwort-456', $cfg['resticPassword']);
        self::assertSame(2, $cfg['secretVersion']);
        // … und behalten es nach „restic init“ (sonst fiele der Agent bis zum Ende des Wechsels aufs alte zurück)
        $repoNew = $this->createRepo($newPc['token'], [], 'neues-passwort-456');
        self::assertSame(2, $hb($newPc['token']));
        self::assertSame('neues-passwort-456', $this->json($this->request('GET', '/agent/config', null, [], $newPc['token']))['resticPassword']);

        // Lauf 1: PC umgestellt (alter Schlüssel entfernt), Laptop hat neuen Schlüssel, aber eine aktive Sperre
        self::assertSame(['backup.password_change:retry'], $this->runJobs(['backup.password_change']));
        $keysPc = array_column($this->fakeState($repoPc)['keys'], 'password');
        self::assertSame(['neues-passwort-456'], $keysPc);
        self::assertSame(['altes-passwort-123', 'neues-passwort-456'], array_column($this->fakeState($repoLaptop)['keys'], 'password'));
        self::assertSame(2, $hb($pc['token']), 'PC bekommt das neue Passwort, sobald sein Repository umgestellt ist');
        self::assertSame('neues-passwort-456', $this->json($this->request('GET', '/agent/config', null, [], $pc['token']))['resticPassword']);
        // Laptop: neuer Schlüssel geprüft → neues Passwort; der alte bleibt, bis das laufende Backup fertig ist
        self::assertSame(2, $hb($laptop['token']));
        self::assertSame('altes-passwort-123', $this->c->get(BackupSecrets::class)->password($uid), 'erst nach allen Repositories aktiv');
        // Solange der Wechsel hängt (Laptop gesperrt, Box weg …): Server-Jobs und Durchsuchen nehmen je Repository
        // das Passwort, das es öffnet – beim umgestellten PC also schon das neue
        $q = $this->c->get(JobQueue::class);
        $q->enqueue('backup', 'backup.prune', ['repoId' => $repoPc], 'prune-pc');
        $q->enqueue('backup', 'backup.check', ['repoId' => $repoPc], 'check-pc');
        $q->enqueue('backup', 'backup.refresh', ['repoId' => $repoPc], 'refresh-pc');
        $ran = array_unique($this->runJobs(['backup.prune', 'backup.check', 'backup.refresh']));
        sort($ran);
        self::assertSame(['backup.check', 'backup.prune', 'backup.refresh'], $ran);
        $row = $this->db->one('SELECT last_prune_at, last_check_at, last_refresh_at, last_error FROM backup_repos WHERE id = ?', [$repoPc]);
        self::assertNull($row['last_error']);
        self::assertNotNull($row['last_prune_at']);
        self::assertNotNull($row['last_check_at']);
        self::assertNotNull($row['last_refresh_at']);
        self::assertSame([], $this->notifier->sent);
        $unlock = ['X-Backup-Unlock' => $this->json($this->request('POST', '/backup/unlock', ['password' => 'altes-passwort-123'], [], $user))['unlockToken']];
        $res = $this->request('GET', '/devices/' . $pc['device'] . '/snapshots/' . substr($snap, 0, 8) . '/download?path=/C/notiz.txt', null, $unlock, $user);
        self::assertSame(200, $res->getStatusCode());
        self::assertSame('Hallo', (string) $res->getBody());
        foreach ($this->fakeCalls($repoPc) as $call) {
            self::assertFalse($call['passwordInArgs']);
            // je Systembenutzer ein eigener Cache (restic legt ihn mit 0700 an)
            self::assertSame(POLDER_TEST_TMP . '/restic-cache/' . posix_getpwuid(posix_geteuid())['name'], $call['cache']);
        }
        self::assertContains(['key', 'add', '--new-password-file', '/dev/fd/3'], array_column($this->fakeCalls($repoPc), 'args'));
        self::assertContains(['cat', 'config', '--no-lock'], array_column($this->fakeCalls($repoPc), 'args'));

        // Sperre verwaist (älter als 30 min) → Lauf 2 schließt ab
        $state = $this->fakeState($repoLaptop);
        $state['locks'] = ['f' . str_repeat('0', 63) => gmdate('Y-m-d\TH:i:s\Z', time() - 3600)];
        $this->writeFakeState($repoLaptop, $state);
        $this->db->exec("UPDATE jobs SET state = 'queued' WHERE type = 'backup.password_change' AND state = 'queued'");
        self::assertSame(['backup.password_change'], $this->runJobs(['backup.password_change']));
        self::assertSame(['neues-passwort-456'], array_column($this->fakeState($repoLaptop)['keys'], 'password'));
        self::assertSame('neues-passwort-456', $this->c->get(BackupSecrets::class)->password($uid));
        self::assertFalse($this->json($this->request('GET', '/backup/password', null, [], $user))['changing']);
        self::assertSame(2, $hb($laptop['token']));
        self::assertSame(2, $hb($pc['token']));
        // Freischaltung jetzt mit dem neuen Passwort
        $this->assertError($this->request('POST', '/backup/unlock', ['password' => 'altes-passwort-123'], [], $user), 403, 'backup_password_wrong');
        self::assertSame(200, $this->request('POST', '/backup/unlock', ['password' => 'neues-passwort-456'], [], $user)->getStatusCode());
    }

    public function testPasswordChangeResumesAfterBoxOutage(): void
    {
        $uid = $this->createUser();
        $user = $this->login($uid);
        $this->setBackupPassword($user, 'altes-passwort-123');
        $pc = $this->pairAgent($user);
        $repo = $this->createRepo($pc['token'], [], 'altes-passwort-123');
        self::assertSame(202, $this->request('POST', '/backup/password/change', ['oldPassword' => 'altes-passwort-123', 'newPassword' => 'neues-passwort-456'], [], $user)->getStatusCode());
        file_put_contents(POLDER_TEST_TMP . '/storage.state', "down 1 3\n");
        self::assertSame(['backup.password_change:retry'], $this->runJobs(['backup.password_change']));
        self::assertSame('altes-passwort-123', $this->c->get(BackupSecrets::class)->password($uid));
        @unlink(POLDER_TEST_TMP . '/storage.state');
        $this->db->exec("UPDATE jobs SET state = 'queued' WHERE type = 'backup.password_change' AND state = 'queued'");
        self::assertSame(['backup.password_change'], $this->runJobs(['backup.password_change']));
        self::assertSame(['neues-passwort-456'], array_column($this->fakeState($repo)['keys'], 'password'));
        self::assertSame('neues-passwort-456', $this->c->get(BackupSecrets::class)->password($uid));
    }

    public function testFailedPasswordChangeIsResumedBySchedule(): void
    {
        $uid = $this->createUser();
        $user = $this->login($uid);
        $this->setBackupPassword($user, 'altes-passwort-123');
        $pc = $this->pairAgent($user);
        $repo = $this->createRepo($pc['token'], [], 'altes-passwort-123');
        self::assertSame(202, $this->request('POST', '/backup/password/change', ['oldPassword' => 'altes-passwort-123', 'newPassword' => 'neues-passwort-456'], [], $user)->getStatusCode());
        // Job nach allen Versuchen gescheitert (z. B. Repository tagelang nicht lesbar)
        $this->db->exec("UPDATE jobs SET state = 'failed' WHERE type = 'backup.password_change'");
        $this->assertError($this->request('POST', '/backup/password/change', ['oldPassword' => 'altes-passwort-123', 'newPassword' => 'drittes-passwort-789'], [], $user), 409, 'conflict');

        $this->c->get(BackupScheduleHandler::class)->handle([]);
        $this->c->get(BackupScheduleHandler::class)->handle([]);
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM jobs WHERE type = 'backup.password_change' AND state = 'queued'"));
        self::assertContains('backup.password_change', $this->runJobs(['backup.password_change']));
        self::assertSame(['neues-passwort-456'], array_column($this->fakeState($repo)['keys'], 'password'));
        self::assertSame('neues-passwort-456', $this->c->get(BackupSecrets::class)->password($uid));
        $this->c->get(BackupScheduleHandler::class)->handle([]);
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM jobs WHERE type = 'backup.password_change' AND state = 'queued'"));
    }

    public function testKeyRotationRewrapsBackupSecrets(): void
    {
        $uid = $this->createUser();
        $user = $this->login($uid);
        $this->setBackupPassword($user, 'altes-passwort-123');
        self::assertSame(202, $this->request('POST', '/backup/password/change', ['oldPassword' => 'altes-passwort-123', 'newPassword' => 'neues-passwort-456'], [], $user)->getStatusCode());
        $created = !is_file(POLDER_TEST_TMP . '/keys/kek-2');
        if ($created) {
            KeyRing::generate(POLDER_TEST_TMP . '/keys', 2);
        }
        try {
            $this->rotateAndCheck($uid);
        } finally {
            if ($created) {
                // andere Tests (KeyRotateTest) erwarten, dass es Version 2 noch nicht gibt
                @unlink(POLDER_TEST_TMP . '/keys/kek-2');
            }
        }
    }

    private function rotateAndCheck(int $uid): void
    {
        $r = $this->c->get(KeyRotator::class)->rotate(2);
        self::assertSame(2, $r['secrets']);
        self::assertSame(['kek_version' => 2, 'pending_kek_version' => 2], $this->db->one('SELECT kek_version, pending_kek_version FROM user_backup_secrets'));
        // Neuer KeyRing (nur Version 2 als aktuelle) liest beide Passwörter
        $secrets = new BackupSecrets($this->db, new KeyRing(POLDER_TEST_TMP . '/keys', 2));
        self::assertSame('altes-passwort-123', $secrets->password($uid));
        self::assertSame('neues-passwort-456', $secrets->pending($uid));
        self::assertTrue($secrets->verify($uid, 'altes-passwort-123'));
        self::assertSame(0, $this->c->get(KeyRotator::class)->rotate(2)['secrets']);
    }
}
