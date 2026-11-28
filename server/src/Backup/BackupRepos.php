<?php

declare(strict_types=1);

namespace Polder\Backup;

use Polder\Config\Config;
use Polder\Crypto\Uuid;
use Polder\Db\Database;
use Polder\Db\Sql;
use Polder\Jobs\JobQueue;
use Polder\Storage\BoxPlacement;
use Polder\Storage\StorageUnavailableException;

/**
 * restic-Repositories der Geräte: Anlegen (Box mit dem meisten Platz), Pfade, URL für den Agent,
 * Löschauftrag. Ein Repository je Gerät; Verzeichnis <resticDir der Box>/<Repo-ID>.
 */
final class BackupRepos
{
    public const DELETE_DELAY_DAYS = 7;
    public const QUEUE = 'backup';

    private readonly string $publicUrl;

    public function __construct(
        private readonly Database $db,
        private readonly BoxPlacement $boxes,
        private readonly JobQueue $jobs,
        Config $config,
        private readonly SnapshotTreeCache $trees,
    ) {
        $this->publicUrl = $config->publicUrl();
    }

    public function publicUrl(): string
    {
        return $this->publicUrl;
    }

    /**
     * Aktives Repository eines Geräts.
     *
     * @return array<string, mixed>|null
     */
    public function forDevice(string $deviceId): ?array
    {
        return $this->db->one("SELECT * FROM backup_repos WHERE device_id = ? AND state = 'active'", [$deviceId]);
    }

    /** @return array<string, mixed>|null */
    public function find(string $repoId): ?array
    {
        return $this->db->one('SELECT * FROM backup_repos WHERE id = ?', [$repoId]);
    }

    /**
     * Lokaler Pfad des Repositories auf seiner Box.
     *
     * @param array<string, mixed> $repo
     */
    public function path(array $repo): string
    {
        $id = (string) $repo['id'];
        if (!Uuid::isValid($id)) {
            throw new \InvalidArgumentException('Ungültige Repo-ID');
        }
        return $this->boxes->resticDir((int) $repo['box_id']) . '/' . strtolower($id);
    }

    public function isAvailable(int $boxId): bool
    {
        return $this->boxes->isAvailable($boxId);
    }

    /**
     * Repository des Geräts anlegen, falls es keins gibt: Box wählen, Verzeichnis anlegen (Rechte für polder,
     * unter dem der rest-server läuft). Ein vorhandenes, aber noch nicht angelegtes Verzeichnis wird ergänzt.
     *
     * @return array<string, mixed>
     * @throws StorageUnavailableException keine Box erreichbar/mit Platz
     */
    public function ensureForDevice(int $userId, string $deviceId): array
    {
        $repo = $this->forDevice($deviceId);
        if ($repo !== null) {
            $this->ensureDirectory($repo);
            return $repo;
        }
        try {
            return $this->db->transaction(function (Database $db) use ($userId, $deviceId): array {
                $box = $this->boxes->placeNew();
                $repo = $db->one(
                    'INSERT INTO backup_repos (user_id, device_id, box_id) VALUES (?, ?, ?) RETURNING *',
                    [$userId, $deviceId, $box],
                );
                if ($repo === null) {
                    throw new \RuntimeException('Repository konnte nicht angelegt werden');
                }
                $this->ensureDirectory($repo);
                return $repo;
            });
        } catch (\PDOException $e) {
            // Paralleler Aufruf hat das Repository gerade angelegt
            if (Sql::isUniqueViolation($e) && ($repo = $this->forDevice($deviceId)) !== null) {
                return $repo;
            }
            throw $e;
        }
    }

    /** @param array<string, mixed> $repo */
    private function ensureDirectory(array $repo): void
    {
        $box = (int) $repo['box_id'];
        if (!$this->boxes->isAvailable($box)) {
            throw new StorageUnavailableException("Storage Box $box nicht erreichbar");
        }
        $path = $this->path($repo);
        if (!is_dir($path) && !@mkdir($path, 0770, true) && !is_dir($path)) {
            throw new StorageUnavailableException('Repository-Verzeichnis nicht anlegbar');
        }
    }

    /**
     * Repo-Objekt für den Agent (URL über nginx /restic/<id>/, Benutzer = Geräte-ID).
     *
     * @param array<string, mixed> $repo
     * @return array<string, mixed>
     */
    public function present(array $repo, string $deviceId): array
    {
        return [
            'id' => (string) $repo['id'],
            'url' => $this->publicUrl . '/restic/' . $repo['id'] . '/',
            'username' => $deviceId,
            'initialized' => $repo['initialized_at'] !== null,
        ];
    }

    public function markInitialized(string $repoId): void
    {
        if ($this->db->exec('UPDATE backup_repos SET initialized_at = coalesce(initialized_at, now()), updated_at = now() WHERE id = ?', [$repoId]) > 0) {
            $this->enqueueRefresh($repoId);
        }
    }

    /** Snapshots/Größe neu lesen (nach jedem gemeldeten Lauf). */
    public function enqueueRefresh(string $repoId, int $delaySeconds = 0): void
    {
        $this->jobs->enqueue(self::QUEUE, 'backup.refresh', ['repoId' => $repoId], 'backup.refresh:' . $repoId, $delaySeconds, 120, 5);
    }

    /**
     * Repository eines (entfernten) Geräts zum Löschen vormerken: nach 7 Tagen löscht backup.delete_repo
     * das Verzeichnis. Bis dahin ist es nicht mehr lesbar (restic-Auth nur für aktive Repositories).
     */
    public function requestDelete(int $userId, string $deviceId): void
    {
        $ids = $this->db->all(
            "UPDATE backup_repos SET state = 'deleting', delete_after = now() + make_interval(days => ?), updated_at = now()
             WHERE user_id = ? AND device_id = ? AND state = 'active' RETURNING id",
            [self::DELETE_DELAY_DAYS, $userId, $deviceId],
        );
        foreach ($ids as $r) {
            // nicht mehr durchsuchbar: Ordnerbaum-Zwischenspeicher sofort weg
            $this->trees->dropRepo((string) $r['id']);
            $this->jobs->enqueue(self::QUEUE, 'backup.delete_repo', ['repoId' => (string) $r['id']], 'backup.delete_repo:' . $r['id'], self::DELETE_DELAY_DAYS * 86400 + 60, 150, 10);
        }
    }

    /**
     * Aktive, initialisierte Repositories eines Nutzers.
     *
     * @return list<array<string, mixed>>
     */
    public function activeForUser(int $userId): array
    {
        return $this->db->all("SELECT * FROM backup_repos WHERE user_id = ? AND state = 'active' AND initialized_at IS NOT NULL ORDER BY created_at", [$userId]);
    }
}
