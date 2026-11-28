<?php

declare(strict_types=1);

namespace Polder\Tests\Backup;

use Polder\Config\Config;
use Polder\Metrics\Connectivity;
use Polder\Metrics\MetricsRollupHandler;
use Polder\Notify\Mailer;
use Polder\Notify\UserNotifier;
use Polder\Tests\Support\RecordingMailer;
use Polder\Tests\Support\RecordingUserNotifier;
use Psr\Log\NullLogger;

/**
 * Dashboard: Verfügbarkeit der Server – Ausfälle aus Lücken zwischen Heartbeats (Neustart, Neustart des Agents,
 * Verbindung), laufender Ausfall, Fenster 24 h/7 d/30 d, „online seit“ im Dashboard des Eigentümers, Fehlschläge laut
 * Agent, Aufbewahrung; Displays, Geräteliste und Push/Mail enthalten nichts davon.
 */
final class DashboardAvailabilityTest extends BackupTestCase
{
    private RecordingUserNotifier $push;
    private RecordingMailer $mailer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->push = new RecordingUserNotifier();
        $this->c->set(UserNotifier::class, $this->push);
        $this->mailer = new RecordingMailer();
        $this->c->set(Mailer::class, new Mailer(Config::fromArray(POLDER_TEST_ENV + ['MAIL_FROM' => 'cloud@example.org']), new NullLogger(), $this->mailer));
    }

    private function dbNow(): int
    {
        return (int) $this->db->value('SELECT extract(epoch FROM now())::bigint');
    }

    private static function iso(int $ts): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $ts);
    }

    /** @param array<string, mixed> $extra */
    private function beat(string $token, ?array $conn, array $extra = []): void
    {
        $body = ['status' => ['state' => 'idle', 'progress' => null, 'message' => null], 'agentVersion' => '2.0.0'] + $extra;
        if ($conn !== null) {
            $body['connectivity'] = $conn;
        }
        $res = $this->request('POST', '/agent/heartbeat', $body, [], $token);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
    }

    /** Letzter Kontakt liegt $secs Sekunden zurück (Lücke). */
    private function gap(string $deviceId, int $secs): void
    {
        $this->db->exec('UPDATE devices SET last_seen_at = now() - make_interval(secs => ?) WHERE id = ?', [$secs, $deviceId]);
    }

    /** @return list<array<string, mixed>> */
    private function outages(string $deviceId): array
    {
        return $this->db->all(
            'SELECT cause, extract(epoch FROM ended_at - started_at)::int AS secs FROM device_outages WHERE device_id = ? ORDER BY ended_at, id',
            [$deviceId],
        );
    }

    /** @return array<string, mixed> */
    private function availability(string $userToken, string $deviceId): array
    {
        $res = $this->request('GET', "/devices/$deviceId/ops", null, [], $userToken);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        return $this->json($res)['availability'];
    }

    /** @return array<string, mixed> */
    private function dashboardServer(string $userToken, string $deviceId): array
    {
        $res = $this->request('GET', '/dashboard', null, [], $userToken);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        foreach ($this->json($res)['servers'] as $s) {
            if ($s['device']['id'] === $deviceId) {
                return $s;
            }
        }
        self::fail("Server $deviceId fehlt im Dashboard");
    }

    public function testOutagesFromHeartbeatGapsWithCause(): void
    {
        $user = $this->login($this->createUser());
        $srv = $this->pairAgent($user, 'Plesk', 'server');
        $id = $srv['device'];
        $now = $this->dbNow();
        $boot = $now - 10 * 86400;
        $agent = $now - 86400;
        $conn = ['bootTime' => self::iso($boot), 'agentStartedAt' => self::iso($agent)];

        $this->beat($srv['token'], $conn);
        self::assertSame([], $this->outages($id), 'erster Heartbeat: keine Lücke');
        self::assertNotNull($this->db->value('SELECT connectivity_since FROM devices WHERE id = ?', [$id]));
        // seit 30 Tagen erfasst (sonst zählte nur die Zeit seit dem ersten Heartbeat)
        $this->db->exec("UPDATE devices SET connectivity_since = now() - interval '30 days' WHERE id = ?", [$id]);

        // normale Takte und eine kurze Lücke (60 s): kein Ausfall
        $this->beat($srv['token'], $conn);
        $this->gap($id, 60);
        $this->beat($srv['token'], $conn);
        self::assertSame([], $this->outages($id));

        // 10 Minuten ohne Kontakt, gleiche Startzeiten (±1 s): Verbindung unterbrochen
        $this->gap($id, 600);
        $this->beat($srv['token'], ['bootTime' => self::iso($boot + 1), 'agentStartedAt' => self::iso($agent)]);
        // nur der Agent neu gestartet (Update)
        $this->gap($id, 300);
        $agent = $this->dbNow() - 20;
        $this->beat($srv['token'], ['bootTime' => self::iso($boot), 'agentStartedAt' => self::iso($agent)]);
        // Rechner neu gestartet
        $this->gap($id, 1200);
        $boot = $this->dbNow() - 300;
        $this->beat($srv['token'], ['bootTime' => self::iso($boot), 'agentStartedAt' => self::iso($boot + 40)]);
        // älterer Agent ohne connectivity: Startzeit aus der gemeldeten Laufzeit (uptimeSeconds) → Neustart erkannt
        $this->gap($id, 900);
        $this->beat($srv['token'], null, ['metrics' => ['sampledAt' => self::iso($this->dbNow()), 'intervalSeconds' => 20, 'uptimeSeconds' => 120, 'filesystems' => []]]);

        $list = $this->outages($id);
        self::assertSame(['network', 'agent_restart', 'reboot', 'reboot'], array_column($list, 'cause'));
        foreach ([600, 300, 1200, 900] as $i => $secs) {
            self::assertEqualsWithDelta($secs, $list[$i]['secs'], 3);
        }
        // die Lücken wurden oben rückwirkend erzeugt und überlappen daher; wie im Betrieb nacheinander legen (der
        // neueste endete vor einer Stunde, die übrigen je eine Stunde früher)
        foreach (array_column($this->db->all('SELECT id FROM device_outages WHERE device_id = ? ORDER BY ended_at, id', [$id]), 'id') as $i => $oid) {
            $this->db->exec('UPDATE device_outages SET started_at = started_at - make_interval(hours => ?), ended_at = ended_at - make_interval(hours => ?) WHERE id = ?',
                [4 - $i, 4 - $i, $oid]);
        }

        $a = $this->availability($user, $id);
        self::assertTrue($a['tracked']);
        self::assertTrue($a['online']);
        self::assertFalse($a['sinceTrackingStart']);
        self::assertNull($a['offlineSince']);
        self::assertSame(Connectivity::GAP_SECONDS, $a['gapSeconds']);
        self::assertEqualsWithDelta($this->dbNow() - 3600, strtotime($a['onlineSince']), 5, 'online seit dem Ende des letzten Ausfalls');
        self::assertSame(4, $a['windows']['h24']['outages']);
        self::assertEqualsWithDelta(3000, $a['windows']['h24']['downtimeSeconds'], 10);
        self::assertEqualsWithDelta(100 * (1 - 3000 / 86400), $a['windows']['h24']['availabilityPercent'], 0.02);
        self::assertSame(86400 * 30, $a['windows']['d30']['coveredSeconds']);
        self::assertSame('reboot', $a['lastOutage']['cause']);
        self::assertFalse($a['lastOutage']['ongoing']);
        self::assertCount(4, $a['outages']);
        self::assertSame(['network', 'agent_restart', 'reboot', 'reboot'], array_reverse(array_column($a['outages'], 'cause')), 'neueste zuerst');
        self::assertEqualsWithDelta($this->dbNow() - 120, strtotime($a['bootTime']), 3);

        // Dashboard (Eigentümer): online seit, letzter Ausfall, 24-h-Werte
        $c = $this->dashboardServer($user, $id)['connectivity'];
        self::assertSame(4, $c['outages24h']);
        self::assertSame('reboot', $c['lastOutage']['cause']);
        self::assertNull($c['offlineSince']);
        self::assertIsString($c['onlineSince']);
        self::assertEqualsWithDelta($a['windows']['h24']['availabilityPercent'], $c['availability24h'], 0.01);
    }

    public function testOngoingOutageDesktopsAndAgentFailures(): void
    {
        $user = $this->login($this->createUser());
        $srv = $this->pairAgent($user, 'Docker', 'server');
        $pc = $this->pairAgent($user, 'Laptop', 'desktop');
        $failures = ['windowHours' => 24, 'total' => 5, 'byKind' => ['timeout' => 3, 'dns' => 1, 'http5xx' => 1],
            'lastAt' => self::iso($this->dbNow() - 60), 'lastKind' => 'timeout',
            'lastStreak' => ['from' => self::iso($this->dbNow() - 120), 'to' => self::iso($this->dbNow() - 60), 'attempts' => 4, 'kind' => 'timeout']];
        $this->beat($srv['token'], ['agentStartedAt' => self::iso($this->dbNow() - 3600), 'failures' => $failures]);
        $this->beat($pc['token'], ['agentStartedAt' => self::iso($this->dbNow() - 3600)]);
        // ohne Ausfall: online seit Beginn der Erfassung
        $a = $this->availability($user, $srv['device']);
        self::assertTrue($a['online']);
        self::assertTrue($a['sinceTrackingStart']);
        self::assertSame(5, $a['agentFailures']['total']);
        self::assertSame(3, $a['agentFailures']['byKind']['timeout']);
        self::assertSame(4, $a['agentFailures']['lastStreak']['attempts']);
        self::assertTrue($this->dashboardServer($user, $srv['device'])['connectivity']['sinceTrackingStart']);

        // ohne Fehlschläge gemeldet: Stand wird geleert
        $this->beat($srv['token'], ['agentStartedAt' => self::iso($this->dbNow() - 3600)]);
        self::assertNull($this->availability($user, $srv['device'])['agentFailures']);

        // PCs schlafen: Lücken sind keine Ausfälle
        $this->gap($pc['device'], 3600);
        $this->beat($pc['token'], ['agentStartedAt' => self::iso($this->dbNow() - 3600)]);
        self::assertSame([], $this->outages($pc['device']));
        self::assertFalse($this->availability($user, $pc['device'])['tracked']);

        // laufender Ausfall: seit dem letzten Kontakt, offen
        $this->gap($srv['device'], 400);
        $a = $this->availability($user, $srv['device']);
        self::assertFalse($a['online']);
        self::assertNull($a['onlineSince']);
        self::assertEqualsWithDelta($this->dbNow() - 400, strtotime($a['offlineSince']), 3);
        self::assertTrue($a['lastOutage']['ongoing']);
        self::assertNull($a['lastOutage']['endedAt']);
        self::assertNull($a['lastOutage']['cause']);
        self::assertEqualsWithDelta(400, $a['lastOutage']['durationSeconds'], 3);
        self::assertSame(1, $a['windows']['h24']['outages']);
        self::assertSame([], $this->outages($srv['device']), 'laufende Ausfälle werden erst beim nächsten Kontakt gespeichert');
        $c = $this->dashboardServer($user, $srv['device'])['connectivity'];
        self::assertNull($c['onlineSince']);
        self::assertIsString($c['offlineSince']);
        self::assertTrue($c['lastOutage']['ongoing']);
        // der bisherige Online-Stand des Dashboards bleibt unverändert (offline erst nach 180 s ohne Kontakt)
        self::assertFalse($this->dashboardServer($user, $srv['device'])['online']);

        // Rückkehr: Ausfall gespeichert
        $this->beat($srv['token'], ['agentStartedAt' => self::iso($this->dbNow() - 3600)]);
        self::assertSame(['network'], array_column($this->outages($srv['device']), 'cause'));
        self::assertTrue($this->availability($user, $srv['device'])['online']);
    }

    public function testRetentionAndVisibility(): void
    {
        $adminId = $this->createUser('active', 'admin@example.org', true);
        $user = $this->login($adminId);
        $srv = $this->pairAgent($user, 'Postgres', 'server');
        $this->beat($srv['token'], ['bootTime' => self::iso($this->dbNow() - 86400), 'agentStartedAt' => self::iso($this->dbNow() - 3600),
            'failures' => ['byKind' => ['refused' => 2], 'lastAt' => self::iso($this->dbNow() - 60), 'lastKind' => 'refused']]);
        $this->db->exec(
            "INSERT INTO device_outages (device_id, started_at, ended_at, cause) VALUES
                (?, now() - interval '400 days', now() - interval '399 days', 'network'),
                (?, now() - interval '2 hours', now() - interval '1 hour', 'reboot')",
            [$srv['device'], $srv['device']],
        );
        $this->c->get(MetricsRollupHandler::class)->handle([]);
        self::assertSame(['reboot'], array_column($this->outages($srv['device']), 'cause'), 'älter als 365 Tage gelöscht');

        // Rechte wie bei den übrigen Betriebsdetails
        self::assertSame(403, $this->request('GET', "/devices/{$srv['device']}/ops", null, [], $srv['token'])->getStatusCode());
        $other = $this->login($this->createUser('active', 'other@example.org'));
        self::assertSame(404, $this->request('GET', "/devices/{$srv['device']}/ops", null, [], $other)->getStatusCode());

        // Displays: Ausgabe unverändert (nur online/offline), keine Ausfälle/Verbindungsdaten; Geräteliste ebenso
        $token = $this->json($this->request('POST', '/dashboard/displays', ['label' => 'Flur'], [], $user))['token'];
        $res = $this->request('GET', '/display/dashboard', null, ['X-Display-Token' => $token]);
        self::assertSame(200, $res->getStatusCode());
        $display = (string) $res->getBody();
        $server = json_decode($display, true)['servers'][0];
        self::assertSame(['ref', 'device', 'online', 'lastMetricsAt', 'current', 'peaks', 'backup', 'ops'], array_keys($server));
        self::assertSame(['name', 'kind', 'platform', 'online', 'lastSeenAt', 'backup'], array_keys($server['device']));
        $devices = (string) $this->request('GET', '/devices', null, [], $user)->getBody();
        foreach (['connectivity', 'onlineSince', 'outage', 'reboot', 'agentFailures', 'refused', 'bootTime', 'agentStartedAt', 'availability'] as $needle) {
            self::assertStringNotContainsString($needle, $display, "Display verrät „{$needle}“");
            self::assertStringNotContainsString($needle, $devices, "Geräteliste verrät „{$needle}“");
        }
        // keine neuen Hinweise per Push/Mail
        self::assertSame([], $this->push->sent);
        self::assertSame([], $this->mailer->mails);
    }
}
