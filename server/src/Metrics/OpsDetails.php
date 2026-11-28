<?php

declare(strict_types=1);

namespace Polder\Metrics;

use Polder\Db\Database;
use Polder\Http\Time;

/**
 * Betriebsdetails eines Servers (docs/API.md „Dashboard: Betriebsdetails eines Servers (Drill-down)“): letzter
 * gemeldeter Stand von „ops.details“ je Gerät und die Zertifikate, die der Eigentümer „nicht mehr überwacht“.
 *
 * Ignorierte Zertifikate zählen im Dashboard nicht für tls.earliestExpiry, die Ampel und die Warnung
 * „tls_expiring“ (Dashboard::ops über ignoreEffect). Ein ignorierter Fingerprint, den der Agent 30 Tage lang nicht
 * mehr meldet, wird entfernt (beim nächsten Bericht des Geräts bzw. im Job metrics.rollup).
 *
 * Die Details verlassen den Server nur über GET /devices/{id}/ops – nie auf Displays, nie in Push/Mail.
 */
final class OpsDetails
{
    public const MAX_IGNORES = 500;
    /** Ignorierte Fingerprints, die so lange nicht gemeldet wurden, entfallen. */
    public const IGNORE_TTL = 30 * 86400;
    /** Software-Bestand älter als das gilt als nicht gemeldet (der Agent meldet ihn unverändert alle 24 h). */
    public const SOFTWARE_MAX_AGE = 3 * 86400;

    public function __construct(
        private readonly Database $db,
        private readonly MetricsStore $metrics,
        private readonly OpsChanges $changes,
        private readonly DomainExpiry $domains,
    ) {
    }

    /**
     * Gemeldete Details als aktuellen Stand merken (ersetzt den vorigen); gemeldete ignorierte Fingerprints gelten
     * damit als gesehen, lange nicht gesehene entfallen.
     *
     * @param array{tls: list<array<string, mixed>>, updates: list<array<string, mixed>>, failedUnits: list<array<string, mixed>>, http5xx: array<string, mixed>|null, errorLog: list<array<string, mixed>>, dbLoad: list<array<string, mixed>>, processes: array<string, mixed>|null, http: array<string, mixed>|null, truncated: bool} $details normalisiert (OpsDetailsInput::normalize)
     */
    public function record(string $deviceId, array $details): void
    {
        $now = $this->metrics->now();
        $fingerprints = array_values(array_filter(array_column($details['tls'], 'fingerprint'), 'is_string'));
        $this->db->transaction(function (Database $db) use ($deviceId, $details, $now, $fingerprints): void {
            $db->exec(
                'INSERT INTO device_ops_details (device_id, reported_at, details) VALUES (?, to_timestamp(?), ?::json)
                 ON CONFLICT (device_id) DO UPDATE SET reported_at = EXCLUDED.reported_at, details = EXCLUDED.details',
                [$deviceId, $now, $details],
            );
            if ($fingerprints !== []) {
                $db->exec(
                    'UPDATE device_cert_ignores SET last_seen_at = to_timestamp(?) WHERE device_id = ? AND fingerprint = ANY(?::text[])',
                    [$now, $deviceId, '{' . implode(',', $fingerprints) . '}'],
                );
            }
            $db->exec(
                'DELETE FROM device_cert_ignores WHERE device_id = ? AND last_seen_at < to_timestamp(?)',
                [$deviceId, $now - self::IGNORE_TTL],
            );
        });
    }

    /**
     * Stand für GET /devices/{id}/ops. Ohne (frische) Meldung leere Listen und reportedAt null.
     *
     * @return array<string, mixed>
     */
    public function load(string $deviceId): array
    {
        $now = $this->metrics->now();
        $row = $this->db->one(
            'SELECT extract(epoch FROM reported_at)::bigint AS at, details FROM device_ops_details
             WHERE device_id = ? AND reported_at >= to_timestamp(?)',
            [$deviceId, $now - Dashboard::OPS_MAX_AGE],
        );
        $d = $row === null ? null : json_decode((string) $row['details'], true);
        $d = is_array($d) ? $d : [];
        $software = $this->part($deviceId, 'software');
        // Ende der Unterstützung (statische Tabelle) für die gemeldeten Versionen
        $eol = $software === null ? [] : EolTable::check($software, $now);
        if ($software !== null) {
            // die vollständige Paketliste gibt es getrennt (GET /devices/{id}/ops/packages)
            unset($software['packages']);
        }
        return [
            'reportedAt' => $row === null ? null : Time::fromUnix((int) $row['at']),
            'tls' => $d['tls'] ?? [],
            'updates' => $d['updates'] ?? [],
            'failedUnits' => $d['failedUnits'] ?? [],
            'http5xx' => $d['http5xx'] ?? null,
            'http' => $d['http'] ?? null,
            'errorLog' => $d['errorLog'] ?? [],
            'dbLoad' => $d['dbLoad'] ?? [],
            'processes' => $d['processes'] ?? null,
            'truncated' =>($d['truncated'] ?? false) === true,
            'certIgnores' => $this->ignores($deviceId),
            'software' => $software,
            'runtime' => $this->part($deviceId, 'runtime'),
            'system' => $d['system'] ?? null,
            'eol' => $eol,
            'domains' => $this->domains->forDomains(DomainExpiry::domainsOf($d), $now),
            'changes' => $this->changes->list($deviceId),
        ];
    }

    /**
     * Teil „software“ bzw. „runtime“ als aktuellen Stand merken (ersetzt den vorigen); der Unterschied zum vorigen Stand
     * kommt in den Änderungsverlauf (OpsChanges).
     *
     * @param 'software'|'runtime' $part
     * @param array<string, mixed> $data normalisiert (OpsPartsInput)
     */
    public function recordPart(string $deviceId, string $part, array $data): void
    {
        $prev = $this->db->value('SELECT data FROM device_ops_parts WHERE device_id = ? AND part = ?', [$deviceId, $part]);
        $prev = is_string($prev) ? json_decode($prev, true) : null;
        if (is_array($prev)) {
            $diff = $part === 'software' ? OpsChanges::diffSoftware($prev, $data) : OpsChanges::diffRuntime($prev, $data);
            $this->changes->record($deviceId, $diff, $this->metrics->now());
        }
        $this->db->exec(
            'INSERT INTO device_ops_parts (device_id, part, reported_at, data) VALUES (?, ?, to_timestamp(?), ?::json)
             ON CONFLICT (device_id, part) DO UPDATE SET reported_at = EXCLUDED.reported_at, data = EXCLUDED.data',
            [$deviceId, $part, $this->metrics->now(), $data],
        );
    }

    /**
     * Gespeicherter Teil mit reportedAt (null ohne bzw. zu alte Meldung: Software 3 Tage – der Agent meldet sie
     * unverändert alle 24 h –, Runtime wie die Details 24 h).
     *
     * @return array<string, mixed>|null
     */
    public function part(string $deviceId, string $part): ?array
    {
        $row = $this->db->one(
            'SELECT extract(epoch FROM reported_at)::bigint AS at, data FROM device_ops_parts
             WHERE device_id = ? AND part = ? AND reported_at >= to_timestamp(?)',
            [$deviceId, $part, $this->metrics->now() - ($part === 'software' ? self::SOFTWARE_MAX_AGE : Dashboard::OPS_MAX_AGE)],
        );
        $d = $row === null ? null : json_decode((string) $row['data'], true);
        return is_array($d) ? ['reportedAt' => Time::fromUnix((int) $row['at'])] + $d : null;
    }

    /**
     * Vollständige Paketliste für GET /devices/{id}/ops/packages.
     *
     * @return array{reportedAt: string|null, packages: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public function packages(string $deviceId): array
    {
        $s = $this->part($deviceId, 'software');
        return [
            'reportedAt' => $s['reportedAt'] ?? null,
            'packages' => is_array($s['packages'] ?? null) ? $s['packages'] : [],
            'total' => (int) ($s['packagesTotal'] ?? 0),
            'truncated' => ($s['truncated'] ?? false) === true,
        ];
    }

    /** @return list<string> ignorierte Fingerprints des Geräts (sortiert) */
    public function ignores(string $deviceId): array
    {
        return array_map(
            fn (array $r): string => (string) $r['fingerprint'],
            $this->db->all('SELECT fingerprint FROM device_cert_ignores WHERE device_id = ? ORDER BY fingerprint', [$deviceId]),
        );
    }

    /**
     * Liste der ignorierten Fingerprints ersetzen. Neue gelten ab jetzt als gesehen (30 Tage Frist), bestehende
     * behalten ihren Stand.
     *
     * @param list<string> $fingerprints geprüft (OpsDetailsInput::fingerprint), ohne Doppelte
     */
    public function setIgnores(string $deviceId, array $fingerprints): void
    {
        $now = $this->metrics->now();
        $this->db->transaction(function (Database $db) use ($deviceId, $fingerprints, $now): void {
            $db->exec(
                'DELETE FROM device_cert_ignores WHERE device_id = ? AND NOT (fingerprint = ANY(?::text[]))',
                [$deviceId, '{' . implode(',', $fingerprints) . '}'],
            );
            foreach (array_chunk($fingerprints, 100) as $chunk) {
                $values = [];
                $params = [];
                foreach ($chunk as $fp) {
                    $values[] = '(?, ?, to_timestamp(?), to_timestamp(?))';
                    array_push($params, $deviceId, $fp, $now, $now);
                }
                $db->exec(
                    'INSERT INTO device_cert_ignores (device_id, fingerprint, created_at, last_seen_at) VALUES ' . implode(', ', $values) . '
                     ON CONFLICT (device_id, fingerprint) DO NOTHING',
                    $params,
                );
            }
        });
    }

    /** Lange nicht mehr gemeldete ignorierte Fingerprints aller Geräte entfernen; liefert die Anzahl. */
    public function purge(): int
    {
        return $this->db->exec(
            'DELETE FROM device_cert_ignores WHERE last_seen_at < to_timestamp(?)',
            [$this->metrics->now() - self::IGNORE_TTL],
        );
    }

    /**
     * Für das Dashboard: je Gerät mit ignorierten Zertifikaten deren Ablauf und die übrigen gemeldeten Zertifikate
     * (Ablauf, erster Name) aus dem letzten Detail-Stand. Geräte ohne Ignorierte bzw. ohne Details fehlen.
     *
     * @param list<string> $ids
     * @return array<string, array{ignored: list<int>, rest: list<array{notAfter: int, domain: string|null}>}>
     */
    public function ignoreEffect(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($this->db->all(
            "SELECT d.device_id, d.details->'tls' AS tls, array_to_json(array_agg(i.fingerprint)) AS ignores
             FROM device_ops_details d JOIN device_cert_ignores i ON i.device_id = d.device_id
             WHERE d.device_id = ANY(?::uuid[]) AND d.reported_at >= to_timestamp(?)
             GROUP BY d.device_id",
            ['{' . implode(',', $ids) . '}', $this->metrics->now() - Dashboard::OPS_MAX_AGE],
        ) as $r) {
            $tls = json_decode((string) $r['tls'], true);
            $ignores = array_flip((array) json_decode((string) $r['ignores'], true));
            $ignored = [];
            $rest = [];
            foreach (is_array($tls) ? $tls : [] as $c) {
                $at = is_array($c) && is_string($c['notAfter'] ?? null) ? strtotime($c['notAfter']) : false;
                if ($at === false) {
                    continue;
                }
                if (is_string($c['fingerprint'] ?? null) && isset($ignores[$c['fingerprint']])) {
                    $ignored[] = $at;
                } else {
                    $rest[] = ['notAfter' => $at, 'domain' => is_string($c['names'][0] ?? null) ? $c['names'][0] : null];
                }
            }
            if ($ignored !== []) {
                $out[(string) $r['device_id']] = ['ignored' => $ignored, 'rest' => $rest];
            }
        }
        return $out;
    }
}
