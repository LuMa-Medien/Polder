<?php

declare(strict_types=1);

namespace Polder\Tests\Backup;

use Polder\Backup\BackupNotifier;
use Polder\Backup\ResticRunner;
use Polder\Tests\Http\HttpTestCase;
use Polder\Tests\Support\RecordingBackupNotifier;

/**
 * Basis für Geräte-/Backup-Tests: restic ist ein Test-Skript (tests/Support/fake-restic), Hinweise an Nutzer
 * werden nur gemerkt.
 */
abstract class BackupTestCase extends HttpTestCase
{
    protected RecordingBackupNotifier $mails;

    /** @var array<string, string> Backup-Passwort je Nutzer-Token (für die Freischaltung beim Koppeln) */
    protected array $backupPasswords = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->mails = new RecordingBackupNotifier();
        $this->c->set(BackupNotifier::class, $this->mails);
        $this->c->set(ResticRunner::class, new ResticRunner(dirname(__DIR__) . '/Support/fake-restic', POLDER_TEST_TMP . '/restic-cache'));
    }

    protected static function resticDir(): string
    {
        return POLDER_TEST_TMP . '/box/polder/restic';
    }

    /**
     * Agent koppeln wie im echten Ablauf (pair → approve → poll).
     *
     * @return array{device: string, token: string}
     */
    protected function pairAgent(string $userToken, string $name = 'Arbeits-PC', string $kind = 'desktop', ?string $installationId = null, ?string $replaces = null): array
    {
        $res = $this->request('POST', '/devices/pair', array_filter([
            'name' => $name, 'platform' => 'windows', 'kind' => $kind, 'hostname' => 'DESKTOP-1',
            'osVersion' => 'Windows 11', 'agentVersion' => '1.0.0', 'installationId' => $installationId,
        ], fn ($v) => $v !== null));
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $p = $this->json($res);
        // mit festgelegtem Backup-Passwort verlangt das Koppeln die Freischaltung
        $unlock = isset($this->backupPasswords[$userToken]) ? $this->unlockHeaders($userToken, $this->backupPasswords[$userToken]) : [];
        $res = $this->request('POST', '/devices/pair/approve', array_filter(['code' => $p['code'], 'replacesDeviceId' => $replaces], fn ($v) => $v !== null), $unlock, $userToken);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $res = $this->request('POST', '/devices/pair/poll', ['pairingId' => $p['pairingId'], 'pollToken' => $p['pollToken']]);
        $data = $this->json($res);
        self::assertSame('approved', $data['state'] ?? null, (string) $res->getBody());
        return ['device' => (string) $data['deviceId'], 'token' => (string) $data['token']];
    }

    /**
     * Backups mit dem Backup-Passwort freischalten (Header für kritische Aktionen).
     *
     * @return array{X-Backup-Unlock: string}
     */
    protected function unlockHeaders(string $userToken, string $password = 'geheim-geheim-123'): array
    {
        $res = $this->request('POST', '/backup/unlock', ['password' => $password], [], $userToken);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        return ['X-Backup-Unlock' => (string) $this->json($res)['unlockToken']];
    }

    /** Backup-Passwort festlegen. */
    protected function setBackupPassword(string $userToken, string $password = 'geheim-geheim-123'): void
    {
        $res = $this->request('PUT', '/backup/password', ['password' => $password], [], $userToken);
        self::assertSame(204, $res->getStatusCode(), (string) $res->getBody());
        $this->backupPasswords[$userToken] = $password;
    }

    /**
     * Repository über die Agent-API anlegen, als initialisiert melden und den Zustand des Fake-restic schreiben.
     *
     * @param array<string, mixed> $state
     * @return string Repo-ID
     */
    protected function createRepo(string $agentToken, array $state = [], string $password = 'geheim-geheim-123'): string
    {
        $res = $this->request('POST', '/agent/repo', null, [], $agentToken);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $repoId = (string) $this->json($res)['id'];
        $this->writeFakeState($repoId, $state + ['keys' => [['id' => hash('sha256', 'k1'), 'password' => $password]]]);
        self::assertSame(204, $this->request('POST', '/agent/repo/initialized', null, [], $agentToken)->getStatusCode());
        return $repoId;
    }

    /** @param array<string, mixed> $state */
    protected function writeFakeState(string $repoId, array $state): void
    {
        $dir = self::resticDir() . '/' . $repoId;
        @mkdir($dir, 0777, true);
        file_put_contents($dir . '/fake.json', json_encode($state, JSON_UNESCAPED_SLASHES));
    }

    /** @return array<string, mixed> */
    protected function fakeState(string $repoId): array
    {
        $s = json_decode((string) file_get_contents(self::resticDir() . '/' . $repoId . '/fake.json'), true);
        self::assertIsArray($s);
        return $s;
    }

    /** @return list<array{args: list<string>, passwordInArgs: bool, cache: string|false}> */
    protected function fakeCalls(string $repoId): array
    {
        $file = self::resticDir() . '/' . $repoId . '/calls.log';
        if (!is_file($file)) {
            return [];
        }
        $out = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $out[] = json_decode($line, true);
        }
        return $out;
    }

    /** @return array<string, mixed> */
    protected static function snapshotJson(string $id, string $time, string $host = 'Arbeits-PC'): array
    {
        return [
            'time' => $time, 'tree' => str_repeat('a', 64), 'paths' => ['C:\\Users'], 'hostname' => $host,
            'username' => 'SYSTEM', 'tags' => ['polder'], 'id' => $id, 'short_id' => substr($id, 0, 8),
            'summary' => ['files_new' => 3, 'files_changed' => 1, 'data_added' => 1234, 'total_files_processed' => 10, 'total_bytes_processed' => 99999],
        ];
    }
}
