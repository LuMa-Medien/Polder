<?php

declare(strict_types=1);

namespace Polder\Files;

use Polder\Crypto\Uuid;
use Polder\Db\Database;
use Polder\Db\Sql;
use Polder\Http\ApiException;

/**
 * Lesezugriffe auf Dateien. Jede Abfrage ist an den anfragenden Nutzer gebunden: Sichtbar ist ein
 * Knoten nur mit Rolle (file_role(), siehe FileAccess) – Papierkorb-Inhalte nur für den Eigentümer.
 *
 * Zeilen enthalten neben file_nodes: sha_hex, blob_state (aktuelle Version), role, shared (liegt in
 * einer aktiven Freigabe), share_root (ist selbst die Wurzel dieser Freigabe), preview_* (Vorschau des Inhalts
 * der aktuellen Version, FilePreviews::present) und playback_* (Abspielversionen, FilePlaybacks::present).
 */
final class FileRepository
{
    private const SELECT = "SELECT n.id, n.owner_id, n.parent_id, n.name, n.kind, n.current_version_id, n.size, n.mime,
            n.modified_at, n.origin, n.trashed_at, n.trashed_root, n.created_at, n.updated_at,
            encode(v.sha256, 'hex') AS sha_hex, b.state AS blob_state,
            file_role(:u, n.id) AS role,
            sh.share_id IS NOT NULL AS shared,
            EXISTS (SELECT 1 FROM shares s WHERE s.id = sh.share_id AND s.node_id = n.id) AS share_root,
            fp.state AS preview_state, fp.thumb_blob_id IS NOT NULL AS preview_thumb, fp.large_blob_id IS NOT NULL AS preview_large,
            fp.width AS preview_width, fp.height AS preview_height, fp.duration_ms AS preview_duration_ms,
            fp.projection AS preview_projection, fp.projection_params AS preview_projection_params, fp.video_codec AS preview_video_codec,
            " . FilePlaybacks::COLUMNS . "
        FROM file_nodes n
        LEFT JOIN file_versions v ON v.id = n.current_version_id
        LEFT JOIN blobs b ON b.id = v.blob_id
        LEFT JOIN file_previews fp ON fp.blob_id = v.blob_id
        " . FilePlaybacks::JOINS . "
        CROSS JOIN LATERAL (SELECT file_share_of(n.id) AS share_id) sh";

    /** Sichtbarkeit: Rolle vorhanden, Papierkorb nur für den Eigentümer */
    private const VISIBLE = '(n.owner_id = :u OR (n.trashed_at IS NULL AND file_role(:u, n.id) IS NOT NULL))';

    public const SORTS = ['name' => 'lower(n.name)', 'modified' => 'n.modified_at', 'size' => 'n.size'];
    private const SORT_CAST = ['name' => 'text', 'modified' => 'timestamptz', 'size' => 'bigint'];
    private const SORT_RAW = ['name' => 'lower(n.name)', 'modified' => 'n.modified_at::text', 'size' => 'n.size'];

    public function __construct(private readonly Database $db)
    {
    }

    /** @return array<string, mixed>|null */
    public function find(int $userId, string $id): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE n.id = :id AND ' . self::VISIBLE, ['u' => $userId, 'id' => $id]);
    }

    /** @return array<string, mixed> */
    public function get(int $userId, string $id): array
    {
        return $this->find($userId, $id) ?? throw ApiException::notFound();
    }

    /**
     * Wie get(), aber auch Papierkorb-Inhalte für Mitglieder mit Rolle – nur für die Antwort direkt nach
     * dem Löschen durch einen Mitbearbeiter (danach ist der Knoten für ihn nicht mehr sichtbar).
     *
     * @return array<string, mixed>
     */
    public function getJustTrashed(int $userId, string $id): array
    {
        return $this->db->one(self::SELECT . ' WHERE n.id = :id AND file_role(:u, n.id) IS NOT NULL', ['u' => $userId, 'id' => $id])
            ?? throw ApiException::notFound();
    }

    /**
     * Version einer Datei (Zugriff auf den Knoten bereits geprüft); null = aktuelle Version.
     *
     * @return array<string, mixed>|null id, blob_id, size, sha_hex
     */
    public function version(string $nodeId, ?string $versionId): ?array
    {
        return $this->db->one(
            "SELECT v.id, v.blob_id, v.size, encode(v.sha256, 'hex') AS sha_hex FROM file_versions v JOIN file_nodes n ON n.id = v.node_id
             WHERE v.node_id = ? AND v.id = coalesce(?::uuid, n.current_version_id)",
            [$nodeId, $versionId],
        );
    }

    /**
     * @param list<string> $ids
     * @return list<array<string, mixed>> nur sichtbare Knoten
     */
    public function findMany(int $userId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        return $this->db->all(
            self::SELECT . ' WHERE n.id = ANY(:ids::uuid[]) AND ' . self::VISIBLE . ' ORDER BY n.id',
            ['u' => $userId, 'ids' => Sql::uuidArray($ids)],
        );
    }

    /**
     * Kinder eines Ordners (Ordner vor Dateien), seitenweise. Der Ordner ist bereits über FileAccess geprüft.
     *
     * @param array<string, mixed> $folder Zeile aus FileAccess::folder()/node() (id null = eigene Wurzel)
     * @return array{items: list<array<string, mixed>>, next: ?string}
     */
    public function children(int $userId, array $folder, ?string $cursor, int $limit, string $sort, string $order): array
    {
        $key = self::SORTS[$sort] ?? throw ApiException::badRequest('err.invalid_sort_parameter');
        $desc = $order === 'desc';
        $rank = "(CASE WHEN n.kind = 'folder' THEN 0 ELSE 1 END)";
        $params = ['u' => $userId, 'lim' => $limit + 1];
        if ($folder['id'] === null) {
            $where = ['n.owner_id = :u', 'n.parent_id IS NULL', 'n.trashed_at IS NULL'];
        } else {
            $where = ['n.parent_id = :f'];
            $params['f'] = $folder['id'];
            // Im Papierkorb liegenden Ordner (nur Eigentümer) mit seinem Inhalt zeigen, sonst ohne Papierkorb
            if ($folder['trashed_at'] === null) {
                $where[] = 'n.trashed_at IS NULL';
            }
        }
        if ($cursor !== null) {
            [$cr, $ck, $ci] = self::decodeCursor($cursor, 3);
            $cast = self::SORT_CAST[$sort];
            $params += ['cr' => (int) $cr, 'ck' => $sort === 'size' ? (int) $ck : (string) $ck, 'ci' => (string) $ci];
            $where[] = $desc
                ? "($rank > :cr OR ($rank = :cr AND ($key, n.id) < (:ck::$cast, :ci::uuid)))"
                : "($rank, $key, n.id) > (:cr, :ck::$cast, :ci::uuid)";
        }
        $dir = $desc ? 'DESC' : 'ASC';
        $rows = $this->db->all(
            str_replace('SELECT n.id,', "SELECT $rank AS sort_rank, " . self::SORT_RAW[$sort] . " AS sort_key,
                CASE WHEN n.kind = 'folder' THEN (SELECT count(*) FROM file_nodes c WHERE c.parent_id = n.id AND c.trashed_at IS NULL) END AS child_count,
                n.id,", self::SELECT)
            . ' WHERE ' . implode(' AND ', $where) . " ORDER BY $rank, $key $dir, n.id $dir LIMIT :lim",
            $params,
        );
        $next = null;
        if (count($rows) > $limit) {
            array_pop($rows);
            $last = $rows[count($rows) - 1];
            $next = self::encodeCursor([(int) $last['sort_rank'], $last['sort_key'], (string) $last['id']]);
        }
        return ['items' => $rows, 'next' => $next];
    }

    /**
     * Brotkrumen bis einschließlich des Ordners. Mitglieder sehen den Pfad erst ab der Freigabe.
     *
     * @return list<array{id: string, name: string}>
     */
    public function path(?string $folderId, string $role): array
    {
        if ($folderId === null) {
            return [];
        }
        $rows = $this->db->all(
            'SELECT a.node_id AS id, n.name, EXISTS (SELECT 1 FROM shares s WHERE s.node_id = n.id AND s.id = file_share_of(:f)) AS share_root
             FROM file_ancestors(:f) a JOIN file_nodes n ON n.id = a.node_id ORDER BY a.depth DESC',
            ['f' => $folderId],
        );
        if ($role !== 'owner') {
            $start = 0;
            foreach ($rows as $i => $r) {
                if ($r['share_root'] === true) {
                    $start = $i;
                }
            }
            $rows = array_slice($rows, $start);
        }
        return array_map(fn (array $r): array => ['id' => (string) $r['id'], 'name' => (string) $r['name']], $rows);
    }

    /**
     * Knoten über einen Pfad relativ zur eigenen Wurzel (ohne Groß-/Kleinschreibung, ohne Papierkorb).
     *
     * @param list<string> $names
     */
    public function resolve(int $userId, array $names): ?string
    {
        $parent = null;
        foreach ($names as $name) {
            $id = $this->db->value(
                "SELECT id FROM file_nodes WHERE owner_id = ?
                   AND coalesce(parent_id, '00000000-0000-0000-0000-000000000000'::uuid) = coalesce(?::uuid, '00000000-0000-0000-0000-000000000000'::uuid)
                   AND lower(name) = lower(?) AND trashed_at IS NULL",
                [$userId, $parent, $name],
            );
            if ($id === null) {
                return null;
            }
            $parent = (string) $id;
        }
        return $parent;
    }

    /**
     * Papierkorb des Eigentümers (nur die gelöschten Wurzeln), neueste zuerst.
     *
     * @return array{items: list<array<string, mixed>>, next: ?string}
     */
    public function trash(int $ownerId, ?string $cursor, int $limit): array
    {
        $where = ['n.owner_id = :u', 'n.trashed_root'];
        $params = ['u' => $ownerId, 'lim' => $limit + 1];
        if ($cursor !== null) {
            [$ct, $ci] = self::decodeCursor($cursor, 2);
            $where[] = '(n.trashed_at, n.id) < (:ct::timestamptz, :ci::uuid)';
            $params += ['ct' => (string) $ct, 'ci' => (string) $ci];
        }
        $rows = $this->db->all(
            str_replace('SELECT n.id,', "SELECT n.trashed_at::text AS sort_key,
                CASE WHEN n.kind = 'folder' THEN (SELECT count(*) FROM file_nodes c WHERE c.parent_id = n.id) END AS child_count,
                n.id,", self::SELECT)
            . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY n.trashed_at DESC, n.id DESC LIMIT :lim',
            $params,
        );
        $next = null;
        if (count($rows) > $limit) {
            array_pop($rows);
            $last = $rows[count($rows) - 1];
            $next = self::encodeCursor([$last['sort_key'], (string) $last['id']]);
        }
        return ['items' => $rows, 'next' => $next];
    }

    /**
     * Suche im Namen (enthält, ohne Groß-/Kleinschreibung) in eigenen Dateien und angenommenen Freigaben.
     *
     * @return list<array<string, mixed>> mit „path“ (Pfad des Elternordners)
     */
    public function search(int $userId, string $q, int $limit): array
    {
        $pattern = '%' . addcslashes(mb_strtolower($q), '%_\\') . '%';
        $rows = $this->db->all(
            self::SELECT . " WHERE n.trashed_at IS NULL AND lower(n.name) LIKE :p
               AND (n.owner_id = :u OR n.id IN (
                   SELECT t.node_id FROM shares s
                   JOIN share_members m ON m.share_id = s.id AND m.user_id = :u AND m.state = 'accepted'
                   CROSS JOIN LATERAL file_subtree(s.node_id) t))
               -- eigene Knoten ohne file_role() je Treffer (nach einem Takeout-Import Hunderttausende)
               AND (n.owner_id = :u OR file_role(:u, n.id) IS NOT NULL)
             ORDER BY (lower(n.name) = :q) DESC, (n.kind = 'folder') DESC, lower(n.name), n.id LIMIT :lim",
            ['u' => $userId, 'p' => $pattern, 'q' => mb_strtolower($q), 'lim' => $limit],
        );
        foreach ($rows as &$r) {
            $names = array_column($this->path($r['parent_id'] === null ? null : (string) $r['parent_id'], (string) $r['role']), 'name');
            if ($r['role'] !== 'owner' && $r['share_root'] === true) {
                $names = [];
            }
            $r['path'] = '/' . implode('/', $names);
        }
        unset($r);
        return $rows;
    }

    /**
     * Versionen einer Datei (Zugriff bereits geprüft), neueste zuerst.
     *
     * @return list<array<string, mixed>>
     */
    public function versions(string $nodeId): array
    {
        return $this->db->all(
            "SELECT v.id, v.size, encode(v.sha256, 'hex') AS sha_hex, v.modified_at, v.created_at, v.created_by,
                    u.display_name AS created_by_name, v.device_name, (n.current_version_id = v.id) AS current
             FROM file_versions v JOIN file_nodes n ON n.id = v.node_id
             LEFT JOIN users u ON u.id = v.created_by
             WHERE v.node_id = ? ORDER BY v.created_at DESC, v.id DESC",
            [$nodeId],
        );
    }

    /** @return array<string, mixed> Belegung des Eigentümers */
    public function usage(int $ownerId): array
    {
        $r = $this->db->one(
            "SELECT count(*) FILTER (WHERE kind = 'file' AND trashed_at IS NULL) AS files,
                    coalesce(sum(size) FILTER (WHERE kind = 'file' AND trashed_at IS NULL), 0) AS file_bytes,
                    count(*) FILTER (WHERE kind = 'file' AND trashed_at IS NOT NULL) AS trash,
                    coalesce(sum(size) FILTER (WHERE kind = 'file' AND trashed_at IS NOT NULL), 0) AS trash_bytes
             FROM file_nodes WHERE owner_id = ?",
            [$ownerId],
        ) ?? [];
        $versions = $this->db->value(
            'SELECT coalesce(sum(v.size), 0) FROM file_versions v JOIN file_nodes n ON n.id = v.node_id
             WHERE n.owner_id = ? AND v.id <> n.current_version_id',
            [$ownerId],
        );
        return [
            'files' => ['count' => (int) ($r['files'] ?? 0), 'bytes' => (int) ($r['file_bytes'] ?? 0)],
            'trash' => ['count' => (int) ($r['trash'] ?? 0), 'bytes' => (int) ($r['trash_bytes'] ?? 0)],
            'versions' => ['bytes' => (int) $versions],
        ];
    }

    /**
     * Teilbaum für den ZIP-Download (ohne Papierkorb), Pfade relativ ab dem Namen des Startknotens.
     * Startknoten sind bereits geprüft.
     *
     * Zeilen werden einzeln geholt (große Ordner: nicht alle Zeilen gleichzeitig als PHP-Arrays im Speicher).
     *
     * @param list<string> $rootIds
     * @return \Generator<int, array<string, mixed>> id, path, kind, origin, size, modified_at, blob_id, spool_path
     */
    public function zipEntries(array $rootIds): \Generator
    {
        $stmt = $this->db->run(
            "WITH RECURSIVE t AS (
                SELECT n.id, n.name::text AS path, n.kind, 0 AS depth FROM file_nodes n
                WHERE n.id = ANY(?::uuid[]) AND n.trashed_at IS NULL
                UNION ALL
                SELECT c.id, t.path || '/' || c.name, c.kind, t.depth + 1 FROM file_nodes c JOIN t ON c.parent_id = t.id
                WHERE c.trashed_at IS NULL AND t.kind = 'folder' AND t.depth < 10000
             )
             SELECT t.id, t.path, t.kind, n.origin, coalesce(v.size, 0) AS size, n.modified_at, v.blob_id, b.spool_path
             FROM t JOIN file_nodes n ON n.id = t.id
             LEFT JOIN file_versions v ON v.id = n.current_version_id
             LEFT JOIN blobs b ON b.id = v.blob_id
             ORDER BY t.path COLLATE \"C\"",
            [Sql::uuidArray($rootIds)],
        );
        while (is_array($row = $stmt->fetch())) {
            yield $row;
        }
        $stmt->closeCursor();
    }

    /** @param list<mixed> $values */
    public static function encodeCursor(array $values): string
    {
        return rtrim(strtr(base64_encode(json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)), '+/', '-_'), '=');
    }

    /** @return list<mixed> */
    public static function decodeCursor(string $cursor, int $parts): array
    {
        $json = base64_decode(strtr($cursor, '-_', '+/'), true);
        $v = $json === false ? null : json_decode($json, true);
        if (!is_array($v) || count($v) !== $parts || !array_is_list($v) || !is_string($v[$parts - 1])
            || !Uuid::isValid($v[$parts - 1])) {
            throw ApiException::badRequest('err.invalid_cursor');
        }
        foreach ($v as $x) {
            if (!is_string($x) && !is_int($x)) {
                throw ApiException::badRequest('err.invalid_cursor');
            }
        }
        return $v;
    }
}
