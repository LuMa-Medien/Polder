<?php

declare(strict_types=1);

namespace Polder\Media;

use Polder\Crypto\Uuid;
use Polder\Db\Database;
use Polder\Db\Sql;
use Polder\Http\ApiException;

/**
 * Zentrale Lesezugriffe auf Medien. Jede Abfrage ist an die user_id gebunden.
 */
final class MediaRepository
{
    private const SELECT = "SELECT m.*, encode(m.sha256, 'hex') AS sha_hex, b.state AS blob_state
        FROM media m JOIN blobs b ON b.id = m.original_blob_id";

    public function __construct(private readonly Database $db)
    {
    }

    /** @return array<string, mixed>|null */
    public function find(int $userId, string $id): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE m.user_id = ? AND m.id = ?', [$userId, $id]);
    }

    /** @return array<string, mixed> */
    public function get(int $userId, string $id): array
    {
        return $this->find($userId, $id) ?? throw ApiException::notFound();
    }

    /**
     * @param list<string> $ids
     * @return list<array<string, mixed>>
     */
    public function findMany(int $userId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        return $this->db->all(
            self::SELECT . ' WHERE m.user_id = ? AND m.id = ANY(?::uuid[]) ORDER BY m.taken_at DESC, m.id DESC',
            [$userId, Sql::uuidArray($ids)],
        );
    }

    /**
     * Seite der Medien (neueste zuerst, inkl. Papierkorb und Archiv), optional gefiltert nach Album/Person.
     *
     * @return array{items: list<array<string, mixed>>, next: ?string}
     */
    public function page(int $userId, ?string $cursor, int $limit, ?string $albumId = null, ?string $personId = null): array
    {
        $where = ['m.user_id = :u'];
        $params = ['u' => $userId, 'lim' => $limit + 1];
        $join = '';
        if ($albumId !== null) {
            $join .= ' JOIN album_items ai ON ai.media_id = m.id AND ai.album_id = :album';
            $params['album'] = $albumId;
        }
        if ($personId !== null) {
            $join .= ' JOIN media_people mp ON mp.media_id = m.id AND mp.person_id = :person';
            $params['person'] = $personId;
        }
        if ($cursor !== null) {
            [$takenAt, $id] = self::decodeCursor($cursor);
            $where[] = '(m.taken_at, m.id) < (:ct::timestamptz, :cid::uuid)';
            $params['ct'] = $takenAt;
            $params['cid'] = $id;
        }
        $rows = $this->db->all(
            "SELECT m.*, encode(m.sha256, 'hex') AS sha_hex, b.state AS blob_state
             FROM media m JOIN blobs b ON b.id = m.original_blob_id$join
             WHERE " . implode(' AND ', $where) . '
             ORDER BY m.taken_at DESC, m.id DESC LIMIT :lim',
            $params,
        );
        $next = null;
        if (count($rows) > $limit) {
            array_pop($rows);
            $last = $rows[count($rows) - 1];
            $next = self::encodeCursor((string) $last['taken_at'], (string) $last['id']);
        }
        return ['items' => $rows, 'next' => $next];
    }

    /**
     * @param list<string> $hexHashes
     * @return array<string, string> Hash (hex) → Medien-ID
     */
    public function existingByHashes(int $userId, array $hexHashes): array
    {
        if ($hexHashes === []) {
            return [];
        }
        $rows = $this->db->all(
            // Medien mit defekter gesicherter Kopie gelten als „nicht vorhanden“: die App lädt sie erneut hoch
            "SELECT encode(m.sha256, 'hex') AS h, m.id FROM media m JOIN blobs b ON b.id = m.original_blob_id
             WHERE m.user_id = ? AND b.state <> 'failed'
               AND m.sha256 = ANY(SELECT decode(x, 'hex') FROM unnest(?::text[]) AS x)",
            [$userId, '{' . implode(',', $hexHashes) . '}'],
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r['h']] = (string) $r['id'];
        }
        return $out;
    }

    public function idBySha(int $userId, string $shaBin): ?string
    {
        $id = $this->db->value('SELECT id FROM media WHERE user_id = ? AND sha256 = ?', [$userId, Database::bytes($shaBin)]);
        return $id === null ? null : (string) $id;
    }

    public function albumExists(int $userId, string $albumId): bool
    {
        return (bool) $this->db->value('SELECT EXISTS (SELECT 1 FROM albums WHERE id = ? AND user_id = ?)', [$albumId, $userId]);
    }

    public function personExists(int $userId, string $personId): bool
    {
        return (bool) $this->db->value('SELECT EXISTS (SELECT 1 FROM people WHERE id = ? AND user_id = ?)', [$personId, $userId]);
    }

    /**
     * Änderungen an einem oder mehreren eigenen Medien.
     *
     * @param list<string> $ids
     * @param array{favorite?: bool, archived?: bool, description?: ?string, trashed?: bool} $changes
     * @return list<string> tatsächlich betroffene IDs
     */
    public function update(int $userId, array $ids, array $changes): array
    {
        if ($ids === [] || $changes === []) {
            return [];
        }
        $set = [];
        $params = [];
        if (array_key_exists('favorite', $changes)) {
            $set[] = 'is_favorite = :fav';
            $params['fav'] = (bool) $changes['favorite'];
        }
        if (array_key_exists('archived', $changes)) {
            $set[] = $changes['archived'] ? 'archived_at = coalesce(archived_at, now())' : 'archived_at = NULL';
        }
        if (array_key_exists('description', $changes)) {
            $set[] = 'description = :descr';
            $params['descr'] = $changes['description'];
        }
        if (array_key_exists('trashed', $changes)) {
            $set[] = $changes['trashed'] ? 'trashed_at = coalesce(trashed_at, now())' : 'trashed_at = NULL';
        }
        $params['u'] = $userId;
        if (array_key_exists('trashed', $changes) && !$changes['trashed']) {
            // Wiederherstellen eines Proxy-Videos (z. B. als eigene Kachel im Papierkorb älterer Clients) stellt
            // sein Original wieder her – und damit alle seine Proxys. Allein wiederhergestellt bliebe es unsichtbar.
            $ids = array_values(array_unique(array_merge($ids, $this->originalsOf($userId, $ids))));
        }
        if (array_key_exists('trashed', $changes) || array_key_exists('archived', $changes)) {
            // Proxy-Videos (LRV) folgen ihrem Original in Papierkorb und Archiv (sie sind selbst nicht sichtbar)
            $ids = array_values(array_unique(array_merge($ids, $this->proxiesOf($userId, $ids))));
        }
        $params['ids'] = Sql::uuidArray($ids);
        $rows = $this->db->all(
            'UPDATE media SET ' . implode(', ', $set) . ' WHERE user_id = :u AND id = ANY(:ids::uuid[]) RETURNING id',
            $params,
        );
        return array_map(fn (array $r): string => (string) $r['id'], $rows);
    }

    /**
     * Proxy-Videos (proxy_of) der angegebenen Originale.
     *
     * @param list<string> $ids
     * @return list<string>
     */
    public function proxiesOf(int $userId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        return array_map(fn (array $r): string => (string) $r['id'], $this->db->all(
            "SELECT m.id FROM media_links l JOIN media m ON m.id = l.media_id
             WHERE l.kind = 'proxy_of' AND m.user_id = ? AND l.related_media_id = ANY(?::uuid[])",
            [$userId, Sql::uuidArray($ids)],
        ));
    }

    /**
     * Originale (proxy_of) der angegebenen Proxy-Videos.
     *
     * @param list<string> $ids
     * @return list<string>
     */
    public function originalsOf(int $userId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        return array_map(fn (array $r): string => (string) $r['id'], $this->db->all(
            "SELECT o.id FROM media_links l JOIN media p ON p.id = l.media_id JOIN media o ON o.id = l.related_media_id
             WHERE l.kind = 'proxy_of' AND p.user_id = ? AND o.user_id = p.user_id AND l.media_id = ANY(?::uuid[])",
            [$userId, Sql::uuidArray($ids)],
        ));
    }

    /**
     * Originale, auf die die angegebenen Medien als bearbeitete Version (edited_from) oder Proxy-Video (proxy_of) zeigen.
     *
     * @param list<string> $ids
     * @return list<string>
     */
    public function linkedOriginals(int $userId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        return array_values(array_unique(array_map(fn (array $r): string => (string) $r['id'], $this->db->all(
            "SELECT o.id FROM media_links l JOIN media p ON p.id = l.media_id JOIN media o ON o.id = l.related_media_id
             WHERE l.kind IN ('edited_from', 'proxy_of') AND p.user_id = ? AND o.user_id = p.user_id AND l.media_id = ANY(?::uuid[])",
            [$userId, Sql::uuidArray($ids)],
        ))));
    }

    /**
     * 360°-Projektion manuell setzen (null = normale Darstellung); die Erkennung überschreibt sie danach nicht mehr.
     *
     * @param array<string, mixed>|null $params
     */
    public function setProjection(int $userId, string $id, ?string $projection, ?array $params): void
    {
        $this->db->exec(
            "UPDATE media SET projection = ?, projection_params = ?::jsonb, projection_source = 'manual' WHERE user_id = ? AND id = ?",
            [$projection, $params === null ? null : json_encode($params, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $userId, $id],
        );
    }

    public static function encodeCursor(string $takenAt, string $id): string
    {
        return rtrim(strtr(base64_encode(json_encode([$takenAt, $id], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }

    /** @return array{0: string, 1: string} */
    public static function decodeCursor(string $cursor): array
    {
        $raw = base64_decode(strtr($cursor, '-_', '+/'), true);
        $data = $raw === false ? null : json_decode($raw, true);
        if (!is_array($data) || count($data) !== 2 || !is_string($data[0] ?? null) || !is_string($data[1] ?? null)
            || !Uuid::isValid($data[1]) || strtotime($data[0]) === false) {
            throw ApiException::badRequest('err.invalid_cursor');
        }
        return [$data[0], $data[1]];
    }
}
