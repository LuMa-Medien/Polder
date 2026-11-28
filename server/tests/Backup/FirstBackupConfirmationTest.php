<?php

declare(strict_types=1);

namespace Polder\Tests\Backup;

use Psr\Http\Message\ResponseInterface;

/**
 * Erste Sicherung erst nach Bestätigung: neu gekoppelte Server sichern erst, wenn der Nutzer die Backup-Einstellungen
 * bestätigt hat (backupConfirmedAt) – „Sicherung aktivieren“, Speichern der Einstellungen oder „Jetzt sichern“.
 * Gesperrt wird dreifach: /agent/config liefert „pausiert“ (auch für ältere Agents), POST /agent/runs nimmt nur
 * manuelle Läufe an, restic-auth lässt keine Daten hochladen, solange kein Lauf angemeldet ist.
 */
final class FirstBackupConfirmationTest extends BackupTestCase
{
    private const K = 'cd34cd34cd34cd34cd34cd34cd34cd34cd34cd34cd34cd34cd34cd34cd34cd34';

    /** @param array{device: string, token: string} $agent */
    private function resticAuth(array $agent, string $uri, string $method): ResponseInterface
    {
        return $this->request('GET', '/internal/restic-auth', null, [
            'X-Original-URI' => $uri, 'X-Original-Method' => $method,
            'Authorization' => 'Basic ' . base64_encode($agent['device'] . ':' . $agent['token']),
        ]);
    }

    /** @return array<string, mixed> */
    private function device(string $user, string $id): array
    {
        $res = $this->request('GET', "/devices/$id", null, [], $user);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        return $this->json($res);
    }

    /** @return array<string, mixed> */
    private function agentConfig(string $token): array
    {
        $res = $this->request('GET', '/agent/config', null, [], $token);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        return $this->json($res);
    }

    public function testNewServerWaitsPcDoesNot(): void
    {
        $user = $this->login($this->createUser());
        $this->setBackupPassword($user);
        $server = $this->pairAgent($user, 'Webserver', 'server');
        $pc = $this->pairAgent($user, 'PC');

        self::assertNull($this->device($user, $server['device'])['backupConfirmedAt']);
        self::assertNotNull($this->device($user, $pc['device'])['backupConfirmedAt'], 'PCs sichern wie bisher sofort');
        $list = array_column($this->json($this->request('GET', '/devices', null, [], $user))['devices'], null, 'name');
        self::assertNull($list['Webserver']['backupConfirmedAt']);

        // Agent: „pausiert“ (ältere Agents), backupConfirmed=false; gespeichert ist die Pause nicht
        $cfg = $this->agentConfig($server['token']);
        self::assertFalse($cfg['backupConfirmed']);
        self::assertTrue($cfg['settings']['paused']);
        self::assertFalse($cfg['device']['settings']['paused']);
        self::assertFalse($this->device($user, $server['device'])['settings']['paused']);
        $cfg = $this->agentConfig($pc['token']);
        self::assertTrue($cfg['backupConfirmed']);
        self::assertFalse($cfg['settings']['paused']);

        // Läufe: geplant bzw. ohne trigger (älterer Agent) → 409; manuell geht; PCs wie bisher
        $res = $this->request('POST', '/agent/runs', ['kind' => 'backup'], [], $server['token']);
        $this->assertError($res, 409, 'backup_not_confirmed');
        self::assertStringContainsString('confirmed in the web interface', $this->json($res)['error']['message']);
        $this->assertError($this->request('POST', '/agent/runs', ['kind' => 'backup', 'trigger' => 'schedule'], [], $server['token']), 409, 'backup_not_confirmed');
        $this->assertError($this->request('POST', '/agent/runs', ['kind' => 'backup', 'trigger' => 'irgendwann'], [], $server['token']), 422, 'validation_failed');
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM backup_runs'));
        self::assertSame(201, $this->request('POST', '/agent/runs', ['kind' => 'backup', 'trigger' => 'manual'], [], $server['token'])->getStatusCode());
        self::assertSame(201, $this->request('POST', '/agent/runs', ['kind' => 'backup'], [], $pc['token'])->getStatusCode());
    }

    public function testResticUploadOnlyAfterConfirmationOrInRun(): void
    {
        $user = $this->login($this->createUser());
        $this->setBackupPassword($user);
        $server = $this->pairAgent($user, 'Webserver', 'server');
        $repo = $this->createRepo($server['token']);

        // Anlegen (init) und Sperren gehen, Daten nicht
        foreach (["/restic/$repo/?create=true", "/restic/$repo/config", "/restic/$repo/keys/" . self::K, "/restic/$repo/locks/" . self::K] as $uri) {
            self::assertSame(204, $this->resticAuth($server, $uri, 'POST')->getStatusCode(), $uri);
        }
        foreach (['data', 'index', 'snapshots'] as $type) {
            self::assertSame(403, $this->resticAuth($server, "/restic/$repo/$type/" . self::K, 'POST')->getStatusCode(), $type);
        }
        self::assertSame(204, $this->resticAuth($server, "/restic/$repo/data/" . self::K, 'GET')->getStatusCode());

        // manueller Lauf angemeldet: hochladen erlaubt, nach dem Ende wieder nicht
        $run = (string) $this->json($this->request('POST', '/agent/runs', ['kind' => 'backup', 'trigger' => 'manual'], [], $server['token']))['id'];
        self::assertSame(204, $this->resticAuth($server, "/restic/$repo/data/" . self::K, 'POST')->getStatusCode());
        self::assertSame(204, $this->request('PATCH', "/agent/runs/$run", ['status' => 'cancelled'], [], $server['token'])->getStatusCode());
        self::assertSame(403, $this->resticAuth($server, "/restic/$repo/snapshots/" . self::K, 'POST')->getStatusCode());

        self::assertSame(200, $this->request('POST', '/devices/' . $server['device'] . '/confirm-backup', null, [], $user)->getStatusCode());
        self::assertSame(204, $this->resticAuth($server, "/restic/$repo/snapshots/" . self::K, 'POST')->getStatusCode());
    }

    public function testConfirmEndpoint(): void
    {
        $user = $this->login($this->createUser());
        $server = $this->pairAgent($user, 'Webserver', 'server');
        $id = $server['device'];
        $before = $this->device($user, $id);

        // nur Web/App, nur eigene aktive Geräte
        $this->assertError($this->request('POST', "/devices/$id/confirm-backup", null, [], $server['token']), 403, 'forbidden');
        $stranger = $this->login($this->createUser('active', 'fremd@example.org'));
        $this->assertError($this->request('POST', "/devices/$id/confirm-backup", null, [], $stranger), 404, 'not_found');
        self::assertNull($this->device($user, $id)['backupConfirmedAt']);

        $res = $this->request('POST', "/devices/$id/confirm-backup", null, [], $user);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $d = $this->json($res);
        self::assertNotNull($d['backupConfirmedAt']);
        self::assertSame($before['settingsVersion'] + 1, $d['settingsVersion'], 'Agent lädt /agent/config neu');
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM audit_log WHERE event = 'device_backup_confirmed'"));
        // erneut: unverändert
        $again = $this->json($this->request('POST', "/devices/$id/confirm-backup", null, [], $user));
        self::assertSame($d['backupConfirmedAt'], $again['backupConfirmedAt']);
        self::assertSame($d['settingsVersion'], $again['settingsVersion']);

        $hb = $this->json($this->request('POST', '/agent/heartbeat', ['status' => ['state' => 'idle']], [], $server['token']));
        self::assertSame($d['settingsVersion'], $hb['settingsVersion']);
        $cfg = $this->agentConfig($server['token']);
        self::assertTrue($cfg['backupConfirmed']);
        self::assertFalse($cfg['settings']['paused']);
        self::assertSame(201, $this->request('POST', '/agent/runs', ['kind' => 'backup'], [], $server['token'])->getStatusCode(), 'auch ältere Agents');

        // entferntes Gerät: 404
        self::assertSame(204, $this->request('DELETE', "/devices/$id", null, [], $user)->getStatusCode());
        $this->assertError($this->request('POST', "/devices/$id/confirm-backup", null, [], $user), 404, 'not_found');
    }

    public function testSavingSettingsOrBackupNowConfirms(): void
    {
        $user = $this->login($this->createUser());
        $a = $this->pairAgent($user, 'Server A', 'server');
        $b = $this->pairAgent($user, 'Server B', 'server');
        $settings = $this->device($user, $a['device'])['settings'];
        $settings['window'] = ['from' => '01:00', 'to' => '05:00'];

        // nur umbenennen bzw. Zwischenstand speichern (confirmBackup=false, Web): bleibt offen
        self::assertSame(200, $this->request('PATCH', '/devices/' . $a['device'], ['name' => 'Server A1'], [], $user)->getStatusCode());
        self::assertNull($this->device($user, $a['device'])['backupConfirmedAt']);
        $res = $this->request('PATCH', '/devices/' . $a['device'], ['settings' => $settings, 'confirmBackup' => false], [], $user);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertNull($this->json($res)['backupConfirmedAt']);
        self::assertSame(['01:00', '05:00'], array_values($this->agentConfig($a['token'])['settings']['window']));
        $this->assertError($this->request('PATCH', '/devices/' . $a['device'], ['settings' => $settings, 'confirmBackup' => 'ja'], [], $user), 422, 'validation_failed');
        // Speichern ohne confirmBackup (App, ältere Clients) bestätigt
        $d = $this->json($this->request('PATCH', '/devices/' . $a['device'], ['settings' => $settings], [], $user));
        self::assertNotNull($d['backupConfirmedAt']);
        // confirmBackup=false nimmt eine Bestätigung nicht zurück
        $d2 = $this->json($this->request('PATCH', '/devices/' . $a['device'], ['settings' => $settings, 'confirmBackup' => false], [], $user));
        self::assertSame($d['backupConfirmedAt'], $d2['backupConfirmedAt']);

        // „Jetzt sichern“ bestätigt ebenfalls
        self::assertSame(202, $this->request('POST', '/devices/' . $b['device'] . '/commands', ['type' => 'backup_now'], [], $user)->getStatusCode());
        self::assertNotNull($this->device($user, $b['device'])['backupConfirmedAt']);
    }

    public function testRePairingAndOverdue(): void
    {
        $user = $this->login($this->createUser());
        $inst = '21111111-2222-4333-8444-555555555555';
        $server = $this->pairAgent($user, 'Server', 'server', $inst);
        // erneut als Server gekoppelt: bleibt offen; als PC: bestätigt
        $again = $this->pairAgent($user, 'Server', 'server', $inst);
        self::assertSame($server['device'], $again['device']);
        self::assertNull($this->device($user, $again['device'])['backupConfirmedAt']);
        $pc = $this->pairAgent($user, 'Server', 'desktop', $inst);
        self::assertNotNull($this->device($user, $pc['device'])['backupConfirmedAt']);

        // unbestätigter Server mit Repository ist nie überfällig; nach der Bestätigung zählt die Zeit ab dann
        $other = $this->pairAgent($user, 'Neu', 'server');
        $this->setBackupPassword($user);
        $this->createRepo($other['token']);
        $this->db->exec("UPDATE devices SET created_at = now() - interval '30 days' WHERE id = ?", [$other['device']]);
        self::assertFalse($this->device($user, $other['device'])['backup']['overdue']);
        $this->request('POST', '/devices/' . $other['device'] . '/confirm-backup', null, [], $user);
        self::assertFalse($this->device($user, $other['device'])['backup']['overdue']);
        $this->db->exec("UPDATE devices SET backup_confirmed_at = now() - interval '3 days' WHERE id = ?", [$other['device']]);
        self::assertTrue($this->device($user, $other['device'])['backup']['overdue']);
    }
}
