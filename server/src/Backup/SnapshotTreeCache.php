<?php

declare(strict_types=1);

namespace Polder\Backup;

use Polder\Crypto\KeyRing;
use Polder\Crypto\Uuid;
use Polder\Db\Database;
use Polder\Jobs\JobQueue;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Ordnerbaum-Zwischenspeicher für „Backups durchsuchen“ (docs/API.md „Schnelles Durchsuchen“): Ohne ihn startet jedes
 * ls restic neu (Schlüsselableitung, Index laden, Baum durchlaufen) – 1–2 s je Ordner. Mit ihm liest ein Job einmal
 * die ganze Struktur eines Snapshots (restic ls --recursive, nur Metadaten) und legt sie verschlüsselt auf der SSD ab.
 *
 * - Ablage CACHE_DIR/backup-trees/<Hash der Bindung> (Format: SnapshotTreeBuilder, Schlüssel: SnapshotTreeKey),
 *   Rechte 0640 in einem Ordner der Gruppe polder (Worker schreibt, PHP-FPM liest). Buchführung in backup_tree_cache:
 *   ausgeliefert wird nur, was dort eine Zeile hat, deren Snapshot in backup_snapshots zum aktiven Repository des
 *   Nutzers gehört. Die Zugriffsprüfung (Freischaltung, Gerät) machen wie bisher die Aufrufer – vor dem Zwischenspeicher.
 * - Nur volle Snapshot-IDs aus backup_snapshots (Kurzformen löst BackupController über die DB auf); sonst direktes ls.
 * - Aufbau als Job backup.tree_cache (Queue backup, niedrige Priorität, höchstens einer je Repository). Die Anfrage,
 *   die ihn auslöst, wartet höchstens WAIT_SECONDS darauf (nicht, wenn der Worker ihn nach QUEUE_GRACE noch nicht
 *   begonnen hat); spätere Anfragen warten nur, bis WAIT_SECONDS seit dem Einplanen bzw. Start vergangen sind.
 * - Weg sind Einträge beim Backup-Passwortwechsel (dropUser, zusätzlich Passwortversion in der Bindung), wenn der
 *   Snapshot verschwindet (forget/prune → backup.refresh, ON DELETE CASCADE; Dateien räumt sweep()), beim Löschen von
 *   Repository/Gerät (dropRepo) und Konto (CASCADE), nach TTL_SECONDS ohne Nutzung und über der Größengrenze
 *   (am längsten unbenutzte zuerst). Snapshots mit mehr als maxEntries Knoten bekommen keinen Eintrag (too_large).
 *
 * Fehler des Zwischenspeichers sind nie ein Fehler der Anfrage: dann direktes ls. In Logs stehen nie Pfade oder Namen.
 */
final class SnapshotTreeCache
{
    public const DEFAULT_MB = 512;
    public const MAX_ENTRIES = 2_000_000;
    public const TTL_SECONDS = 7 * 86400;
    public const WAIT_SECONDS = 3.0;
    public const JOB = 'backup.tree_cache';
    /** Vor backup.refresh (120): Durchsuchen wartet darauf; hinter keinen Kundenanfragen, der Worker läuft mit nice */
    public const JOB_PRIORITY = 60;
    /** Erster Schlüssel der Sperre je Repository (pg_try_advisory_lock(LOCK_CLASS, hashtext(Repo-ID))) – „LBT“. */
    public const LOCK_CLASS = 0x4C4254;
    /** Fehlgeschlagenen Aufbau frühestens nach dieser Zeit erneut versuchen */
    public const RETRY_FAILED_SECONDS = 3600;
    /** Steht der Job so lange noch in der Queue, ist der Worker beschäftigt: nicht weiter warten */
    private const QUEUE_GRACE = 1.0;
    private const POLL_MICROSECONDS = 100_000;
    /** queued/building so lange ohne Abschluss: neu einplanen bzw. (sweep) verwerfen */
    private const STALE_SECONDS = 3 * 3600;
    /** last_used_at höchstens so oft auffrischen */
    private const TOUCH_AFTER = 600;
    /** Dateien ohne Zeile erst ab diesem Alter löschen (Aufbau benennt vor dem Eintragen um) */
    private const ORPHAN_MIN_AGE = 600;
    /** Liegengebliebene Arbeitsdateien (abgebrochener Aufbau) nach dieser Zeit löschen */
    private const TMP_MAX_AGE = 6 * 3600;
    /** Ein Snapshot darf höchstens diesen Anteil der Grenze belegen */
    private const MAX_SHARE = 0.25;
    private const PRUNE_TO = 0.9;

    private readonly LoggerInterface $log;

    public function __construct(
        private readonly Database $db,
        private readonly KeyRing $keys,
        private readonly JobQueue $jobs,
        private readonly string $dir,
        private readonly int $maxBytes,
        private readonly float $waitSeconds = self::WAIT_SECONDS,
        private readonly int $maxEntries = self::MAX_ENTRIES,
        ?LoggerInterface $log = null,
    ) {
        $this->log = $log ?? new NullLogger();
    }

    public function enabled(): bool
    {
        return $this->maxBytes > 0;
    }

    /**
     * Leser für den Snapshot, oder null (aus, Snapshot nicht in backup_snapshots, zu groß, Aufbau läuft noch/dauert
     * länger als die Wartezeit). Plant den Aufbau ein, wenn es noch keinen Eintrag gibt.
     *
     * @param array<string, mixed> $repo aktives Repository des Geräts (Zugriff bereits geprüft)
     */
    public function reader(int $userId, array $repo, string $snapshotId): ?SnapshotTreeReader
    {
        $repoId = strtolower((string) ($repo['id'] ?? ''));
        if (!$this->enabled() || $userId <= 0 || !Uuid::isValid($repoId) || !preg_match('/^[0-9a-f]{64}$/', $snapshotId)) {
            return null;
        }
        try {
            return $this->lookup($userId, $repoId, $snapshotId, (int) ($repo['password_version'] ?? 0));
        } catch (\Throwable $e) {
            $this->log->warning('Ordnerbaum-Zwischenspeicher nicht nutzbar', ['repo' => $repoId, 'error' => $e::class]);
            return null;
        }
    }

    private function lookup(int $userId, string $repoId, string $snapshotId, int $passwordVersion): ?SnapshotTreeReader
    {
        // Snapshot gehört zum aktiven Repository dieses Nutzers (unabhängig von der Prüfung des Aufrufers)
        $known = $this->db->value(
            "SELECT 1 FROM backup_snapshots s JOIN backup_repos r ON r.id = s.repo_id
             WHERE s.repo_id = ? AND s.snapshot_id = ? AND r.user_id = ? AND r.state = 'active'",
            [$repoId, $snapshotId, $userId],
        );
        if ($known === null) {
            return null;
        }
        $deadline = null;
        while (true) {
            $row = $this->db->one(
                'SELECT *, extract(epoch FROM now() - updated_at)::float8 AS age, extract(epoch FROM now() - last_used_at)::float8 AS idle
                 FROM backup_tree_cache WHERE repo_id = ? AND snapshot_id = ?',
                [$repoId, $snapshotId],
            );
            if ($row !== null && ((int) $row['user_id'] !== $userId || (int) $row['password_version'] !== $passwordVersion)) {
                // andere Bindung (Passwort gewechselt): verwerfen
                $this->discard($repoId, $snapshotId);
                $row = null;
            }
            $state = $row === null ? null : (string) $row['state'];
            if ($row !== null && $state === 'ready') {
                $reader = $this->open($row, $userId, $repoId, $snapshotId, $passwordVersion);
                if ($reader !== null) {
                    return $reader;
                }
                $this->log->warning('Ordnerbaum-Zwischenspeicher beschädigt, wird neu aufgebaut', ['repo' => $repoId]);
                $this->discard($repoId, $snapshotId);
                $row = null;
                $state = null;
            }
            $age = $row === null ? 0.0 : (float) $row['age'];
            if ($state === 'too_large' || ($state === 'failed' && $age < self::RETRY_FAILED_SECONDS)) {
                return null;
            }
            if ($state === null || $state === 'failed' || $age > self::STALE_SECONDS) {
                if (!$this->schedule($userId, $repoId, $snapshotId, $passwordVersion)) {
                    return null;
                }
                $state = 'queued';
                $age = 0.0;
            } elseif ($state === 'queued' && $deadline === null) {
                // Job evtl. verloren (Zeile neu eingeplant, während ein älterer Aufbau noch lief): erneut einreihen
                $this->enqueue($repoId, $snapshotId);
            }
            $deadline ??= microtime(true) + max(0.0, $this->waitSeconds - $age);
            if (microtime(true) >= $deadline || ($state === 'queued' && $age >= self::QUEUE_GRACE)) {
                return null;
            }
            usleep(self::POLL_MICROSECONDS);
        }
    }

    /**
     * Eintrag einer fertigen Zeile öffnen (Dateiname und Schlüssel aus der Bindung, nicht aus der Zeile).
     *
     * @param array<string, mixed> $row
     */
    private function open(array $row, int $userId, string $repoId, string $snapshotId, int $passwordVersion): ?SnapshotTreeReader
    {
        $key = SnapshotTreeKey::derive($this->keys, $userId, $repoId, $snapshotId, $passwordVersion);
        if (!is_string($row['file_name']) || !hash_equals($key->fileName, $row['file_name'])) {
            return null;
        }
        $reader = SnapshotTreeReader::open($this->path($key->fileName), $key);
        if ($reader !== null && (float) $row['idle'] > self::TOUCH_AFTER) {
            $this->db->exec('UPDATE backup_tree_cache SET last_used_at = now() WHERE repo_id = ? AND snapshot_id = ?', [$repoId, $snapshotId]);
        }
        return $reader;
    }

    /** Aufbau einplanen (Zeile „queued“ + Job). false = Snapshot inzwischen weg. */
    private function schedule(int $userId, string $repoId, string $snapshotId, int $passwordVersion): bool
    {
        try {
            $this->db->exec(
                "INSERT INTO backup_tree_cache (repo_id, snapshot_id, user_id, password_version) VALUES (?, ?, ?, ?)
                 ON CONFLICT (repo_id, snapshot_id) DO UPDATE SET state = 'queued', user_id = EXCLUDED.user_id,
                     password_version = EXCLUDED.password_version, file_name = NULL, size_bytes = 0, entries = 0, updated_at = now()
                 WHERE backup_tree_cache.state <> 'ready'",
                [$repoId, $snapshotId, $userId, $passwordVersion],
            );
        } catch (\PDOException) {
            return false; // Fremdschlüssel: Snapshot gerade gelöscht
        }
        $this->enqueue($repoId, $snapshotId);
        return true;
    }

    /** Job einreihen (höchstens einer je Snapshot wartet bzw. läuft). */
    private function enqueue(string $repoId, string $snapshotId): void
    {
        $this->jobs->enqueue(BackupRepos::QUEUE, self::JOB, ['repoId' => $repoId, 'snapshotId' => $snapshotId], self::JOB . ':' . $repoId . ':' . $snapshotId, 0, self::JOB_PRIORITY, 5);
    }

    /**
     * Aufbau (Job backup.tree_cache). $chunks liefert die Ausgabe von restic ls --recursive --json und wird nur
     * aufgerufen, wenn ein Aufbau ansteht.
     *
     * @param array<string, mixed> $repo
     * @param \Closure(): iterable<string> $chunks
     * @return array{state: string, entries: int, bytes: int}
     */
    public function build(array $repo, string $snapshotId, \Closure $chunks): array
    {
        $repoId = strtolower((string) $repo['id']);
        $userId = (int) $repo['user_id'];
        $pv = (int) ($repo['password_version'] ?? 0);
        $where = 'repo_id = ? AND snapshot_id = ?';
        $skipped = ['state' => 'skipped', 'entries' => 0, 'bytes' => 0];
        if (!$this->enabled() || $this->db->exec(
            "UPDATE backup_tree_cache SET state = 'building', updated_at = now()
             WHERE $where AND state IN ('queued', 'building') AND user_id = ? AND password_version = ?",
            [$repoId, $snapshotId, $userId, $pv],
        ) === 0) {
            return $skipped;
        }
        $key = SnapshotTreeKey::derive($this->keys, $userId, $repoId, $snapshotId, $pv);
        $old = umask(0007);
        $tmp = null;
        try {
            if (!is_dir($this->dir) && !@mkdir($this->dir, 0770, true) && !is_dir($this->dir)) {
                throw new \RuntimeException('Ordner des Ordnerbaum-Zwischenspeichers nicht anlegbar');
            }
            $rand = bin2hex(random_bytes(8));
            $tmp = $this->dir . '/.tmp-' . $rand;
            $result = (new SnapshotTreeBuilder($key, $this->maxEntries))->build($chunks(), $tmp, $this->dir . '/.build-' . $rand);
            if ($result['state'] === 'too_large' || $result['bytes'] > $this->maxBytes * self::MAX_SHARE) {
                $this->db->exec(
                    "UPDATE backup_tree_cache SET state = 'too_large', entries = ?, updated_at = now() WHERE $where AND state = 'building'",
                    [min($result['entries'], 2_147_483_647), $repoId, $snapshotId],
                );
                return ['state' => 'too_large', 'entries' => $result['entries'], 'bytes' => 0];
            }
            $final = $this->path($key->fileName);
            if (!@chmod($tmp, 0640) || !@rename($tmp, $final)) {
                throw new \RuntimeException('Ordnerbaum nicht ablegbar');
            }
            $tmp = null;
            // Nur übernehmen, wenn die Zeile noch zum Aufbau gehört (nicht inzwischen verworfen) und das Repository
            // noch aktiv ist und dieselbe Passwortversion hat
            $ok = $this->db->exec(
                "UPDATE backup_tree_cache c SET state = 'ready', file_name = ?, size_bytes = ?, entries = ?, updated_at = now(), last_used_at = now()
                 FROM backup_repos r
                 WHERE r.id = c.repo_id AND c.repo_id = ? AND c.snapshot_id = ? AND c.state = 'building' AND c.password_version = ?
                   AND r.state = 'active' AND coalesce(r.password_version, 0) = c.password_version AND r.user_id = c.user_id",
                [$key->fileName, $result['bytes'], $result['entries'], $repoId, $snapshotId, $pv],
            );
            if ($ok === 0) {
                @unlink($final);
                return $skipped;
            }
            $this->prune();
            return ['state' => 'ready', 'entries' => $result['entries'], 'bytes' => $result['bytes']];
        } catch (\Throwable $e) {
            $this->db->exec("UPDATE backup_tree_cache SET state = 'failed', updated_at = now() WHERE $where AND state = 'building'", [$repoId, $snapshotId]);
            throw $e;
        } finally {
            if ($tmp !== null) {
                @unlink($tmp);
            }
            umask($old);
        }
    }

    /** Eintrag eines Snapshots verwerfen (beschädigt, andere Bindung). */
    public function discard(string $repoId, string $snapshotId): void
    {
        $this->deleteRows('repo_id = ? AND snapshot_id = ?', [strtolower($repoId), $snapshotId]);
    }

    /** Alle Einträge eines Nutzers verwerfen (Backup-Passwortwechsel). */
    public function dropUser(int $userId): int
    {
        return $this->deleteRows('user_id = ?', [$userId]);
    }

    /** Alle Einträge eines Repositorys verwerfen (Gerät mit Backups entfernt, Repository gelöscht). */
    public function dropRepo(string $repoId): int
    {
        return Uuid::isValid($repoId) ? $this->deleteRows('repo_id = ?', [strtolower($repoId)]) : 0;
    }

    /**
     * Einträge von Snapshots verwerfen, die es im Repository nicht mehr gibt (forget/prune; backup.refresh).
     *
     * @param list<string> $snapshotIds vorhandene Snapshots
     */
    public function dropMissing(string $repoId, array $snapshotIds): int
    {
        $ids = array_values(array_filter($snapshotIds, fn (string $id): bool => (bool) preg_match('/^[0-9a-f]{64}$/', $id)));
        return Uuid::isValid($repoId)
            ? $this->deleteRows('repo_id = ? AND NOT (snapshot_id = ANY(?::text[]))', [strtolower($repoId), '{' . implode(',', $ids) . '}'])
            : 0;
    }

    /**
     * Unbenutzte (TTL_SECONDS) und hängengebliebene Einträge löschen, auf die Größengrenze zurückschneiden
     * (am längsten unbenutzte zuerst).
     */
    public function prune(): int
    {
        $removed = $this->deleteRows('last_used_at < now() - make_interval(secs => ?)', [self::TTL_SECONDS]);
        $removed += $this->deleteRows("state IN ('queued', 'building') AND updated_at < now() - make_interval(secs => ?)", [self::STALE_SECONDS * 8]);
        $rows = $this->db->all("SELECT repo_id, snapshot_id, size_bytes FROM backup_tree_cache WHERE state = 'ready' ORDER BY last_used_at DESC, created_at DESC");
        $total = array_sum(array_map(fn (array $r): int => (int) $r['size_bytes'], $rows));
        if ($total <= $this->maxBytes) {
            return $removed;
        }
        $keep = 0;
        foreach ($rows as $r) {
            $size = (int) $r['size_bytes'];
            if ($keep + $size <= $this->maxBytes * self::PRUNE_TO) {
                $keep += $size;
                continue;
            }
            $removed += $this->deleteRows('repo_id = ? AND snapshot_id = ?', [$r['repo_id'], $r['snapshot_id']]);
        }
        return $removed;
    }

    /**
     * Wartung (maintenance.cleanup, nach backup.refresh): prune() und Dateien ohne Zeile (Snapshot vergessen,
     * Repository/Konto gelöscht) sowie liegengebliebene Arbeitsdateien entfernen.
     *
     * @return array{removed: int, files: int, bytes: int}
     */
    public function sweep(): array
    {
        $removed = $this->prune();
        $names = [];
        foreach (@scandir($this->dir) ?: [] as $name) {
            $p = $this->dir . '/' . $name;
            if (preg_match('/^[0-9a-f]{64}$/', $name)) {
                $names[] = $name;
            } elseif (preg_match('/^\.(tmp|build)-[0-9a-f]{16}$/', $name)) {
                $m = @filemtime($p);
                if ($m !== false && $m < time() - self::TMP_MAX_AGE) {
                    if (is_dir($p) && !is_link($p)) {
                        array_map('unlink', glob($p . '/*') ?: []);
                        @rmdir($p);
                    } else {
                        @unlink($p);
                    }
                    $removed++;
                }
            }
        }
        $known = [];
        foreach (array_chunk($names, 1000) as $chunk) {
            foreach ($this->db->all('SELECT file_name FROM backup_tree_cache WHERE file_name = ANY(?::text[])', ['{' . implode(',', $chunk) . '}']) as $r) {
                $known[(string) $r['file_name']] = true;
            }
        }
        $files = 0;
        $bytes = 0;
        foreach ($names as $name) {
            $p = $this->dir . '/' . $name;
            $st = @stat($p);
            if ($st === false) {
                continue;
            }
            if (!isset($known[$name]) && $st['mtime'] < time() - self::ORPHAN_MIN_AGE) {
                if (@unlink($p)) {
                    $removed++;
                }
                continue;
            }
            $files++;
            $bytes += (int) $st['size'];
        }
        return ['removed' => $removed, 'files' => $files, 'bytes' => $bytes];
    }

    /** @param list<mixed> $params */
    private function deleteRows(string $where, array $params): int
    {
        $rows = $this->db->all("DELETE FROM backup_tree_cache WHERE $where RETURNING file_name", $params);
        foreach ($rows as $r) {
            if (is_string($r['file_name']) && preg_match('/^[0-9a-f]{64}$/', $r['file_name'])) {
                @unlink($this->path($r['file_name']));
            }
        }
        return count($rows);
    }

    private function path(string $fileName): string
    {
        return $this->dir . '/' . $fileName;
    }
}
