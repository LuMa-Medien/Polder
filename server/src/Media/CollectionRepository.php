<?php

declare(strict_types=1);

namespace Polder\Media;

use Polder\Db\Database;
use Polder\Db\Sql;
use Polder\Http\Time;

/** Alben und Personen (aus Takeout) als API-Objekte; immer mit Nutzerfilter. */
final class CollectionRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param list<string>|null $ids nur diese (für den Änderungs-Feed)
     * @return list<array<string, mixed>>
     */
    public function albums(int $userId, ?array $ids = null): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = $this->db->all(
            'SELECT a.id, a.origin, a.title, a.description, a.created_at, a.updated_at,
                    coalesce(c.cnt, 0) AS media_count, cover.id AS cover_id
             FROM albums a
             LEFT JOIN LATERAL (
                SELECT count(*) AS cnt FROM album_items ai JOIN media m ON m.id = ai.media_id
                WHERE ai.album_id = a.id AND m.trashed_at IS NULL) c ON true
             LEFT JOIN LATERAL (
                SELECT m.id FROM album_items ai JOIN media m ON m.id = ai.media_id
                WHERE ai.album_id = a.id AND m.trashed_at IS NULL
                ORDER BY m.taken_at DESC, m.id DESC LIMIT 1) cover ON true
             WHERE a.user_id = ?' . ($ids !== null ? ' AND a.id = ANY(?::uuid[])' : '') . '
             ORDER BY lower(a.title), a.id',
            $ids !== null ? [$userId, Sql::uuidArray($ids)] : [$userId],
        );
        return array_map(fn (array $a): array => [
            'id' => (string) $a['id'],
            'origin' => (string) $a['origin'],
            'title' => (string) $a['title'],
            'description' => $a['description'],
            'mediaCount' => (int) $a['media_count'],
            'coverMediaId' => $a['cover_id'] === null ? null : (string) $a['cover_id'],
            'createdAt' => Time::iso($a['created_at']),
            'updatedAt' => Time::iso($a['updated_at']),
        ], $rows);
    }

    /**
     * @param list<string>|null $ids
     * @return list<array<string, mixed>>
     */
    public function people(int $userId, ?array $ids = null): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = $this->db->all(
            'SELECT p.id, p.name, coalesce(c.cnt, 0) AS media_count, cover.id AS cover_id
             FROM people p
             LEFT JOIN LATERAL (
                SELECT count(*) AS cnt FROM media_people mp JOIN media m ON m.id = mp.media_id
                WHERE mp.person_id = p.id AND m.trashed_at IS NULL) c ON true
             LEFT JOIN LATERAL (
                SELECT m.id FROM media_people mp JOIN media m ON m.id = mp.media_id
                WHERE mp.person_id = p.id AND m.trashed_at IS NULL
                ORDER BY m.taken_at DESC, m.id DESC LIMIT 1) cover ON true
             WHERE p.user_id = ?' . ($ids !== null ? ' AND p.id = ANY(?::uuid[])' : '') . '
             ORDER BY lower(p.name), p.id',
            $ids !== null ? [$userId, Sql::uuidArray($ids)] : [$userId],
        );
        return array_map(fn (array $p): array => [
            'id' => (string) $p['id'],
            'name' => (string) $p['name'],
            'mediaCount' => (int) $p['media_count'],
            'coverMediaId' => $p['cover_id'] === null ? null : (string) $p['cover_id'],
        ], $rows);
    }
}
