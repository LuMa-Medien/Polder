<?php

declare(strict_types=1);

namespace Polder\Tests\Backup;

/** Kopplung, Geräteliste (Agents + App-Sitzungen), Fremdzugriff. */
final class PairingTest extends BackupTestCase
{
    /**
     * Mit festgelegtem Backup-Passwort verlangt das Koppeln die Freischaltung: ein neues Gerät bekommt das Passwort
     * und darf die Backups der PCs lesen – eine gestohlene Sitzung allein soll das nicht können.
     */
    public function testApproveNeedsUnlockWhenPasswordSet(): void
    {
        $user = $this->login($this->createUser());
        $this->setBackupPassword($user);
        $p = $this->json($this->request('POST', '/devices/pair', ['name' => 'Fremd', 'platform' => 'linux', 'kind' => 'desktop']));
        $this->assertError($this->request('POST', '/devices/pair/approve', ['code' => $p['code']], [], $user), 403, 'backup_locked');
        $this->assertError($this->request('POST', '/devices/pair/approve', ['code' => $p['code']], ['X-Backup-Unlock' => 'lbu_' . str_repeat('A', 43)], $user), 403, 'backup_locked');
        self::assertSame(['state' => 'pending'], $this->json($this->request('POST', '/devices/pair/poll', ['pairingId' => $p['pairingId'], 'pollToken' => $p['pollToken']])));
        $res = $this->request('POST', '/devices/pair/approve', ['code' => $p['code']], $this->unlockHeaders($user), $user);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
    }

    public function testPairingFlowTokenOnlyOnce(): void
    {
        $uid = $this->createUser();
        $user = $this->login($uid, 'Galaxy S24');

        $res = $this->request('POST', '/devices/pair', ['name' => 'Arbeits-PC', 'platform' => 'windows', 'kind' => 'desktop', 'hostname' => 'DESKTOP-1']);
        self::assertSame(201, $res->getStatusCode());
        $p = $this->json($res);
        self::assertMatchesRegularExpression('/^[ABCDEFGHJKLMNPQRSTUVWXYZ23456789]{4}-[ABCDEFGHJKLMNPQRSTUVWXYZ23456789]{4}$/', $p['code']);
        self::assertSame('https://polder.example.org/#/devices/pair?code=' . $p['code'], $p['url']);
        self::assertNotEmpty($p['expiresAt']);
        // Poll-Token nur als Hash gespeichert
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM device_pairings WHERE poll_token_hash = ?', [$p['pollToken']]));

        $poll = ['pairingId' => $p['pairingId'], 'pollToken' => $p['pollToken']];
        self::assertSame(['state' => 'pending'], $this->json($this->request('POST', '/devices/pair/poll', $poll)));
        $this->assertError($this->request('POST', '/devices/pair/poll', ['pollToken' => 'falsch'] + $poll), 404, 'not_found');

        // Anzeige vor dem Bestätigen, Code ohne Bindestrich/klein geschrieben
        $info = $this->request('GET', '/devices/pair/' . strtolower(str_replace('-', '', $p['code'])), null, [], $user);
        self::assertSame(200, $info->getStatusCode());
        self::assertSame(['name' => 'Arbeits-PC', 'platform' => 'windows', 'kind' => 'desktop', 'hostname' => 'DESKTOP-1'], array_diff_key($this->json($info), ['expiresAt' => 1]));
        // ohne Anmeldung nicht
        $this->assertError($this->request('GET', '/devices/pair/' . $p['code']), 401, 'unauthorized');

        $res = $this->request('POST', '/devices/pair/approve', ['code' => $p['code']], [], $user);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $device = $this->json($res);
        self::assertSame('agent', $device['type']);
        self::assertSame(24, $device['settings']['intervalHours']);
        self::assertFalse($device['online']);
        // Code ist verbraucht
        $this->assertError($this->request('POST', '/devices/pair/approve', ['code' => $p['code']], [], $user), 404, 'not_found');

        $res = $this->request('POST', '/devices/pair/poll', $poll);
        $ok = $this->json($res);
        self::assertSame('approved', $ok['state']);
        self::assertSame($device['id'], $ok['deviceId']);
        self::assertSame($uid, $ok['user']['id']);
        self::assertMatchesRegularExpression('/^lmc_[A-Za-z0-9_-]{43}$/', $ok['token']);
        // einmalig
        $again = $this->request('POST', '/devices/pair/poll', $poll);
        self::assertSame(410, $again->getStatusCode());
        self::assertSame(['state' => 'expired'], $this->json($again));

        // Agent-Token ist eine normale Sitzung und am Gerät vermerkt
        $config = $this->request('GET', '/agent/config', null, [], $ok['token']);
        self::assertSame(200, $config->getStatusCode(), (string) $config->getBody());
        $cfg = $this->json($config);
        self::assertSame($device['id'], $cfg['device']['id']);
        self::assertNull($cfg['resticPassword']);
        self::assertSame(0, $cfg['secretVersion']);
        self::assertNull($cfg['repo']);
        self::assertContains('C:\\Windows', $cfg['defaults']['excludes']['windows']);
        self::assertContains('/proc', $cfg['defaults']['excludes']['linux']);
        // Normale Sitzungen dürfen /agent/* nicht
        $this->assertError($this->request('GET', '/agent/config', null, [], $user), 404, 'not_found');
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM audit_log WHERE event = 'device_paired'"));
    }

    public function testExpiredCodeAndPoll(): void
    {
        $user = $this->login($this->createUser());
        $p = $this->json($this->request('POST', '/devices/pair', ['name' => 'Server', 'platform' => 'linux', 'kind' => 'server']));
        $this->db->exec("UPDATE device_pairings SET expires_at = now() - interval '1 second'");
        $this->assertError($this->request('GET', '/devices/pair/' . $p['code'], null, [], $user), 404, 'not_found');
        $this->assertError($this->request('POST', '/devices/pair/approve', ['code' => $p['code']], [], $user), 404, 'not_found');
        $res = $this->request('POST', '/devices/pair/poll', ['pairingId' => $p['pairingId'], 'pollToken' => $p['pollToken']]);
        self::assertSame(410, $res->getStatusCode());

        // Nach der Bestätigung: Abholen nur innerhalb der Frist
        $p = $this->json($this->request('POST', '/devices/pair', ['name' => 'Server', 'platform' => 'linux', 'kind' => 'server']));
        self::assertSame(200, $this->request('POST', '/devices/pair/approve', ['code' => $p['code']], [], $user)->getStatusCode());
        $this->db->exec("UPDATE device_pairings SET expires_at = now() - interval '1 second' WHERE id = ?", [$p['pairingId']]);
        self::assertSame(410, $this->request('POST', '/devices/pair/poll', ['pairingId' => $p['pairingId'], 'pollToken' => $p['pollToken']])->getStatusCode());
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM devices WHERE session_id IS NOT NULL'));
    }

    public function testPairValidation(): void
    {
        $res = $this->request('POST', '/devices/pair', ['name' => '', 'platform' => 'android', 'kind' => 'phone', 'installationId' => 'x']);
        $this->assertError($res, 422, 'validation_failed');
        $fields = $this->json($res)['error']['fields'];
        self::assertSame(['name', 'platform', 'kind', 'installationId'], array_keys($fields));
    }

    public function testDeviceListMergesAgentsAndAppSessions(): void
    {
        $uid = $this->createUser();
        $phone = $this->c->get(\Polder\Auth\SessionService::class)->create($uid, 'Galaxy S24', 'SM-S921B', '1.4.0')['token'];
        $this->c->get(\Polder\Auth\SessionService::class)->create($uid, 'Browser (Chrome, Windows)', 'Chrome 141', 'web-1.0.0');
        $agent = $this->pairAgent($phone);
        $this->request('POST', '/agent/heartbeat', ['status' => ['state' => 'idle']], [], $agent['token']);

        $list = $this->json($this->request('GET', '/devices', null, [], $phone))['devices'];
        self::assertCount(3, $list);
        $byType = [];
        foreach ($list as $d) {
            $byType[$d['kind']] = $d;
        }
        self::assertSame('agent', $byType['desktop']['type']);
        self::assertTrue($byType['desktop']['online']);
        self::assertSame('app', $byType['phone']['type']);
        self::assertSame('android', $byType['phone']['platform']);
        self::assertTrue($byType['phone']['online']);
        self::assertNull($byType['phone']['settings']);
        self::assertSame('web', $byType['browser']['platform']);
        self::assertSame('app', $byType['browser']['type']);

        // offline nach 3 min ohne Heartbeat
        $this->db->exec("UPDATE devices SET last_seen_at = now() - interval '4 minutes'");
        self::assertFalse($this->json($this->request('GET', '/devices/' . $agent['device'], null, [], $phone))['online']);

        // App-Gerät abrufen und entfernen (= Sitzung widerrufen)
        $browserId = $byType['browser']['id'];
        self::assertSame('browser', $this->json($this->request('GET', "/devices/$browserId", null, [], $phone))['kind']);
        self::assertSame(204, $this->request('DELETE', "/devices/$browserId", null, [], $phone)->getStatusCode());
        self::assertCount(2, $this->json($this->request('GET', '/devices', null, [], $phone))['devices']);
    }

    public function testForeignDevicesAreNotFound(): void
    {
        $a = $this->login($this->createUser('active', 'a@example.org'));
        $b = $this->login($this->createUser('active', 'b@example.org'));
        $agent = $this->pairAgent($a);
        $id = $agent['device'];
        $this->assertError($this->request('GET', "/devices/$id", null, [], $b), 404, 'not_found');
        $this->assertError($this->request('PATCH', "/devices/$id", ['name' => 'X'], [], $b), 404, 'not_found');
        $this->assertError($this->request('DELETE', "/devices/$id", null, [], $b), 404, 'not_found');
        $this->assertError($this->request('POST', "/devices/$id/commands", ['type' => 'backup_now'], [], $b), 404, 'not_found');
        $this->assertError($this->request('GET', "/devices/$id/runs", null, [], $b), 404, 'not_found');
        $listB = $this->json($this->request('GET', '/devices', null, [], $b))['devices'];
        self::assertSame(['app'], array_values(array_unique(array_column($listB, 'type'))));
        self::assertNotContains($id, array_column($listB, 'id'));
        // Fremde Sitzung als „App-Gerät“
        $sessionA = (string) $this->db->value('SELECT id FROM sessions WHERE id NOT IN (SELECT session_id FROM devices WHERE session_id IS NOT NULL) ORDER BY created_at LIMIT 1');
        $this->assertError($this->request('GET', "/devices/$sessionA", null, [], $b), 404, 'not_found');
        $this->assertError($this->request('DELETE', "/devices/$sessionA", null, [], $b), 404, 'not_found');
        // Agent-Token von A erreicht Geräte von B nicht (und umgekehrt)
        $agentB = $this->pairAgent($b, 'PC von B');
        $this->assertError($this->request('GET', '/devices/' . $agentB['device'], null, [], $agent['token']), 404, 'not_found');
        $this->assertError($this->request('PATCH', '/devices/' . $agentB['device'], ['settings' => ['syncFolders' => []]], [], $agent['token']), 404, 'not_found');
    }

    public function testRePairingSameInstallationReusesDevice(): void
    {
        $user = $this->login($this->createUser());
        $inst = '11111111-2222-4333-8444-555555555555';
        $first = $this->pairAgent($user, 'PC', 'desktop', $inst);
        $second = $this->pairAgent($user, 'PC neu', 'desktop', $inst);
        self::assertSame($first['device'], $second['device']);
        // altes Token ist widerrufen, neues gilt
        $this->assertError($this->request('GET', '/agent/config', null, [], $first['token']), 401, 'unauthorized');
        self::assertSame('PC neu', $this->json($this->request('GET', '/agent/config', null, [], $second['token']))['device']['name']);
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM devices'));
    }

    public function testReplacingDeviceTakesOverRepo(): void
    {
        $user = $this->login($this->createUser());
        $this->setBackupPassword($user);
        $old = $this->pairAgent($user, 'Alter PC');
        $repoId = $this->createRepo($old['token']);
        $settings = $this->json($this->request('GET', '/devices/' . $old['device'], null, [], $user))['settings'];
        $settings['retention']['keepWithinDays'] = 30;
        self::assertSame(200, $this->request('PATCH', '/devices/' . $old['device'], ['settings' => $settings], [], $user)->getStatusCode());

        $new = $this->pairAgent($user, 'Neuer PC', 'desktop', null, $old['device']);
        self::assertNotSame($old['device'], $new['device']);
        $cfg = $this->json($this->request('GET', '/agent/config', null, [], $new['token']));
        self::assertSame($repoId, $cfg['repo']['id']);
        self::assertSame($new['device'], $cfg['repo']['username']);
        self::assertSame(30, $cfg['settings']['retention']['keepWithinDays']);
        self::assertSame('geheim-geheim-123', $cfg['resticPassword']);
        // altes Gerät widerrufen, sein Token ungültig
        $this->assertError($this->request('GET', '/agent/config', null, [], $old['token']), 401, 'unauthorized');
        $this->assertError($this->request('GET', '/devices/' . $old['device'], null, [], $user), 404, 'not_found');
    }
}
