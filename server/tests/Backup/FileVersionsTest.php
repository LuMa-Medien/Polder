<?php

declare(strict_types=1);

namespace Polder\Tests\Backup;

use Polder\Backup\FileVersions;

/**
 * GET /devices/{id}/versions?path=… – Versionen einer Datei über alle Datei-Snapshots (restic find, Fake-restic).
 */
final class FileVersionsTest extends BackupTestCase
{
    private const FILE = '/C/Users/Max/Dokumente/Plan [v2]*.xlsx';

    /** @return array<string, mixed> */
    private static function node(string $path, string $mtime, int $size, string $type = 'file'): array
    {
        return ['path' => $path, 'type' => $type, 'mtime' => $mtime, 'size' => $size, 'permissions' => '-rw-r--r--'];
    }

    private static function sid(string $c): string
    {
        return str_repeat($c, 64);
    }

    /**
     * Gerät mit Repository, Snapshots a…e (Datei) + einem Datenbank-Snapshot; Datei: a, b gleich; c geändert; d fehlt;
     * e wieder da (gleicher Stand wie c, aber nach einer Lücke → eigene Version).
     *
     * @return array{user: string, device: string, repo: string, unlock: array<string, string>}
     */
    private function setUpDevice(): array
    {
        $user = $this->login($this->createUser());
        $this->setBackupPassword($user);
        $pc = $this->pairAgent($user);
        $db = self::snapshotJson(self::sid('f'), '2026-10-05T10:00:00Z');
        $db['tags'] = ['luma-db', 'db:mysql-default/wp'];
        $repo = $this->createRepo($pc['token'], [
            'snapshots' => [
                self::snapshotJson(self::sid('a'), '2026-10-01T10:00:00Z'),
                self::snapshotJson(self::sid('b'), '2026-10-02T10:00:00Z'),
                self::snapshotJson(self::sid('c'), '2026-10-03T10:00:00Z'),
                self::snapshotJson(self::sid('d'), '2026-10-04T10:00:00Z'),
                self::snapshotJson(self::sid('e'), '2026-10-06T10:00:00Z'),
                $db,
            ],
            'find' => [
                ['snapshot' => self::sid('e'), 'matches' => [self::node(self::FILE, '2026-10-02T14:00:00.5+02:00', 200)]],
                // gleicher Zeitpunkt, andere Zeitzone (Zeitumstellung): derselbe Stand
                ['snapshot' => self::sid('c'), 'matches' => [self::node(self::FILE, '2026-10-02T12:00:00.5Z', 200), self::node('/C/Users/Max/Dokumente/anders.txt', '2026-10-02T12:00:00Z', 1)]],
                ['snapshot' => self::sid('b'), 'matches' => [self::node(self::FILE, '2026-09-30T08:00:00Z', 100)]],
                ['snapshot' => self::sid('a'), 'matches' => [self::node(self::FILE, '2026-09-30T08:00:00Z', 100)]],
                // Datenbank-Snapshot und unbekannter Snapshot zählen nicht
                ['snapshot' => self::sid('f'), 'matches' => [self::node(self::FILE, '2026-10-05T08:00:00Z', 999)]],
                ['snapshot' => self::sid('9'), 'matches' => [self::node(self::FILE, '2026-10-07T08:00:00Z', 999)]],
            ],
        ]);
        $this->runJobs(['backup.refresh']);
        $unlock = ['X-Backup-Unlock' => $this->json($this->request('POST', '/backup/unlock', ['password' => 'geheim-geheim-123'], [], $user))['unlockToken']];
        return ['user' => $user, 'device' => $pc['device'], 'repo' => $repo, 'unlock' => $unlock];
    }

    public function testVersionsAcrossSnapshots(): void
    {
        $t = $this->setUpDevice();
        $url = '/devices/' . $t['device'] . '/versions?path=' . rawurlencode(self::FILE . '/');
        $res = $this->request('GET', $url, null, $t['unlock'], $t['user']);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $v = $this->json($res);
        self::assertSame(self::FILE, $v['path'], 'normalisiert');
        self::assertSame(self::sid('e'), $v['latestSnapshotId']);
        self::assertSame(5, $v['snapshotsSearched']);
        self::assertFalse($v['deletedInLatest']);
        self::assertNull($v['deletedSince']);
        self::assertFalse($v['truncated']);
        self::assertSame([
            ['snapshotId' => self::sid('e'), 'time' => '2026-10-06T10:00:00Z', 'firstSnapshotId' => self::sid('e'), 'from' => '2026-10-06T10:00:00Z',
             'until' => '2026-10-06T10:00:00Z', 'snapshotCount' => 1, 'mtime' => '2026-10-02T12:00:00Z', 'size' => 200, 'current' => true],
            ['snapshotId' => self::sid('c'), 'time' => '2026-10-03T10:00:00Z', 'firstSnapshotId' => self::sid('c'), 'from' => '2026-10-03T10:00:00Z',
             'until' => '2026-10-03T10:00:00Z', 'snapshotCount' => 1, 'mtime' => '2026-10-02T12:00:00Z', 'size' => 200, 'current' => false],
            ['snapshotId' => self::sid('b'), 'time' => '2026-10-02T10:00:00Z', 'firstSnapshotId' => self::sid('a'), 'from' => '2026-10-01T10:00:00Z',
             'until' => '2026-10-02T10:00:00Z', 'snapshotCount' => 2, 'mtime' => '2026-09-30T08:00:00Z', 'size' => 100, 'current' => false],
        ], $v['versions']);

        // genau ein restic find, Platzhalter als Zeichenklasse, ohne Sperre; Passwort nie in den Argumenten
        $finds = array_values(array_filter($this->fakeCalls($t['repo']), fn (array $c): bool => $c['args'][0] === 'find'));
        self::assertCount(1, $finds);
        self::assertSame(['find', '--no-lock', '/C/Users/Max/Dokumente/Plan [[]v2][*].xlsx', '--json'], $finds[0]['args']);
        self::assertFalse($finds[0]['passwordInArgs']);

        // zweiter Aufruf aus dem Cache (verschlüsselt, Pfad nicht im Klartext)
        self::assertSame($v, $this->json($this->request('GET', $url, null, $t['unlock'], $t['user'])));
        self::assertCount(1, array_filter($this->fakeCalls($t['repo']), fn (array $c): bool => $c['args'][0] === 'find'));
        $cached = (string) shell_exec('grep -rl ' . escapeshellarg('Plan') . ' ' . escapeshellarg(POLDER_TEST_TMP . '/cache') . ' 2>/dev/null');
        self::assertSame('', $cached, 'kein Dateiname im Klartext im Cache');

        // Download einer älteren Version über den vorhandenen Snapshot-Download
        $state = $this->fakeState($t['repo']);
        $state['files'] = [self::FILE => ['type' => 'file', 'size' => 3, 'content' => 'alt']];
        $this->writeFakeState($t['repo'], $state);
        $dl = $this->request('GET', '/devices/' . $t['device'] . '/snapshots/' . substr(self::sid('b'), 0, 8) . '/download?path=' . rawurlencode(self::FILE), null, $t['unlock'], $t['user']);
        self::assertSame('alt', (string) $dl->getBody());

        // neuer Snapshot ohne die Datei (gelöscht): Cache-Schlüssel ändert sich, Kennzeichnung „fehlt im neuesten Stand“
        $state = $this->fakeState($t['repo']);
        $state['snapshots'][] = self::snapshotJson(self::sid('7'), '2026-10-08T10:00:00Z');
        $this->writeFakeState($t['repo'], $state);
        $this->c->get(\Polder\Backup\BackupRepos::class)->enqueueRefresh($t['repo']);
        $this->runJobs(['backup.refresh']);
        $v = $this->json($this->request('GET', $url, null, $t['unlock'], $t['user']));
        self::assertCount(2, array_filter($this->fakeCalls($t['repo']), fn (array $c): bool => $c['args'][0] === 'find'));
        self::assertTrue($v['deletedInLatest']);
        self::assertSame('2026-10-08T10:00:00Z', $v['deletedSince']);
        self::assertSame(self::sid('7'), $v['latestSnapshotId']);
        self::assertFalse($v['versions'][0]['current']);
        self::assertCount(3, $v['versions']);
    }

    public function testAccessRules(): void
    {
        $t = $this->setUpDevice();
        $base = '/devices/' . $t['device'] . '/versions?path=';
        // ohne Freischaltung 403, auch vor der Prüfung des Pfads
        $this->assertError($this->request('GET', $base . rawurlencode(self::FILE), null, [], $t['user']), 403, 'backup_locked');
        $this->assertError($this->request('GET', $base . '..', null, [], $t['user']), 403, 'backup_locked');
        foreach (['', '/', 'relativ.txt', '/C/../geheim', rawurlencode("/C/a\nb")] as $bad) {
            $this->assertError($this->request('GET', $base . $bad, null, $t['unlock'], $t['user']), 400, 'bad_request');
        }
        $this->assertError($this->request('GET', '/devices/' . $t['device'] . '/versions', null, $t['unlock'], $t['user']), 400, 'bad_request');
        // Datei in keinem Stand bzw. Ordner statt Datei → 404
        $this->assertError($this->request('GET', $base . rawurlencode('/C/Users/Max/fehlt.txt'), null, $t['unlock'], $t['user']), 404, 'not_found');
        $state = $this->fakeState($t['repo']);
        $state['find'][] = ['snapshot' => self::sid('e'), 'matches' => [self::node('/C/Users', '2026-10-01T00:00:00Z', 0, 'dir')]];
        $this->writeFakeState($t['repo'], $state);
        $this->assertError($this->request('GET', $base . rawurlencode('/C/Users'), null, $t['unlock'], $t['user']), 404, 'not_found');

        // fremdes Gerät → 404 (auch freigeschaltet), Agent-Token → 403 (nur App/Web)
        $stranger = $this->login($this->createUser('active', 'b@example.org'));
        $this->setBackupPassword($stranger, 'fremdes-passwort-1');
        $su = ['X-Backup-Unlock' => $this->json($this->request('POST', '/backup/unlock', ['password' => 'fremdes-passwort-1'], [], $stranger))['unlockToken']];
        $this->assertError($this->request('GET', $base . rawurlencode(self::FILE), null, $su, $stranger), 404, 'not_found');
        $agentToken = (string) $this->pairAgent($t['user'], 'Zweiter PC')['token'];
        $this->assertError($this->request('GET', $base . rawurlencode(self::FILE), null, $t['unlock'], $agentToken), 403, 'forbidden');
        // Gerät ohne Repository → 404
        $empty = $this->pairAgent($t['user'], 'Neuer PC');
        $this->assertError($this->request('GET', '/devices/' . $empty['device'] . '/versions?path=' . rawurlencode(self::FILE), null, $t['unlock'], $t['user']), 404, 'not_found');
    }

    public function testGroupingAndPattern(): void
    {
        // ein Backslash (unter Linux ein gültiges Zeichen im Dateinamen) wird zu [\\]
        self::assertSame('/a/[*][?][[]x][\\\\]b', FileVersions::findPattern('/a/*?[x]\\b'));
        self::assertSame('/etc/hosts', FileVersions::findPattern('/etc/hosts'));
        $snaps = [['id' => 'a', 'time' => '2026-01-01 00:00:00+00'], ['id' => 'b', 'time' => '2026-01-02 00:00:00+00'], ['id' => 'c', 'time' => '2026-01-03 00:00:00+00']];
        // nur im ältesten vorhanden → gelöscht seit b
        $g = FileVersions::group($snaps, ['a' => ['mtime' => '2025-12-31T00:00:00Z', 'size' => 1]]);
        self::assertTrue($g['deletedInLatest']);
        self::assertSame('2026-01-02T00:00:00Z', $g['deletedSince']);
        self::assertCount(1, $g['versions']);
        // gleiche Größe, andere Änderungszeit → zwei Versionen; Größe allein ändert ebenso
        $g = FileVersions::group($snaps, [
            'a' => ['mtime' => '2025-12-31T00:00:00Z', 'size' => 1],
            'b' => ['mtime' => '2025-12-31T00:00:01Z', 'size' => 1],
            'c' => ['mtime' => '2025-12-31T00:00:01Z', 'size' => 2],
        ]);
        self::assertSame(['c', 'b', 'a'], array_column($g['versions'], 'snapshotId'));
        self::assertSame([true, false, false], array_column($g['versions'], 'current'));
        self::assertFalse($g['deletedInLatest']);
    }
}
