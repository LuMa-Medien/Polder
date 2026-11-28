<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Db\Database;
use Polder\Jobs\JobQueue;

/**
 * 360°-Erkennung für schon gespeicherte Medien nachholen (z. B. nach dem Update auf Migration 0016 oder nach
 * geänderten Vorgaben INSTA360_*): plant „media.extract“ mit redetect ein – für Insta360-Formate, Medien mit
 * Projektion und Fotos/Videos im Seitenverhältnis 2:1 bzw. 1:1 (Stereo) oder ohne bekannte Größe. Mit --all
 * alle Medien. Manuell gesetzte Projektionen bleiben unverändert. Die Neuerkennung ergänzt außerdem unbekannte
 * Maße/Dauer und plant eine fehlende Vorschau ein (z. B. sehr große Videos, deren Index früher nicht lesbar war).
 */
final class MediaProjectionScanCommand implements Command
{
    public function __construct(private readonly Database $db, private readonly JobQueue $jobs)
    {
    }

    public function name(): string
    {
        return 'media:projection-scan';
    }

    public function description(): string
    {
        return Translator::t('cli.media_projection.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        $where = ["(m.projection_source IS NULL OR m.projection_source <> 'manual')", 'm.trashed_at IS NULL'];
        $params = [];
        if (!isset($opts['all'])) {
            $where[] = "(m.file_ext IN ('insv', 'insp', 'lrv') OR m.projection IS NOT NULL OR m.width IS NULL OR m.height IS NULL
                OR (m.height > 0 AND (abs(m.width::float / m.height - 2) < 0.06 OR abs(m.width::float / m.height - 1) < 0.03)))";
        }
        if (isset($opts['user'])) {
            if (!ctype_digit((string) $opts['user'])) {
                $out->error(Translator::t('cli.media_projection.user_arg'));
                return 2;
            }
            $where[] = 'm.user_id = ?';
            $params[] = (int) $opts['user'];
        }
        $ids = array_column($this->db->all('SELECT m.id FROM media m WHERE ' . implode(' AND ', $where) . ' ORDER BY m.taken_at DESC', $params), 'id');
        if (isset($opts['dry-run'])) {
            $out->line(Translator::t('cli.media_projection.would', ['n' => count($ids)]));
            return 0;
        }
        $n = 0;
        foreach ($ids as $id) {
            // eigener Schlüssel: ein wartender normaler Extract-Job verhindert die Neuerkennung nicht
            if ($this->jobs->enqueue('media', 'media.extract', ['media_id' => (string) $id, 'redetect' => true], 'redetect:' . $id, 0, 150) !== null) {
                $n++;
            }
        }
        $out->line(Translator::t('cli.media_projection.queued', ['n' => $n]));
        return 0;
    }
}
