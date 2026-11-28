<?php

declare(strict_types=1);

namespace Polder\Metrics;

use Polder\Backup\DevicePresenter;
use Polder\Backup\DeviceRepository;
use Polder\Db\Database;
use Polder\Http\ApiException;
use Polder\Http\Time;
use Polder\Storage\StoragePool;

/**
 * Dashboard (docs/API.md „Dashboard: Auslastung von Servern und Storage Boxen“).
 *
 * Sichtbar sind nur die eigenen aktiven Agent-Geräte und die Storage Boxen, die auf ihnen eingebunden sind;
 * die Boxen des Speicherpools nur für Admins. Messungen derselben Box (gleiche Kennung/account) werden zu einer
 * Box zusammengeführt – Quellen, Höchstwerte und Reihen umfassen dabei nur die für den Nutzer sichtbaren
 * Messquellen (eigene Agents, Admins zusätzlich der Speicherpool).
 */
final class Dashboard
{
    private const PERCENT = ['cpuPercent', 'memoryPercent', 'usedPercent'];
    /** Werte mit einer Nachkommastelle (Anfragen/s, Verbindungen, Abfragen/s) */
    private const ONE_DECIMAL = ['webRps', 'dbConnections', 'dbQps'];
    /** TLS-Zertifikat gilt als bald ablaufend unter so vielen Tagen (Warnung) */
    public const TLS_WARN_DAYS = 14;
    /** Betriebsdaten („ops“), die älter sind, gelten als nicht mehr gemeldet (z. B. Agent zurückgestuft). */
    public const OPS_MAX_AGE = 86400;

    public function __construct(
        private readonly Database $db,
        private readonly DeviceRepository $devices,
        private readonly MetricsStore $metrics,
        private readonly StoragePool $pool,
        private readonly OpsDetails $opsDetails,
        private readonly ServerOrder $order,
        private readonly Connectivity $connectivity,
        private readonly DomainExpiry $domains,
    ) {
    }

    /**
     * Ende der Unterstützung (aus dem Software-Bestand) und Domain-Ablauf (aus den Details) je Server – nur die kleinen
     * Teile der gespeicherten JSON-Dokumente werden gelesen.
     *
     * @param list<string> $ids
     * @return array<string, array{eol: list<array<string, mixed>>, domains: list<array<string, mixed>>}>
     */
    private function opsExtra(array $ids, int $now): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        $list = '{' . implode(',', $ids) . '}';
        foreach ($this->db->all(
            "SELECT device_id, json_build_object('os', data->'os', 'php', data->'php', 'databases', data->'databases', 'runtimes', data->'runtimes',
                    'apps', data->'apps', 'keyPackages', data->'keyPackages') AS s
             FROM device_ops_parts WHERE part = 'software' AND device_id = ANY(?::uuid[]) AND reported_at >= to_timestamp(?)",
            [$list, $now - OpsDetails::SOFTWARE_MAX_AGE],
        ) as $r) {
            $s = json_decode((string) $r['s'], true);
            $out[(string) $r['device_id']]['eol'] = is_array($s) ? EolTable::check($s, $now) : [];
        }
        // nur die Namen der Zertifikate und die Hosts der HTTP-Statistik
        foreach ($this->db->all(
            "SELECT device_id,
                    (SELECT json_agg(DISTINCT n) FROM json_array_elements(CASE WHEN json_typeof(details->'tls') = 'array' THEN details->'tls' ELSE '[]'::json END) c,
                            json_array_elements_text(CASE WHEN json_typeof(c->'names') = 'array' THEN c->'names' ELSE '[]'::json END) n) AS names,
                    (SELECT json_agg(h->>'host') FROM json_array_elements(CASE WHEN json_typeof(details->'http'->'hosts') = 'array'
                            THEN details->'http'->'hosts' ELSE '[]'::json END) h) AS hosts
             FROM device_ops_details WHERE device_id = ANY(?::uuid[]) AND reported_at >= to_timestamp(?)",
            [$list, $now - self::OPS_MAX_AGE],
        ) as $r) {
            $names = json_decode((string) ($r['names'] ?? 'null'), true);
            $hosts = json_decode((string) ($r['hosts'] ?? 'null'), true);
            $d = ['tls' => [['names' => is_array($names) ? $names : []]], 'http' => ['hosts' => array_map(fn (mixed $h): array => ['host' => $h], is_array($hosts) ? $hosts : [])]];
            $out[(string) $r['device_id']]['domains'] = $this->domains->forDomains(DomainExpiry::domainsOf($d), $now);
        }
        return $out;
    }

    /** @return array<string, mixed> */
    public function build(int $userId, bool $admin, bool $includeDesktops, bool $org = false): array
    {
        $now = $this->metrics->now();
        $agents = $this->activeAgents($userId, $org);
        $latest = $this->latest(array_keys($agents));
        $shown = array_values(array_filter($agents, fn (array $d): bool => $includeDesktops || $d['kind'] === 'server'));
        $ids = array_map(fn (array $d): string => (string) $d['id'], $shown);
        $peaks = $this->metrics->devicePeaks($ids);
        $fsPeaks = $this->metrics->filesystemPeaks($ids);
        $ops = $this->opsLatest($ids, $now);
        $certIgnores = $this->opsDetails->ignoreEffect($ids);
        $extra = $this->opsExtra($ids, $now);
        $conn = $this->connectivity->dashboard(array_combine($ids, $shown));
        $servers = [];
        foreach ($shown as $d) {
            $id = (string) $d['id'];
            $device = DevicePresenter::agent($d);
            $l = $latest[$id] ?? null;
            $current = $l === null ? null : self::current($l['metrics']);
            $p = [];
            foreach (MetricsStore::DEVICE_METRICS as $name) {
                $p[$name] = self::roundPeaks($name, $peaks[$id][$name] ?? null);
            }
            $fs = [];
            foreach ($current['filesystems'] ?? [] as $f) {
                $fs[$f['mount']] = self::roundPeaks('usedPercent', $fsPeaks[$id][$f['mount']] ?? null);
            }
            $p['filesystems'] = (object) $fs;
            $servers[] = [
                'device' => $device,
                'online' => $device['online'],
                'lastMetricsAt' => $l === null ? null : Time::fromUnix($l['at']),
                'current' => $current,
                'peaks' => $p,
                'backup' => $device['backup'],
                'ops' => self::ops($l['metrics'] ?? null, $ops[$id] ?? null, $now, $certIgnores[$id] ?? null, $extra[$id] ?? []),
                // nur hier (Eigentümer): online seit, letzter Ausfall, 24-h-Werte – Displays übernehmen das nicht (DisplayPresenter)
                'connectivity' => $conn[$id] ?? null,
            ];
        }
        // alphabetisch nach Namen (docs/API.md „Dashboard-Anzeige ohne Anmeldung …“), gleiche Namen nach ID;
        // darüber die Anordnung des Nutzers (docs/API.md „Dashboard: Anordnung der Server“)
        usort($servers, fn (array $a, array $b): int => self::compareNames($a['device']['name'], $b['device']['name']) ?: strcmp($a['device']['id'], $b['device']['id']));
        $order = $this->order->load($userId, array_map('strval', array_keys($agents)));
        return [
            'generatedAt' => Time::fromUnix($now),
            'servers' => ServerOrder::apply($servers, $order),
            'serverOrder' => $order === [] ? 'name' : 'custom',
            'storageBoxes' => $this->storageBoxes($userId, $admin, $agents, $latest, $now),
        ];
    }

    /**
     * Reihe für GET /dashboard/series. Genau eins von $deviceId/$box; fremde bzw. unsichtbare → 404.
     *
     * @return list<array{t: string, avg: float|int, max: float|int|null}>
     */
    public function series(int $userId, bool $admin, ?string $deviceId, ?string $box, ?string $metric, ?string $range, bool $org = false): array
    {
        $range ??= '24h';
        if (($deviceId === null) === ($box === null)) {
            throw ApiException::badRequest('err.exactly_one_of_the_parameters_device_or_storageb');
        }
        if (MetricsStore::range($range, 0) === null) {
            throw ApiException::badRequest('err.invalid_range_parameter_24h_7d_30d_365d');
        }
        if ($deviceId !== null) {
            if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $deviceId)
                || ($this->devices->findAgent($userId, strtolower($deviceId)) === null
                    && !($org && $this->devices->findOrgAgent($userId, strtolower($deviceId)) !== null))) {
                throw ApiException::notFound();
            }
            $deviceId = strtolower($deviceId);
            if ($metric !== null && str_starts_with($metric, 'fs:') && strlen($metric) > 3) {
                $points = $this->metrics->filesystemSeries($deviceId, substr($metric, 3), $range);
                $metric = 'usedPercent';
            } elseif (in_array($metric, MetricsStore::DEVICE_METRICS, true)) {
                $points = $this->metrics->deviceSeries($deviceId, $metric, $range);
            } else {
                throw ApiException::badRequest('err.invalid_metric_parameter');
            }
        } else {
            // Storage Box: usedPercent (Standard, auch fs:…) oder usedBytes
            $metric = $metric === 'usedBytes' ? 'usedBytes' : ($metric === null || $metric === 'usedPercent' || str_starts_with($metric, 'fs:') ? 'usedPercent' : null);
            if ($metric === null) {
                throw ApiException::badRequest('err.invalid_metric_parameter_usedpercent_usedbytes');
            }
            $agents = $this->activeAgents($userId);
            $visible = $this->storageBoxes($userId, $admin, $agents, $this->latest(array_keys($agents)), $this->metrics->now(), false);
            if (!in_array((string) $box, array_column($visible, 'id'), true)) {
                throw ApiException::notFound();
            }
            $points = $this->metrics->storageBoxSeries((string) $box, self::owners($userId, $admin), $metric, $range);
        }
        return array_map(fn (array $p): array => [
            't' => $p['t'],
            'avg' => self::round($metric, $p['avg']) ?? 0,
            'max' => self::round($metric, $p['max']),
        ], $points);
    }

    /**
     * Objekte, die das Dashboard des Nutzers zeigt (für die Referenzen der Display-Links): Geräte-IDs der
     * angezeigten Server und Kennungen der sichtbaren Storage Boxen.
     *
     * @return array{devices: list<string>, boxes: list<string>}
     */
    public function targets(int $userId, bool $admin, bool $includeDesktops, bool $org = false): array
    {
        $agents = $this->activeAgents($userId, $org);
        $devices = [];
        foreach ($agents as $id => $d) {
            if ($includeDesktops || $d['kind'] === 'server') {
                $devices[] = (string) $id;
            }
        }
        $boxes = $this->storageBoxes($userId, $admin, $agents, $this->latest(array_keys($agents)), $this->metrics->now(), false);
        return ['devices' => $devices, 'boxes' => array_column($boxes, 'id')];
    }

    /**
     * Anzeigename einer Storage Box setzen (null = wieder der Standardname). Boxen des Speicherpools haben einen
     * globalen Namen (nur Admins sehen und benennen sie), Boxen aus Agent-Messungen einen Namen je Nutzer –
     * benennen darf sie, wer sie über die eigenen Geräte sieht. Unsichtbare Box → 404.
     */
    public function renameBox(int $userId, bool $admin, string $box, ?string $name): void
    {
        $agents = $this->activeAgents($userId);
        $visible = $this->storageBoxes($userId, $admin, $agents, $this->latest(array_keys($agents)), $this->metrics->now(), false);
        $hit = null;
        foreach ($visible as $b) {
            if ($b['id'] === $box) {
                $hit = $b;
            }
        }
        if ($hit === null) {
            throw ApiException::notFound();
        }
        $owner = $hit['pool'] ? MetricsStore::POOL_OWNER : $userId;
        if ($name === null) {
            $this->db->exec('DELETE FROM storage_box_names WHERE box = ? AND owner = ?', [$box, $owner]);
            return;
        }
        $this->db->exec(
            'INSERT INTO storage_box_names (box, owner, name) VALUES (?, ?, ?)
             ON CONFLICT (box, owner) DO UPDATE SET name = EXCLUDED.name, updated_at = now()',
            [$box, $owner, $name],
        );
    }

    /**
     * Anordnung der Server speichern (PUT /dashboard/server-order): nur eigene aktive Agent-Geräte (Server und PCs),
     * andere IDs werden übergangen. Liefert die gespeicherte Reihenfolge.
     *
     * @param list<string> $deviceIds kleingeschriebene UUIDs ohne Doppelte
     * @return list<string>
     */
    public function saveServerOrder(int $userId, array $deviceIds): array
    {
        return $this->order->save($userId, $deviceIds, array_map('strval', array_keys($this->activeAgents($userId))));
    }

    /** Anordnung verwerfen (DELETE /dashboard/server-order): wieder alphabetisch. */
    public function resetServerOrder(int $userId): void
    {
        $this->order->reset($userId);
    }

    /**
     * Aktive Agent-Geräte des Nutzers (entfernte erscheinen im Dashboard nicht).
     *
     * @return array<string, array<string, mixed>>
     */
    private function activeAgents(int $userId, bool $org = false): array
    {
        $out = [];
        foreach ($org ? [...$this->devices->listAgents($userId), ...$this->devices->listOrgAgents($userId)] : $this->devices->listAgents($userId) as $d) {
            if ($d['revoked_at'] === null) {
                $out[(string) $d['id']] = $d;
            }
        }
        return $out;
    }

    /**
     * Letzte Meldung je Gerät.
     *
     * @param list<string> $ids
     * @return array<string, array{at: int, metrics: array<string, mixed>}>
     */
    private function latest(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($this->db->all(
            'SELECT device_id, extract(epoch FROM reported_at)::bigint AS at, metrics FROM device_metrics_latest WHERE device_id = ANY(?::uuid[])',
            ['{' . implode(',', $ids) . '}'],
        ) as $r) {
            $m = json_decode((string) $r['metrics'], true);
            if (is_array($m)) {
                $out[(string) $r['device_id']] = ['at' => (int) $r['at'], 'metrics' => $m];
            }
        }
        return $out;
    }

    /**
     * Storage Boxen: auf eigenen Agents eingebundene (laut letzter Meldung) und – für Admins – die des
     * Speicherpools, zusammengeführt nach Kennung.
     *
     * @param array<string, array<string, mixed>> $agents
     * @param array<string, array{at: int, metrics: array<string, mixed>}> $latest
     * @return list<array<string, mixed>>
     */
    private function storageBoxes(int $userId, bool $admin, array $agents, array $latest, int $now, bool $details = true): array
    {
        /** @var array<string, array{pool: int|null, host: string|null, sources: list<array<string, mixed>>}> $boxes */
        $boxes = [];
        if ($admin) {
            foreach ($this->db->all(
                'SELECT id, capacity_bytes, used_bytes, extract(epoch FROM stats_at)::bigint AS at, account, host FROM storage_boxes ORDER BY id',
            ) as $r) {
                $id = (int) $r['id'];
                $key = MetricsStore::poolBoxKey($id, $r['account']);
                $boxes[$key] ??= ['pool' => $id, 'host' => is_string($r['host']) ? $r['host'] : null, 'sources' => []];
                $boxes[$key]['sources'][] = [
                    'source' => ['type' => 'polder-pool', 'boxId' => $id],
                    'capacity' => $r['capacity_bytes'] === null ? null : (int) $r['capacity_bytes'],
                    'used' => $r['used_bytes'] === null ? null : (int) $r['used_bytes'],
                    'at' => $r['at'] === null ? null : (int) $r['at'],
                    'online' => $details && $this->pool->isAvailable($id),
                ];
            }
        }
        foreach ($latest as $deviceId => $l) {
            foreach ($l['metrics']['filesystems'] ?? [] as $fs) {
                $box = $fs['storageBox'] ?? null;
                if (!is_array($box) || !is_string($box['account'] ?? null)) {
                    continue;
                }
                $key = $box['account'];
                $boxes[$key] ??= ['pool' => null, 'host' => null, 'sources' => []];
                $boxes[$key]['sources'][] = [
                    'source' => ['type' => 'agent', 'deviceId' => $deviceId, 'deviceName' => (string) $agents[$deviceId]['name'], 'mount' => (string) $fs['mount']],
                    'capacity' => (int) $fs['totalBytes'],
                    'used' => (int) $fs['usedBytes'],
                    'at' => $l['at'],
                    'online' => $now - $l['at'] <= DeviceRepository::ONLINE_SECONDS,
                ];
            }
        }
        if (!$details) {
            return array_map(fn (string|int $k): array => ['id' => (string) $k, 'pool' => $boxes[$k]['pool'] !== null], array_keys($boxes));
        }
        $keys = array_map('strval', array_keys($boxes));
        $names = $this->boxNames($keys, $userId);
        $owners = self::owners($userId, $admin);
        $peaks = $this->metrics->storageBoxPeaks($keys, $owners);
        $baseline = $this->metrics->storageBoxBaseline($keys, $owners);
        $out = [];
        foreach ($boxes as $key => $b) {
            $key = (string) $key;
            // Stand: jüngste Messung, erreichbare Quellen zuerst
            $measured = array_values(array_filter($b['sources'], fn (array $s): bool => $s['capacity'] !== null && $s['used'] !== null && $s['at'] !== null));
            usort($measured, fn (array $x, array $y): int => [$y['online'], $y['at']] <=> [$x['online'], $x['at']]);
            $m = $measured[0] ?? null;
            $capacity = $m['capacity'] ?? null;
            $used = $m['used'] ?? null;
            $growth = null;
            $base = $baseline[$key] ?? null;
            if ($used !== null && $base !== null && $now - $base['t'] >= 86400) {
                $growth = (int) round(($used - $base['usedBytes']) / (($now - $base['t']) / 86400));
            }
            $isAccount = !str_starts_with($key, 'pool-');
            $out[] = [
                'id' => $key,
                'name' => $b['pool'] !== null
                    ? ($names[MetricsStore::POOL_OWNER][$key] ?? 'Polder Box ' . $b['pool'])
                    : ($names[$userId][$key] ?? 'Storage Box ' . $key),
                'host' => $isAccount ? $key . '.your-storagebox.de' : $b['host'],
                'sources' => array_map(fn (array $s): array => $s['source'], $b['sources']),
                'capacityBytes' => $capacity,
                'usedBytes' => $used,
                'usedPercent' => $capacity !== null && $capacity > 0 ? round($used / $capacity * 100, 1) : null,
                'online' => in_array(true, array_column($b['sources'], 'online'), true),
                'measuredAt' => $m === null ? null : Time::fromUnix($m['at']),
                'peaks' => ['usedPercent' => self::roundPeaks('usedPercent', $peaks[$key] ?? null)],
                'growthBytesPerDay30d' => $growth,
                'fullInDays' => $growth !== null && $growth > 0 && $capacity !== null ? (int) floor(max(0, $capacity - $used) / $growth) : null,
            ];
        }
        // alphabetisch nach Namen, gleiche Namen nach Kennung
        usort($out, fn (array $a, array $b): int => self::compareNames($a['name'], $b['name']) ?: strcmp($a['id'], $b['id']));
        return $out;
    }

    /**
     * Gespeicherte Anzeigenamen: global (Speicherpool) und die des Nutzers.
     *
     * @param list<string> $keys
     * @return array<int, array<string, string>> owner => [Kennung => Name]
     */
    private function boxNames(array $keys, int $userId): array
    {
        if ($keys === []) {
            return [];
        }
        $out = [];
        foreach ($this->db->all(
            'SELECT box, owner, name FROM storage_box_names WHERE box = ANY(?::text[]) AND owner = ANY(?::bigint[])',
            ['{' . implode(',', array_map(fn (string $k): string => '"' . addcslashes($k, '"\\') . '"', $keys)) . '}', '{' . MetricsStore::POOL_OWNER . ',' . $userId . '}'],
        ) as $r) {
            $out[(int) $r['owner']][(string) $r['box']] = (string) $r['name'];
        }
        return $out;
    }

    /** Natürliche Sortierung ohne Groß-/Kleinschreibung („Box 2“ vor „Box 10“). */
    private static function compareNames(mixed $a, mixed $b): int
    {
        return strnatcasecmp(mb_strtolower((string) $a), mb_strtolower((string) $b));
    }

    /**
     * „current“ aus der letzten Meldung.
     *
     * @param array<string, mixed> $m
     * @return array<string, mixed>
     */
    private static function current(array $m): array
    {
        $cpu = $m['cpu'] ?? null;
        $mem = $m['memory'] ?? null;
        $net = $m['network'] ?? null;
        $disk = $m['disk'] ?? null;
        $swapTotal = $mem['swapTotalBytes'] ?? null;
        $swapUsed = $mem['swapUsedBytes'] ?? null;
        return [
            'cpuPercent' => self::round('cpuPercent', $cpu['percent'] ?? null),
            'load' => $m['load'] ?? null,
            'cores' => $cpu['cores'] ?? null,
            'memoryPercent' => $mem === null ? null : round($mem['usedBytes'] / $mem['totalBytes'] * 100, 1),
            'memoryUsedBytes' => $mem['usedBytes'] ?? null,
            'memoryTotalBytes' => $mem['totalBytes'] ?? null,
            'swapPercent' => $swapTotal === null || $swapUsed === null ? null : ($swapTotal > 0 ? round($swapUsed / $swapTotal * 100, 1) : 0.0),
            'rxBps' => self::round('rxBps', $net['rxBps'] ?? null),
            'txBps' => self::round('txBps', $net['txBps'] ?? null),
            'uptimeSeconds' => $m['uptimeSeconds'] ?? null,
            'processCount' => $m['processCount'] ?? null,
            'diskReadBps' => self::round('rxBps', $disk['readBps'] ?? null),
            'diskWriteBps' => self::round('rxBps', $disk['writeBps'] ?? null),
            'filesystems' => array_map(fn (array $f): array => [
                'mount' => $f['mount'],
                'usedPercent' => round($f['usedBytes'] / $f['totalBytes'] * 100, 1),
                'usedBytes' => $f['usedBytes'],
                'totalBytes' => $f['totalBytes'],
                'fsType' => $f['fsType'] ?? null,
                'storageBoxId' => $f['storageBox']['account'] ?? null,
                'network' => self::isNetworkFs($f),
            ], $m['filesystems'] ?? []),
        ];
    }

    /**
     * Netzlaufwerk oder Storage Box? (Dateisystemtypen wie im Agent; fuse.* außer fuseblk zählt dazu.) Die Platten-Anzeige
     * der Kachel nimmt nur lokale Dateisysteme; Displays bekommen dieses Kennzeichen statt Typ und Quelle.
     *
     * @param array<string, mixed> $f
     */
    public static function isNetworkFs(array $f): bool
    {
        $t = strtolower((string) ($f['fsType'] ?? ''));
        return ($f['storageBox'] ?? null) !== null
            || in_array($t, ['cifs', 'smb3', 'smbfs', 'nfs', 'nfs4', 'sshfs', 'davfs', 'glusterfs', 'ceph'], true)
            || (str_starts_with($t, 'fuse.') && $t !== 'fuseblk');
    }

    /**
     * TLS-Zusammenfassung eines Servers. Ignorierte Zertifikate („nicht mehr überwachen“) zählen nicht: liegt das
     * gemeldete früheste Ablaufdatum nicht vor dem frühesten ignorierten, stammt es von einem überwachten Zertifikat
     * und bleibt; sonst gilt das früheste der übrigen Zertifikate aus den Details (keines → kein Ablaufdatum).
     *
     * @param array<string, mixed> $t gemeldetes ops.tls
     * @param array{ignored: list<int>, rest: list<array{notAfter: int, domain: string|null}>}|null $ignore
     * @return array{certificates: int, earliestExpiry: string|null, daysLeft: int|null, domain: string|null, ignored: int}
     */
    private static function tls(array $t, int $now, ?array $ignore): array
    {
        $count = (int) ($t['certificates'] ?? 0);
        $expiry = is_string($t['earliestExpiry'] ?? null) ? strtotime($t['earliestExpiry']) : false;
        $domain = $expiry === false ? null : ($t['domain'] ?? null);
        $ignored = $ignore === null ? 0 : count($ignore['ignored']);
        if ($ignored > 0) {
            $count = max(0, $count - $ignored);
            if ($expiry === false || $expiry >= min($ignore['ignored'])) {
                usort($ignore['rest'], fn (array $a, array $b): int => $a['notAfter'] <=> $b['notAfter']);
                $first = $count > 0 ? ($ignore['rest'][0] ?? null) : null;
                $expiry = $first === null ? false : $first['notAfter'];
                $domain = $first['domain'] ?? null;
            }
        }
        return [
            'certificates' => $count,
            'earliestExpiry' => $expiry === false ? null : Time::fromUnix($expiry),
            // ganze Tage bis zum Ablauf (abgerundet, negativ = abgelaufen)
            'daysLeft' => $expiry === false ? null : (int) floor(($expiry - $now) / 86400),
            'domain' => $expiry === false ? null : $domain,
            'ignored' => $ignored,
        ];
    }

    /**
     * Gemeldete Betriebsdaten je Gerät (nur jünger als OPS_MAX_AGE).
     *
     * @param list<string> $ids
     * @return array<string, array{at: int, ops: array<string, mixed>}>
     */
    private function opsLatest(array $ids, int $now): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($this->db->all(
            'SELECT device_id, extract(epoch FROM reported_at)::bigint AS at, ops FROM device_ops_latest
             WHERE device_id = ANY(?::uuid[]) AND reported_at >= to_timestamp(?)',
            ['{' . implode(',', $ids) . '}', $now - self::OPS_MAX_AGE],
        ) as $r) {
            $o = json_decode((string) $r['ops'], true);
            if (is_array($o)) {
                $out[(string) $r['device_id']] = ['at' => (int) $r['at'], 'ops' => $o];
            }
        }
        return $out;
    }

    /**
     * „ops“ eines Servers: Webserver, PHP-FPM und Datenbanken aus der letzten Messung, Dienste, TLS, Updates und
     * Neustart aus der letzten ops-Meldung, dazu die Warnungen der Anzeige. null, wenn der Agent nichts davon meldet.
     *
     * @param array<string, mixed>|null $m letzte Messwerte
     * @param array{at: int, ops: array<string, mixed>}|null $o letzte ops-Meldung
     * @param array{ignored: list<int>, rest: list<array{notAfter: int, domain: string|null}>}|null $ignore ignorierte
     *        Zertifikate (OpsDetails::ignoreEffect)
     * @return array<string, mixed>|null
     */
    private static function ops(?array $m, ?array $o, int $now, ?array $ignore = null, array $extra = []): ?array
    {
        $web = is_array($m['web'] ?? null) ? $m['web'] : null;
        $fpm = is_array($m['phpFpm'] ?? null) ? $m['phpFpm'] : null;
        $dbs = is_array($m['databases'] ?? null) ? $m['databases'] : null;
        $ops = $o['ops'] ?? null;
        if ($web === null && $fpm === null && $dbs === null && $ops === null && ($extra['eol'] ?? []) === [] && ($extra['domains'] ?? []) === []) {
            return null;
        }
        $services = null;
        if (is_array($ops['services'] ?? null)) {
            $units = array_map(fn (array $u): array => [
                'name' => $u['name'],
                'unit' => $u['unit'],
                'state' => $u['state'],
                'ok' => in_array($u['state'], OpsInput::OK_STATES, true),
            ], $ops['services']['units'] ?? []);
            $services = [
                'total' => count($units),
                'down' => count(array_filter($units, fn (array $u): bool => !$u['ok'])),
                'failedUnits' => (int) ($ops['services']['failedCount'] ?? 0),
                'units' => $units,
                'failedNames' => $ops['services']['failedUnits'] ?? [],
            ];
        }
        $tls = null;
        if (is_array($ops['tls'] ?? null)) {
            $tls = self::tls($ops['tls'], $now, $ignore);
        }
        $updates = is_array($ops['updates'] ?? null) ? [
            'pending' => (int) $ops['updates']['pending'],
            'security' => (int) $ops['updates']['security'],
            'checkedAt' => $ops['updates']['checkedAt'] ?? null,
        ] : null;
        $databases = null;
        if ($dbs !== null) {
            $qps = array_filter(array_column($dbs, 'queriesPerSecond'), 'is_numeric');
            $slow = array_filter(array_column($dbs, 'slowQueriesPerMinute'), 'is_numeric');
            $databases = [
                'instances' => count($dbs),
                'connections' => (int) array_sum(array_column($dbs, 'connections')),
                'queriesPerSecond' => $qps === [] ? null : round((float) array_sum($qps), 1),
                'slowQueriesPerMinute' => $slow === [] ? null : round((float) array_sum($slow), 2),
                'items' => array_map(fn (array $d): array => [
                    'instance' => $d['instance'] ?? null,
                    'engine' => $d['engine'] ?? null,
                    'connections' => $d['connections'],
                    'queriesPerSecond' => isset($d['queriesPerSecond']) ? round((float) $d['queriesPerSecond'], 1) : null,
                    'slowQueriesPerMinute' => isset($d['slowQueriesPerMinute']) ? round((float) $d['slowQueriesPerMinute'], 2) : null,
                ], $dbs),
            ];
        }
        $reboot = is_bool($ops['rebootRequired'] ?? null) ? $ops['rebootRequired'] : null;
        $alerts = [];
        if ($services !== null && ($services['down'] > 0 || $services['failedUnits'] > 0)) {
            $alerts[] = 'service_down';
        }
        if ($tls !== null && $tls['daysLeft'] !== null && $tls['daysLeft'] < self::TLS_WARN_DAYS) {
            $alerts[] = 'tls_expiring';
        }
        if ($updates !== null && $updates['security'] > 0) {
            $alerts[] = 'security_updates';
        }
        $storage = is_array($ops['storage'] ?? null) ? $ops['storage'] : null;
        if ($storage !== null && $storage['raidDegraded'] !== []) {
            $alerts[] = 'raid_degraded';
        }
        if ($storage !== null && $storage['smartFailing'] !== []) {
            $alerts[] = 'smart_failing';
        }
        $eolBad = array_values(array_filter($extra['eol'] ?? [], fn (array $e): bool => $e['level'] !== 'ok'));
        $eolOut = $eolBad === [] ? null : array_map(fn (array $e): array => ['label' => $e['label'], 'eol' => $e['eol'], 'daysLeft' => $e['daysLeft'], 'level' => $e['level']], $eolBad);
        if ($eolBad !== []) {
            $alerts[] = 'eol';
        }
        $domBad = array_values(array_filter($extra['domains'] ?? [], fn (array $d): bool => $d['level'] === 'soon' || $d['level'] === 'expired'));
        $domainsOut = $domBad === [] ? null : array_map(fn (array $d): array => ['domain' => $d['domain'], 'daysLeft' => $d['daysLeft'], 'level' => $d['level']], $domBad);
        if ($domBad !== []) {
            $alerts[] = 'domain_expiring';
        }
        if ($reboot === true) {
            $alerts[] = 'reboot_required';
        }
        return [
            'reportedAt' => $o === null ? null : Time::fromUnix($o['at']),
            'services' => $services,
            'web' => $web === null ? null : [
                'source' => $web['source'] ?? null,
                'requestsPerSecond' => round((float) $web['requestsPerSecond'], 1),
                'errorPercent5xx' => isset($web['errorPercent5xx']) ? round((float) $web['errorPercent5xx'], 1) : null,
                'activeConnections' => $web['activeConnections'] ?? null,
            ],
            'phpFpm' => $fpm === null ? null : ['pools' => $fpm['pools'], 'processes' => $fpm['processes']],
            'databases' => $databases,
            'tls' => $tls,
            'updates' => $updates,
            'rebootRequired' => $reboot,
            // nur angemeldet (Displays übernehmen diese Felder nicht): RAID/SMART, Ende der Unterstützung, Domain-Ablauf
            'storage' => $storage,
            'eol' => $eolOut,
            'domains' => $domainsOut,
            'alerts' => $alerts,
        ];
    }

    /** @return list<int> sichtbare Messquellen der Storage Boxen */
    private static function owners(int $userId, bool $admin): array
    {
        return $admin ? [MetricsStore::POOL_OWNER, $userId] : [$userId];
    }

    /**
     * @param array{h24: float|null, d7: float|null, d30: float|null, d365: float|null}|null $p
     * @return array{h24: float|int|null, d7: float|int|null, d30: float|int|null, d365: float|int|null}
     */
    private static function roundPeaks(string $metric, ?array $p): array
    {
        return [
            'h24' => self::round($metric, $p['h24'] ?? null),
            'd7' => self::round($metric, $p['d7'] ?? null),
            'd30' => self::round($metric, $p['d30'] ?? null),
            'd365' => self::round($metric, $p['d365'] ?? null),
        ];
    }

    /** Prozent auf 1, Last auf 2 Nachkommastellen, Bytes(/s) ganzzahlig. */
    private static function round(string $metric, mixed $v): float|int|null
    {
        if (!is_int($v) && !is_float($v)) {
            return null;
        }
        return match (true) {
            in_array($metric, self::PERCENT, true) => round((float) $v, 1),
            $metric === 'load1' => round((float) $v, 2),
            in_array($metric, self::ONE_DECIMAL, true) => round((float) $v, 1),
            default => (int) round((float) $v),
        };
    }
}
