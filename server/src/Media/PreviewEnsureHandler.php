<?php

declare(strict_types=1);

namespace Polder\Media;

use Polder\Db\Database;
use Polder\Jobs\JobHandler;
use Polder\Jobs\RetryLater;
use Polder\Notify\Notifier;
use Polder\Storage\Spool;
use Polder\Storage\SpoolRelease;
use Psr\Log\LoggerInterface;

/**
 * Job „preview.ensure“ (Queue media): fehlende Vorschauen selbst erzeugen (thumb immer,
 * large nur für RAW/HEIC). Läuft nach Uploads mit Verzögerung – meist hat das Handy dann
 * schon geliefert und es gibt nichts zu tun.
 */
final class PreviewEnsureHandler implements JobHandler
{
    public function __construct(
        private readonly Database $db,
        private readonly PlainFileProvider $files,
        private readonly PreviewGenerator $generator,
        private readonly PreviewStore $store,
        private readonly Spool $spool,
        private readonly LoggerInterface $log,
        private readonly SpoolRelease $spoolRelease,
        private readonly Notifier $notifier,
    ) {
    }

    public function handle(array $payload): void
    {
        $media = $this->db->one('SELECT * FROM media WHERE id = ?', [(string) ($payload['media_id'] ?? '')]);
        if ($media === null) {
            return;
        }
        if (MediaTypes::isCamera360((string) $media['file_ext']) && !$media['metadata_extracted'] && $this->extractPending((string) $media['id'])) {
            // Insta360-Original: die Vorschau hängt an der erkannten Projektion (Dual-Fisheye → equirektangular) –
            // erst nach media.extract erzeugen. Ist kein Extract-Job mehr offen (endgültig gescheitert), nicht warten.
            throw new RetryLater('Metadaten noch nicht gelesen', 60);
        }
        $missing = $this->missingVariants($media);
        if ($missing === []) {
            $this->spoolRelease->releaseForMedia((string) $media['id']);
            return;
        }
        try {
            $this->generate($media, $missing);
        } catch (SandboxUnavailableException $e) {
            // Infrastruktur, nicht die Datei: Vorschau nicht aufgeben, später erneut
            MediaExtractHandler::sandboxAlarm($this->notifier, $this->log, $e);
            throw new RetryLater('Sandbox für Medienwerkzeuge nicht startbar', 600);
        }
        // Versuch abgeschlossen (auch wenn eine Vorschau nicht erzeugbar war): gehaltene Spool-Kopie freigeben
        $this->spoolRelease->releaseForMedia((string) $media['id'], true);
    }

    /**
     * @param array<string, mixed> $media
     * @param list<string> $missing
     */
    private function generate(array $media, array $missing): void
    {
        $this->files->with($media, function (string $path) use ($media, $missing): void {
            foreach ($missing as $variant) {
                $tmp = $this->spool->path('tmp', 'gen-' . bin2hex(random_bytes(8)) . '.webp');
                try {
                    $info = $this->generator->generate($path, (string) $media['file_ext'], (string) $media['mime'], $variant, $tmp, self::projectionOf($media));
                    $data = (string) file_get_contents($tmp);
                    $this->store->store($media, $variant, $data, 'webp', $info['width'], $info['height'], 'server');
                } catch (PreviewException $e) {
                    // Wiederholen hilft nicht; App zeigt einen Platzhalter
                    $this->log->warning('Vorschau nicht erzeugbar', ['media' => $media['id'], 'variant' => $variant, 'error' => $e->getMessage()]);
                } finally {
                    @unlink($tmp);
                }
            }
        });
    }

    /**
     * @param array<string, mixed> $media
     * @return array{projection: ?string, params: array<string, mixed>}|null
     */
    public static function projectionOf(array $media): ?array
    {
        if (($media['projection'] ?? null) === null) {
            return null;
        }
        $params = is_string($media['projection_params'] ?? null) ? json_decode($media['projection_params'], true) : null;
        return ['projection' => (string) $media['projection'], 'params' => is_array($params) ? $params : []];
    }

    private function extractPending(string $mediaId): bool
    {
        return (bool) $this->db->value(
            "SELECT EXISTS (SELECT 1 FROM jobs WHERE unique_key = ANY(?::text[]) AND state IN ('queued', 'running'))",
            ['{extract:' . $mediaId . ',redetect:' . $mediaId . '}'],
        );
    }

    /**
     * @param array<string, mixed> $media
     * @return list<string>
     */
    public function missingVariants(array $media): array
    {
        $needed = MediaTypes::neededPreviewVariants((string) $media['file_ext'], (string) $media['mime']);
        $have = array_column($this->db->all('SELECT variant FROM previews WHERE media_id = ?', [$media['id']]), 'variant');
        return array_values(array_diff($needed, $have));
    }
}
