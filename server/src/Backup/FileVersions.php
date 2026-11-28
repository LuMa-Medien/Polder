<?php

declare(strict_types=1);

namespace Polder\Backup;

use Polder\Db\Database;
use Polder\Http\ApiException;
use Polder\Http\Time;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Versionen einer Datei über alle Datei-Snapshots eines Geräts (docs/API.md „Versionen einer Datei“).
 *
 * Ein Aufruf von „restic find --json <Muster>“ durchsucht alle Snapshots auf einmal; das Muster ist der absolute Pfad,
 * in dem die Platzhalterzeichen von restic (* ? [ \) als Zeichenklasse stehen – es trifft also genau diese Datei und
 * restic steigt nur in die Ordner entlang des Pfads ab (keine vollständige Liste je Snapshot). Ohne Shell, als
 * Argumentliste, mit Zeitlimit und ohne Sperre (--no-lock).
 *
 * Aufeinanderfolgende Snapshots mit gleicher Änderungszeit und Größe bilden eine Version (Spanne von … bis …); fehlt
 * die Datei in einem Snapshot dazwischen, beginnt danach eine neue. Grundlage ist die Snapshot-Liste der Datenbank
 * (dieselben IDs wie GET …/snapshots, ohne Datenbank-Dumps). Eine Inhalts-Kennung liefert restic find nicht (dafür
 * müsste jeder Stand gelesen werden) – Änderungszeit und Größe genügen, wie beim inkrementellen Backup selbst.
 *
 * Das Ergebnis bleibt kurz im Cache (5 min, Schlüssel ändert sich mit jedem neuen Snapshot), verschlüsselt mit einem
 * aus dem Backup-Passwort abgeleiteten Schlüssel: Dateinamen liegen nie im Klartext auf der Platte. Abgelaufene Einträge
 * räumt maintenance.cleanup stündlich weg.
 *
 * Schonung des Servers: je Nutzer höchstens eine Suche gleichzeitig (pg_try_advisory_lock, sonst 429 rate_limited); ein
 * Fehlschlag (auch Zeitüberschreitung) wird je Repository und Snapshot-Stand FAIL_TTL lang gemerkt (503
 * storage_unavailable ohne neuen restic-Aufruf). Das Zeitlimit liegt weit unter fastcgi_read_timeout (nginx) und
 * request_terminate_timeout (PHP-FPM, beide 3600 s); restic endet spätestens kurz danach auch dann, wenn PHP es nicht
 * mehr beenden kann (ResticRunner: coreutils timeout).
 */
final class FileVersions
{
    public const FIND_TIMEOUT = 300;
    public const CACHE_TTL = 300;
    /** So lange antwortet der Server nach einem Fehlschlag von restic find mit 503, ohne es erneut zu versuchen. */
    public const FAIL_TTL = 120;
    /** Erster Schlüssel der Sperre je Nutzer (pg_try_advisory_lock(LOCK_CLASS, user_id)) – „LFV“. */
    public const LOCK_CLASS = 0x4C4656;
    /** Retry-After bei 429 (eine Suche dauert meist Sekunden, höchstens FIND_TIMEOUT). */
    public const BUSY_RETRY_AFTER = 10;
    /** Höchstens so viele Versionen in der Antwort (neueste zuerst); mehr → truncated */
    public const MAX_VERSIONS = 1000;

    private readonly LoggerInterface $log;

    public function __construct(
        private readonly Database $db,
        private readonly SnapshotBrowser $browser,
        private readonly ResticRunner $restic,
        private readonly CacheItemPoolInterface $cache,
        ?LoggerInterface $log = null,
    ) {
        $this->log = $log ?? new NullLogger();
    }

    /**
     * Muster für restic find, das genau diesen Pfad trifft: Platzhalter als Zeichenklasse ([*], [?], [[], [\\]).
     * Der Pfad ist schon normalisiert (absolut, ohne „.“/„..“, ohne doppelte „/“), beginnt also nie mit „!“.
     */
    public static function findPattern(string $path): string
    {
        return strtr($path, ['*' => '[*]', '?' => '[?]', '[' => '[[]', '\\' => '[\\\\]']);
    }

    /**
     * Versionen bilden.
     *
     * @param list<array{id: string, time: string}> $snapshots Datei-Snapshots, älteste zuerst
     * @param array<string, array{mtime: string, size: int}> $hits Snapshot-ID → Stand der Datei in diesem Snapshot
     * @return array{versions: list<array<string, mixed>>, deletedInLatest: bool, deletedSince: ?string, truncated: bool}
     */
    public static function group(array $snapshots, array $hits): array
    {
        $spans = [];
        $prevIndex = null;
        foreach ($snapshots as $i => $s) {
            $hit = $hits[$s['id']] ?? null;
            if ($hit === null) {
                continue;
            }
            $key = self::mtimeKey($hit['mtime']) . '|' . $hit['size'];
            $n = count($spans);
            if ($n > 0 && $prevIndex === $i - 1 && $spans[$n - 1]['key'] === $key) {
                $spans[$n - 1]['last'] = $i;
                $spans[$n - 1]['count']++;
            } else {
                $spans[] = ['key' => $key, 'first' => $i, 'last' => $i, 'count' => 1, 'mtime' => $hit['mtime'], 'size' => $hit['size']];
            }
            $prevIndex = $i;
        }
        $latest = count($snapshots) - 1;
        $deleted = $spans !== [] && $spans[count($spans) - 1]['last'] !== $latest;
        $deletedSince = $deleted ? Time::iso($snapshots[$spans[count($spans) - 1]['last'] + 1]['time']) : null;
        $versions = [];
        foreach (array_reverse($spans) as $sp) {
            $first = $snapshots[$sp['first']];
            $last = $snapshots[$sp['last']];
            $versions[] = [
                // Herunterladen über diesen Snapshot (der jüngste der Spanne: ihn entfernt die Aufbewahrung zuletzt)
                'snapshotId' => $last['id'],
                'time' => Time::iso($last['time']),
                'firstSnapshotId' => $first['id'],
                'from' => Time::iso($first['time']),
                'until' => Time::iso($last['time']),
                'snapshotCount' => $sp['count'],
                'mtime' => Time::iso($sp['mtime']),
                'size' => $sp['size'],
                'current' => $sp['last'] === $latest,
            ];
        }
        $truncated = count($versions) > self::MAX_VERSIONS;
        return [
            'versions' => array_slice($versions, 0, self::MAX_VERSIONS),
            'deletedInLatest' => $deleted,
            'deletedSince' => $deletedSince,
            'truncated' => $truncated,
        ];
    }

    /**
     * Versionen der Datei $path (normalisiert, nicht „/“) im Repository des Geräts.
     *
     * @param array<string, mixed> $repo
     * @return array<string, mixed>
     */
    public function list(int $userId, array $repo, string $path): array
    {
        [$repoPath, $password] = $this->browser->open($userId, $repo);
        $snapshots = array_map(
            fn (array $r): array => ['id' => (string) $r['snapshot_id'], 'time' => (string) $r['time']],
            $this->db->all(
                "SELECT snapshot_id, time FROM backup_snapshots WHERE repo_id = ? AND NOT tags @> '[\"luma-db\"]'::jsonb ORDER BY time, snapshot_id",
                [$repo['id']],
            ),
        );
        if ($snapshots === []) {
            throw ApiException::notFound('err.no_file_snapshot_yet');
        }
        $latest = $snapshots[count($snapshots) - 1];
        // Schlüssel und Inhalt hängen am Passwort: ohne es lässt sich weder der Pfad erraten noch der Eintrag lesen
        $secret = hash_hmac('sha256', 'luma-backup-versions-cache', $password, true);
        $cacheKey = 'backup_versions_' . hash_hmac('sha256', implode("\0", [(string) $repo['id'], $path, $latest['id'], (string) count($snapshots)]), $secret);
        $hits = $this->cached($cacheKey, $secret);
        if ($hits === null) {
            $hits = $this->search($userId, $repo, $latest['id'], count($snapshots), $repoPath, $password, $path, $cacheKey, $secret);
        }
        $known = array_flip(array_column($snapshots, 'id'));
        $hits = array_intersect_key($hits, $known);
        if ($hits === []) {
            throw ApiException::notFound('err.file_not_found_in_any_snapshot');
        }
        return ['path' => $path, 'latestSnapshotId' => $latest['id'], 'latestSnapshotTime' => Time::iso($latest['time']),
                'snapshotsSearched' => count($snapshots)] + self::group($snapshots, $hits);
    }

    /**
     * restic find unter der Sperre des Nutzers; Fehlschläge werden kurz gemerkt.
     *
     * @param array<string, mixed> $repo
     * @return array<string, array{mtime: string, size: int}>
     */
    private function search(int $userId, array $repo, string $latestId, int $count, string $repoPath, string $password, string $path, string $cacheKey, string $secret): array
    {
        // Fehlschlag gilt für das Repository in diesem Stand (Zeitüberschreitung, beschädigter Index …), nicht je Pfad
        $failKey = 'backup_versions_failed_' . hash('sha256', implode("\0", [(string) $repo['id'], $latestId, (string) $count]));
        if ($this->failedRecently($failKey)) {
            throw self::unavailable();
        }
        if (!(bool) $this->db->value('SELECT pg_try_advisory_lock(?::int, ?::int)', [self::LOCK_CLASS, $userId])) {
            throw new ApiException(429, 'rate_limited', 'err.a_version_search_is_already_running_please_try_a', [], ['Retry-After' => (string) self::BUSY_RETRY_AFTER]);
        }
        try {
            // Inzwischen von einer anderen Anfrage gefunden?
            $hits = $this->cached($cacheKey, $secret);
            if ($hits !== null) {
                return $hits;
            }
            try {
                $hits = $this->find($repoPath, $password, $path);
            } catch (ResticException $e) {
                $this->markFailed($failKey);
                $this->log->warning('Dateiversionen nicht ermittelbar', ['repo' => $repo['id'], 'exit' => $e->getCode(), 'error' => $e->getMessage()]);
                throw self::unavailable();
            }
            $this->store($cacheKey, $secret, $hits);
            return $hits;
        } finally {
            $this->db->value('SELECT pg_advisory_unlock(?::int, ?::int)', [self::LOCK_CLASS, $userId]);
        }
    }

    private static function unavailable(): ApiException
    {
        return new ApiException(503, 'storage_unavailable', 'err.versions_cannot_be_determined_right_now_please_t', [], ['Retry-After' => (string) self::FAIL_TTL]);
    }

    private function failedRecently(string $key): bool
    {
        try {
            return $this->cache->getItem($key)->isHit();
        } catch (\Throwable) {
            return false;
        }
    }

    private function markFailed(string $key): void
    {
        $this->save($key, '1', self::FAIL_TTL);
    }

    /**
     * Eintrag schreiben. umask 0007: Cache-Ordner und -Dateien bleiben für die Gruppe polder beschreibbar, damit
     * maintenance.cleanup (Worker als polder) abgelaufene Einträge von PHP-FPM (polder-api) löschen kann.
     */
    private function save(string $key, string $value, int $ttl): void
    {
        $old = umask(0007);
        try {
            $item = $this->cache->getItem($key);
            $item->set($value);
            $item->expiresAfter($ttl);
            $this->cache->save($item);
        } catch (\Throwable $e) {
            // Cache ist nur eine Abkürzung
            $this->log->warning('Dateiversionen nicht zwischengespeichert', ['error' => $e->getMessage()]);
        } finally {
            umask($old);
        }
    }

    /**
     * restic find über alle Snapshots: Snapshot-ID → Stand der Datei (nur Einträge vom Typ „file“ mit genau diesem Pfad).
     *
     * @return array<string, array{mtime: string, size: int}>
     */
    private function find(string $repoPath, string $password, string $path): array
    {
        $start = microtime(true);
        $out = $this->restic->json($repoPath, $password, ['find', '--no-lock', self::findPattern($path)], self::FIND_TIMEOUT);
        $hits = [];
        foreach (is_array($out) ? $out : [] as $group) {
            $id = is_array($group) ? ($group['snapshot'] ?? null) : null;
            if (!is_string($id) || !preg_match('/^[0-9a-f]{64}$/', $id) || !is_array($group['matches'] ?? null)) {
                continue;
            }
            foreach ($group['matches'] as $m) {
                if (is_array($m) && ($m['path'] ?? null) === $path && ($m['type'] ?? null) === 'file' && is_string($m['mtime'] ?? null)) {
                    $hits[$id] = ['mtime' => $m['mtime'], 'size' => max(0, (int) ($m['size'] ?? 0))];
                }
            }
        }
        $this->log->debug('Dateiversionen gesucht', ['snapshots' => count($hits), 'ms' => (int) ((microtime(true) - $start) * 1000)]);
        return $hits;
    }

    /** @return array<string, array{mtime: string, size: int}>|null */
    private function cached(string $key, string $secret): ?array
    {
        try {
            $item = $this->cache->getItem($key);
        } catch (\Throwable) {
            return null;
        }
        $box = $item->isHit() ? $item->get() : null;
        if (!is_string($box) || strlen($box) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $plain = sodium_crypto_secretbox_open(substr($box, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($box, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $secret);
        $data = $plain === false ? null : json_decode($plain, true);
        if (!is_array($data)) {
            return null;
        }
        $hits = [];
        foreach ($data as $id => $h) {
            if (is_string($id) && is_array($h) && is_string($h['mtime'] ?? null) && is_int($h['size'] ?? null)) {
                $hits[$id] = ['mtime' => $h['mtime'], 'size' => $h['size']];
            }
        }
        return $hits;
    }

    /** @param array<string, array{mtime: string, size: int}> $hits */
    private function store(string $key, string $secret, array $hits): void
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $this->save($key, $nonce . sodium_crypto_secretbox((string) json_encode($hits, JSON_UNESCAPED_SLASHES), $nonce, $secret), self::CACHE_TTL);
    }

    /** Änderungszeit als Zeitpunkt (gleicher Moment mit anderer Zeitzone, z. B. nach der Zeitumstellung, ist gleich). */
    private static function mtimeKey(string $mtime): string
    {
        try {
            return (new \DateTimeImmutable($mtime))->format('U.u');
        } catch (\Exception) {
            return $mtime;
        }
    }
}
