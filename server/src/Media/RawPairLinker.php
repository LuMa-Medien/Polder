<?php

declare(strict_types=1);

namespace Polder\Media;

use Polder\Db\Database;

/**
 * Verknüpft RAW+JPEG/HEIC derselben Aufnahme: gleicher Nutzer, gleiches Verzeichnis
 * (relative_path bzw. Takeout-Ordner), gleicher Dateiname ohne Endung, Aufnahmezeit höchstens
 * MAX_SECONDS_APART auseinander.
 * media_links: RAW → JPEG/HEIC, kind „raw_pair“. Idempotent.
 */
final class RawPairLinker
{
    private const DIR_EXPR = "CASE WHEN %1\$s.origin = 'device' THEN coalesce(%1\$s.relative_path, '')
        ELSE coalesce(nullif(regexp_replace(coalesce(%1\$s.takeout_path, ''), '/[^/]*$', ''), %1\$s.takeout_path), '') END";
    private const STEM_EXPR = "lower(regexp_replace(%s.original_filename, '\\.[^.]*$', ''))";
    public const MAX_SECONDS_APART = 60;
    private const PARTNER_EXT = ['jpg', 'jpeg', 'heic', 'heif'];
    private const PARTNER_MIME = ['image/jpeg', 'image/heic', 'image/heif'];

    public function __construct(private readonly Database $db)
    {
    }

    /** @return int Anzahl neu angelegter Verknüpfungen */
    public function link(string $mediaId): int
    {
        $self = $this->db->one('SELECT id, user_id, is_raw, mime, file_ext, media_type, taken_at FROM media WHERE id = ?', [$mediaId]);
        if ($self === null || $self['media_type'] !== 'image') {
            return 0;
        }
        $selfRaw = (bool) $self['is_raw'];
        if (!$selfRaw && !self::isPartner($self)) {
            return 0;
        }
        $candidates = $this->db->all(
            'SELECT DISTINCT m2.id, m2.is_raw, m2.mime, m2.file_ext, m2.media_type, m2.taken_at
             FROM media_sources s1
             JOIN media_sources s2
               ON s2.user_id = s1.user_id
              AND s2.media_id <> s1.media_id
              AND s2.origin = s1.origin
              AND ' . sprintf(self::STEM_EXPR, 's2') . ' = ' . sprintf(self::STEM_EXPR, 's1') . '
              AND ' . sprintf(self::DIR_EXPR, 's2') . ' = ' . sprintf(self::DIR_EXPR, 's1') . '
             JOIN media m2 ON m2.id = s2.media_id AND m2.user_id = s1.user_id
             WHERE s1.media_id = ? AND s1.user_id = ?',
            [$mediaId, $self['user_id']],
        );
        $created = 0;
        $selfTime = (new \DateTimeImmutable((string) $self['taken_at']))->getTimestamp();
        foreach ($candidates as $c) {
            if ($c['media_type'] !== 'image') {
                continue;
            }
            // Kameras zählen nach 9999 wieder von vorn: gleicher Name allein reicht nicht, die Aufnahmen
            // müssen auch zeitlich zusammenpassen
            if (abs((new \DateTimeImmutable((string) $c['taken_at']))->getTimestamp() - $selfTime) > self::MAX_SECONDS_APART) {
                continue;
            }
            if ($selfRaw && !$c['is_raw'] && self::isPartner($c)) {
                $created += $this->insert($mediaId, (string) $c['id']);
            } elseif (!$selfRaw && $c['is_raw']) {
                $created += $this->insert((string) $c['id'], $mediaId);
            }
        }
        return $created;
    }

    private function insert(string $raw, string $jpeg): int
    {
        return $this->db->exec(
            "INSERT INTO media_links (media_id, related_media_id, kind) VALUES (?, ?, 'raw_pair') ON CONFLICT DO NOTHING",
            [$raw, $jpeg],
        );
    }

    /** @param array<string, mixed> $m */
    private static function isPartner(array $m): bool
    {
        return in_array(strtolower((string) $m['file_ext']), self::PARTNER_EXT, true)
            || in_array(strtolower((string) $m['mime']), self::PARTNER_MIME, true);
    }
}
