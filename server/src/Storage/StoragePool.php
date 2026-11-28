<?php

declare(strict_types=1);

namespace Polder\Storage;

use Polder\Db\Database;
use Psr\Log\LoggerInterface;

/**
 * Speicherpool aus mehreren Storage Boxen (Tabelle storage_boxes, docs/KONZEPT-DATEIEN-BACKUP.md Abschnitt 2).
 *
 * - Jede Blob-Datei liegt auf genau einer Box (blobs.box_id); Zugriffe gehen immer über box($id) bzw.
 *   boxFor($blob), nie über eine globale Box.
 * - Box 1 mit data_dir = NULL ist die Box aus der Konfiguration (STORAGE_DIR, STORAGE_VERIFY_DIR,
 *   STORAGE_MARKER, STORAGE_STATE_FILE, STORAGE_VERIFY_STATE_FILE), weitere Boxen haben eigene Pfade.
 * - Neues kommt auf die erreichbare Box mit dem meisten freien Platz unter accepts_new
 *   (frei = Kapazität − belegt − Reserve; Reserve 5 % bzw. mindestens 50 GB). Vorhandenes wird nie umverteilt.
 * - Kapazität/Belegung: beim SFTP-Transport (rclone) aus der Belegungsdatei des Watchdogs (<zustand>.usage,
 *   rclone about), sonst statvfs auf dem Mount (die Storage Box meldet ihre echte Größe); unplausible Werte
 *   gelten als nicht messbar. Die Werte stehen gecacht in der Tabelle und werden von monitor.check alle
 *   10 Minuten aktualisiert.
 * - Erreichbarkeit je Box aus der jeweiligen Zustandsdatei des Watchdogs (+ Markerdatei).
 */
final class StoragePool implements BoxPlacement
{
    public const PRIMARY = 1;
    /** Messwerte älter als das gelten als veraltet (monitor.check misst neu). */
    public const STATS_INTERVAL = 600;
    /** Warnung, sobald die Box mit dem meisten Platz so voll ist (Prozent der Kapazität). */
    public const WARN_USED_PERCENT = 85;
    /** Entprell-Schlüssel der kritischen Meldung „Speicher voll“ (Upload-Ablehnung und monitor.check). */
    public const FULL_DEDUPE = 'storage-full';
    public const FULL_TITLE = 'notify.storage_full.title';
    /** Zustandsdateien weiterer Boxen (Watchdog): <dir>/storage-<id>.state, <dir>/verify-<id>.state */
    public const STATE_DIR = '/run/polder';
    /** Zeilen höchstens so lange (Sekunden) zwischenspeichern – lange laufende Worker sehen neue Boxen. */
    private const RELOAD_SECONDS = 60;
    /** Belegungsdatei des Watchdogs (alle 10 min neu) gilt so lange (Sekunden) als frisch. */
    public const USAGE_MAX_AGE = 1800;
    /** Ab dieser Größe (1 EiB) ist eine Messung sicher falsch (rclone meldet „unbekannt“ als 2^64 Byte). */
    private const IMPLAUSIBLE_BYTES = 1 << 60;

    /** @var array<int, array<string, mixed>> */
    private array $rows = [];
    private float $loadedAt = 0.0;
    /** @var array<int, array{sig: string, box: StorageBox}> */
    private array $boxes = [];

    /**
     * @param \Closure(): StorageBox $primary Box 1 aus der Konfiguration (polder.env)
     */
    public function __construct(
        private readonly Database $db,
        private readonly \Closure $primary,
        private readonly LoggerInterface $log,
        private readonly int $reservePercent = 5,
        private readonly int $reserveMinBytes = 50_000_000_000,
        private readonly int $visibilityDelayMs = 1000,
        private readonly ?string $primaryResticDir = null,
    ) {
    }

    /** @return list<int> IDs aller eingetragenen Boxen (aufsteigend) */
    public function ids(): array
    {
        return array_keys($this->rows());
    }

    public function has(int $boxId): bool
    {
        return isset($this->rows()[$boxId]) || isset($this->rows(true)[$boxId]);
    }

    public function name(int $boxId): string
    {
        return (string) ($this->row($boxId)['name']);
    }

    /** ID zum Namen (box2) bzw. zur Nummer („2“); null = unbekannt. */
    public function resolve(string $nameOrId): ?int
    {
        foreach ($this->rows(true) as $id => $r) {
            if ($r['name'] === $nameOrId || (ctype_digit($nameOrId) && (int) $nameOrId === $id)) {
                return $id;
            }
        }
        return null;
    }

    /**
     * Zugriff auf Box $boxId.
     *
     * @throws StorageException Box ist nicht eingetragen
     */
    public function box(int $boxId): StorageBox
    {
        $r = $this->row($boxId);
        if ($r['data_dir'] === null) {
            // Box 1 aus der Konfiguration (bei jedem Aufruf neu geholt: Tests tauschen sie im Container aus)
            return ($this->primary)();
        }
        $dataDir = rtrim((string) $r['data_dir'], '/');
        $verifyDir = rtrim((string) ($r['verify_dir'] ?? $dataDir), '/');
        $stateFile = (string) $r['state_file'];
        $verifyState = $r['verify_state_file'] !== null ? (string) $r['verify_state_file']
            : ($verifyDir !== $dataDir ? dirname($stateFile) . '/verify-' . $boxId . '.state' : null);
        $sig = implode("\0", [$dataDir, $verifyDir, (string) $r['marker'], $stateFile, (string) $verifyState]);
        if (($this->boxes[$boxId]['sig'] ?? null) !== $sig) {
            $this->boxes[$boxId] = [
                'sig' => $sig,
                'box' => new StorageBox($dataDir, (string) $r['marker'], $stateFile, $verifyDir, $this->visibilityDelayMs, $verifyState),
            ];
        }
        return $this->boxes[$boxId]['box'];
    }

    /**
     * Box, auf der die Datei eines Blobs liegt.
     *
     * @param array<string, mixed> $blob Zeile aus blobs (braucht box_id)
     * @throws StorageException Blob liegt (noch) auf keiner Box bzw. Box nicht eingetragen
     */
    public function boxFor(array $blob): StorageBox
    {
        if (!array_key_exists('box_id', $blob)) {
            throw new \LogicException('box_id fehlt in der Blob-Zeile');
        }
        if ($blob['box_id'] === null) {
            throw new StorageException('Blob ' . ($blob['id'] ?? '?') . ' liegt auf keiner Storage Box (nur im Spool)');
        }
        return $this->box((int) $blob['box_id']);
    }

    public function isAvailable(int $boxId): bool
    {
        return $this->has($boxId) && $this->box($boxId)->isAvailable();
    }

    /**
     * Wurzel der restic-Repositories einer Box. Box 1: RESTIC_REPO_DIR, falls gesetzt (Geräte-Backups getrennt von
     * den Daten, z. B. auf einem lokalen Backup-Verzeichnis), sonst <Datenverzeichnis>/restic.
     */
    public function resticDir(int $boxId): string
    {
        if ($boxId === 1 && $this->primaryResticDir !== null && $this->primaryResticDir !== '') {
            return rtrim($this->primaryResticDir, '/');
        }
        return rtrim($this->box($boxId)->root(), '/') . '/restic';
    }

    /**
     * Box mit dem meisten freien Platz unter accepts_new, die gerade erreichbar ist. Veraltete Messwerte
     * werden vorher neu gemessen. Boxen ohne Messwerte (statvfs liefert nichts) nur, wenn keine Box mit
     * bekanntem Platz in Frage kommt.
     *
     * @param array<int, int> $reserved Box-ID → schon zugesagte, noch nicht geschriebene Bytes (laufende
     *        Direkt-Uploads, DirectStore::reservedByBox) – zählen wie belegt
     * @param (\Closure(int): bool)|null $eligible Vorauswahl ohne Zugriff auf den Mount (Direktmodus: Watchdog meldet
     *        die Box als gesund); andere Boxen werden gar nicht erst geprüft
     */
    public function placeNew(int $bytes = 0, array $reserved = [], ?\Closure $eligible = null): int
    {
        $best = null;
        $bestFree = 0;
        $unknown = null;
        $reachable = 0;
        foreach ($this->rows(true) as $id => $r) {
            if (!$r['accepts_new'] || ($eligible !== null && !$eligible($id)) || !$this->isAvailable($id)) {
                continue;
            }
            $reachable++;
            if ($r['stats_age'] === null || (float) $r['stats_age'] > self::STATS_INTERVAL) {
                $r = $this->measure($id) ?? $r;
            }
            if ($r['capacity_bytes'] === null || $r['used_bytes'] === null) {
                $unknown ??= $id;
                continue;
            }
            $free = $this->freeForNew((int) $r['capacity_bytes'], (int) $r['used_bytes']) - max(0, $bytes) - max(0, $reserved[$id] ?? 0);
            if ($free > $bestFree) {
                $best = $id;
                $bestFree = $free;
            }
        }
        $chosen = $best ?? $unknown;
        if ($chosen === null) {
            throw new StorageUnavailableException($reachable === 0
                ? 'Keine Storage Box für neue Dateien erreichbar'
                : 'Kein Platz mehr auf den Storage Boxen (Reserve erreicht) – weitere Storage Box anbinden');
        }
        return $chosen;
    }

    /** Freier Platz für Neues: Kapazität − belegt − Reserve (kann negativ sein). */
    public function freeForNew(int $capacity, int $used): int
    {
        return $capacity - $used - $this->reserve($capacity);
    }

    /** Reserve einer Box: RESERVE_PERCENT der Kapazität, mindestens reserveMinBytes. */
    public function reserve(int $capacity): int
    {
        return max(intdiv(max(0, $capacity) * $this->reservePercent, 100), $this->reserveMinBytes);
    }

    /**
     * Kann irgendeine Box (accepts_new) laut gecachten Messwerten noch $bytes aufnehmen? Unabhängig von der
     * Erreichbarkeit: Uploads landen ohnehin erst im Spool. Boxen ohne Messwerte gelten als „hat Platz“.
     */
    public function hasRoomForNew(int $bytes = 0): bool
    {
        foreach ($this->rows(true) as $r) {
            if (!$r['accepts_new']) {
                continue;
            }
            if ($r['capacity_bytes'] === null || $r['used_bytes'] === null
                || $this->freeForNew((int) $r['capacity_bytes'], (int) $r['used_bytes']) - max(0, $bytes) > 0) {
                return true;
            }
        }
        return false;
    }

    /** Kann gerade eine Box Neues annehmen (accepts_new, erreichbar, Platz laut Messwerten)? */
    public function canAcceptNew(): bool
    {
        foreach ($this->rows(true) as $id => $r) {
            if (!$r['accepts_new'] || !$this->isAvailable($id)) {
                continue;
            }
            if ($r['capacity_bytes'] === null || $r['used_bytes'] === null
                || $this->freeForNew((int) $r['capacity_bytes'], (int) $r['used_bytes']) > 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Box, die Neues bekäme (meister freier Platz unter accepts_new, gecachte Messwerte), mit ihrer Belegung.
     *
     * @return array{id: int, name: string, used_percent: float, free_bytes: int}|null
     */
    public function placementCandidate(): ?array
    {
        $best = null;
        foreach ($this->rows(true) as $id => $r) {
            if (!$r['accepts_new'] || $r['capacity_bytes'] === null || $r['used_bytes'] === null || (int) $r['capacity_bytes'] <= 0) {
                continue;
            }
            $free = $this->freeForNew((int) $r['capacity_bytes'], (int) $r['used_bytes']);
            if ($best === null || $free > $best['free_bytes']) {
                $best = [
                    'id' => $id,
                    'name' => (string) $r['name'],
                    'used_percent' => (int) $r['used_bytes'] / (int) $r['capacity_bytes'] * 100,
                    'free_bytes' => $free,
                ];
            }
        }
        return $best;
    }

    /** Liegen Daten auf Box $boxId (Blobs, die nicht endgültig gelöscht sind, oder Backup-Repositories)? */
    public function hasData(int $boxId): bool
    {
        if ((bool) $this->db->value("SELECT EXISTS (SELECT 1 FROM blobs WHERE box_id = ? AND state <> 'deleted')", [$boxId])) {
            return true;
        }
        return ($this->repoCounts()[$boxId] ?? 0) > 0;
    }

    /**
     * Kapazität und Belegung erreichbarer Boxen neu messen (statvfs), deren Messwerte älter als $maxAge
     * Sekunden sind. Liefert die Anzahl gemessener Boxen.
     */
    public function refreshStats(int $maxAge = 0): int
    {
        $n = 0;
        foreach ($this->rows(true) as $id => $r) {
            if ($maxAge > 0 && $r['stats_age'] !== null && (float) $r['stats_age'] < $maxAge) {
                continue;
            }
            if ($this->isAvailable($id) && $this->measure($id) !== null) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * Übersicht für storage:list und GET /admin/storage.
     *
     * @return list<array{id: int, name: string, root: string, capacity_bytes: int|null, used_bytes: int|null,
     *     stats_at: string|null, accepts_new: bool, online: bool, blob_count: int, blob_bytes: int, repo_count: int}>
     */
    public function overview(): array
    {
        $blobs = [];
        foreach ($this->db->all(
            "SELECT box_id, count(*) AS n, coalesce(sum(coalesce(size_enc, size_plain)), 0) AS bytes
             FROM blobs WHERE box_id IS NOT NULL AND state <> 'deleted' GROUP BY box_id",
        ) as $b) {
            $blobs[(int) $b['box_id']] = ['n' => (int) $b['n'], 'bytes' => (int) $b['bytes']];
        }
        $repos = $this->repoCounts();
        $out = [];
        foreach ($this->rows(true) as $id => $r) {
            $out[] = [
                'id' => $id,
                'name' => (string) $r['name'],
                'root' => $this->box($id)->root(),
                'capacity_bytes' => $r['capacity_bytes'] === null ? null : (int) $r['capacity_bytes'],
                'used_bytes' => $r['used_bytes'] === null ? null : (int) $r['used_bytes'],
                'stats_at' => $r['stats_at'] === null ? null : (string) $r['stats_at'],
                'accepts_new' => (bool) $r['accepts_new'],
                'online' => $this->isAvailable($id),
                'blob_count' => $blobs[$id]['n'] ?? 0,
                'blob_bytes' => $blobs[$id]['bytes'] ?? 0,
                'repo_count' => $repos[$id] ?? 0,
            ];
        }
        return $out;
    }

    /**
     * Weitere Box eintragen (polder storage:register). Erneutes Eintragen derselben Box (gleicher Name, gleiche
     * ID) aktualisiert die Pfade. Box 1 kommt immer aus der Konfiguration und lässt sich nicht eintragen.
     *
     * @return int ID der Box
     * @throws \InvalidArgumentException ungültige Angaben
     */
    public function register(
        string $name,
        string $dataDir,
        ?string $verifyDir,
        string $marker,
        ?string $stateFile = null,
        ?string $verifyStateFile = null,
        ?int $id = null,
    ): int {
        if (!preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $name)) {
            throw new \InvalidArgumentException('Name ungültig (Kleinbuchstaben, Ziffern, - und _, z. B. box2)');
        }
        if ($id === null && preg_match('/^box([0-9]{1,4})$/', $name, $m)) {
            $id = (int) $m[1];
        }
        $dataDir = self::absolute($dataDir, 'data-dir');
        $verifyDir = self::absolute($verifyDir ?? $dataDir, 'verify-dir');
        $marker = self::absolute($marker, 'marker');
        if (!str_starts_with($marker, $dataDir . '/')) {
            throw new \InvalidArgumentException('Die Markerdatei muss unter --data-dir liegen');
        }
        return $this->db->transaction(function (Database $db) use ($name, $dataDir, $verifyDir, $marker, $stateFile, $verifyStateFile, $id): int {
            $db->exec('LOCK TABLE storage_boxes IN SHARE ROW EXCLUSIVE MODE');
            $byName = $db->one('SELECT id FROM storage_boxes WHERE name = ?', [$name]);
            if ($byName !== null && $id !== null && (int) $byName['id'] !== $id) {
                throw new \InvalidArgumentException("Name $name gehört schon zu Box " . $byName['id']);
            }
            $id ??= $byName !== null ? (int) $byName['id'] : (int) $db->value('SELECT coalesce(max(id), 0) + 1 FROM storage_boxes');
            if ($id === self::PRIMARY) {
                throw new \InvalidArgumentException('Box 1 kommt aus der Konfiguration (STORAGE_DIR …) und wird nicht eingetragen');
            }
            if ($id < 2 || $id > 9999) {
                throw new \InvalidArgumentException('Box-ID muss zwischen 2 und 9999 liegen');
            }
            $byId = $db->one('SELECT name FROM storage_boxes WHERE id = ?', [$id]);
            if ($byId !== null && $byId['name'] !== $name) {
                throw new \InvalidArgumentException("Box $id heißt schon " . $byId['name']);
            }
            foreach ($this->rows(true) as $otherId => $_) {
                if ($otherId !== $id && $this->box($otherId)->root() === $dataDir) {
                    throw new \InvalidArgumentException("$dataDir gehört schon zu Box $otherId");
                }
            }
            $stateFile = self::absolute($stateFile ?? self::STATE_DIR . "/storage-$id.state", 'state-file');
            $verifyStateFile = $verifyStateFile !== null ? self::absolute($verifyStateFile, 'verify-state-file')
                : ($verifyDir !== $dataDir ? self::STATE_DIR . "/verify-$id.state" : null);
            $db->exec(
                'INSERT INTO storage_boxes (id, name, data_dir, verify_dir, marker, state_file, verify_state_file)
                 VALUES (?, ?, ?, ?, ?, ?, ?)
                 ON CONFLICT (id) DO UPDATE SET data_dir = EXCLUDED.data_dir, verify_dir = EXCLUDED.verify_dir,
                    marker = EXCLUDED.marker, state_file = EXCLUDED.state_file, verify_state_file = EXCLUDED.verify_state_file,
                    capacity_bytes = NULL, used_bytes = NULL, stats_at = NULL',
                [$id, $name, $dataDir, $verifyDir, $marker, $stateFile, $verifyStateFile],
            );
            $this->log->info('Storage Box eingetragen', ['box' => $id, 'name' => $name, 'data_dir' => $dataDir]);
            $this->loadedAt = 0.0;
            return $id;
        });
    }

    /** Zeile von Box 1 anlegen, falls sie fehlt (Wiederherstellung in eine leere Datenbank). */
    public function ensurePrimaryRow(): void
    {
        $this->db->exec("INSERT INTO storage_boxes (id, name) VALUES (?, 'box1') ON CONFLICT DO NOTHING", [self::PRIMARY]);
    }

    /** Box für Neues sperren bzw. freigeben (polder storage:set). */
    public function setAcceptsNew(int $boxId, bool $accepts): void
    {
        $this->row($boxId);
        $this->db->exec('UPDATE storage_boxes SET accepts_new = ? WHERE id = ?', [$accepts, $boxId]);
        $this->log->info('Storage Box: Annahme neuer Dateien geändert', ['box' => $boxId, 'accepts_new' => $accepts]);
        $this->loadedAt = 0.0;
    }

    /**
     * Kapazität/Belegung aus Gesamt- und freiem Platz, null = nicht plausibel. Ein rclone-Mount (SFTP) meldet
     * bei gescheiterter Abfrage „unbekannt“ als riesige Werte (2^64 Byte); solche Messungen dürfen nie dazu
     * führen, dass eine Box als leer gilt.
     *
     * @return array{capacity: int, used: int}|null
     */
    public static function plausibleUsage(float|int|false $total, float|int|false $free): ?array
    {
        if ($total === false || $free === false || $total <= 0 || $free < 0 || $free > $total || $total >= self::IMPLAUSIBLE_BYTES) {
            return null;
        }
        $capacity = (int) $total;
        return ['capacity' => $capacity, 'used' => max(0, $capacity - (int) $free)];
    }

    /**
     * Belegung aus der Datei des Watchdogs (SFTP: rclone about, JSON {"total", "used", "free"}), wenn sie
     * frisch ist. null = keine (SMB), veraltet oder unlesbar – dann misst statvfs.
     *
     * @return array{capacity: int, used: int}|null
     */
    private function usageFromFile(int $boxId, StorageBox $box): ?array
    {
        $file = $box->usageFile();
        clearstatcache(true, $file);
        $mtime = @filemtime($file);
        if ($mtime === false || time() - $mtime > self::USAGE_MAX_AGE) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($file), true);
        if (!is_array($data) || !is_int($data['total'] ?? null) || !is_int($data['free'] ?? null)) {
            $this->log->warning('Belegungsdatei der Storage Box unlesbar', ['box' => $boxId, 'file' => $file]);
            return null;
        }
        return self::plausibleUsage($data['total'], $data['free']);
    }

    /**
     * Kapazität und Belegung messen, Ergebnis in die Tabelle. Quelle: Belegungsdatei des Watchdogs (SFTP),
     * sonst statvfs auf dem Mount (SMB meldet die echte Größe der Box). null = nicht messbar.
     *
     * @return array<string, mixed>|null aktualisierte Zeile
     */
    private function measure(int $boxId): ?array
    {
        $box = $this->box($boxId);
        $root = $box->root();
        $usage = $this->usageFromFile($boxId, $box);
        if ($usage === null) {
            $total = @disk_total_space($root);
            $free = @disk_free_space($root);
            $usage = self::plausibleUsage($total, $free);
            if ($usage === null) {
                $this->log->warning('Belegung der Storage Box nicht messbar', [
                    'box' => $boxId, 'root' => $root, 'total' => $total, 'free' => $free,
                ]);
                return null;
            }
        }
        $capacity = $usage['capacity'];
        $used = $usage['used'];
        $this->db->exec(
            'UPDATE storage_boxes SET capacity_bytes = ?, used_bytes = ?, stats_at = now() WHERE id = ?',
            [$capacity, $used, $boxId],
        );
        $this->rows[$boxId] = ['capacity_bytes' => $capacity, 'used_bytes' => $used, 'stats_age' => 0.0] + ($this->rows[$boxId] ?? []);
        return $this->rows[$boxId];
    }

    /** @return array<string, mixed> */
    private function row(int $boxId): array
    {
        $r = $this->rows()[$boxId] ?? $this->rows(true)[$boxId] ?? null;
        if ($r === null) {
            throw new StorageException("Storage Box $boxId ist nicht eingetragen");
        }
        return $r;
    }

    /** @return array<int, array<string, mixed>> */
    private function rows(bool $fresh = false): array
    {
        if (!$fresh && $this->rows !== [] && microtime(true) - $this->loadedAt < self::RELOAD_SECONDS) {
            return $this->rows;
        }
        try {
            $rows = $this->db->all(
                'SELECT id, name, data_dir, verify_dir, marker, state_file, verify_state_file, capacity_bytes, used_bytes,
                        stats_at, extract(epoch FROM now() - stats_at) AS stats_age, accepts_new
                 FROM storage_boxes ORDER BY id',
            );
        } catch (\PDOException $e) {
            if ($e->getCode() !== '42P01') {
                throw $e;
            }
            // Tabelle fehlt (Ersteinrichtung vor db:migrate): nur Box 1 aus der Konfiguration
            $rows = [];
        }
        $this->rows = [];
        foreach ($rows as $r) {
            $this->rows[(int) $r['id']] = $r;
        }
        // Box 1 gibt es immer (Konfiguration), auch wenn ihre Zeile fehlt
        $this->rows[self::PRIMARY] ??= [
            'id' => self::PRIMARY, 'name' => 'box1', 'data_dir' => null, 'verify_dir' => null, 'marker' => null,
            'state_file' => null, 'verify_state_file' => null, 'capacity_bytes' => null, 'used_bytes' => null,
            'stats_at' => null, 'stats_age' => null, 'accepts_new' => true,
        ];
        ksort($this->rows);
        $this->loadedAt = microtime(true);
        return $this->rows;
    }

    /** @return array<int, int> Box-ID → Anzahl Backup-Repositories (Tabelle backup_repos, falls vorhanden) */
    private function repoCounts(): array
    {
        if ($this->db->value("SELECT to_regclass('public.backup_repos')") === null) {
            return [];
        }
        try {
            $out = [];
            foreach ($this->db->all("SELECT box_id, count(*) AS n FROM backup_repos WHERE state <> 'deleted' GROUP BY box_id") as $r) {
                $out[(int) $r['box_id']] = (int) $r['n'];
            }
            return $out;
        } catch (\PDOException $e) {
            $this->log->warning('Backup-Repositories je Box nicht zählbar', ['error' => $e->getMessage()]);
            return [];
        }
    }

    private static function absolute(string $path, string $what): string
    {
        $path = rtrim(trim($path), '/');
        if (!str_starts_with($path, '/') || str_contains($path, '/../') || str_ends_with($path, '/..') || preg_match('/[\x00-\x1f]/', $path)) {
            throw new \InvalidArgumentException("--$what muss ein absoluter Pfad sein");
        }
        return $path;
    }
}
