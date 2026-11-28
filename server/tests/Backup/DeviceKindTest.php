<?php

declare(strict_types=1);

namespace Polder\Tests\Backup;

/**
 * Geräteart aus dem Heartbeat (deviceKind): übernommen wird nur „server“ (einschränkend); Server → PC verlangt erneutes
 * Koppeln, weil ein PC die Backups anderer PCs lesen darf. Dazu: Sync-Paare mit ungewöhnlichen Pfaden lassen sich im
 * Web unverändert pausieren.
 */
final class DeviceKindTest extends BackupTestCase
{
    private const FOLDER = ['id' => '7f0c1d2e-0000-4000-8000-0000000000aa', 'localPath' => '/home/max/Sync',
                            'remoteFolderId' => '7f0c1d2e-0000-4000-8000-0000000000bb', 'paused' => false];

    /** @return array<string, mixed> */
    private function heartbeat(string $token, ?string $kind): array
    {
        $body = ['status' => ['state' => 'idle']] + ($kind === null ? [] : ['deviceKind' => $kind]);
        $res = $this->request('POST', '/agent/heartbeat', $body, [], $token);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        return $this->json($res);
    }

    public function testAgentMayOnlyDowngradeToServer(): void
    {
        $user = $this->login($this->createUser());
        $pc = $this->pairAgent($user, 'Linux-Kiste');
        self::assertSame(200, $this->request('PATCH', '/devices/' . $pc['device'], ['settings' => ['syncFolders' => [self::FOLDER]]], [], $pc['token'])->getStatusCode());
        $before = $this->json($this->request('GET', '/devices/' . $pc['device'], null, [], $user));

        // ohne bzw. mit „desktop“: keine Änderung
        self::assertSame($before['settingsVersion'], $this->heartbeat($pc['token'], null)['settingsVersion']);
        self::assertSame($before['settingsVersion'], $this->heartbeat($pc['token'], 'desktop')['settingsVersion']);
        $this->assertError($this->request('POST', '/agent/heartbeat', ['status' => ['state' => 'idle'], 'deviceKind' => 'phone'], [], $pc['token']), 422, 'validation_failed');

        // „server“: umgestellt, Sync-Ordner entfallen, übrige Einstellungen bleiben wie bisher wirksam
        $hb = $this->heartbeat($pc['token'], 'server');
        self::assertSame($before['settingsVersion'] + 1, $hb['settingsVersion']);
        $after = $this->json($this->request('GET', '/devices/' . $pc['device'], null, [], $user));
        self::assertSame('server', $after['kind']);
        self::assertSame([], $after['settings']['syncFolders']);
        self::assertFalse($after['settings']['databases']['enabled'], 'Voreinstellung des PCs bleibt (keine Dumps)');
        self::assertSame($before['settings']['retention'], $after['settings']['retention']);
        // erneut „server“: keine weitere Änderung
        self::assertSame($hb['settingsVersion'], $this->heartbeat($pc['token'], 'server')['settingsVersion']);

        // Server → PC nicht über das Agent-Token
        $this->heartbeat($pc['token'], 'desktop');
        self::assertSame('server', $this->db->value('SELECT kind FROM devices WHERE id = ?', [$pc['device']]));
        $this->assertError($this->request('PATCH', '/devices/' . $pc['device'], ['settings' => ['syncFolders' => [self::FOLDER]]], [], $pc['token']), 422, 'validation_failed');
    }

    /**
     * Erneutes Koppeln derselben Installation als PC stellt die Geräteart um (Gerät und Einstellungen bleiben).
     */
    public function testRepairAsDesktopSwitchesKind(): void
    {
        $user = $this->login($this->createUser());
        $install = '5d7c0a1e-1111-4111-8111-111111111111';
        $srv = $this->pairAgent($user, 'Kiste', 'server', $install);
        $again = $this->pairAgent($user, 'Kiste', 'desktop', $install);
        self::assertSame($srv['device'], $again['device']);
        self::assertSame('desktop', $this->db->value('SELECT kind FROM devices WHERE id = ?', [$srv['device']]));
    }

    /**
     * Das Web schickt bestehende Paare unverändert zurück: auch Pfade mit Leerzeichen am Ende oder solche, die sich nur in
     * Groß-/Kleinschreibung unterscheiden (Linux), lassen sich pausieren.
     */
    public function testWebPausesPairsWithUnusualPaths(): void
    {
        $user = $this->login($this->createUser());
        $pc = $this->pairAgent($user);
        $id = $pc['device'];
        $folders = [
            ['localPath' => '/home/max/Sync '] + self::FOLDER,
            ['id' => '7f0c1d2e-0000-4000-8000-0000000000cc', 'localPath' => '/home/max/projekte', 'remoteFolderId' => self::FOLDER['remoteFolderId'], 'paused' => false],
            ['id' => '7f0c1d2e-0000-4000-8000-0000000000dd', 'localPath' => '/home/max/Projekte', 'remoteFolderId' => self::FOLDER['remoteFolderId'], 'paused' => false],
        ];
        self::assertSame(200, $this->request('PATCH', "/devices/$id", ['settings' => ['syncFolders' => $folders]], [], $pc['token'])->getStatusCode());
        $settings = $this->json($this->request('GET', "/devices/$id", null, [], $user))['settings'];
        $settings['syncFolders'][0]['paused'] = true;
        $settings['syncFolders'][2]['paused'] = true;
        $res = $this->request('PATCH', "/devices/$id", ['settings' => $settings], [], $user);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $got = $this->json($res)['settings']['syncFolders'];
        self::assertSame(['/home/max/Sync ', '/home/max/projekte', '/home/max/Projekte'], array_column($got, 'localPath'));
        self::assertSame([true, false, true], array_column($got, 'paused'));
    }
}
