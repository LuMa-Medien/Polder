<?php

declare(strict_types=1);

namespace Polder\Files;

use Polder\Config\Config;
use Polder\Db\Database;
use Polder\Jobs\JobHandler;
use Polder\Jobs\RetryLater;
use Polder\Media\ExternalTool;
use Polder\Media\MediaExtractHandler;
use Polder\Media\MediaTypes;
use Polder\Media\MetadataExtractor;
use Polder\Media\PlainFileProvider;
use Polder\Media\PreviewException;
use Polder\Media\PreviewGenerator;
use Polder\Media\Projection;
use Polder\Media\SandboxUnavailableException;
use Polder\Notify\Notifier;
use Polder\Storage\Spool;
use Psr\Log\LoggerInterface;

/**
 * Job „files.preview“ (Queue media, Priorität unter allen Medien-Jobs): Vorschau eines Datei-Inhalts erzeugen –
 * mit der Medien-Pipeline (PlainFileProvider inkl. Teil-Entschlüsselung sehr großer Dateien, MetadataExtractor,
 * 360°-Erkennung Projection, PreviewGenerator in der Sandbox). Werkzeuge laufen mit nice 19 und strikt nacheinander
 * (ein media-Worker, schwere Werkzeuge zusätzlich systemweit per Sperre).
 *
 * Ablauf: Metadaten (Maße, Dauer, Codec, Projektion) → large (2048 px; Dual-Fisheye equirektangular umgerechnet) →
 * thumb (320 px, aus large verkleinert – das Original wird nur einmal dekodiert). Gesamtzeit je Datei höchstens
 * FILE_PREVIEW_TIMEOUT_SECONDS (Standard 300; jedes Werkzeug hat zusätzlich sein eigenes Zeitlimit).
 *
 * Fehler: Datei nicht lesbar/kein Bild → „failed“ (nie wiederholen, Log). Unerwartete Fehler zählen als Versuch
 * (file_previews.attempts), nach MAX_ATTEMPTS „failed“. Sandbox startet nicht bzw. Storage Box weg → später erneut,
 * ohne Versuch.
 */
final class FilePreviewHandler implements JobHandler
{
    public const MAX_ATTEMPTS = 3;

    public function __construct(
        private readonly Database $db,
        private readonly PlainFileProvider $files,
        private readonly MetadataExtractor $extractor,
        private readonly PreviewGenerator $generator,
        private readonly FilePreviews $previews,
        private readonly Spool $spool,
        private readonly Config $config,
        private readonly Notifier $notifier,
        private readonly LoggerInterface $log,
    ) {
    }

    public function handle(array $payload): void
    {
        $blobId = (string) ($payload['blob_id'] ?? '');
        $row = $this->db->one(
            'SELECT fp.*, b.state AS blob_state FROM file_previews fp JOIN blobs b ON b.id = fp.blob_id WHERE fp.blob_id = ?',
            [$blobId],
        );
        if ($row === null || $row['state'] !== 'pending' || in_array($row['blob_state'], ['deleting', 'deleted'], true)) {
            return;
        }
        if ($row['blob_state'] === 'failed') {
            // gesicherte Kopie defekt und keine Spool-Kopie: kein Inhalt zum Lesen (kommt er erneut, zieht die Zeile mit)
            $this->fail($blobId, 'Inhalt nicht lesbar (Blob defekt)');
            return;
        }
        // Versuch vorab zählen: auch ein Absturz mitten in einem Werkzeug (Speicher, Zeitlimit des Workers) zählt
        $attempts = (int) $this->db->value(
            'UPDATE file_previews SET attempts = attempts + 1, updated_at = now() WHERE blob_id = ? RETURNING attempts',
            [$blobId],
        );
        if ($attempts > self::MAX_ATTEMPTS) {
            $this->fail($blobId, 'Zu viele Versuche');
            return;
        }
        try {
            $result = $this->files->with(
                ['original_blob_id' => $blobId, 'file_ext' => (string) $row['file_ext']],
                fn (string $path): array => ExternalTool::niced(19, fn (): array => $this->generate($path, $row)),
            );
        } catch (RetryLater $e) {
            if (!$e->countsAttempt) {
                // Box gerade weg u. ä.: kein Versuch der Datei
                $this->db->exec('UPDATE file_previews SET attempts = greatest(attempts - 1, 0) WHERE blob_id = ?', [$blobId]);
                throw $e;
            }
            if ($attempts >= self::MAX_ATTEMPTS) {
                $this->fail($blobId, $e->getMessage());
                return;
            }
            throw $e;
        } catch (SandboxUnavailableException $e) {
            // Infrastruktur, nicht die Datei: nichts aufgeben, später erneut
            $this->db->exec('UPDATE file_previews SET attempts = greatest(attempts - 1, 0) WHERE blob_id = ?', [$blobId]);
            MediaExtractHandler::sandboxAlarm($this->notifier, $this->log, $e);
            throw new RetryLater('Sandbox für Medienwerkzeuge nicht startbar', 600);
        } catch (PreviewException $e) {
            // Inhalt nicht darstellbar: Wiederholen hilft nicht
            $this->fail($blobId, $e->getMessage());
            return;
        } catch (\Throwable $e) {
            $this->log->warning('Datei-Vorschau: Fehler', ['blob' => $blobId, 'attempt' => $attempts, 'error' => $e->getMessage()]);
            if ($attempts >= self::MAX_ATTEMPTS) {
                $this->fail($blobId, $e->getMessage());
                return;
            }
            throw new RetryLater('Datei-Vorschau fehlgeschlagen: ' . $e->getMessage(), 900, true);
        }
        $this->save($row, $result);
    }

    /**
     * @param array<string, mixed> $row Zeile aus file_previews
     * @return array{meta: array<string, mixed>, thumb: ?string, large: ?string} Pfade der erzeugten WebP-Dateien (spool/tmp)
     */
    private function generate(string $path, array $row): array
    {
        $deadline = microtime(true) + max(30, $this->config->int('FILE_PREVIEW_TIMEOUT_SECONDS', 300));
        $ext = (string) $row['file_ext'];
        $mime = (string) ($row['mime'] ?? '');
        $mediaType = MediaTypes::typeForExt($ext) ?? (str_starts_with($mime, 'video/') ? 'video' : 'image');

        try {
            $found = $this->extractor->extract($path, $mediaType);
        } catch (SandboxUnavailableException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // Metadaten sind Beiwerk: die Vorschau kann trotzdem gelingen
            $this->log->info('Datei-Vorschau: Metadaten nicht lesbar', ['blob' => $row['blob_id'], 'error' => $e->getMessage()]);
            $found = [];
        }
        self::assertStillThere($path);
        $projection = MediaExtractHandler::hasFrameData($found)
            ? Projection::detect($ext, $mediaType, $found, Projection::defaults($this->config))
            : null;
        $meta = [
            'width' => isset($found['width']) && (int) $found['width'] > 0 ? (int) $found['width'] : null,
            'height' => isset($found['height']) && (int) $found['height'] > 0 ? (int) $found['height'] : null,
            'duration_ms' => isset($found['duration_ms']) && (int) $found['duration_ms'] > 0 ? (int) $found['duration_ms'] : null,
            'video_codec' => is_string($found['video_codec'] ?? null) ? $found['video_codec'] : null,
            'projection' => $projection['projection'] ?? null,
            'projection_params' => $projection === null ? null : json_encode($projection['params'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        ];
        $forGenerator = $projection === null ? null : ['projection' => $projection['projection'], 'params' => $projection['params']];

        $large = $this->tmp();
        $thumb = $this->tmp();
        try {
            try {
                $this->generator->generate($path, $ext, $mime, 'large', $large, $forGenerator);
            } catch (PreviewException $e) {
                self::assertStillThere($path);
                $this->log->info('Datei-Vorschau: große Variante nicht erzeugbar', ['blob' => $row['blob_id'], 'error' => $e->getMessage()]);
                @unlink($large);
                $large = null;
            }
            if (microtime(true) > $deadline) {
                throw new PreviewException('Zeitlimit für die Vorschau überschritten');
            }
            if ($large !== null) {
                // aus der großen Vorschau verkleinern (bei 360° schon umgerechnet)
                $this->generator->generate($large, 'webp', 'image/webp', 'thumb', $thumb);
            } else {
                $this->generator->generate($path, $ext, $mime, 'thumb', $thumb, $forGenerator);
            }
            if (microtime(true) > $deadline) {
                throw new PreviewException('Zeitlimit für die Vorschau überschritten');
            }
        } catch (\Throwable $e) {
            @unlink($thumb);
            if ($large !== null) {
                @unlink($large);
            }
            throw $e;
        }
        return ['meta' => $meta, 'thumb' => $thumb, 'large' => $large];
    }

    /**
     * Ergebnis speichern – nur, wenn die Zeile noch offen ist und der Inhalt nicht gerade gelöscht wird.
     *
     * @param array<string, mixed> $row
     * @param array{meta: array<string, mixed>, thumb: ?string, large: ?string} $result
     */
    private function save(array $row, array $result): void
    {
        $blobId = (string) $row['blob_id'];
        try {
            $saved = $this->db->transaction(function (Database $db) use ($row, $blobId, $result): bool {
                $open = $db->value(
                    "SELECT 1 FROM file_previews fp JOIN blobs b ON b.id = fp.blob_id
                     WHERE fp.blob_id = ? AND fp.state = 'pending' AND b.state NOT IN ('deleting', 'deleted')
                     FOR UPDATE OF fp",
                    [$blobId],
                );
                if ($open === null || $result['thumb'] === null) {
                    return false;
                }
                $owner = (int) $row['owner_id'];
                $thumbId = $this->previews->storeImage($db, $owner, $result['thumb'], 'thumb');
                $largeId = $result['large'] === null ? null : $this->previews->storeImage($db, $owner, $result['large'], 'large');
                $m = $result['meta'];
                $db->exec(
                    "UPDATE file_previews SET state = 'done', thumb_blob_id = ?, large_blob_id = ?, width = ?, height = ?,
                            duration_ms = ?, projection = ?, projection_params = ?::jsonb, video_codec = ?, last_error = NULL,
                            generated_at = now(), updated_at = now()
                     WHERE blob_id = ?",
                    [$thumbId, $largeId, $m['width'], $m['height'], $m['duration_ms'], $m['projection'], $m['projection_params'], $m['video_codec'], $blobId],
                );
                return true;
            });
        } finally {
            foreach ([$result['thumb'], $result['large']] as $f) {
                if ($f !== null && is_file($f)) {
                    @unlink($f);
                }
            }
        }
        if ($saved) {
            $this->log->info('Datei-Vorschau erzeugt', ['blob' => $blobId, 'large' => $result['large'] !== null]);
        }
    }

    private function fail(string $blobId, string $error): void
    {
        $this->db->exec(
            "UPDATE file_previews SET state = 'failed', last_error = ?, updated_at = now() WHERE blob_id = ? AND state = 'pending'",
            [mb_substr($error, 0, 2000), $blobId],
        );
        $this->log->warning('Datei-Vorschau nicht erzeugbar', ['blob' => $blobId, 'error' => $error]);
    }

    private function tmp(): string
    {
        return $this->spool->path('tmp', 'fpv-' . bin2hex(random_bytes(8)) . '.webp');
    }

    /** Spool-Kopie während der Arbeit gespeichert und entfernt → später (dann von der Box) erneut, ohne Versuch. */
    private static function assertStillThere(string $path): void
    {
        clearstatcache(true, $path);
        if (!is_file($path)) {
            throw new RetryLater('Quelldatei während des Lesens entfernt', 60);
        }
    }
}
