<?php

declare(strict_types=1);

namespace Polder\Tests\Backup;

use Psr\Http\Message\ResponseInterface;

/** GET /internal/restic-auth: Matrix aus Gerät, Repository, Nutzer und Methode. */
final class ResticAuthTest extends BackupTestCase
{
    private const K = 'ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12';

    private function auth(?string $device, ?string $token, string $uri, string $method = 'GET', bool $headers = true): ResponseInterface
    {
        $h = [];
        if ($headers) {
            $h['X-Original-URI'] = $uri;
            $h['X-Original-Method'] = $method;
        }
        if ($device !== null && $token !== null) {
            $h['Authorization'] = 'Basic ' . base64_encode("$device:$token");
        }
        return $this->request('GET', '/internal/restic-auth', null, $h);
    }

    private function assertAuth(int $status, ResponseInterface $res): void
    {
        self::assertSame($status, $res->getStatusCode());
        self::assertSame('', (string) $res->getBody(), 'ohne Details');
        if ($status === 204) {
            self::assertSame('8101', $res->getHeaderLine('X-Polder-Restic-Port'));
        } else {
            self::assertSame('', $res->getHeaderLine('X-Polder-Restic-Port'));
        }
    }

    public function testMatrix(): void
    {
        $user = $this->login($this->createUser('active', 'a@example.org'));
        $this->setBackupPassword($user);
        $pc = $this->pairAgent($user, 'PC');
        $laptop = $this->pairAgent($user, 'Laptop');
        $own = $this->createRepo($pc['token']);
        $other = $this->createRepo($laptop['token']);

        $stranger = $this->login($this->createUser('active', 'b@example.org'));
        $this->setBackupPassword($stranger);
        $foreign = $this->pairAgent($stranger, 'Fremd');
        $foreignRepo = $this->createRepo($foreign['token']);

        [$d, $t] = [$pc['device'], $pc['token']];
        // eigenes Repository: lesen und schreiben (inkl. init), DELETE nur auf locks/
        $this->assertAuth(204, $this->auth($d, $t, "/restic/$own/config", 'HEAD'));
        $this->assertAuth(204, $this->auth($d, $t, "/restic/$own/config"));
        $this->assertAuth(204, $this->auth($d, $t, "/restic/$own/data/"));
        $this->assertAuth(204, $this->auth($d, $t, "/restic/$own/data/" . self::K));
        $this->assertAuth(204, $this->auth($d, $t, "/restic/$own/?create=true", 'POST'));
        $this->assertAuth(204, $this->auth($d, $t, "/restic/$own/config", 'POST'));
        foreach (['data', 'keys', 'locks', 'snapshots', 'index'] as $type) {
            $this->assertAuth(204, $this->auth($d, $t, "/restic/$own/$type/" . self::K, 'POST'));
        }
        $this->assertAuth(204, $this->auth($d, $t, "/restic/$own/locks/" . self::K, 'DELETE'));
        $this->assertAuth(403, $this->auth($d, $t, "/restic/$own/data/" . self::K, 'DELETE'));
        $this->assertAuth(403, $this->auth($d, $t, "/restic/$own/snapshots/" . self::K, 'DELETE'));
        $this->assertAuth(403, $this->auth($d, $t, "/restic/$own/", 'DELETE'));
        $this->assertAuth(403, $this->auth($d, $t, "/restic/$own/data/", 'POST'));
        $this->assertAuth(403, $this->auth($d, $t, "/restic/$own/config", 'PUT'));

        // anderes Repository desselben Nutzers: nur lesen
        $this->assertAuth(204, $this->auth($d, $t, "/restic/$other/config"));
        $this->assertAuth(204, $this->auth($d, $t, "/restic/$other/snapshots/", 'GET'));
        $this->assertAuth(403, $this->auth($d, $t, "/restic/$other/data/" . self::K, 'POST'));
        $this->assertAuth(403, $this->auth($d, $t, "/restic/$other/locks/" . self::K, 'DELETE'));
        $this->assertAuth(403, $this->auth($d, $t, "/restic/$other/?create=true", 'POST'));

        // fremder Nutzer: weder lesen noch schreiben; unbekanntes Repository ebenso
        $this->assertAuth(403, $this->auth($d, $t, "/restic/$foreignRepo/config"));
        $this->assertAuth(403, $this->auth($d, $t, "/restic/$foreignRepo/data/" . self::K, 'POST'));
        $this->assertAuth(403, $this->auth($d, $t, '/restic/00000000-0000-4000-8000-000000000000/config'));
        // Token passt nicht zur Geräte-ID (fremdes oder anderes eigenes Gerät)
        $this->assertAuth(401, $this->auth($foreign['device'], $t, "/restic/$own/config"));
        $this->assertAuth(401, $this->auth($laptop['device'], $t, "/restic/$own/config"));
        $this->assertAuth(401, $this->auth($d, $foreign['token'], "/restic/$own/config"));
        // App-Sitzung des Nutzers (kein Agent) gilt nicht
        $this->assertAuth(401, $this->auth($d, $user, "/restic/$own/config"));
        // Pfadtricks, Kodierungen, fremde Abfragen
        $this->assertAuth(403, $this->auth($d, $t, "/restic/$own/../$foreignRepo/config"));
        $this->assertAuth(403, $this->auth($d, $t, "/restic/$own/%2e%2e/$foreignRepo/config"));
        $this->assertAuth(403, $this->auth($d, $t, "/restic/$own//config"));
        $this->assertAuth(403, $this->auth($d, $t, "/restic/$own/config?x=1"));
        $this->assertAuth(403, $this->auth($d, $t, "/restic/$own/data/zz"));
        $this->assertAuth(403, $this->auth($d, $t, '/restic/'));
        // ohne nginx-Header bzw. ohne Anmeldung
        $this->assertAuth(403, $this->auth($d, $t, "/restic/$own/config", 'GET', false));
        $this->assertAuth(401, $this->auth(null, null, "/restic/$own/config"));
        $this->assertAuth(401, $this->request('GET', '/internal/restic-auth', null, [
            'X-Original-URI' => "/restic/$own/config", 'X-Original-Method' => 'GET', 'Authorization' => 'Bearer ' . $t,
        ]));

        // Gesperrter Nutzer, widerrufene Sitzung, entferntes Gerät
        $this->db->exec("UPDATE users SET status = 'blocked' WHERE email = 'a@example.org'");
        $this->assertAuth(401, $this->auth($d, $t, "/restic/$own/config"));
        $this->db->exec("UPDATE users SET status = 'active' WHERE email = 'a@example.org'");
        $this->assertAuth(204, $this->auth($d, $t, "/restic/$own/config"));
        self::assertSame(204, $this->request('DELETE', '/devices/' . $laptop['device'], null, [], $user)->getStatusCode());
        $this->assertAuth(401, $this->auth($laptop['device'], $laptop['token'], "/restic/$other/config"));
        // Repository des entfernten Geräts bleibt für andere Geräte lesbar …
        $this->assertAuth(204, $this->auth($d, $t, "/restic/$other/config"));
        // … bis es zum Löschen vorgemerkt ist
        $this->db->exec("UPDATE backup_repos SET state = 'deleting', delete_after = now() WHERE id = ?", [$other]);
        $this->assertAuth(403, $this->auth($d, $t, "/restic/$other/config"));
        $sessionId = (string) $this->db->value('SELECT session_id FROM devices WHERE id = ?', [$d]);
        // Agent-Sitzung im Web unter /sessions widerrufen = Gerät gesperrt
        self::assertSame(204, $this->request('DELETE', "/sessions/$sessionId", null, [], $user)->getStatusCode());
        $this->assertAuth(401, $this->auth($d, $t, "/restic/$own/config"));
        $this->assertError($this->request('GET', '/agent/config', null, [], $t), 401, 'unauthorized');
        self::assertFalse($this->json($this->request('GET', "/devices/$d", null, [], $user))['online']);
    }

    /**
     * Gestohlenes Agent-Token eines Servers: liest nur das eigene Repository – nicht die Backups (Datenbank-Dumps)
     * der anderen Server bzw. PCs; die Repositories von Servern liest auch kein PC. Von PC zu PC bleibt es lesbar.
     */
    public function testServersReadOnlyTheirOwnRepository(): void
    {
        $user = $this->login($this->createUser());
        $this->setBackupPassword($user);
        $web = $this->pairAgent($user, 'Webserver', 'server');
        $db = $this->pairAgent($user, 'DB-Server', 'server');
        $pc = $this->pairAgent($user, 'PC');
        $laptop = $this->pairAgent($user, 'Laptop');
        $webRepo = $this->createRepo($web['token']);
        $dbRepo = $this->createRepo($db['token']);
        $pcRepo = $this->createRepo($pc['token']);

        $this->assertAuth(204, $this->auth($web['device'], $web['token'], "/restic/$webRepo/config"));
        $this->assertAuth(204, $this->auth($web['device'], $web['token'], "/restic/$webRepo/snapshots/"));
        foreach (["/restic/$dbRepo/config", "/restic/$dbRepo/snapshots/", "/restic/$dbRepo/data/" . self::K, "/restic/$pcRepo/config"] as $uri) {
            $this->assertAuth(403, $this->auth($web['device'], $web['token'], $uri));
            $this->assertAuth(403, $this->auth($web['device'], $web['token'], $uri, 'HEAD'));
        }
        $this->assertAuth(403, $this->auth($pc['device'], $pc['token'], "/restic/$dbRepo/config"));
        $this->assertAuth(403, $this->auth($laptop['device'], $laptop['token'], "/restic/$webRepo/keys/"));
        // Wiederherstellen vom alten PC
        $this->assertAuth(204, $this->auth($laptop['device'], $laptop['token'], "/restic/$pcRepo/config"));
        $this->assertAuth(204, $this->auth($laptop['device'], $laptop['token'], "/restic/$pcRepo/data/" . self::K));
        // Ein neuer Server, der den alten ersetzt, übernimmt dessen Repository als eigenes
        $new = $this->pairAgent($user, 'DB-Server neu', 'server', null, $db['device']);
        $this->assertAuth(204, $this->auth($new['device'], $new['token'], "/restic/$dbRepo/config"));
        // … schreibt aber erst nach der Bestätigung seiner Einstellungen (neues Gerät, Pfade nicht übernommen)
        $this->assertAuth(403, $this->auth($new['device'], $new['token'], "/restic/$dbRepo/data/" . self::K, 'POST'));
        self::assertSame(200, $this->request('POST', '/devices/' . $new['device'] . '/confirm-backup', null, [], $user)->getStatusCode());
        $this->assertAuth(204, $this->auth($new['device'], $new['token'], "/restic/$dbRepo/data/" . self::K, 'POST'));
    }

    public function testTouchesSessionAtMostOncePerMinute(): void
    {
        $user = $this->login($this->createUser());
        $this->setBackupPassword($user);
        $pc = $this->pairAgent($user);
        $repo = $this->createRepo($pc['token']);
        $this->db->exec("UPDATE sessions SET last_used_at = now() - interval '2 minutes', expires_at = now() + interval '1 day' WHERE id = (SELECT session_id FROM devices)");
        $this->assertAuth(204, $this->auth($pc['device'], $pc['token'], "/restic/$repo/config"));
        $row = $this->db->one('SELECT last_used_at > now() - interval \'5 seconds\' AS fresh, expires_at > now() + interval \'170 days\' AS extended FROM sessions WHERE id = (SELECT session_id FROM devices)');
        self::assertTrue($row['fresh']);
        self::assertTrue($row['extended']);
    }
}
