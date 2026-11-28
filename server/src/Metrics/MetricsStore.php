<?php

declare(strict_types=1);

namespace Polder\Metrics;

use Polder\Db\Database;
use Polder\Storage\StoragePool;

/**
 * Messreihen des Dashboards (Migration 0013): Einrechnen in 5-Minuten-Eimer, Verdichtung zu Stunden und
 * Tagen, Aufbewahrung, Höchstwerte und Reihen.
 *
 * Höchstwerte ohne Vollscan: 24 h aus den 5-Minuten-Eimern (≤ 288 Zeilen je Reihe), 7 d/30 d aus den
 * Stundeneimern, 365 d aus den Tageseimern – jeweils über den Primärschlüssel (Reihe, res, t). Jeder längere
 * Zeitraum schließt die feineren Werte der kürzeren ein; so fehlt nichts, auch wenn die Verdichtung der
 * laufenden Stunde bzw. des laufenden Tages noch aussteht.
 */
final class MetricsStore
{
    public const RES_5MIN = 1;
    public const RES_HOUR = 2;
    public const RES_DAY = 3;
    /** Eimerlänge in Sekunden je Auflösung */
    public const STEP = [self::RES_5MIN => 300, self::RES_HOUR => 3600, self::RES_DAY => 86400];
    /** Aufbewahrung in Sekunden: 5 min 8 Tage, Stunde 400 Tage, Tag 5 Jahre */
    public const KEEP = [self::RES_5MIN => 8 * 86400, self::RES_HOUR => 400 * 86400, self::RES_DAY => 1827 * 86400];
    /** Messquelle „Speicherpool“ in storage_box_metrics.owner (sonst users.id) */
    public const POOL_OWNER = 0;
    /** Meldungen in kürzerem Abstand (Sekunden) werden verworfen (Agent sendet höchstens alle 20 s). */
    public const MIN_GAP = 5;
    /** Gewicht einer Meldung höchstens so viele Sekunden (ein 5-Minuten-Eimer). */
    private const MAX_WEIGHT = 300;
    private const ROLLUP_STATE = 'metrics:rollup';
    /** Spalten von device_metrics: Wertname => [Gewichtsspalte, Summenspalte, Maximumspalte] */
    private const DEVICE_VALUES = [
        'cpuPercent' => ['cpu_w', 'cpu_sum', 'cpu_max'],
        'memoryPercent' => ['mem_w', 'mem_sum', 'mem_max'],
        'load1' => ['load_w', 'load_sum', 'load_max'],
        'rxBps' => ['net_w', 'rx_sum', 'rx_max'],
        'txBps' => ['net_w', 'tx_sum', 'tx_max'],
        // Betriebsdaten (Migration 0015)
        'webRps' => ['web_w', 'rps_sum', 'rps_max'],
        'dbConnections' => ['db_w', 'dbconn_sum', 'dbconn_max'],
        'dbQps' => ['db_w', 'qps_sum', 'qps_max'],
    ];
    /** Namen der Server-Werte (Höchstwerte und Reihen) */
    public const DEVICE_METRICS = ['cpuPercent', 'memoryPercent', 'load1', 'rxBps', 'txBps', 'webRps', 'dbConnections', 'dbQps'];
    /** Spalten von filesystem_metrics bzw. storage_box_metrics: Wertname => [Gewicht, Summe, Maximum] */
    private const VOLUME_VALUES = [
        'usedPercent' => ['weight', 'used_pct_sum', 'used_pct_max'],
        'usedBytes' => ['weight', null, 'used_bytes_max'],
    ];

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /**
     * @param (\Closure(): int)|null $clock Unix-Zeit (Tests fälschen sie)
     */
    public function __construct(
        private readonly Database $db,
        ?\Closure $clock = null,
        private readonly string $mountsFile = '/proc/self/mounts',
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function now(): int
    {
        return ($this->clock)();
    }

    /** Beginn des Eimers, in den $ts fällt. */
    public static function bucket(int $ts, int $res): int
    {
        $step = self::STEP[$res];
        return intdiv($ts, $step) * $step;
    }

    /**
     * Heartbeat-Messwerte einrechnen: letzte Meldung merken, laufenden 5-Minuten-Eimer des Geräts, seiner
     * Dateisysteme und der darauf eingebundenen Storage Boxen per UPSERT ergänzen. Liefert false, wenn die
     * Meldung verworfen wurde (kürzer als MIN_GAP nach der vorigen).
     *
     * @param array<string, mixed> $m normalisiert (MetricsInput::normalize)
     */
    public function recordHeartbeat(string $deviceId, int $userId, array $m): bool
    {
        $now = $this->now();
        return $this->db->transaction(function (Database $db) use ($deviceId, $userId, $m, $now): bool {
            $fresh = $db->value(
                'INSERT INTO device_metrics_latest (device_id, reported_at, metrics) VALUES (?, to_timestamp(?), ?::jsonb)
                 ON CONFLICT (device_id) DO UPDATE SET reported_at = EXCLUDED.reported_at, metrics = EXCLUDED.metrics
                 WHERE device_metrics_latest.reported_at <= EXCLUDED.reported_at - make_interval(secs => ?)
                 RETURNING 1',
                [$deviceId, $now, $m, self::MIN_GAP],
            );
            if ($fresh === null) {
                return false;
            }
            $t = self::bucket($now, self::RES_5MIN);
            $w = min(self::MAX_WEIGHT, max(1, (int) ($m['intervalSeconds'] ?? 20)));
            $this->upsertDevice($db, $deviceId, $t, $w, $m);
            $fsRows = [];
            $boxes = [];
            foreach ($m['filesystems'] ?? [] as $fs) {
                $pct = $fs['usedBytes'] / $fs['totalBytes'] * 100;
                $fsRows[] = [$fs['mount'], $pct, (int) $fs['usedBytes'], (int) $fs['totalBytes']];
                $box = $fs['storageBox'] ?? null;
                if (is_array($box)) {
                    // dieselbe Box über mehrere Mounts (Sub-Accounts): der höchste Stand zählt
                    $prev = $boxes[$box['account']] ?? null;
                    if ($prev === null || $pct > $prev[0]) {
                        $boxes[$box['account']] = [$pct, (int) $fs['usedBytes'], (int) $fs['totalBytes']];
                    }
                }
            }
            if ($fsRows !== []) {
                $values = [];
                $params = [];
                foreach ($fsRows as [$mount, $pct, $used, $total]) {
                    $values[] = '(?, ?, 1, to_timestamp(?), ?, ?, ?, ?, ?)';
                    array_push($params, $deviceId, $mount, $t, $w, $pct * $w, $pct, $used, $total);
                }
                $db->exec(
                    'INSERT INTO filesystem_metrics AS f (device_id, mount, res, t, weight, used_pct_sum, used_pct_max, used_bytes_max, capacity_bytes)
                     VALUES ' . implode(', ', $values) . '
                     ON CONFLICT (device_id, mount, res, t) DO UPDATE SET ' . self::volumeMerge('f'),
                    $params,
                );
            }
            foreach ($boxes as $account => [$pct, $used, $total]) {
                $this->upsertBox($db, (string) $account, $userId, $t, $w, $pct, $used, $total);
            }
            return true;
        });
    }

    /**
     * Betriebsdaten (Feld „ops“ des Heartbeats) als aktuellen Stand des Geräts merken; ersetzt den vorigen Stand.
     *
     * @param array<string, mixed> $ops normalisiert (OpsInput::normalize)
     */
    public function recordOps(string $deviceId, array $ops): void
    {
        $this->db->exec(
            'INSERT INTO device_ops_latest (device_id, reported_at, ops) VALUES (?, to_timestamp(?), ?::jsonb)
             ON CONFLICT (device_id) DO UPDATE SET reported_at = EXCLUDED.reported_at, ops = EXCLUDED.ops',
            [$deviceId, $this->now(), $ops],
        );
    }

    /**
     * Messung der Boxen des Speicherpools (monitor.check, statvfs alle 10 Minuten) in dieselben Reihen wie die
     * Agents schreiben. Nur erreichbare Boxen mit frischen Messwerten; die Kennung (account) kommt aus der
     * Mount-Quelle und wird an der Box gemerkt. Liefert die Anzahl eingerechneter Boxen.
     */
    public function recordPool(StoragePool $pool): int
    {
        $t = self::bucket($this->now(), self::RES_5MIN);
        $n = 0;
        $rows = $this->db->all(
            'SELECT id, capacity_bytes, used_bytes, account, host FROM storage_boxes
             WHERE capacity_bytes > 0 AND used_bytes IS NOT NULL AND stats_at > now() - make_interval(secs => ?)
             ORDER BY id',
            [StoragePool::STATS_INTERVAL],
        );
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            if (!$pool->isAvailable($id)) {
                continue;
            }
            $ident = StorageBoxIdent::forPath($pool->box($id)->root(), $this->mountsFile);
            if ($ident !== null && ($ident['account'] !== $r['account'] || $ident['host'] !== $r['host'])) {
                $this->db->exec('UPDATE storage_boxes SET account = ?, host = ? WHERE id = ?', [$ident['account'], $ident['host'], $id]);
                $r['account'] = $ident['account'];
            }
            $capacity = (int) $r['capacity_bytes'];
            $used = min($capacity, (int) $r['used_bytes']);
            $this->upsertBox($this->db, self::poolBoxKey($id, $r['account']), self::POOL_OWNER, $t, self::MAX_WEIGHT, $used / $capacity * 100, $used, $capacity);
            $n++;
        }
        return $n;
    }

    /** Kennung einer Pool-Box im Dashboard: account, sonst pool-<Box-Nummer>. */
    public static function poolBoxKey(int $boxId, mixed $account): string
    {
        return is_string($account) && $account !== '' ? $account : 'pool-' . $boxId;
    }

    /**
     * Verdichten und Aufräumen (Job metrics.rollup, Scheduler in jedem Takt): Stundeneimer ab der Stunde vor dem
     * letzten Lauf aus den 5-Minuten-Eimern neu berechnen, Tageseimer der betroffenen Tage aus den Stunden,
     * danach alles löschen, was älter als die Aufbewahrung ist. Wiederholbar (Ergebnis hängt nur von den
     * feineren Eimern ab).
     *
     * @return array{from: int, deleted: int}
     */
    public function rollup(): array
    {
        $now = $this->now();
        $last = $this->db->value("SELECT (value->>'at')::bigint FROM system_state WHERE key = ?", [self::ROLLUP_STATE]);
        // nie weiter zurück als die 5-Minuten-Eimer reichen (sonst würden volle Stunden aus Resten überschrieben)
        $oldest = self::bucket($now - self::KEEP[self::RES_5MIN], self::RES_HOUR) + self::STEP[self::RES_HOUR];
        $from = max(self::bucket(is_int($last) ? min($last, $now) : 0, self::RES_HOUR) - self::STEP[self::RES_HOUR], $oldest);
        $fromDay = self::bucket($from, self::RES_DAY);
        $deleted = 0;
        $this->db->transaction(function (Database $db) use ($from, $fromDay, $now, &$deleted): void {
            $this->aggregate($db, self::RES_5MIN, self::RES_HOUR, $from);
            $this->aggregate($db, self::RES_HOUR, self::RES_DAY, $fromDay);
            foreach (['device_metrics', 'filesystem_metrics', 'storage_box_metrics'] as $table) {
                foreach (self::KEEP as $res => $keep) {
                    $deleted += $db->exec("DELETE FROM $table WHERE res = ? AND t < to_timestamp(?)", [$res, $now - $keep]);
                }
            }
            $db->exec(
                'INSERT INTO system_state (key, value, updated_at) VALUES (?, ?::jsonb, now())
                 ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()',
                [self::ROLLUP_STATE, ['at' => $now]],
            );
        });
        return ['from' => $from, 'deleted' => $deleted];
    }

    /**
     * Höchstwerte der Server-Werte je Gerät.
     *
     * @param list<string> $deviceIds
     * @return array<string, array<string, array{h24: float|null, d7: float|null, d30: float|null, d365: float|null}>>
     */
    public function devicePeaks(array $deviceIds): array
    {
        if ($deviceIds === []) {
            return [];
        }
        $cols = array_map(fn (array $c): string => $c[2], self::DEVICE_VALUES);
        $out = [];
        foreach ($this->peaks('device_metrics', ['device_id'], $cols, 'm.device_id = ANY(?::uuid[])', [self::pgArray($deviceIds)]) as $r) {
            $out[(string) $r['device_id']] = $r['peaks'];
        }
        return $out;
    }

    /**
     * Höchstwerte der Belegung (Prozent) je Gerät und Mountpunkt.
     *
     * @param list<string> $deviceIds
     * @return array<string, array<string, array{h24: float|null, d7: float|null, d30: float|null, d365: float|null}>>
     */
    public function filesystemPeaks(array $deviceIds): array
    {
        if ($deviceIds === []) {
            return [];
        }
        $out = [];
        foreach ($this->peaks('filesystem_metrics', ['device_id', 'mount'], ['usedPercent' => 'used_pct_max'], 'm.device_id = ANY(?::uuid[])', [self::pgArray($deviceIds)]) as $r) {
            $out[(string) $r['device_id']][(string) $r['mount']] = $r['peaks']['usedPercent'];
        }
        return $out;
    }

    /**
     * Höchstwerte der Belegung (Prozent) je Storage Box, zusammengeführt über die sichtbaren Messquellen.
     *
     * @param list<string> $boxes
     * @param list<int> $owners
     * @return array<string, array{h24: float|null, d7: float|null, d30: float|null, d365: float|null}>
     */
    public function storageBoxPeaks(array $boxes, array $owners): array
    {
        if ($boxes === [] || $owners === []) {
            return [];
        }
        $out = [];
        foreach ($this->peaks('storage_box_metrics', ['box'], ['usedPercent' => 'used_pct_max'],
            'm.box = ANY(?::text[]) AND m.owner = ANY(?::bigint[])', [self::pgArray($boxes), self::pgArray($owners)]) as $r) {
            $out[(string) $r['box']] = $r['peaks']['usedPercent'];
        }
        return $out;
    }

    /**
     * Ältester Stand je Box in den letzten 30 Tagen (Stundeneimer, belegte Bytes) für die Zuwachs-Hochrechnung.
     *
     * @param list<string> $boxes
     * @param list<int> $owners
     * @return array<string, array{t: int, usedBytes: int}>
     */
    public function storageBoxBaseline(array $boxes, array $owners): array
    {
        if ($boxes === [] || $owners === []) {
            return [];
        }
        $rows = $this->db->all(
            sprintf(
                'SELECT DISTINCT ON (box) box, extract(epoch FROM t)::bigint AS ts, used_bytes_max FROM storage_box_metrics
                 WHERE box = ANY(?::text[]) AND owner = ANY(?::bigint[]) AND res = %d AND t >= to_timestamp(%d)
                 ORDER BY box, t, used_bytes_max DESC',
                self::RES_HOUR,
                $this->now() - 30 * 86400,
            ),
            [self::pgArray($boxes), self::pgArray($owners)],
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r['box']] = ['t' => (int) $r['ts'], 'usedBytes' => (int) $r['used_bytes_max']];
        }
        return $out;
    }

    /**
     * Reihe eines Server-Werts (DEVICE_METRICS: cpuPercent, memoryPercent, load1, rxBps, txBps, webRps, dbConnections, dbQps).
     *
     * @return list<array{t: string, avg: float, max: float|null}>
     */
    public function deviceSeries(string $deviceId, string $metric, string $range): array
    {
        [$w, $sum, $max] = self::DEVICE_VALUES[$metric] ?? throw new \InvalidArgumentException("Unbekannter Wert: $metric");
        return $this->series('device_metrics', $w, $sum, $max, 'device_id = ?', [$deviceId], $range);
    }

    /**
     * Reihe der Belegung eines Dateisystems (Prozent).
     *
     * @return list<array{t: string, avg: float, max: float|null}>
     */
    public function filesystemSeries(string $deviceId, string $mount, string $range): array
    {
        return $this->series('filesystem_metrics', 'weight', 'used_pct_sum', 'used_pct_max', 'device_id = ? AND mount = ?', [$deviceId, $mount], $range);
    }

    /**
     * Reihe einer Storage Box (usedPercent bzw. usedBytes), zusammengeführt über die sichtbaren Messquellen.
     *
     * @param list<int> $owners
     * @return list<array{t: string, avg: float, max: float|null}>
     */
    public function storageBoxSeries(string $box, array $owners, string $metric, string $range): array
    {
        [$w, $sum, $max] = self::VOLUME_VALUES[$metric] ?? throw new \InvalidArgumentException("Unbekannter Wert: $metric");
        return $this->series('storage_box_metrics', $w, $sum, $max, 'box = ? AND owner = ANY(?::bigint[])', [$box, self::pgArray($owners)], $range);
    }

    /**
     * Auflösung und Beginn eines Zeitraums (24h, 7d, 30d, 365d); null = unbekannt.
     *
     * @return array{0: int, 1: int}|null
     */
    public static function range(string $range, int $now): ?array
    {
        return match ($range) {
            '24h' => [self::RES_5MIN, $now - 86400],
            '7d' => [self::RES_HOUR, $now - 7 * 86400],
            '30d' => [self::RES_HOUR, $now - 30 * 86400],
            '365d' => [self::RES_DAY, $now - 365 * 86400],
            default => null,
        };
    }

    /** @param array<string, mixed> $m */
    private function upsertDevice(Database $db, string $deviceId, int $t, int $w, array $m): void
    {
        $cpu = $m['cpu'] ?? null;
        $mem = $m['memory'] ?? null;
        $load = $m['load'] ?? null;
        $net = $m['network'] ?? null;
        $web = $m['web'] ?? null;
        $dbs = $m['databases'] ?? null;
        $memPct = $mem === null ? null : $mem['usedBytes'] / $mem['totalBytes'] * 100;
        $memMax = $mem === null ? null : $mem['maxUsedBytes'] / $mem['totalBytes'] * 100;
        $values = [
            [$cpu === null ? null : $cpu['percent'], $cpu === null ? null : $cpu['max']],
            [$memPct, $memMax],
            [$load === null ? null : $load[0], $load === null ? null : $load[0]],
        ];
        $params = [$deviceId, $t];
        foreach ($values as [$avg, $max]) {
            array_push($params, $avg === null ? 0 : $w, $avg === null ? 0.0 : $avg * $w, $max);
        }
        array_push(
            $params,
            $net === null ? 0 : $w,
            $net === null ? 0.0 : $net['rxBps'] * $w,
            $net === null ? null : $net['maxRxBps'],
            $net === null ? 0.0 : $net['txBps'] * $w,
            $net === null ? null : $net['maxTxBps'],
            $web === null ? 0 : $w,
            $web === null ? 0.0 : $web['requestsPerSecond'] * $w,
            $web === null ? null : $web['maxRequestsPerSecond'],
        );
        // Datenbanken: Summe über alle Instanzen (Verbindungen, Abfragen/s; Instanzen ohne Abfragen/s zählen 0)
        $conn = $dbs === null ? null : (float) array_sum(array_column($dbs, 'connections'));
        $qps = $dbs === null ? null : (float) array_sum(array_map(fn (array $d): float => (float) ($d['queriesPerSecond'] ?? 0), $dbs));
        array_push($params, $dbs === null ? 0 : $w, $conn === null ? 0.0 : $conn * $w, $conn, $qps === null ? 0.0 : $qps * $w, $qps);
        $merge = [];
        foreach (['cpu', 'mem', 'load'] as $p) {
            $merge[] = "{$p}_w = d.{$p}_w + EXCLUDED.{$p}_w, {$p}_sum = d.{$p}_sum + EXCLUDED.{$p}_sum, {$p}_max = greatest(d.{$p}_max, EXCLUDED.{$p}_max)";
        }
        $merge[] = 'net_w = d.net_w + EXCLUDED.net_w, rx_sum = d.rx_sum + EXCLUDED.rx_sum, rx_max = greatest(d.rx_max, EXCLUDED.rx_max),
                    tx_sum = d.tx_sum + EXCLUDED.tx_sum, tx_max = greatest(d.tx_max, EXCLUDED.tx_max)';
        $merge[] = 'web_w = d.web_w + EXCLUDED.web_w, rps_sum = d.rps_sum + EXCLUDED.rps_sum, rps_max = greatest(d.rps_max, EXCLUDED.rps_max)';
        $merge[] = 'db_w = d.db_w + EXCLUDED.db_w, dbconn_sum = d.dbconn_sum + EXCLUDED.dbconn_sum, dbconn_max = greatest(d.dbconn_max, EXCLUDED.dbconn_max),
                    qps_sum = d.qps_sum + EXCLUDED.qps_sum, qps_max = greatest(d.qps_max, EXCLUDED.qps_max)';
        $db->exec(
            'INSERT INTO device_metrics AS d (device_id, res, t, cpu_w, cpu_sum, cpu_max, mem_w, mem_sum, mem_max,
                    load_w, load_sum, load_max, net_w, rx_sum, rx_max, tx_sum, tx_max,
                    web_w, rps_sum, rps_max, db_w, dbconn_sum, dbconn_max, qps_sum, qps_max)
             VALUES (?, 1, to_timestamp(?), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (device_id, res, t) DO UPDATE SET ' . implode(', ', $merge),
            $params,
        );
    }

    private function upsertBox(Database $db, string $box, int $owner, int $t, int $w, float $pct, int $used, int $capacity): void
    {
        $db->exec(
            'INSERT INTO storage_box_metrics AS f (box, owner, res, t, weight, used_pct_sum, used_pct_max, used_bytes_max, capacity_bytes)
             VALUES (?, ?, 1, to_timestamp(?), ?, ?, ?, ?, ?)
             ON CONFLICT (box, owner, res, t) DO UPDATE SET ' . self::volumeMerge('f'),
            [$box, $owner, $t, $w, $pct * $w, $pct, $used, $capacity],
        );
    }

    private static function volumeMerge(string $alias): string
    {
        return "weight = $alias.weight + EXCLUDED.weight, used_pct_sum = $alias.used_pct_sum + EXCLUDED.used_pct_sum,
                used_pct_max = greatest($alias.used_pct_max, EXCLUDED.used_pct_max),
                used_bytes_max = greatest($alias.used_bytes_max, EXCLUDED.used_bytes_max), capacity_bytes = EXCLUDED.capacity_bytes";
    }

    /** Eimer der Auflösung $to ab $from aus den Eimern der Auflösung $fine neu berechnen (überschreibt). */
    private function aggregate(Database $db, int $fine, int $to, int $from): void
    {
        $step = self::STEP[$to];
        $bucket = "to_timestamp(floor(extract(epoch FROM t) / $step) * $step)";
        $db->exec(
            "INSERT INTO device_metrics (device_id, res, t, cpu_w, cpu_sum, cpu_max, mem_w, mem_sum, mem_max,
                    load_w, load_sum, load_max, net_w, rx_sum, rx_max, tx_sum, tx_max,
                    web_w, rps_sum, rps_max, db_w, dbconn_sum, dbconn_max, qps_sum, qps_max)
             SELECT device_id, $to, $bucket, sum(cpu_w), sum(cpu_sum), max(cpu_max), sum(mem_w), sum(mem_sum), max(mem_max),
                    sum(load_w), sum(load_sum), max(load_max), sum(net_w), sum(rx_sum), max(rx_max), sum(tx_sum), max(tx_max),
                    sum(web_w), sum(rps_sum), max(rps_max), sum(db_w), sum(dbconn_sum), max(dbconn_max), sum(qps_sum), max(qps_max)
             FROM device_metrics WHERE res = ? AND t >= to_timestamp(?) GROUP BY device_id, 3
             ON CONFLICT (device_id, res, t) DO UPDATE SET cpu_w = EXCLUDED.cpu_w, cpu_sum = EXCLUDED.cpu_sum, cpu_max = EXCLUDED.cpu_max,
                    mem_w = EXCLUDED.mem_w, mem_sum = EXCLUDED.mem_sum, mem_max = EXCLUDED.mem_max,
                    load_w = EXCLUDED.load_w, load_sum = EXCLUDED.load_sum, load_max = EXCLUDED.load_max,
                    net_w = EXCLUDED.net_w, rx_sum = EXCLUDED.rx_sum, rx_max = EXCLUDED.rx_max,
                    tx_sum = EXCLUDED.tx_sum, tx_max = EXCLUDED.tx_max,
                    web_w = EXCLUDED.web_w, rps_sum = EXCLUDED.rps_sum, rps_max = EXCLUDED.rps_max,
                    db_w = EXCLUDED.db_w, dbconn_sum = EXCLUDED.dbconn_sum, dbconn_max = EXCLUDED.dbconn_max,
                    qps_sum = EXCLUDED.qps_sum, qps_max = EXCLUDED.qps_max",
            [$fine, $from],
        );
        $volume = 'weight = EXCLUDED.weight, used_pct_sum = EXCLUDED.used_pct_sum, used_pct_max = EXCLUDED.used_pct_max,
                   used_bytes_max = EXCLUDED.used_bytes_max, capacity_bytes = EXCLUDED.capacity_bytes';
        // Kapazität: die zuletzt gemessene im Eimer (größte Zeit), Belegung: Maximum
        $db->exec(
            "INSERT INTO filesystem_metrics (device_id, mount, res, t, weight, used_pct_sum, used_pct_max, used_bytes_max, capacity_bytes)
             SELECT device_id, mount, $to, $bucket, sum(weight), sum(used_pct_sum), max(used_pct_max), max(used_bytes_max),
                    (array_agg(capacity_bytes ORDER BY t DESC))[1]
             FROM filesystem_metrics WHERE res = ? AND t >= to_timestamp(?) GROUP BY device_id, mount, 4
             ON CONFLICT (device_id, mount, res, t) DO UPDATE SET $volume",
            [$fine, $from],
        );
        $db->exec(
            "INSERT INTO storage_box_metrics (box, owner, res, t, weight, used_pct_sum, used_pct_max, used_bytes_max, capacity_bytes)
             SELECT box, owner, $to, $bucket, sum(weight), sum(used_pct_sum), max(used_pct_max), max(used_bytes_max),
                    (array_agg(capacity_bytes ORDER BY t DESC))[1]
             FROM storage_box_metrics WHERE res = ? AND t >= to_timestamp(?) GROUP BY box, owner, 4
             ON CONFLICT (box, owner, res, t) DO UPDATE SET $volume",
            [$fine, $from],
        );
    }

    /**
     * Höchstwerte über 24 h, 7 d, 30 d, 365 d je Reihe (Zeitraum ohne Daten → null).
     *
     * @param list<string> $keys Schlüsselspalten der Reihe
     * @param array<string, string> $cols Wertname => Maximumspalte
     * @param list<mixed> $params
     * @return list<array<string, mixed>> Schlüsselspalten + 'peaks' => [Wertname => [h24, d7, d30, d365]]
     */
    private function peaks(string $table, array $keys, array $cols, string $where, array $params): array
    {
        $now = $this->now();
        $select = [];
        foreach (array_values($cols) as $i => $col) {
            $select[] = sprintf(
                'max(m.%1$s) FILTER (WHERE m.res = 1) AS p%2$d_h24,
                 max(m.%1$s) FILTER (WHERE m.res = 1 OR (m.res = 2 AND m.t >= to_timestamp(%3$d))) AS p%2$d_d7,
                 max(m.%1$s) FILTER (WHERE m.res <= 2) AS p%2$d_d30, max(m.%1$s) AS p%2$d_d365',
                $col,
                $i,
                $now - 7 * 86400,
            );
        }
        $keyList = implode(', ', array_map(fn (string $k): string => "m.$k", $keys));
        $rows = $this->db->all(
            sprintf(
                'SELECT %s, %s FROM %s m
                 WHERE %s AND ((m.res = 1 AND m.t >= to_timestamp(%d)) OR (m.res = 2 AND m.t >= to_timestamp(%d))
                               OR (m.res = 3 AND m.t >= to_timestamp(%d)))
                 GROUP BY %s',
                $keyList,
                implode(', ', $select),
                $table,
                $where,
                $now - 86400,
                $now - 30 * 86400,
                $now - 365 * 86400,
                $keyList,
            ),
            $params,
        );
        $out = [];
        foreach ($rows as $r) {
            $row = array_intersect_key($r, array_flip($keys));
            foreach (array_keys($cols) as $i => $name) {
                $row['peaks'][$name] = [
                    'h24' => self::float($r["p{$i}_h24"]),
                    'd7' => self::float($r["p{$i}_d7"]),
                    'd30' => self::float($r["p{$i}_d30"]),
                    'd365' => self::float($r["p{$i}_d365"]),
                ];
            }
            $out[] = $row;
        }
        return $out;
    }

    /**
     * @param list<mixed> $params
     * @return list<array{t: string, avg: float, max: float|null}>
     */
    private function series(string $table, string $w, ?string $sum, string $max, string $where, array $params, string $range): array
    {
        $now = $this->now();
        [$res, $from] = self::range($range, $now) ?? throw new \InvalidArgumentException("Unbekannter Zeitraum: $range");
        // ohne Summenspalte (belegte Bytes) ist das Mittel der Mittelwert der Maxima
        $avg = $sum === null ? "avg($max)" : "sum($sum) / sum($w)";
        $rows = $this->db->all(
            sprintf(
                'SELECT extract(epoch FROM t)::bigint AS ts, %s AS avg, max(%s) AS max FROM %s
                 WHERE %s AND res = %d AND t >= to_timestamp(%d)
                 GROUP BY t HAVING sum(%s) > 0 ORDER BY t',
                $avg,
                $max,
                $table,
                $where,
                $res,
                self::bucket($from, $res),
                $w,
            ),
            $params,
        );
        return array_map(fn (array $r): array => [
            't' => gmdate('Y-m-d\TH:i:s\Z', (int) $r['ts']),
            'avg' => (float) $r['avg'],
            'max' => self::float($r['max']),
        ], $rows);
    }

    private static function float(mixed $v): ?float
    {
        return $v === null ? null : (float) $v;
    }

    /** @param list<string|int> $values */
    private static function pgArray(array $values): string
    {
        return '{' . implode(',', array_map(fn (string|int $v): string => '"' . addcslashes((string) $v, '"\\') . '"', $values)) . '}';
    }
}
