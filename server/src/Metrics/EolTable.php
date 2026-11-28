<?php

declare(strict_types=1);

namespace Polder\Metrics;

/**
 * Ende der Unterstützung (EOL) wichtiger Software – statische, im Repository gepflegte Tabelle (Stand 2026-11; beim
 * Erscheinen neuer Versionen ergänzen). Maßgeblich ist das Ende der Sicherheitsupdates des Herstellers bzw. bei Debian
 * und Ubuntu das Ende von LTS/Standard-Support.
 *
 * Pakete, die Debian selbst in dieser Version ausliefert (DEBIAN_SHIPS, z. B. nodejs 20 in Debian 13), bekommen ihre
 * Sicherheitsupdates von Debian – für sie gilt das Ende des Debian-Releases (via = „Debian 13“, upstreamEol = Ende beim
 * Hersteller). Fremdquellen (NodeSource, PGDG, Sury, MariaDB-Repo, Plesk, TuxCare) zählen nach dem Hersteller.
 *
 * check() vergleicht den Software-Bestand eines Servers (ops.software) damit: abgelaufen bzw. höchstens WARN_DAYS vor
 * dem Ende → Hinweis. Unbekannte Versionen werden übergangen.
 */
final class EolTable
{
    public const WARN_DAYS = 90;

    /** Produkt → Version (Zyklus) → letzter Tag der Unterstützung */
    public const TABLE = [
        'debian' => ['9' => '2022-06-30', '10' => '2024-06-30', '11' => '2026-08-31', '12' => '2028-06-30', '13' => '2030-06-30'],
        'ubuntu' => ['18.04' => '2023-05-31', '20.04' => '2025-05-31', '22.04' => '2027-06-01', '24.04' => '2029-05-31', '26.04' => '2031-05-31'],
        'php' => ['5.6' => '2018-12-31', '7.0' => '2019-01-10', '7.1' => '2019-12-01', '7.2' => '2020-11-30', '7.3' => '2021-12-06', '7.4' => '2022-11-28',
            '8.0' => '2023-11-26', '8.1' => '2025-12-31', '8.2' => '2026-12-31', '8.3' => '2027-12-31', '8.4' => '2028-12-31', '8.5' => '2029-12-31'],
        'postgresql' => ['11' => '2023-11-09', '12' => '2024-11-21', '13' => '2025-11-13', '14' => '2026-11-12', '15' => '2027-11-11', '16' => '2028-11-09',
            '17' => '2029-11-08', '18' => '2030-11-14'],
        'mariadb' => ['10.3' => '2023-05-25', '10.4' => '2024-06-18', '10.5' => '2025-06-24', '10.6' => '2026-07-06', '10.11' => '2028-02-16',
            '11.4' => '2029-05-29', '11.8' => '2028-06-04'],
        'mysql' => ['5.7' => '2023-10-31', '8.0' => '2026-04-30', '8.4' => '2032-04-30'],
        'node' => ['14' => '2023-04-30', '16' => '2023-09-11', '18' => '2025-04-30', '20' => '2026-04-30', '22' => '2027-04-30', '24' => '2028-04-30'],
        'python' => ['3.7' => '2023-06-27', '3.8' => '2024-10-07', '3.9' => '2025-10-31', '3.10' => '2026-10-31', '3.11' => '2027-10-31',
            '3.12' => '2028-10-31', '3.13' => '2029-10-31', '3.14' => '2030-10-31'],
    ];

    /** Debian-Release → Produkt → Version, die Debian selbst ausliefert (und mit Sicherheitsupdates versorgt) */
    public const DEBIAN_SHIPS = [
        '11' => ['php' => '7.4', 'postgresql' => '13', 'mariadb' => '10.5', 'python' => '3.9'],
        '12' => ['php' => '8.2', 'postgresql' => '15', 'mariadb' => '10.11', 'node' => '18', 'python' => '3.11'],
        '13' => ['php' => '8.4', 'postgresql' => '17', 'mariadb' => '11.8', 'node' => '20', 'python' => '3.13'],
    ];

    /** Kennzeichen fremder Paketquellen in Paketversionen */
    private const THIRD_PARTY_RE = '/nodesource|pgdg|sury|\+0~|maria~|\+maria|percona|mysql-community/i';

    public const LABELS = ['debian' => 'Debian', 'ubuntu' => 'Ubuntu', 'php' => 'PHP', 'postgresql' => 'PostgreSQL', 'mariadb' => 'MariaDB',
        'mysql' => 'MySQL', 'node' => 'Node.js', 'python' => 'Python'];

    /**
     * Alle bekannten Versionen eines Software-Bestands mit ihrem Ende der Unterstützung, früheste zuerst.
     *
     * @param array<string, mixed> $s gespeichertes ops.software (bzw. die Teile os, php, databases, apps, runtimes, keyPackages)
     * @return list<array{product: string, label: string, cycle: string, source: string, eol: string, daysLeft: int, level: string}>
     */
    public static function check(array $s, int $now): array
    {
        $found = [];
        // $version: Paketversion (null = unbekannt, z. B. nur „8.2“); $third: sicher aus einer Fremdquelle
        $add = function (string $product, ?string $cycle, string $source, ?string $version = null, bool $third = false) use (&$found): void {
            if ($cycle === null || !isset(self::TABLE[$product][$cycle])) {
                return;
            }
            $k = "$product:$cycle";
            $found[$k] ??= ['product' => $product, 'cycle' => $cycle, 'source' => $source, 'known' => false, 'third' => false];
            $found[$k]['known'] = $found[$k]['known'] || $version !== null || $third;
            $found[$k]['third'] = $found[$k]['third'] || $third || ($version !== null && preg_match(self::THIRD_PARTY_RE, $version) === 1);
        };
        $os = is_array($s['os'] ?? null) ? $s['os'] : [];
        $debian = null;
        if (in_array($os['id'] ?? null, ['debian', 'ubuntu'], true) && is_string($os['versionId'] ?? null)) {
            $v = $os['id'] === 'debian' ? explode('.', $os['versionId'])[0] : $os['versionId'];
            $add($os['id'], $v, 'Betriebssystem');
            $debian = $os['id'] === 'debian' ? $v : null;
        }
        foreach (is_array($s['php'] ?? null) ? $s['php'] : [] as $p) {
            if (is_array($p) && is_string($p['version'] ?? null)) {
                $flavor = $p['flavor'] ?? null;
                $add('php', $p['version'], is_string($p['path'] ?? null) ? $p['path'] : 'PHP',
                    is_string($p['packageVersion'] ?? null) && $p['packageVersion'] !== '' ? $p['packageVersion'] : null,
                    is_string($flavor) && $flavor !== 'debian');
            }
        }
        foreach (is_array($s['databases'] ?? null) ? $s['databases'] : [] as $d) {
            if (!is_array($d) || !is_string($d['version'] ?? null)) {
                continue;
            }
            $engine = $d['engine'] ?? null;
            if ($engine === 'postgresql') {
                $add('postgresql', self::major($d['version'], 1), (string) ($d['instance'] ?? ''), $d['version']);
            } elseif ($engine === 'mariadb' || $engine === 'mysql') {
                $add($engine, self::major($d['version'], 2), (string) ($d['instance'] ?? ''), $d['version']);
            }
        }
        // Pakete (auch ohne Anmeldung an der Datenbank) und Laufzeiten
        foreach (is_array($s['keyPackages'] ?? null) ? $s['keyPackages'] : [] as $p) {
            $name = is_array($p) ? ($p['name'] ?? null) : null;
            $ver = is_array($p) && is_string($p['version'] ?? null) ? $p['version'] : null;
            if (!is_string($name) || $ver === null) {
                continue;
            }
            if (preg_match('/^postgresql-(\d+)$/D', $name, $m)) {
                $add('postgresql', $m[1], $name, $ver);
            } elseif ($name === 'mariadb-server') {
                $add('mariadb', self::major($ver, 2), $name, $ver);
            } elseif ($name === 'mysql-server') {
                $add('mysql', self::major($ver, 2), $name, $ver);
            }
        }
        $runtimes = array_merge(is_array($s['runtimes'] ?? null) ? $s['runtimes'] : [], is_array($s['apps'] ?? null) ? $s['apps'] : []);
        foreach ($runtimes as $r) {
            if (!is_array($r) || !is_string($r['version'] ?? null)) {
                continue;
            }
            $name = $r['name'] ?? null;
            if ($name === 'node' || $name === 'Node.js') {
                $add('node', self::major($r['version'], 1), 'Node.js', $r['version']);
            } elseif ($name === 'python3' || $name === 'Python 3') {
                $add('python', self::major($r['version'], 2), 'Python 3', $r['version']);
            }
        }
        $out = [];
        foreach ($found as ['product' => $product, 'cycle' => $cycle, 'source' => $source, 'known' => $known, 'third' => $third]) {
            $eol = $upstream = self::TABLE[$product][$cycle];
            $via = null;
            // von Debian selbst ausgeliefert → Sicherheitsupdates bis zum Ende des Debian-Releases (wenn das später ist)
            if ($debian !== null && $known && !$third && (self::DEBIAN_SHIPS[$debian][$product] ?? null) === $cycle
                && isset(self::TABLE['debian'][$debian]) && self::TABLE['debian'][$debian] > $eol) {
                $eol = self::TABLE['debian'][$debian];
                $via = 'Debian ' . $debian;
            }
            $days = (int) floor((strtotime($eol . 'T23:59:59Z') - $now) / 86400);
            $out[] = ['product' => $product, 'label' => self::LABELS[$product] . ' ' . $cycle, 'cycle' => $cycle, 'source' => $source, 'eol' => $eol,
                'daysLeft' => $days, 'level' => $days < 0 ? 'expired' : ($days <= self::WARN_DAYS ? 'soon' : 'ok'),
                'via' => $via, 'upstreamEol' => $via === null ? null : $upstream];
        }
        usort($out, fn (array $a, array $b): int => $a['daysLeft'] <=> $b['daysLeft'] ?: strcmp($a['label'], $b['label']));
        return $out;
    }

    /** Erste $parts Zahlen einer Paket-/Programmversion („1:10.11.9-0+deb12u1“ → „10.11“; „20.18.0-1nodesource1“ → „20“). */
    public static function major(string $version, int $parts): ?string
    {
        $v = preg_replace('/^\d+:/', '', $version);
        if (!preg_match('/^(\d+)(?:\.(\d+))?/', (string) $v, $m)) {
            return null;
        }
        if ($parts === 1) {
            return $m[1];
        }
        return isset($m[2]) ? $m[1] . '.' . $m[2] : null;
    }
}
