<?php

declare(strict_types=1);

namespace Polder\Tests\Backup;

use Polder\Metrics\ServerOrder;

/**
 * Anordnung der Server im Dashboard (PUT/DELETE /dashboard/server-order): Prüfung, nur eigene aktive Geräte,
 * Reihenfolge in GET /dashboard und GET /display/dashboard, neue Geräte hinten (alphabetisch), entfernte fallen
 * heraus, ausgeblendete PCs behalten ihren Platz, Ersatzgerät übernimmt den Platz, Displays nur lesend.
 */
final class DashboardServerOrderTest extends BackupTestCase
{
    /** @return array<string, mixed> */
    private function dashboard(string $userToken, string $query = ''): array
    {
        $res = $this->request('GET', '/dashboard' . $query, null, [], $userToken);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        return $this->json($res);
    }

    /** @return list<string> */
    private function names(string $userToken, string $query = ''): array
    {
        return array_column(array_column($this->dashboard($userToken, $query)['servers'], 'device'), 'name');
    }

    /**
     * @param list<string> $ids
     * @return list<string>
     */
    private function put(string $userToken, array $ids): array
    {
        $res = $this->request('PUT', '/dashboard/server-order', ['deviceIds' => $ids], [], $userToken);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        return $this->json($res)['deviceIds'];
    }

    /** @return array<string, string> Name → Geräte-ID */
    private function pairServers(string $userToken, string ...$names): array
    {
        $out = [];
        foreach ($names as $n) {
            $out[$n] = $this->pairAgent($userToken, $n, 'server')['device'];
        }
        return $out;
    }

    public function testOrderIsAppliedToDashboardAndDisplay(): void
    {
        $user = $this->login($this->createUser());
        $ids = $this->pairServers($user, 'Polder', 'Acme App', 'Acme Maps', 'Acme Files');
        $dash = $this->dashboard($user);
        self::assertSame('name', $dash['serverOrder']);
        self::assertSame(['Acme App', 'Acme Files', 'Acme Maps', 'Polder'], array_column(array_column($dash['servers'], 'device'), 'name'));

        $want = [$ids['Polder'], $ids['Acme Maps'], $ids['Acme App'], $ids['Acme Files']];
        self::assertSame($want, $this->put($user, array_map('strtoupper', $want)), 'IDs ohne Rücksicht auf Groß-/Kleinschreibung');
        $dash = $this->dashboard($user);
        self::assertSame('custom', $dash['serverOrder']);
        self::assertSame(['Polder', 'Acme Maps', 'Acme App', 'Acme Files'], array_column(array_column($dash['servers'], 'device'), 'name'));
        self::assertSame([0, 1, 2, 3], array_map('intval', array_column($this->db->all('SELECT position FROM dashboard_server_order ORDER BY position'), 'position')));

        // Display-Link desselben Nutzers: gleiche Reihenfolge, ohne IDs und ohne serverOrder (Positivliste)
        $res = $this->request('POST', '/dashboard/displays', ['label' => 'Büro'], [], $user);
        self::assertSame(201, $res->getStatusCode());
        $token = (string) $this->json($res)['token'];
        $disp = $this->json($this->request('GET', '/display/dashboard', null, ['X-Display-Token' => $token]));
        self::assertSame(['Polder', 'Acme Maps', 'Acme App', 'Acme Files'], array_column(array_column($disp['servers'], 'device'), 'name'));
        self::assertArrayNotHasKey('serverOrder', $disp);

        // Display ist nur lesend: kein Schreiben über den Display-Zugang
        $this->assertError($this->request('PUT', '/display/dashboard', ['deviceIds' => []], ['X-Display-Token' => $token]), 405, 'method_not_allowed');
        $this->assertError($this->request('PUT', '/dashboard/server-order', ['deviceIds' => [$ids['Polder']]], ['X-Display-Token' => $token]), 401, 'unauthorized');

        // zurücksetzen: wieder alphabetisch
        self::assertSame(204, $this->request('DELETE', '/dashboard/server-order', null, [], $user)->getStatusCode());
        self::assertSame(['Acme App', 'Acme Files', 'Acme Maps', 'Polder'], $this->names($user));
        self::assertSame('name', $this->dashboard($user)['serverOrder']);
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM dashboard_server_order'));
    }

    public function testNewDevicesAreAppendedAndRemovedOnesDropOut(): void
    {
        $user = $this->login($this->createUser());
        $ids = $this->pairServers($user, 'Delta', 'Alpha', 'Charlie');
        $this->put($user, [$ids['Charlie'], $ids['Delta'], $ids['Alpha']]);

        // neu gekoppelt: hinter den angeordneten, untereinander alphabetisch
        $ids += $this->pairServers($user, 'Zulu', 'Bravo');
        self::assertSame(['Charlie', 'Delta', 'Alpha', 'Bravo', 'Zulu'], $this->names($user));

        // Gerät entfernen (widerrufen): fällt heraus, die anderen behalten ihre Reihenfolge
        self::assertSame(204, $this->request('DELETE', '/devices/' . $ids['Delta'], null, [], $user)->getStatusCode());
        self::assertSame(['Charlie', 'Alpha', 'Bravo', 'Zulu'], $this->names($user));
        // beim nächsten Speichern verschwindet seine Zeile
        self::assertSame([$ids['Zulu'], $ids['Charlie'], $ids['Alpha']], $this->put($user, [$ids['Zulu'], $ids['Charlie'], $ids['Alpha']]));
        self::assertSame(['Zulu', 'Charlie', 'Alpha', 'Bravo'], $this->names($user));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM dashboard_server_order WHERE device_id = ?', [$ids['Delta']]));

        // gelöschtes Gerät: Zeile entfällt (ON DELETE CASCADE)
        $this->db->exec('DELETE FROM devices WHERE id = ?', [$ids['Zulu']]);
        self::assertSame(['Charlie', 'Alpha', 'Bravo'], $this->names($user));
        self::assertSame(2, (int) $this->db->value('SELECT count(*) FROM dashboard_server_order'));
    }

    public function testHiddenDesktopsKeepTheirPlace(): void
    {
        $user = $this->login($this->createUser());
        $s = $this->pairServers($user, 'Server A', 'Server B');
        $pc = $this->pairAgent($user, 'Büro-PC', 'desktop')['device'];
        // mit „PCs anzeigen“ angeordnet: PC zwischen den Servern
        $this->put($user, [$s['Server B'], $pc, $s['Server A']]);
        self::assertSame(['Server B', 'Büro-PC', 'Server A'], $this->names($user, '?includeDesktops=true'));
        self::assertSame(['Server B', 'Server A'], $this->names($user));

        // ohne PCs umsortiert: Der PC behält seinen Platz
        self::assertSame([$s['Server A'], $pc, $s['Server B']], $this->put($user, [$s['Server A'], $s['Server B']]));
        self::assertSame(['Server A', 'Server B'], $this->names($user));
        self::assertSame(['Server A', 'Büro-PC', 'Server B'], $this->names($user, '?includeDesktops=true'));
    }

    public function testValidationAndOwnership(): void
    {
        $userId = $this->createUser();
        $user = $this->login($userId);
        $ids = $this->pairServers($user, 'Eins', 'Zwei');
        $other = $this->login($this->createUser('active', 'other@example.org'));
        $foreign = $this->pairServers($other, 'Fremd')['Fremd'];

        $bad = [
            [], // deviceIds fehlt
            ['deviceIds' => 'abc'],
            ['deviceIds' => ['kein-uuid']],
            ['deviceIds' => [123]],
            ['deviceIds' => ['a' => $ids['Eins']]],
            ['deviceIds' => [$ids['Eins'], $ids['Zwei'], strtoupper($ids['Eins'])]],
            ['deviceIds' => array_fill(0, ServerOrder::MAX_ITEMS + 1, $ids['Eins'])],
        ];
        foreach ($bad as $i => $body) {
            $this->assertError($this->request('PUT', '/dashboard/server-order', $body, [], $user), 422, 'validation_failed');
            self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM dashboard_server_order'), "Fall $i");
        }

        // fremde und unbekannte Geräte werden übergangen (nie gespeichert)
        $saved = $this->put($user, [$foreign, $ids['Zwei'], '00000000-0000-4000-8000-000000000000', $ids['Eins']]);
        self::assertSame([$ids['Zwei'], $ids['Eins']], $saved);
        self::assertSame([$ids['Zwei'], $ids['Eins']], array_column($this->db->all('SELECT device_id FROM dashboard_server_order WHERE user_id = ? ORDER BY position', [$userId]), 'device_id'));
        self::assertSame(['Zwei', 'Eins'], $this->names($user));
        self::assertSame([], $this->put($other, []), 'leere Liste ist gültig');
        self::assertSame(['Fremd'], $this->names($other), 'der andere Nutzer ist nicht betroffen');

        // ohne Anmeldung 401, mit Agent-Token 403
        $this->assertError($this->request('PUT', '/dashboard/server-order', ['deviceIds' => []]), 401, 'unauthorized');
        $agent = $this->pairAgent($user, 'Agent', 'server');
        $this->assertError($this->request('PUT', '/dashboard/server-order', ['deviceIds' => []], [], $agent['token']), 403, 'forbidden');
        $this->assertError($this->request('DELETE', '/dashboard/server-order', null, [], $agent['token']), 403, 'forbidden');
    }

    public function testReplacementTakesOverThePlace(): void
    {
        $user = $this->login($this->createUser());
        $ids = $this->pairServers($user, 'Alt', 'Bravo', 'Charlie');
        $this->put($user, [$ids['Charlie'], $ids['Alt'], $ids['Bravo']]);
        $new = $this->pairAgent($user, 'Neu', 'server', null, $ids['Alt'])['device'];
        self::assertSame(['Charlie', 'Neu', 'Bravo'], $this->names($user));
        self::assertSame(1, (int) $this->db->value('SELECT position FROM dashboard_server_order WHERE device_id = ?', [$new]));
    }

    public function testMergeAndApply(): void
    {
        self::assertSame(['b', 'p', 'n', 'a'], ServerOrder::merge(['a', 'p', 'b'], ['b', 'n', 'a']));
        self::assertSame(['x', 'y'], ServerOrder::merge([], ['x', 'y']));
        self::assertSame(['a', 'b'], ServerOrder::merge(['a', 'b'], []));
        $s = fn (string $id): array => ['device' => ['id' => $id]];
        $out = ServerOrder::apply([$s('a'), $s('b'), $s('c'), $s('d')], ['c', 'a']);
        self::assertSame(['c', 'a', 'b', 'd'], array_map(fn (array $x): string => $x['device']['id'], $out));
    }
}
