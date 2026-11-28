<?php

declare(strict_types=1);

namespace Polder\Media;

use Polder\Db\Database;
use Polder\Jobs\JobQueue;
use Psr\Log\LoggerInterface;

/**
 * Vorschauen folgen der 360°-Projektion: Die Server-Vorschau eines Dual-Fisheye-Mediums ist mit ffmpeg v360
 * equirektangular umgerechnet (Linsenanordnung, Sichtfeld, Drehung). Ändern sich Projektion oder diese Parameter
 * (PATCH /media/{id}, erneute Erkennung), passt die alte Vorschau nicht mehr: Server-Vorschauen verwerfen (bei neuer
 * Projektion dual_fisheye auch die des Geräts – sie zeigt die rohen Fisheye-Kreise) und preview.ensure einplanen.
 * Zwischen equirektangular und normal ändert sich die Vorschau nicht (beides das Bild selbst).
 *
 * Verpackte Vorschauen fallen beim nächsten Zusammenfassen des Pakets weg (wie beim endgültigen Löschen).
 */
final class ProjectionPreviews
{
    /** Parameter ohne Einfluss auf die Vorschau */
    private const IGNORED_PARAMS = ['camera', 'calibration'];

    public function __construct(
        private readonly Database $db,
        private readonly JobQueue $jobs,
        private readonly LoggerInterface $log,
    ) {
    }

    /**
     * Nach einer möglichen Änderung der Projektion aufrufen.
     *
     * @param array<string, mixed> $before Zeile des Mediums vor der Änderung (projection, projection_params)
     * @return bool true, wenn Vorschauen verworfen und neu eingeplant wurden
     */
    public function afterChange(array $before): bool
    {
        $mediaId = (string) $before['id'];
        $after = $this->db->one('SELECT id, user_id, projection, projection_params FROM media WHERE id = ?', [$mediaId]);
        if ($after === null || !self::affectsPreview($before, $after)) {
            return false;
        }
        $generatedBy = ($after['projection'] ?? null) === Projection::DUAL_FISHEYE ? ['server', 'device'] : ['server'];
        $removed = $this->db->all(
            'DELETE FROM previews WHERE media_id = ? AND user_id = ? AND generated_by = ANY(?::text[]) RETURNING spool_path',
            [$mediaId, (int) $after['user_id'], '{' . implode(',', $generatedBy) . '}'],
        );
        foreach ($removed as $p) {
            $f = (string) ($p['spool_path'] ?? '');
            if ($f !== '' && is_file($f)) {
                @unlink($f);
            }
        }
        // eigener Schlüssel: ein wartender preview.ensure (Upload-Verzögerung) soll die neue Vorschau nicht aufhalten
        $this->jobs->enqueue('media', 'preview.ensure', ['media_id' => $mediaId], 'ensure-projection:' . $mediaId, 5, 120);
        $this->log->info('Vorschau nach geänderter 360°-Projektion neu eingeplant', ['media' => $mediaId, 'removed' => count($removed)]);
        return true;
    }

    /**
     * Nach erneuter Erkennung: fehlt noch ein Vorschaubild (thumb, weder vom Gerät noch vom Server), preview.ensure
     * einplanen – z. B. für sehr große Videos, deren Standbild früher nicht erzeugbar war.
     *
     * @return bool true, wenn eingeplant
     */
    public function ensureMissing(string $mediaId): bool
    {
        $missing = (bool) $this->db->value(
            "SELECT NOT EXISTS (SELECT 1 FROM previews WHERE media_id = ? AND variant = 'thumb')",
            [$mediaId],
        );
        return $missing && $this->jobs->enqueue('media', 'preview.ensure', ['media_id' => $mediaId], 'ensure-projection:' . $mediaId, 5, 120) !== null;
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    public static function affectsPreview(array $before, array $after): bool
    {
        $old = $before['projection'] ?? null;
        $new = $after['projection'] ?? null;
        if ($old !== Projection::DUAL_FISHEYE && $new !== Projection::DUAL_FISHEYE) {
            return false;
        }
        return $old !== $new || self::params($before['projection_params'] ?? null) != self::params($after['projection_params'] ?? null);
    }

    /** @return array<string, mixed> */
    private static function params(mixed $json): array
    {
        $p = is_string($json) ? json_decode($json, true) : (is_array($json) ? $json : null);
        if (!is_array($p)) {
            return [];
        }
        foreach (self::IGNORED_PARAMS as $k) {
            unset($p[$k]);
        }
        ksort($p);
        return $p;
    }
}
