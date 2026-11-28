<?php

declare(strict_types=1);

namespace Polder\Media;

use Polder\Db\Database;

/**
 * Verknüpft Dateien derselben Insta360-Aufnahme (Muster wie RawPairLinker), erkannt am Kamera-Dateinamen
 * <Präfix>_<YYYYMMDD>_<HHMMSS>_<Linse/Proxy>_<NNN> (SQL-Funktion insta_capture_key, Migration 0016):
 *
 *   proxy_of     LRV → INSV: das Proxy-Video der Kamera dient als leichte Streaming-Quelle des Originals,
 *                erscheint nicht in der Zeitleiste und übernimmt Papierkorb/Archiv des Originals.
 *   edited_from  Export → Original (INSV/INSP): eine aus Insta360 Studio/App exportierte equirektangulare Datei
 *                (Projektion aus Metadaten) wird bevorzugt angezeigt, das Original ist über „Original anzeigen“ erreichbar.
 *
 * Verknüpft wird nur, wenn die Zuordnung eindeutig ist (genau ein Original je Schlüssel und Medienart, gleicher
 * Nutzer); sonst bleibt alles getrennt sichtbar. Idempotent.
 */
final class Insta360Linker
{
    public function __construct(private readonly Database $db)
    {
    }

    /** @return int Anzahl neu angelegter Verknüpfungen */
    public function link(string $mediaId): int
    {
        $self = $this->db->one('SELECT id, user_id, media_type, file_ext, projection FROM media WHERE id = ?', [$mediaId]);
        if ($self === null) {
            return 0;
        }
        $userId = (int) $self['user_id'];
        $keys = array_values(array_filter(array_column($this->db->all(
            'SELECT DISTINCT insta_capture_key(original_filename) AS k FROM media_sources WHERE media_id = ? AND user_id = ?',
            [$mediaId, $userId],
        ), 'k')));
        if (count($keys) !== 1) {
            return 0; // kein Kamera-Name oder widersprüchliche Namen
        }
        $others = $this->db->all(
            'SELECT DISTINCT m.id, m.media_type, m.file_ext, m.projection
             FROM media_sources s JOIN media m ON m.id = s.media_id AND m.user_id = s.user_id
             WHERE s.user_id = ? AND insta_capture_key(s.original_filename) = ? AND m.id <> ?',
            [$userId, $keys[0], $mediaId],
        );
        $all = array_merge([$self], $others);
        $created = 0;
        foreach (['video' => 'insv', 'image' => 'insp'] as $type => $originalExt) {
            $originals = array_values(array_filter($all, fn (array $m): bool => $m['media_type'] === $type && strtolower((string) $m['file_ext']) === $originalExt));
            if (count($originals) !== 1) {
                continue;
            }
            $original = (string) $originals[0]['id'];
            foreach ($all as $m) {
                $id = (string) $m['id'];
                // Nur Verknüpfungen, an denen dieses Medium beteiligt ist (die anderen legt deren eigener Lauf an)
                if ($id !== $mediaId && $original !== $mediaId) {
                    continue;
                }
                $mExt = strtolower((string) $m['file_ext']);
                if ($type === 'video' && $mExt === 'lrv' && $m['media_type'] === 'video') {
                    $created += $this->insert($id, $original, 'proxy_of');
                    $this->followOriginal($id, $original);
                } elseif ($m['media_type'] === $type && !MediaTypes::isCamera360($mExt) && $m['projection'] === Projection::EQUIRECT
                    && !$this->hasEdit($id)) {
                    $created += $this->insert($id, $original, 'edited_from');
                }
            }
        }
        return $created;
    }

    /**
     * Das Proxy-Video übernimmt Papierkorb- und Archiv-Zustand des Originals (es ist selbst nicht sichtbar und folgt
     * ihm sonst bei jeder Änderung, MediaRepository::update) – auch wenn es erst nach dem Löschen des Originals ankommt.
     */
    private function followOriginal(string $proxyId, string $originalId): void
    {
        $this->db->exec(
            'UPDATE media p SET trashed_at = o.trashed_at, archived_at = o.archived_at
             FROM media o
             WHERE p.id = ? AND o.id = ? AND o.user_id = p.user_id
               AND (p.trashed_at IS DISTINCT FROM o.trashed_at OR p.archived_at IS DISTINCT FROM o.archived_at)',
            [$proxyId, $originalId],
        );
    }

    private function hasEdit(string $mediaId): bool
    {
        return (bool) $this->db->value("SELECT EXISTS (SELECT 1 FROM media_links WHERE media_id = ? AND kind = 'edited_from')", [$mediaId]);
    }

    private function insert(string $from, string $to, string $kind): int
    {
        return $this->db->exec(
            'INSERT INTO media_links (media_id, related_media_id, kind) VALUES (?, ?, ?) ON CONFLICT DO NOTHING',
            [$from, $to, $kind],
        );
    }
}
