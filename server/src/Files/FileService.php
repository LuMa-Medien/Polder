<?php

declare(strict_types=1);

namespace Polder\Files;

use Polder\Crypto\Uuid;
use Polder\Db\Database;
use Polder\Http\ApiException;
use Polder\Jobs\JobQueue;
use Polder\Storage\DirectBlob;
use Polder\Storage\Spool;
use Polder\Upload\UploadService;
use Psr\Log\LoggerInterface;

/**
 * Änderungen an Dateien und Ordnern: anlegen, umbenennen, verschieben, Papierkorb, wiederherstellen,
 * endgültig löschen, Versionen, Hochladen (Deduplizierung, Konfliktregeln).
 *
 * Jede Änderung prüft den Zugriff über FileAccess und läuft unter der Struktur-Sperre des Eigentümers
 * (FileAccess::lockTree). Inhalte (Blobs) verwaltet FileContentStore; Sperrreihenfolge immer
 * lockSha → lockTree. Blobs werden erst nach dem Commit aufgeräumt (FileContentStore::collect).
 */
final class FileService
{
    public const FOLDER_CONFLICTS = ['fail', 'reuse', 'rename'];
    public const UPLOAD_CONFLICTS = ['version', 'rename', 'fail'];
    public const ORIGINS = ['upload', 'web', 'android_backup', 'sync', 'google_drive', 'google_takeout'];
    public const EMPTY_SHA256 = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';
    /** So viele Papierkorb-Einträge werden direkt im Request gelöscht, der Rest im Hintergrund. */
    public const EMPTY_INLINE_MAX = 50;
    public const EMPTY_INLINE_SECONDS = 5.0;
    /**
     * So viele Blobs werden nach dem endgültigen Löschen direkt aufgeräumt (je Blob eine kurze Transaktion);
     * mehr (z. B. ein großer importierter Ordner) übernimmt files.cleanup im Hintergrund.
     */
    public const COLLECT_INLINE_MAX = 1000;
    private const ZERO = '00000000-0000-0000-0000-000000000000';

    public function __construct(
        private readonly Database $db,
        private readonly FileAccess $access,
        private readonly FileContentStore $contents,
        private readonly UploadService $uploads,
        private readonly Spool $spool,
        private readonly JobQueue $jobs,
        private readonly LoggerInterface $log,
        private readonly FilePreviews $previews,
    ) {
    }

    // --- Ordner ---------------------------------------------------------------------------------

    /**
     * Ordner anlegen. onConflict: fail (409 name_exists) | reuse (vorhandenen Ordner liefern) | rename.
     *
     * @return array{id: string, created: bool}
     */
    public function createFolder(int $userId, ?string $parentId, mixed $name, string $onConflict): array
    {
        $name = FileNames::normalize($name);
        return $this->db->transaction(function (Database $db) use ($userId, $parentId, $name, $onConflict): array {
            $parent = $this->lockedFolder($db, $userId, $parentId, 'editor');
            $owner = (int) $parent['owner_id'];
            $existing = $this->byName($db, $owner, $parentId, $name);
            if ($existing !== null) {
                if ($onConflict === 'reuse' && $existing['kind'] === 'folder') {
                    return ['id' => (string) $existing['id'], 'created' => false];
                }
                if ($onConflict !== 'rename') {
                    throw self::nameExists((string) $existing['id']);
                }
                $name = $this->freeName($db, $owner, $parentId, $name, true);
            }
            return ['id' => $this->insertFolder($db, $owner, $parentId, $name, 'upload', $userId), 'created' => true];
        });
    }

    /** Fehlende Ordner eines Pfads unterhalb von $parentId anlegen; liefert die ID des letzten. */
    public function ensurePath(int $userId, ?string $parentId, string $path): string
    {
        $names = FileNames::splitPath($path);
        if ($names === []) {
            throw ApiException::validation(['path' => 'err.required']);
        }
        return $this->db->transaction(function (Database $db) use ($userId, $parentId, $names): string {
            $parent = $this->lockedFolder($db, $userId, $parentId, 'editor');
            return $this->ensureIn($db, (int) $parent['owner_id'], $parentId, $names, 'upload', $userId);
        });
    }

    /**
     * Ordnerpfad ab der Wurzel eines Eigentümers sicherstellen (Import, ohne Rollenprüfung).
     *
     * @param list<string> $names normalisierte Namen
     */
    public function ensureOwnerPath(int $ownerId, array $names, string $origin): ?string
    {
        if ($names === []) {
            return null;
        }
        return $this->db->transaction(function (Database $db) use ($ownerId, $names, $origin): string {
            FileAccess::lockTree($db, $ownerId);
            return $this->ensureIn($db, $ownerId, null, $names, $origin, $ownerId);
        });
    }

    /** @param list<string> $names */
    private function ensureIn(Database $db, int $owner, ?string $parentId, array $names, string $origin, ?int $actor): string
    {
        $current = $parentId;
        foreach ($names as $name) {
            $existing = $this->byName($db, $owner, $current, $name);
            if ($existing !== null && $existing['kind'] !== 'folder') {
                throw self::nameExists((string) $existing['id']);
            }
            $current = $existing !== null ? (string) $existing['id'] : $this->insertFolder($db, $owner, $current, $name, $origin, $actor);
        }
        return (string) $current;
    }

    // --- Umbenennen, Verschieben, Papierkorb -------------------------------------------------------

    /**
     * Umbenennen und/oder verschieben ($move = parentId war angegeben, null = Wurzel).
     * Nicht in eigene Unterordner, nicht aus einer Freigabe heraus bzw. in eine fremde hinein
     * (außer der Eigentümer selbst), keine verschachtelten Freigaben → 409 conflict.
     */
    public function update(int $userId, string $nodeId, mixed $newName, bool $move, ?string $newParentId, string $onConflict): void
    {
        $name = $newName === null ? null : FileNames::normalize($newName);
        $this->db->transaction(function (Database $db) use ($userId, $nodeId, $name, $move, $newParentId, $onConflict): void {
            $node = $this->lockedNode($db, $userId, $nodeId, 'editor');
            $owner = (int) $node['owner_id'];
            $isOwner = $node['role'] === 'owner';
            if (!$isOwner && $this->isShareRoot($nodeId)) {
                throw new ApiException(403, 'forbidden', 'err.only_the_owner_can_change_the_shared_folder_itse');
            }
            $oldParent = $node['parent_id'] === null ? null : (string) $node['parent_id'];
            $parent = $move ? $newParentId : $oldParent;
            $name ??= (string) $node['name'];
            if ($parent !== $oldParent) {
                if ($parent === null) {
                    if (!$isOwner) {
                        throw ApiException::conflict('err.do_not_move_out_of_the_share');
                    }
                } else {
                    $target = $this->access->folder($userId, $parent, 'editor');
                    if ((int) $target['owner_id'] !== $owner) {
                        throw ApiException::conflict('err.do_not_move_into_someone_else_s_share');
                    }
                    if ((bool) $db->value('SELECT EXISTS (SELECT 1 FROM file_ancestors(?::uuid) WHERE node_id = ?::uuid)', [$parent, $nodeId])) {
                        throw ApiException::conflict('err.a_folder_cannot_be_moved_into_itself_or_a_subfol');
                    }
                }
                $toShare = $this->access->shareOf($parent);
                if (!$isOwner && $this->access->shareOf($oldParent) !== $toShare) {
                    throw ApiException::conflict('err.do_not_move_out_of_the_share');
                }
                if ($toShare !== null && $this->containsShare($nodeId)) {
                    throw ApiException::conflict('err.shares_cannot_be_nested');
                }
            }
            if ($parent === $oldParent && $name === $node['name']) {
                return;
            }
            $existing = $this->byName($db, $owner, $parent, $name);
            if ($existing !== null && $existing['id'] !== $nodeId) {
                if ($onConflict !== 'rename') {
                    throw self::nameExists((string) $existing['id']);
                }
                $name = $this->freeName($db, $owner, $parent, $name, $node['kind'] === 'folder');
            }
            $db->exec('UPDATE file_nodes SET name = ?, parent_id = ? WHERE id = ?', [$name, $parent, $nodeId]);
            if ($node['kind'] === 'file' && $name !== $node['name'] && $node['current_version_id'] !== null) {
                // Umbenannt (z. B. in „.jpg“): Vorschau einplanen, falls der Typ jetzt passt und es noch keine gibt
                $v = $db->one('SELECT blob_id, size FROM file_versions WHERE id = ?', [$node['current_version_id']]);
                if ($v !== null) {
                    $this->previews->schedule($db, (string) $v['blob_id'], $owner, $name, $node['mime'] === null ? null : (string) $node['mime'], (int) $v['size'], 'upload');
                }
            }
        });
    }

    /** In den Papierkorb des Eigentümers; Ordner samt Inhalt (Kinder erben trashed_at). */
    public function trash(int $userId, string $nodeId): void
    {
        $this->db->transaction(function (Database $db) use ($userId, $nodeId): void {
            $node = $this->lockedNode($db, $userId, $nodeId, 'editor', true);
            if ($node['trashed_at'] !== null) {
                return;
            }
            if ($node['role'] !== 'owner' && $this->isShareRoot($nodeId)) {
                throw new ApiException(403, 'forbidden', 'err.only_the_owner_can_delete_the_shared_folder_itse');
            }
            $db->exec('UPDATE file_nodes SET trashed_at = now(), trashed_root = true WHERE id = ?', [$nodeId]);
            $db->exec(
                'UPDATE file_nodes SET trashed_at = now() WHERE id IN (SELECT node_id FROM file_subtree(?::uuid)) AND id <> ? AND trashed_at IS NULL',
                [$nodeId, $nodeId],
            );
        });
    }

    /**
     * Aus dem Papierkorb an den alten Ort (fehlt der Ordner oder liegt er selbst im Papierkorb: in die
     * Wurzel). Namenskonflikt: rename (Standard) oder fail.
     */
    public function restore(int $userId, string $nodeId, string $onConflict): void
    {
        $this->db->transaction(function (Database $db) use ($userId, $nodeId, $onConflict): void {
            $node = $this->lockedNode($db, $userId, $nodeId, 'editor', true);
            if ($node['trashed_at'] === null) {
                throw ApiException::conflict('err.is_not_in_the_trash');
            }
            if ($node['trashed_root'] !== true) {
                throw ApiException::conflict('err.is_in_a_deleted_folder_restore_that_folder_inste');
            }
            $owner = (int) $node['owner_id'];
            $parent = $node['parent_id'] === null ? null : (string) $node['parent_id'];
            if ($parent !== null && $db->value('SELECT 1 FROM file_nodes WHERE id = ? AND trashed_at IS NULL', [$parent]) === null) {
                $parent = null;
            }
            $name = (string) $node['name'];
            $existing = $this->byName($db, $owner, $parent, $name);
            if ($existing !== null) {
                if ($onConflict === 'fail') {
                    throw self::nameExists((string) $existing['id']);
                }
                $name = $this->freeName($db, $owner, $parent, $name, $node['kind'] === 'folder');
            }
            $db->exec('UPDATE file_nodes SET trashed_at = NULL, trashed_root = false, parent_id = ?, name = ? WHERE id = ?', [$parent, $name, $nodeId]);
            // Nur, was mit diesem Knoten gelöscht wurde (vorher einzeln Gelöschtes bleibt im Papierkorb)
            $db->exec(
                'UPDATE file_nodes SET trashed_at = NULL WHERE id IN (SELECT node_id FROM file_subtree(?::uuid)) AND id <> ?
                   AND trashed_at = ?::timestamptz AND NOT trashed_root',
                [$nodeId, $nodeId, (string) $node['trashed_at']],
            );
        });
    }

    /** Endgültig löschen (nur Wurzeln im Papierkorb, nur Eigentümer). */
    public function purge(int $userId, string $nodeId, string $reason = 'user'): void
    {
        $blobs = $this->db->transaction(function (Database $db) use ($userId, $nodeId, $reason): array {
            $node = $this->lockedNode($db, $userId, $nodeId, 'owner', true);
            if ($node['trashed_at'] === null || $node['trashed_root'] !== true) {
                throw ApiException::conflict('err.is_not_in_the_trash_as_an_entry_of_its_own');
            }
            return $this->deleteTree($db, $node, $reason);
        });
        $this->collectSoon($blobs);
    }

    /**
     * Papierkorb leeren: bis zu EMPTY_INLINE_MAX Einträge sofort, den Rest im Hintergrund
     * (files.trash_empty, alles bis zum Zeitpunkt der Anfrage).
     *
     * @return bool true, wenn ein Rest im Hintergrund gelöscht wird
     */
    public function emptyTrash(int $userId): bool
    {
        $before = (string) $this->db->value('SELECT now()::text');
        $ids = array_column($this->db->all(
            'SELECT id FROM file_nodes WHERE owner_id = ? AND trashed_root ORDER BY trashed_at LIMIT ?',
            [$userId, self::EMPTY_INLINE_MAX + 1],
        ), 'id');
        $start = microtime(true);
        foreach ($ids as $i => $id) {
            if ($i >= self::EMPTY_INLINE_MAX || microtime(true) - $start > self::EMPTY_INLINE_SECONDS) {
                // Schlüssel mit Zeitpunkt: läuft noch ein früherer Job (älteres „before“), darf diese Anfrage nicht verfallen
                $this->jobs->enqueue('maintenance', 'files.trash_empty', ['user_id' => $userId, 'before' => $before], 'files.trash_empty:' . $userId . ':' . $before, 0, 90);
                return true;
            }
            $this->purgeQuietly($userId, (string) $id, 'empty');
        }
        return false;
    }

    /** Hintergrund: alles löschen, was bis $before im Papierkorb lag. */
    public function emptyTrashBefore(int $userId, string $before, int $batch = 500): int
    {
        $n = 0;
        do {
            $ids = array_column($this->db->all(
                'SELECT id FROM file_nodes WHERE owner_id = ? AND trashed_root AND trashed_at <= ?::timestamptz ORDER BY trashed_at LIMIT ?',
                [$userId, $before, $batch],
            ), 'id');
            foreach ($ids as $id) {
                $n += $this->purgeQuietly($userId, (string) $id, 'empty') ? 1 : 0;
            }
        } while (count($ids) === $batch);
        return $n;
    }

    /**
     * Frist abgelaufen: Papierkorb-Einträge älter als $days endgültig löschen.
     *
     * @return array{purged: int, more: bool}
     */
    public function purgeExpired(int $days, int $limit = 500): array
    {
        $rows = $this->db->all(
            'SELECT id, owner_id FROM file_nodes WHERE trashed_root AND trashed_at < now() - make_interval(days => ?)
             ORDER BY trashed_at LIMIT ?',
            [$days, $limit],
        );
        $n = 0;
        foreach ($rows as $r) {
            $n += $this->purgeQuietly((int) $r['owner_id'], (string) $r['id'], 'retention', $days) ? 1 : 0;
        }
        return ['purged' => $n, 'more' => count($rows) === $limit];
    }

    private function purgeQuietly(int $ownerId, string $nodeId, string $reason, ?int $olderThanDays = null): bool
    {
        $blobs = $this->db->transaction(function (Database $db) use ($ownerId, $nodeId, $reason, $olderThanDays): ?array {
            FileAccess::lockTree($db, $ownerId);
            $node = $db->one(
                'SELECT * FROM file_nodes WHERE id = ? AND owner_id = ? AND trashed_root
                   AND (?::int IS NULL OR trashed_at < now() - make_interval(days => ?::int)) FOR UPDATE',
                [$nodeId, $ownerId, $olderThanDays, $olderThanDays],
            );
            return $node === null ? null : $this->deleteTree($db, $node, $reason);
        });
        if ($blobs === null) {
            return false;
        }
        $this->collectSoon($blobs);
        return true;
    }

    /**
     * Blobs nach dem endgültigen Löschen aufräumen: wenige sofort, viele im Hintergrund (files.cleanup findet
     * Inhalte ohne Version selbst). Sonst dauerte das Löschen eines Ordners mit Hunderttausenden Dateien im
     * Request viele Minuten.
     *
     * @param list<string> $blobs
     */
    private function collectSoon(array $blobs): void
    {
        if (count($blobs) <= self::COLLECT_INLINE_MAX) {
            $this->contents->collect($blobs);
            return;
        }
        $this->jobs->enqueue('maintenance', 'files.cleanup', [], 'files.cleanup:collect', 0, 140);
    }

    /**
     * Knoten samt Teilbaum, Versionen und Freigaben löschen (unter lockTree).
     *
     * @param array<string, mixed> $node
     * @return list<string> Blobs der gelöschten Versionen (danach FileContentStore::collect)
     */
    private function deleteTree(Database $db, array $node, string $reason): array
    {
        $blobs = array_map('strval', array_column($db->all(
            'SELECT DISTINCT v.blob_id FROM file_subtree(?::uuid) t JOIN file_versions v ON v.node_id = t.node_id',
            [$node['id']],
        ), 'blob_id'));
        $count = (int) $db->value('SELECT count(*) FROM file_subtree(?::uuid)', [$node['id']]);
        $db->exec('DELETE FROM file_nodes WHERE id = ?', [$node['id']]);
        $db->exec(
            "INSERT INTO audit_log (user_id, event, details) VALUES (?, 'file_purged', ?::jsonb)",
            [(int) $node['owner_id'], ['node_id' => $node['id'], 'kind' => $node['kind'], 'nodes' => $count, 'reason' => $reason]],
        );
        $this->log->info('Datei endgültig gelöscht', ['user' => $node['owner_id'], 'node' => $node['id'], 'nodes' => $count, 'reason' => $reason]);
        return $blobs;
    }

    // --- Versionen -------------------------------------------------------------------------------

    /** Version wiederherstellen = neue Version mit dem alten Inhalt. */
    public function restoreVersion(int $userId, string $nodeId, string $versionId, ?string $sessionId, ?string $deviceName): void
    {
        $this->db->transaction(function (Database $db) use ($userId, $nodeId, $versionId, $sessionId, $deviceName): void {
            $node = $this->lockedNode($db, $userId, $nodeId, 'editor');
            $v = $db->one('SELECT * FROM file_versions WHERE id = ? AND node_id = ?', [$versionId, $nodeId]);
            if ($node['kind'] !== 'file' || $v === null) {
                throw ApiException::notFound();
            }
            if ($v['id'] === $node['current_version_id']) {
                return;
            }
            $newId = Uuid::v4();
            $db->exec(
                'INSERT INTO file_versions (id, node_id, blob_id, sha256, size, modified_at, created_by, session_id, device_name)
                 VALUES (?, ?, ?, ?, ?, now(), ?, ?, ?)',
                [$newId, $nodeId, $v['blob_id'], Database::bytes((string) $v['sha256']), (int) $v['size'], $userId, $sessionId, $deviceName],
            );
            $db->exec('UPDATE file_nodes SET current_version_id = ?, size = ?, modified_at = now() WHERE id = ?', [$newId, (int) $v['size'], $nodeId]);
            $this->previews->schedule($db, (string) $v['blob_id'], (int) $node['owner_id'], (string) $node['name'], $node['mime'] === null ? null : (string) $node['mime'], (int) $v['size'], 'upload');
        });
    }

    /**
     * Alte Versionen entfernen: älter als $days oder über $max je Datei (die aktuelle bleibt immer).
     *
     * @return int entfernte Versionen
     */
    public function pruneVersions(int $days = 30, int $max = 100, int $limit = 5000): int
    {
        $rows = $this->db->all(
            'WITH cand AS (
                SELECT node_id FROM file_versions WHERE created_at < now() - make_interval(days => ?)
                UNION
                SELECT node_id FROM file_versions GROUP BY node_id HAVING count(*) > ?
             ), ranked AS (
                SELECT v.id, v.node_id, v.blob_id, v.created_at,
                       row_number() OVER (PARTITION BY v.node_id ORDER BY v.created_at DESC, v.id DESC) AS rn
                FROM file_versions v WHERE v.node_id IN (SELECT node_id FROM cand)
             )
             SELECT r.id, r.blob_id, n.owner_id FROM ranked r JOIN file_nodes n ON n.id = r.node_id
             WHERE r.id <> n.current_version_id AND (r.created_at < now() - make_interval(days => ?) OR r.rn > ?)
             LIMIT ?',
            [$days, $max, $days, $max, $limit],
        );
        $byOwner = [];
        foreach ($rows as $r) {
            $byOwner[(int) $r['owner_id']][] = (string) $r['id'];
        }
        $n = 0;
        $blobs = [];
        foreach ($byOwner as $owner => $ids) {
            foreach (array_chunk($ids, 500) as $chunk) {
                $deleted = $this->db->transaction(function (Database $db) use ($owner, $chunk): array {
                    FileAccess::lockTree($db, $owner);
                    return $db->all(
                        'DELETE FROM file_versions v USING file_nodes n
                         WHERE v.id = ANY(?::uuid[]) AND n.id = v.node_id AND v.id <> n.current_version_id
                         RETURNING v.blob_id',
                        ['{' . implode(',', $chunk) . '}'],
                    );
                });
                $n += count($deleted);
                foreach ($deleted as $d) {
                    $blobs[] = (string) $d['blob_id'];
                }
            }
        }
        $this->contents->collect($blobs);
        if ($n > 0) {
            $this->log->info('Alte Dateiversionen entfernt', ['count' => $n]);
        }
        return $n;
    }

    // --- Hochladen -------------------------------------------------------------------------------

    /**
     * POST /files/uploads: Inhalt beim Eigentümer schon vorhanden (oder 0 Byte) → Knoten/Version sofort
     * anlegen („exists“), sonst fortsetzbaren Upload mit Ziel öffnen.
     *
     * @param array{sha256: string, size: int, parentId: ?string, name: string, modifiedAt: ?string, mimeType: ?string,
     *              onConflict: string, baseVersionId: ?string, origin: string, deviceName: ?string} $req
     * @return array{status: string, node_id?: string, outcome?: string, upload?: array<string, mixed>}
     */
    public function startUpload(int $userId, string $sessionId, ?string $sessionDevice, array $req): array
    {
        $parent = $this->access->folder($userId, $req['parentId'], 'editor');
        $owner = (int) $parent['owner_id'];
        $sha = (string) hex2bin($req['sha256']);
        if ($req['size'] === 0 && $req['sha256'] !== self::EMPTY_SHA256) {
            throw ApiException::validation(['sha256' => 'err.does_not_match_an_empty_file']);
        }
        // Konflikte, die nicht vom Inhalt abhängen, vor der Übertragung melden
        $this->precheck($owner, $req);

        $linked = null;
        $empty = null;
        try {
            $placed = $this->db->transaction(function (Database $db) use ($userId, $sessionId, $sessionDevice, $req, $owner, $sha, &$linked, &$empty): ?array {
                FileContentStore::lockSha($db, $owner, $sha);
                $content = $this->contents->find($db, $owner, $sha);
                if ($content !== null && $userId !== $owner && !self::mayReuse($db, $userId, $sha, (string) $content['blob_id'])) {
                    // Mitbearbeiter: nur den Hash zu kennen reicht nicht, um an Inhalte des Eigentümers außerhalb
                    // der Freigabe zu kommen – übertragen (gespeichert wird beim Abschluss trotzdem nur einmal)
                    $content = null;
                }
                if ($content === null && $req['size'] > 0) {
                    return null;
                }
                if ($content === null) {
                    // 0 Byte: nichts zu übertragen – leeren Inhalt direkt anlegen
                    $empty = $this->spool->path('tmp', 'empty-' . Uuid::v4());
                    if (@file_put_contents($empty, '') === false) {
                        throw new \RuntimeException('Leere Datei im Spool nicht anlegbar');
                    }
                    $blobId = $this->contents->obtain($db, $owner, $sha, $empty, 0, true, $linked)['blob_id'];
                } else {
                    $blobId = (string) $content['blob_id'];
                }
                return $this->placeFile($db, self::placement($owner, $req, $blobId, $sha, $userId, $sessionId, $sessionDevice));
            });
        } catch (\Throwable $e) {
            if (is_string($linked) && is_file($linked)) {
                @unlink($linked);
            }
            throw $e;
        } finally {
            if ($empty !== null) {
                @unlink($empty);
            }
        }
        if ($placed !== null) {
            return ['status' => 'exists', 'node_id' => $placed['node_id'], 'outcome' => $placed['outcome']];
        }
        $target = [
            'key' => $owner . ':' . ($req['parentId'] ?? 'root') . ':' . mb_strtolower($req['name']),
            'parentId' => $req['parentId'],
            'name' => $req['name'],
            'modifiedAt' => $req['modifiedAt'],
            'mimeType' => $req['mimeType'],
            'onConflict' => $req['onConflict'],
            'baseVersionId' => $req['baseVersionId'],
            'origin' => $req['origin'],
            'deviceName' => $req['deviceName'],
        ];
        return ['status' => 'upload', 'upload' => $this->uploads->openFile($userId, $sessionId, $req['sha256'], $req['size'], $target)];
    }

    /**
     * POST /uploads/{id}/complete für Datei-Uploads: Größe/SHA-256 prüfen (UploadService), Inhalt
     * übernehmen (Spool → Speicher-Job), Knoten bzw. Version anlegen. Scheitert nur das Einordnen an
     * einem Konflikt (409 version_conflict / name_exists), bleibt der Inhalt gespeichert: die
     * Konfliktkopie wird danach per „exists“ ohne erneute Übertragung angelegt.
     *
     * @return array{node_id: string, outcome: string}
     */
    public function completeUpload(int $userId, string $sessionId, ?string $sessionDevice, string $uploadId): array
    {
        $upload = $this->uploads->get($userId, $uploadId);
        if ($upload['kind'] !== 'file') {
            throw ApiException::conflict('err.not_a_file_upload');
        }
        return $this->uploads->finish($userId, $uploadId, function (array $upload, string|DirectBlob $path, string $sha) use ($userId, $sessionId, $sessionDevice): array {
            $t = json_decode((string) $upload['target'], true);
            if (!is_array($t)) {
                throw new \RuntimeException('Upload-Ziel fehlt');
            }
            $req = [
                'parentId' => is_string($t['parentId'] ?? null) ? $t['parentId'] : null,
                'name' => (string) ($t['name'] ?? ''),
                'size' => (int) $upload['size'],
                'modifiedAt' => is_string($t['modifiedAt'] ?? null) ? $t['modifiedAt'] : null,
                'mimeType' => is_string($t['mimeType'] ?? null) ? $t['mimeType'] : null,
                'onConflict' => (string) ($t['onConflict'] ?? 'version'),
                'baseVersionId' => is_string($t['baseVersionId'] ?? null) ? $t['baseVersionId'] : null,
                'origin' => (string) ($t['origin'] ?? 'upload'),
                'deviceName' => is_string($t['deviceName'] ?? null) ? $t['deviceName'] : null,
            ];
            $linked = null;
            $deferred = null;
            try {
                $result = $this->db->transaction(function (Database $db) use ($userId, $sessionId, $sessionDevice, $upload, $path, $sha, $req, &$linked, &$deferred): ?array {
                    $parent = $this->access->folder($userId, $req['parentId'], 'editor');
                    $owner = (int) $parent['owner_id'];
                    FileContentStore::lockSha($db, $owner, $sha);
                    $blobId = $this->contents->obtain($db, $owner, $sha, $path, (int) $upload['size'], true, $linked)['blob_id'];
                    $db->exec("UPDATE uploads SET state = 'complete', updated_at = now() WHERE id = ? AND state = 'open'", [$upload['id']]);
                    try {
                        return $db->transaction(fn (Database $db): array => $this->placeFile(
                            $db,
                            self::placement($owner, $req, $blobId, $sha, $userId, $sessionId, $sessionDevice),
                        ));
                    } catch (ApiException $e) {
                        if ($e->status !== 409) {
                            throw $e;
                        }
                        $deferred = $e;
                        return null;
                    }
                });
            } catch (\Throwable $e) {
                if (is_string($linked) && is_file($linked)) {
                    @unlink($linked);
                }
                throw $e;
            }
            if ($deferred !== null || $result === null) {
                if (is_string($path)) {
                    @unlink($path);
                }
                throw $deferred ?? ApiException::conflict();
            }
            $this->log->info('Datei-Upload abgeschlossen', ['user' => $userId, 'upload' => $upload['id'], 'node' => $result['node_id'], 'outcome' => $result['outcome']]);
            return $result;
        });
    }

    /**
     * @param array<string, mixed> $req
     * @return array<string, mixed>
     */
    private static function placement(int $owner, array $req, string $blobId, string $sha, ?int $actor, ?string $sessionId, ?string $sessionDevice): array
    {
        return [
            'owner_id' => $owner,
            'parent_id' => $req['parentId'],
            'name' => $req['name'],
            'blob_id' => $blobId,
            'sha256' => $sha,
            'size' => (int) $req['size'],
            'modified_at' => $req['modifiedAt'],
            'mime' => $req['mimeType'],
            'origin' => $req['origin'],
            'on_conflict' => $req['onConflict'],
            'base_version_id' => $req['baseVersionId'],
            'actor' => $actor,
            'session_id' => $sessionId,
            'device_name' => $req['deviceName'] ?? $sessionDevice,
        ];
    }

    /**
     * Darf ein Mitbearbeiter einen vorhandenen Inhalt des Eigentümers ohne Übertragung übernehmen? Nur wenn er ihn
     * schon sieht (eine Version mit diesem Blob in einem für ihn sichtbaren Knoten) oder selbst schon übertragen hat
     * (abgeschlossener Upload desselben Inhalts, z. B. die Konfliktkopie nach 409 beim Abschluss). Sonst wäre
     * POST /files/uploads mit bekanntem SHA-256 ein Weg, private Dateien des Eigentümers in die Freigabe zu holen
     * (bzw. ihr Vorhandensein zu prüfen).
     */
    private static function mayReuse(Database $db, int $userId, string $sha, string $blobId): bool
    {
        return (bool) $db->value(
            "SELECT EXISTS (SELECT 1 FROM file_versions v JOIN file_nodes n ON n.id = v.node_id
                            WHERE v.blob_id = ? AND n.trashed_at IS NULL AND file_role(?, n.id) IS NOT NULL)
                 OR EXISTS (SELECT 1 FROM uploads WHERE user_id = ? AND sha256 = ? AND kind = 'file' AND state = 'complete')",
            [$blobId, $userId, $userId, Database::bytes($sha)],
        );
    }

    /** @param array<string, mixed> $req */
    private function precheck(int $owner, array $req): void
    {
        $existing = $this->byName($this->db, $owner, $req['parentId'], $req['name']);
        if ($existing === null) {
            return;
        }
        if ($existing['kind'] === 'file' && $req['baseVersionId'] !== null) {
            if ($existing['current_version_id'] !== $req['baseVersionId']) {
                throw self::versionConflict((string) $existing['current_version_id']);
            }
            return;
        }
        if (($existing['kind'] === 'file' && $req['onConflict'] === 'version') || $req['onConflict'] === 'rename') {
            return;
        }
        throw self::nameExists((string) $existing['id']);
    }

    /**
     * Datei mit einem (bereits gespeicherten) Inhalt einordnen – unter lockSha in einer Transaktion.
     * Gleicher Name im Ordner: neue Version (on_conflict version; gleicher Inhalt wie die aktuelle
     * Version → nichts Neues), „Name (2).ext“ (rename) oder 409 name_exists (fail). base_version_id:
     * neue Version nur, wenn die aktuelle Version passt, sonst 409 version_conflict.
     *
     * @param array<string, mixed> $p owner_id, parent_id, name, blob_id, sha256 (binär), size, modified_at, mime,
     *        origin, on_conflict, base_version_id, actor, session_id, device_name
     * @return array{node_id: string, outcome: string} outcome: created | version | unchanged
     */
    public function placeFile(Database $db, array $p): array
    {
        $owner = (int) $p['owner_id'];
        $parentId = $p['parent_id'] === null ? null : (string) $p['parent_id'];
        FileAccess::lockTree($db, $owner);
        if ($parentId !== null) {
            $parent = $db->one('SELECT owner_id, kind, trashed_at FROM file_nodes WHERE id = ?', [$parentId]);
            if ($parent === null || (int) $parent['owner_id'] !== $owner || $parent['kind'] !== 'folder') {
                throw ApiException::notFound();
            }
            if ($parent['trashed_at'] !== null) {
                throw ApiException::conflict('err.folder_is_in_the_trash');
            }
        }
        $name = (string) $p['name'];
        $existing = $this->byName($db, $owner, $parentId, $name);
        if ($existing !== null && $existing['kind'] === 'file' && $p['base_version_id'] !== null) {
            if ($existing['current_version_id'] !== $p['base_version_id']) {
                throw self::versionConflict((string) $existing['current_version_id']);
            }
            return $this->addVersion($db, $existing, $p);
        }
        if ($existing !== null) {
            if ($existing['kind'] === 'file' && $p['on_conflict'] === 'version') {
                return $this->addVersion($db, $existing, $p);
            }
            if ($p['on_conflict'] !== 'rename') {
                throw self::nameExists((string) $existing['id']);
            }
            $name = $this->freeName($db, $owner, $parentId, $name, false);
        }
        $nodeId = Uuid::v4();
        $versionId = Uuid::v4();
        $db->exec(
            "INSERT INTO file_nodes (id, owner_id, parent_id, name, kind, current_version_id, size, mime, modified_at, origin, created_by)
             VALUES (?, ?, ?, ?, 'file', ?, ?, ?, coalesce(?::timestamptz, now()), ?, ?)",
            [$nodeId, $owner, $parentId, $name, $versionId, (int) $p['size'], FileNames::mime($p['mime'], $name),
             $p['modified_at'], (string) $p['origin'], $p['actor'] ?? $owner],
        );
        $this->insertVersion($db, $versionId, $nodeId, $p, $name);
        return ['node_id' => $nodeId, 'outcome' => 'created'];
    }

    /**
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $p
     * @return array{node_id: string, outcome: string}
     */
    private function addVersion(Database $db, array $existing, array $p): array
    {
        $nodeId = (string) $existing['id'];
        $current = $db->value('SELECT sha256 FROM file_versions WHERE id = ?', [$existing['current_version_id']]);
        if (is_string($current) && hash_equals($current, (string) $p['sha256'])) {
            return ['node_id' => $nodeId, 'outcome' => 'unchanged'];
        }
        $versionId = Uuid::v4();
        $this->insertVersion($db, $versionId, $nodeId, $p, (string) $existing['name']);
        $db->exec(
            'UPDATE file_nodes SET current_version_id = ?, size = ?, mime = ?, modified_at = coalesce(?::timestamptz, now()) WHERE id = ?',
            [$versionId, (int) $p['size'], FileNames::mime($p['mime'], (string) $existing['name']), $p['modified_at'], $nodeId],
        );
        return ['node_id' => $nodeId, 'outcome' => 'version'];
    }

    /**
     * Version anlegen und ihre Vorschau einplanen (FilePreviews; nur passende Typen).
     *
     * @param array<string, mixed> $p
     */
    private function insertVersion(Database $db, string $versionId, string $nodeId, array $p, string $name): void
    {
        $db->exec(
            'INSERT INTO file_versions (id, node_id, blob_id, sha256, size, modified_at, created_by, session_id, device_name)
             VALUES (?, ?, ?, ?, ?, coalesce(?::timestamptz, now()), ?, ?, ?)',
            [$versionId, $nodeId, (string) $p['blob_id'], Database::bytes((string) $p['sha256']), (int) $p['size'],
             $p['modified_at'], $p['actor'] ?? (int) $p['owner_id'], $p['session_id'], $p['device_name']],
        );
        $this->previews->schedule($db, (string) $p['blob_id'], (int) $p['owner_id'], $name, FileNames::mime($p['mime'], $name), (int) $p['size'], (string) $p['origin']);
    }

    // --- Hilfen ----------------------------------------------------------------------------------

    /**
     * Knoten unter der Struktur-Sperre seines Eigentümers holen und prüfen (erst sperren, dann prüfen).
     *
     * @return array<string, mixed>
     */
    private function lockedNode(Database $db, int $userId, string $nodeId, string $need, bool $allowTrashed = false): array
    {
        $owner = $db->value('SELECT owner_id FROM file_nodes WHERE id = ?', [$nodeId]);
        if ($owner === null) {
            throw ApiException::notFound();
        }
        FileAccess::lockTree($db, (int) $owner);
        return $this->access->node($userId, $nodeId, $need, $allowTrashed);
    }

    /** @return array<string, mixed> */
    private function lockedFolder(Database $db, int $userId, ?string $folderId, string $need): array
    {
        $owner = $folderId === null ? $userId : $db->value('SELECT owner_id FROM file_nodes WHERE id = ?', [$folderId]);
        if ($owner === null) {
            throw ApiException::notFound();
        }
        FileAccess::lockTree($db, (int) $owner);
        return $this->access->folder($userId, $folderId, $need);
    }

    /** @return array<string, mixed>|null gleichnamiger Knoten (ohne Groß-/Kleinschreibung, ohne Papierkorb) */
    private function byName(Database $db, int $owner, ?string $parentId, string $name): ?array
    {
        return $db->one(
            'SELECT id, kind, name, current_version_id FROM file_nodes
             WHERE owner_id = ? AND coalesce(parent_id, ?::uuid) = coalesce(?::uuid, ?::uuid) AND lower(name) = lower(?) AND trashed_at IS NULL',
            [$owner, self::ZERO, $parentId, self::ZERO, $name],
        );
    }

    private function freeName(Database $db, int $owner, ?string $parentId, string $name, bool $isFolder): string
    {
        for ($n = 2; $n < 100000; $n++) {
            $candidate = FileNames::variant($name, $n, $isFolder);
            if ($this->byName($db, $owner, $parentId, $candidate) === null) {
                return $candidate;
            }
        }
        throw ApiException::conflict('err.no_free_name_found');
    }

    private function insertFolder(Database $db, int $owner, ?string $parentId, string $name, string $origin, ?int $actor): string
    {
        return (string) $db->value(
            "INSERT INTO file_nodes (owner_id, parent_id, name, kind, origin, created_by) VALUES (?, ?, ?, 'folder', ?, ?) RETURNING id",
            [$owner, $parentId, $name, $origin, $actor ?? $owner],
        );
    }

    /** Ist der Knoten die Wurzel der aktiven Freigabe, in der er liegt? */
    private function isShareRoot(string $nodeId): bool
    {
        return (bool) $this->db->value(
            'SELECT EXISTS (SELECT 1 FROM shares s WHERE s.node_id = ?::uuid AND s.id = file_share_of(?::uuid))',
            [$nodeId, $nodeId],
        );
    }

    /** Enthält der Teilbaum (inkl. Knoten) eine aktive Freigabe? */
    private function containsShare(string $nodeId): bool
    {
        return (bool) $this->db->value(
            "SELECT EXISTS (SELECT 1 FROM file_subtree(?::uuid) t JOIN shares s ON s.node_id = t.node_id
                WHERE EXISTS (SELECT 1 FROM share_members m WHERE m.share_id = s.id AND m.state IN ('invited', 'accepted')))",
            [$nodeId],
        );
    }

    public static function nameExists(string $existingId): ApiException
    {
        return new ApiException(409, 'name_exists', 'err.name_already_taken_in_this_folder', ['existingId' => $existingId]);
    }

    public static function versionConflict(string $currentVersionId): ApiException
    {
        return new ApiException(409, 'version_conflict', 'err.the_file_has_been_changed_in_the_meantime', ['currentVersionId' => $currentVersionId]);
    }
}
