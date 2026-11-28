<?php

declare(strict_types=1);

namespace Polder\Tests\Backup;

use Polder\Maintenance\MaintenanceCleanupHandler;

/** Ordnerauswahl: Anfrage im Web → Heartbeat → Antwort des Agents; Zugriff, Verfall, Prüfung, excludePaths. */
final class DeviceBrowseTest extends BackupTestCase
{
    private const HB = ['status' => ['state' => 'idle', 'progress' => null, 'message' => null], 'agentVersion' => '1.1.0', 'osVersion' => 'Windows 11'];

    /** @return array<string, mixed> */
    private function heartbeat(string $agentToken): array
    {
        $res = $this->request('POST', '/agent/heartbeat', self::HB, [], $agentToken);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        return $this->json($res);
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function entry(string $name, string $path, array $extra = []): array
    {
        return array_merge(['name' => $name, 'path' => $path, 'type' => 'dir', 'hasChildren' => true, 'defaultExcluded' => false, 'excludeReason' => null], $extra);
    }

    public function testBrowseFlow(): void
    {
        $user = $this->login($this->createUser());
        $pc = $this->pairAgent($user);
        $id = $pc['device'];
        $hb = $this->heartbeat($pc['token']);
        self::assertSame(20, $hb['nextHeartbeatSeconds']);
        self::assertSame([], $hb['browseRequests']);

        $res = $this->request('POST', "/devices/$id/browse", ['path' => ''], [], $user);
        self::assertSame(202, $res->getStatusCode(), (string) $res->getBody());
        $start = $this->json($res);
        self::assertSame(['requestId', 'state'], array_keys($start));
        self::assertSame('pending', $start['state']);
        $rid = $start['requestId'];
        self::assertSame(['state' => 'pending', 'path' => '', 'entries' => [], 'truncated' => false, 'error' => null],
            $this->json($this->request('GET', "/devices/$id/browse/$rid", null, [], $user)));

        // Abholen mit dem Heartbeat; bleibt bis zur Antwort in der Liste, Takt 1 s
        $hb = $this->heartbeat($pc['token']);
        self::assertSame([['id' => $rid, 'path' => '']], $hb['browseRequests']);
        self::assertSame(1, $hb['nextHeartbeatSeconds']);
        self::assertCount(1, $this->heartbeat($pc['token'])['browseRequests']);
        self::assertNotNull($this->db->value('SELECT delivered_at FROM device_browse_requests WHERE id = ?', [$rid]));

        $entries = [
            ['type' => 'drive', 'excludeReason' => null, 'name' => 'C:', 'path' => 'C:\\', 'defaultExcluded' => false, 'hasChildren' => true],
            self::entry('Windows', 'C:\\Windows', ['defaultExcluded' => true, 'excludeReason' => 'system']),
            // ohne Grund ausgeschlossen → other; Grund ohne Ausschluss entfällt
            self::entry('Speicher', 'D:\\Speicher', ['type' => 'mount', 'defaultExcluded' => true, 'hasChildren' => false]),
            self::entry('Daten', 'D:\\Daten', ['excludeReason' => 'cache']),
        ];
        self::assertSame(204, $this->request('POST', "/agent/browse/$rid", ['entries' => $entries, 'error' => null], [], $pc['token'])->getStatusCode());
        $r = $this->json($this->request('GET', "/devices/$id/browse/$rid", null, [], $user));
        self::assertSame('done', $r['state']);
        self::assertFalse($r['truncated']);
        self::assertNull($r['error']);
        self::assertSame([
            self::entry('C:', 'C:\\', ['type' => 'drive']),
            self::entry('Windows', 'C:\\Windows', ['defaultExcluded' => true, 'excludeReason' => 'system']),
            self::entry('Speicher', 'D:\\Speicher', ['type' => 'mount', 'defaultExcluded' => true, 'hasChildren' => false, 'excludeReason' => 'other']),
            self::entry('Daten', 'D:\\Daten'),
        ], $r['entries']);
        foreach ($r['entries'] as $e) {
            self::assertSame(['name', 'path', 'type', 'hasChildren', 'defaultExcluded', 'excludeReason'], array_keys($e));
        }
        // beantwortet: nicht mehr im Heartbeat, Takt bleibt kurz (es wird gerade geblättert)
        $hb = $this->heartbeat($pc['token']);
        self::assertSame([], $hb['browseRequests']);
        self::assertSame(1, $hb['nextHeartbeatSeconds']);
        // Wiederholung der Antwort (Verbindungsabbruch) → 204, Ergebnis bleibt
        self::assertSame(204, $this->request('POST', "/agent/browse/$rid", ['entries' => [], 'error' => 'anders'], [], $pc['token'])->getStatusCode());
        self::assertSame('done', $this->json($this->request('GET', "/devices/$id/browse/$rid", null, [], $user))['state']);

        // Fehler des Agents (Zugriff verweigert)
        $rid2 = $this->json($this->request('POST', "/devices/$id/browse", ['path' => 'C:\\System Volume Information'], [], $user))['requestId'];
        self::assertSame(204, $this->request('POST', "/agent/browse/$rid2", ['entries' => [], 'error' => 'Zugriff verweigert'], [], $pc['token'])->getStatusCode());
        self::assertSame(['state' => 'error', 'path' => 'C:\\System Volume Information', 'entries' => [], 'truncated' => false, 'error' => 'Zugriff verweigert'],
            $this->json($this->request('GET', "/devices/$id/browse/$rid2", null, [], $user)));
        // path fehlt = Wurzeln; Unix-Pfad
        self::assertSame(202, $this->request('POST', "/devices/$id/browse", [], [], $user)->getStatusCode());
        self::assertSame(202, $this->request('POST', "/devices/$id/browse", ['path' => '/mnt/storagebox'], [], $user)->getStatusCode());
        self::assertSame(['', '/mnt/storagebox'], array_column($this->heartbeat($pc['token'])['browseRequests'], 'path'));
    }

    public function testAccess(): void
    {
        $user = $this->login($this->createUser());
        $pc = $this->pairAgent($user, 'PC');
        $other = $this->pairAgent($user, 'Laptop');
        $id = $pc['device'];

        // ohne Heartbeat offline
        $this->assertError($this->request('POST', "/devices/$id/browse", ['path' => ''], [], $user), 409, 'device_offline');
        $this->heartbeat($pc['token']);
        $this->heartbeat($other['token']);
        $this->db->exec("UPDATE devices SET last_seen_at = now() - interval '4 minutes' WHERE id = ?", [$id]);
        $this->assertError($this->request('POST', "/devices/$id/browse", ['path' => ''], [], $user), 409, 'device_offline');
        $this->heartbeat($pc['token']);

        // Agent-Token: weder für andere Geräte noch für sich selbst anfragen oder Ergebnisse lesen
        foreach ([$id, $other['device']] as $d) {
            $this->assertError($this->request('POST', "/devices/$d/browse", ['path' => ''], [], $pc['token']), 403, 'forbidden');
        }
        $rid = $this->json($this->request('POST', "/devices/$id/browse", ['path' => '/home'], [], $user))['requestId'];
        $this->assertError($this->request('GET', "/devices/$id/browse/$rid", null, [], $pc['token']), 403, 'forbidden');
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM device_browse_requests'));

        // Antwort nur vom Gerät, dem die Anfrage gehört; Nutzer-Sitzungen haben keinen Zugang zu /agent
        $this->assertError($this->request('POST', "/agent/browse/$rid", ['entries' => [], 'error' => null], [], $other['token']), 404, 'not_found');
        $this->assertError($this->request('POST', "/agent/browse/$rid", ['entries' => [], 'error' => null], [], $user), 404, 'not_found');
        self::assertSame([], $this->heartbeat($other['token'])['browseRequests']);
        self::assertSame('pending', $this->db->value('SELECT state FROM device_browse_requests WHERE id = ?', [$rid]));
        // Ergebnis nur über das richtige Gerät
        $this->assertError($this->request('GET', '/devices/' . $other['device'] . "/browse/$rid", null, [], $user), 404, 'not_found');
        $this->assertError($this->request('GET', "/devices/$id/browse/" . '7f0c1d2e-0000-4000-8000-000000000001', null, [], $user), 404, 'not_found');

        // fremder Nutzer: 404 (nicht 409/403)
        $stranger = $this->login($this->createUser('active', 'fremd@example.org'));
        $this->assertError($this->request('POST', "/devices/$id/browse", ['path' => ''], [], $stranger), 404, 'not_found');
        $this->assertError($this->request('GET', "/devices/$id/browse/$rid", null, [], $stranger), 404, 'not_found');

        // App-/Browser-Sitzung als „Gerät“ und entferntes Gerät: 404
        $sessionId = $this->db->value('SELECT id FROM sessions WHERE user_id = (SELECT user_id FROM devices WHERE id = ?) AND NOT EXISTS (SELECT 1 FROM devices d WHERE d.session_id = sessions.id) LIMIT 1', [$id]);
        $this->assertError($this->request('POST', "/devices/$sessionId/browse", ['path' => ''], [], $user), 404, 'not_found');
        self::assertSame(204, $this->request('DELETE', "/devices/$id", null, [], $user)->getStatusCode());
        $this->assertError($this->request('POST', "/devices/$id/browse", ['path' => ''], [], $user), 404, 'not_found');
        $this->assertError($this->request('GET', "/devices/$id/browse/$rid", null, [], $user), 404, 'not_found');
        // widerrufenes Token kann nicht mehr antworten
        $this->assertError($this->request('POST', "/agent/browse/$rid", ['entries' => [], 'error' => null], [], $pc['token']), 401, 'unauthorized');
    }

    public function testExpiryRateLimitAndCleanup(): void
    {
        $user = $this->login($this->createUser());
        $pc = $this->pairAgent($user);
        $id = $pc['device'];
        $this->heartbeat($pc['token']);

        $rids = [];
        for ($i = 0; $i < 10; $i++) {
            $res = $this->request('POST', "/devices/$id/browse", ['path' => "/home/n$i"], [], $user);
            self::assertSame(202, $res->getStatusCode(), (string) $res->getBody());
            $rids[] = $this->json($res)['requestId'];
        }
        $res = $this->request('POST', "/devices/$id/browse", ['path' => '/home'], [], $user);
        $this->assertError($res, 429, 'rate_limited');
        self::assertNotSame('', $res->getHeaderLine('Retry-After'));
        // eine Antwort gibt einen Platz frei
        self::assertSame(204, $this->request('POST', "/agent/browse/{$rids[0]}", ['entries' => []], [], $pc['token'])->getStatusCode());
        self::assertSame(202, $this->request('POST', "/devices/$id/browse", ['path' => '/home'], [], $user)->getStatusCode());
        $this->assertError($this->request('POST', "/devices/$id/browse", ['path' => '/home'], [], $user), 429, 'rate_limited');

        // Verfall nach 2 min: expired, nicht mehr im Heartbeat, Antwort zu spät → 404, zählt nicht mehr
        $this->db->exec("UPDATE device_browse_requests SET expires_at = now() - interval '1 second', created_at = now() - interval '3 minutes'");
        $r = $this->json($this->request('GET', "/devices/$id/browse/{$rids[1]}", null, [], $user));
        self::assertSame('expired', $r['state']);
        self::assertSame([], $r['entries']);
        self::assertNotNull($r['error']);
        self::assertSame('done', $this->json($this->request('GET', "/devices/$id/browse/{$rids[0]}", null, [], $user))['state']);
        $hb = $this->heartbeat($pc['token']);
        self::assertSame([], $hb['browseRequests']);
        self::assertSame(20, $hb['nextHeartbeatSeconds']);
        $this->assertError($this->request('POST', "/agent/browse/{$rids[1]}", ['entries' => []], [], $pc['token']), 404, 'not_found');
        self::assertSame(202, $this->request('POST', "/devices/$id/browse", ['path' => '/'], [], $user)->getStatusCode());

        // nach 10 min nicht mehr sichtbar, die Wartung löscht die Zeilen
        $this->db->exec("UPDATE device_browse_requests SET created_at = now() - interval '11 minutes', answered_at = CASE WHEN answered_at IS NULL THEN NULL ELSE now() - interval '11 minutes' END
                         WHERE id = ANY(?::uuid[])", ['{' . implode(',', $rids) . '}']);
        $this->assertError($this->request('GET', "/devices/$id/browse/{$rids[0]}", null, [], $user), 404, 'not_found');
        $this->assertError($this->request('GET', "/devices/$id/browse/{$rids[1]}", null, [], $user), 404, 'not_found');
        self::assertSame(12, (int) $this->db->value('SELECT count(*) FROM device_browse_requests'));
        $this->c->get(MaintenanceCleanupHandler::class)->handle([]);
        self::assertSame(2, (int) $this->db->value('SELECT count(*) FROM device_browse_requests'));
        // Gerät gelöscht → Anfragen mit weg
        $this->db->exec('DELETE FROM devices WHERE id = ?', [$id]);
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM device_browse_requests'));
    }

    public function testValidation(): void
    {
        $user = $this->login($this->createUser());
        $pc = $this->pairAgent($user);
        $id = $pc['device'];
        $this->heartbeat($pc['token']);

        foreach (['relativ/pfad', 42, "C:\\a\nb", str_repeat('/a', 2049)] as $bad) {
            $res = $this->request('POST', "/devices/$id/browse", ['path' => $bad], [], $user);
            $this->assertError($res, 422, 'validation_failed');
            self::assertArrayHasKey('path', $this->json($res)['error']['fields']);
        }
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM device_browse_requests'));

        $rid = $this->json($this->request('POST', "/devices/$id/browse", ['path' => '/'], [], $user))['requestId'];
        $bad = [
            self::entry('', '/leer'),
            self::entry('ok', 'relativ'),
            self::entry('x', '/x', ['type' => 'file']),
            self::entry('y', '/y', ['hasChildren' => 'ja']),
            self::entry('z', '/z', ['excludeReason' => 'egal', 'defaultExcluded' => true]),
            self::entry("a\tb", '/ab'),
            self::entry(str_repeat('n', 256), '/lang'),
            self::entry('extra', '/extra', ['size' => 1]),
            'kein Objekt',
        ];
        $res = $this->request('POST', "/agent/browse/$rid", ['entries' => $bad, 'error' => null], [], $pc['token']);
        $this->assertError($res, 422, 'validation_failed');
        $fields = $this->json($res)['error']['fields'];
        foreach (['entries.0.name', 'entries.1.path', 'entries.2.type', 'entries.3.hasChildren', 'entries.4.excludeReason', 'entries.5.name',
                  'entries.6.name', 'entries.7.size', 'entries.8'] as $f) {
            self::assertArrayHasKey($f, $fields, json_encode($fields, JSON_THROW_ON_ERROR));
        }
        $this->assertError($this->request('POST', "/agent/browse/$rid", ['entries' => 'x'], [], $pc['token']), 422, 'validation_failed');
        $this->assertError($this->request('POST', "/agent/browse/$rid", ['entries' => [], 'error' => str_repeat('e', 1001)], [], $pc['token']), 422, 'validation_failed');
        $this->assertError($this->request('POST', "/agent/browse/$rid", ['entries' => [], 'truncated' => 'ja'], [], $pc['token']), 422, 'validation_failed');
        self::assertSame('pending', $this->db->value('SELECT state FROM device_browse_requests WHERE id = ?', [$rid]));
        // 255 Zeichen (auch mehrbyteig) sind erlaubt
        $name = str_repeat('ä', 255);
        self::assertSame(204, $this->request('POST', "/agent/browse/$rid", ['entries' => [self::entry($name, "/$name")], 'truncated' => true], [], $pc['token'])->getStatusCode());
        $r = $this->json($this->request('GET', "/devices/$id/browse/$rid", null, [], $user));
        self::assertTrue($r['truncated'], 'vom Agent gemeldet');
        self::assertSame($name, $r['entries'][0]['name']);

        // mehr als 5000 Einträge werden gekürzt
        $rid = $this->json($this->request('POST', "/devices/$id/browse", ['path' => '/srv'], [], $user))['requestId'];
        $many = [];
        for ($i = 0; $i < 5003; $i++) {
            $many[] = ['name' => "d$i", 'path' => "/srv/d$i", 'type' => 'dir', 'hasChildren' => false, 'defaultExcluded' => false, 'excludeReason' => null];
        }
        self::assertSame(204, $this->request('POST', "/agent/browse/$rid", ['entries' => $many, 'error' => null], [], $pc['token'])->getStatusCode());
        $r = $this->json($this->request('GET', "/devices/$id/browse/$rid", null, [], $user));
        self::assertSame('done', $r['state']);
        self::assertTrue($r['truncated']);
        self::assertCount(5000, $r['entries']);
        self::assertSame('/srv/d4999', $r['entries'][4999]['path']);
    }

    public function testExcludePathsSetting(): void
    {
        $user = $this->login($this->createUser());
        $pc = $this->pairAgent($user);
        $id = $pc['device'];
        $d = $this->json($this->request('GET', "/devices/$id", null, [], $user));
        self::assertSame([], $d['settings']['excludePaths']);
        $keys = array_keys($d['settings']);
        self::assertSame('excludePaths', $keys[array_search('excludePatterns', $keys, true) + 1]);
        self::assertSame([], $this->json($this->request('GET', '/agent/config', null, [], $pc['token']))['settings']['excludePaths']);

        $s = $d['settings'];
        $s['scope'] = 'computer';
        $s['includePaths'] = ['C:\\Windows\\Fonts'];
        $s['excludePaths'] = ['C:\\Users\\Max\\Videos', '/home/max/.cache', '\\\\nas\\freigabe\\alt', 'C:\\Users\\Max\\Videos'];
        $res = $this->request('PATCH', "/devices/$id", ['settings' => $s], [], $user);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $d = $this->json($res);
        self::assertSame(['C:\\Users\\Max\\Videos', '/home/max/.cache', '\\\\nas\\freigabe\\alt'], $d['settings']['excludePaths'], 'Doppelte entfernt');
        self::assertSame(2, $d['settingsVersion']);

        // ohne Feld (ältere Clients): Auswahl bleibt erhalten
        unset($s['excludePaths']);
        $s['intervalHours'] = 6;
        $d = $this->json($this->request('PATCH', "/devices/$id", ['settings' => $s], [], $user));
        self::assertSame(6, $d['settings']['intervalHours']);
        self::assertSame(['C:\\Users\\Max\\Videos', '/home/max/.cache', '\\\\nas\\freigabe\\alt'], $d['settings']['excludePaths']);
        // leere Liste löscht
        $s['excludePaths'] = [];
        self::assertSame([], $this->json($this->request('PATCH', "/devices/$id", ['settings' => $s], [], $user))['settings']['excludePaths']);

        // gleiche Pfadprüfung wie includePaths, höchstens 500
        $s['excludePaths'] = ['relativ', '/ok', 7];
        $res = $this->request('PATCH', "/devices/$id", ['settings' => $s], [], $user);
        $this->assertError($res, 422, 'validation_failed');
        $fields = $this->json($res)['error']['fields'];
        self::assertArrayHasKey('settings.excludePaths.0', $fields);
        self::assertArrayHasKey('settings.excludePaths.2', $fields);
        $s['excludePaths'] = 'C:\\x';
        self::assertArrayHasKey('settings.excludePaths', $this->json($this->request('PATCH', "/devices/$id", ['settings' => $s], [], $user))['error']['fields']);
        $s['excludePaths'] = array_map(fn (int $i): string => "/daten/$i", range(1, 500));
        self::assertSame(200, $this->request('PATCH', "/devices/$id", ['settings' => $s], [], $user)->getStatusCode());
        $s['excludePaths'][] = '/daten/501';
        self::assertArrayHasKey('settings.excludePaths', $this->json($this->request('PATCH', "/devices/$id", ['settings' => $s], [], $user))['error']['fields']);

        // gespeicherte Einstellungen ohne excludePaths (vor der Ordnerauswahl) → []
        $this->db->exec("UPDATE devices SET settings = settings - 'excludePaths' WHERE id = ?", [$id]);
        self::assertSame([], $this->json($this->request('GET', "/devices/$id", null, [], $user))['settings']['excludePaths']);
        // Agent-Token (nur syncFolders) lässt excludePaths unberührt
        $s['excludePaths'] = ['/daten/1'];
        $this->request('PATCH', "/devices/$id", ['settings' => $s], [], $user);
        $res = $this->request('PATCH', "/devices/$id", ['settings' => ['syncFolders' => [], 'excludePaths' => []]], [], $pc['token']);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame(['/daten/1'], $this->json($res)['settings']['excludePaths']);
    }
}
