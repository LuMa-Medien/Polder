<?php

declare(strict_types=1);

namespace Polder\Metrics;

use Polder\Db\Database;
use Polder\Http\Time;
use Psr\Log\LoggerInterface;

/**
 * Ablauf der Domain-Registrierungen (docs/API.md „Dashboard: Systemzustand“): Die Cloud fragt einmal täglich (Job
 * domains.check) per RDAP das Ablaufdatum der registrierbaren Domains ab, die die Server in ihren Details melden
 * (Zertifikatsnamen, Hosts der HTTP-Statistik) – öffentliche Angaben, je Domain einmal für alle Nutzer zwischengespeichert.
 * Registrierbare Domain = eTLD+1 (mit einer kleinen Liste mehrteiliger Endungen wie co.uk); IP-Adressen und interne
 * Namen (.local, .lan, .internal, localhost) werden übergangen. Höchstens MAX_PER_RUN Abfragen je Lauf, je Domain höchstens
 * einmal am Tag, nach Fehlern frühestens nach einem Tag erneut. Warnung ab WARN_DAYS vor Ablauf. Nur für den Eigentümer.
 */
final class DomainExpiry
{
    public const WARN_DAYS = 30;
    public const MAX_PER_RUN = 200;
    public const MAX_PER_DEVICE = 100;
    /** Domains, die kein Server mehr meldet, nach so vielen Tagen vergessen */
    public const FORGET_DAYS = 30;
    private const BOOTSTRAP_URL = 'https://data.iana.org/rdap/dns.json';
    private const BOOTSTRAP_KEY = 'rdap:bootstrap';
    /** mehrteilige öffentliche Endungen (Auswahl der häufigsten) */
    private const MULTI = ['co.uk', 'org.uk', 'ac.uk', 'gov.uk', 'me.uk', 'ltd.uk', 'plc.uk', 'co.at', 'or.at', 'ac.at', 'gv.at', 'com.au', 'net.au', 'org.au',
        'co.nz', 'org.nz', 'com.br', 'com.tr', 'co.jp', 'ne.jp', 'or.jp', 'co.za', 'com.cn', 'com.mx', 'com.ar', 'com.pl', 'co.il', 'co.in', 'com.es'];
    private const INTERNAL = ['local', 'lan', 'internal', 'localhost', 'localdomain', 'home', 'corp', 'test', 'invalid', 'example', 'arpa', 'intranet'];

    public function __construct(
        private readonly Database $db,
        private readonly RdapFetcher $rdap,
        private readonly LoggerInterface $log,
    ) {
    }

    /** Registrierbare Domain eines Hostnamens oder null. */
    public static function registrable(string $host): ?string
    {
        $h = strtolower(trim($host, '. '));
        $h = (string) preg_replace('/^\*\./', '', $h);
        if ($h === '' || filter_var($h, FILTER_VALIDATE_IP) !== false || !preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)+$/D', $h) || strlen($h) > 253) {
            return null;
        }
        $labels = explode('.', $h);
        $tld = end($labels);
        if (in_array($tld, self::INTERNAL, true) || ctype_digit($tld) || str_ends_with($h, 'your-storagebox.de')) {
            return null;
        }
        $n = count($labels);
        $last2 = $labels[$n - 2] . '.' . $tld;
        if (in_array($last2, self::MULTI, true)) {
            return $n >= 3 ? $labels[$n - 3] . '.' . $last2 : null;
        }
        return $last2;
    }

    /**
     * Registrierbare Domains aus den gespeicherten Details eines Servers (Zertifikatsnamen, Hosts der HTTP-Statistik).
     *
     * @param array<string, mixed> $details
     * @return list<string>
     */
    public static function domainsOf(array $details): array
    {
        $hosts = [];
        foreach (is_array($details['tls'] ?? null) ? $details['tls'] : [] as $c) {
            foreach (is_array($c['names'] ?? null) ? $c['names'] : [] as $n) {
                $hosts[] = $n;
            }
        }
        foreach (is_array($details['http']['hosts'] ?? null) ? $details['http']['hosts'] : [] as $h) {
            $hosts[] = $h['host'] ?? null;
        }
        $out = [];
        foreach ($hosts as $h) {
            $d = is_string($h) ? self::registrable($h) : null;
            if ($d !== null && !in_array($d, $out, true) && count($out) < self::MAX_PER_DEVICE) {
                $out[] = $d;
            }
        }
        sort($out);
        return $out;
    }

    /**
     * Ablauf der Domains eines Servers für GET /devices/{id}/ops (früheste zuerst, ungeprüfte am Ende).
     *
     * @param list<string> $domains
     * @return list<array{domain: string, expiresAt: string|null, daysLeft: int|null, level: string, checkedAt: string|null, error: string|null}>
     */
    public function forDomains(array $domains, int $now): array
    {
        if ($domains === []) {
            return [];
        }
        $rows = [];
        foreach ($this->db->all(
            'SELECT domain, extract(epoch FROM expires_at)::bigint AS exp, extract(epoch FROM checked_at)::bigint AS chk, error FROM domain_expiry
             WHERE domain = ANY(?::text[])',
            ['{' . implode(',', $domains) . '}'],
        ) as $r) {
            $rows[(string) $r['domain']] = $r;
        }
        $out = [];
        foreach ($domains as $d) {
            $r = $rows[$d] ?? null;
            $exp = $r !== null && $r['exp'] !== null ? (int) $r['exp'] : null;
            $days = $exp === null ? null : (int) floor(($exp - $now) / 86400);
            $out[] = [
                'domain' => $d,
                'expiresAt' => $exp === null ? null : Time::fromUnix($exp),
                'daysLeft' => $days,
                'level' => $days === null ? 'unknown' : ($days < 0 ? 'expired' : ($days <= self::WARN_DAYS ? 'soon' : 'ok')),
                'checkedAt' => $r !== null && $r['chk'] !== null ? Time::fromUnix((int) $r['chk']) : null,
                'error' => $r !== null && is_string($r['error']) ? $r['error'] : null,
            ];
        }
        usort($out, fn (array $a, array $b): int => ($a['daysLeft'] ?? PHP_INT_MAX) <=> ($b['daysLeft'] ?? PHP_INT_MAX) ?: strcmp($a['domain'], $b['domain']));
        return $out;
    }

    /**
     * Job domains.check: gemeldete Domains aller aktiven Server sammeln, fällige per RDAP prüfen. Liefert die Zahl der Abfragen.
     */
    public function run(): int
    {
        $wanted = [];
        foreach ($this->db->all(
            "SELECT d.details FROM device_ops_details d JOIN devices v ON v.id = d.device_id
             WHERE v.revoked_at IS NULL AND v.kind = 'server' AND d.reported_at > now() - interval '3 days'",
        ) as $r) {
            $det = json_decode((string) $r['details'], true);
            foreach (is_array($det) ? self::domainsOf($det) : [] as $dom) {
                $wanted[$dom] = true;
            }
        }
        foreach (array_chunk(array_keys($wanted), 500) as $chunk) {
            $this->db->exec(
                'INSERT INTO domain_expiry (domain, last_wanted_at) SELECT unnest(?::text[]), now()
                 ON CONFLICT (domain) DO UPDATE SET last_wanted_at = now()',
                ['{' . implode(',', $chunk) . '}'],
            );
        }
        $this->db->exec("DELETE FROM domain_expiry WHERE last_wanted_at < now() - make_interval(days => ?)", [self::FORGET_DAYS]);
        $due = array_column($this->db->all(
            "SELECT domain FROM domain_expiry WHERE checked_at IS NULL OR checked_at < now() - interval '20 hours'
             ORDER BY checked_at NULLS FIRST LIMIT " . self::MAX_PER_RUN,
        ), 'domain');
        if ($due === []) {
            return 0;
        }
        $bootstrap = $this->bootstrap();
        $n = 0;
        foreach ($due as $domain) {
            $domain = (string) $domain;
            $base = self::rdapBase($bootstrap, $domain);
            $exp = null;
            $error = null;
            if ($base === null) {
                $error = 'kein RDAP-Dienst für diese Endung';
            } else {
                $n++;
                $res = $this->rdap->fetch(rtrim($base, '/') . '/domain/' . rawurlencode($domain));
                if ($res === null) {
                    $error = 'RDAP nicht erreichbar oder Domain unbekannt';
                } else {
                    $exp = self::expiration($res);
                    if ($exp === null) {
                        $error = 'kein Ablaufdatum veröffentlicht';
                    }
                }
            }
            $this->db->exec(
                'UPDATE domain_expiry SET expires_at = to_timestamp(?), checked_at = now(), error = ? WHERE domain = ?',
                [$exp, $error, $domain],
            );
        }
        $this->log->info('Domain-Ablauf geprüft', ['abfragen' => $n, 'domains' => count($due)]);
        return $n;
    }

    /**
     * RDAP-Bootstrap der IANA (Endung → Basis-URL), eine Woche zwischengespeichert.
     *
     * @return list<array{0: list<string>, 1: list<string>}>
     */
    private function bootstrap(): array
    {
        $row = $this->db->one("SELECT value, updated_at > now() - interval '7 days' AS fresh FROM system_state WHERE key = ?", [self::BOOTSTRAP_KEY]);
        $cached = $row === null ? null : json_decode((string) $row['value'], true);
        if (is_array($cached) && ($row['fresh'] ?? false) === true) {
            return $cached;
        }
        $res = $this->rdap->fetch(self::BOOTSTRAP_URL);
        $services = is_array($res['services'] ?? null) ? $res['services'] : null;
        if ($services === null) {
            return is_array($cached) ? $cached : [];
        }
        $this->db->exec(
            'INSERT INTO system_state (key, value, updated_at) VALUES (?, ?::jsonb, now())
             ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()',
            [self::BOOTSTRAP_KEY, $services],
        );
        return $services;
    }

    /**
     * Basis-URL für eine Domain (nur https).
     *
     * @param list<mixed> $services
     */
    public static function rdapBase(array $services, string $domain): ?string
    {
        $tld = substr($domain, (int) strrpos($domain, '.') + 1);
        foreach ($services as $s) {
            if (!is_array($s) || !is_array($s[0] ?? null) || !is_array($s[1] ?? null) || !in_array($tld, $s[0], true)) {
                continue;
            }
            foreach ($s[1] as $url) {
                if (is_string($url) && str_starts_with($url, 'https://')) {
                    return $url;
                }
            }
        }
        return null;
    }

    /**
     * Ablaufdatum aus einer RDAP-Antwort (events: eventAction „expiration“).
     *
     * @param array<string, mixed> $res
     */
    public static function expiration(array $res): ?int
    {
        foreach (is_array($res['events'] ?? null) ? $res['events'] : [] as $e) {
            if (is_array($e) && ($e['eventAction'] ?? null) === 'expiration' && is_string($e['eventDate'] ?? null)) {
                $t = strtotime($e['eventDate']);
                return $t === false ? null : $t;
            }
        }
        return null;
    }
}
