<?php

declare(strict_types=1);

namespace Polder\Media;

use Polder\I18n\Translator;
use Polder\Db\Database;
use Polder\Http\ApiException;
use Polder\Jobs\JobQueue;
use Polder\Packs\PackLocator;
use Polder\Storage\IntegrityAlarm;
use Polder\Storage\Spool;
use Psr\Http\Message\StreamInterface;

/**
 * Vorschauen speichern (Handy-Upload bzw. Server-Erzeugung) und ausliefern
 * (aus dem Spool, solange sie dort liegen, sonst aus dem Paket).
 */
final class PreviewStore
{
    public const VARIANTS = ['thumb', 'large'];
    public const MAX_BYTES = 2_097_152;
    public const PACK_DELAY = 600;
    private const FORMATS = ['image/webp' => 'webp', 'image/jpeg' => 'jpeg'];

    public function __construct(
        private readonly Database $db,
        private readonly Spool $spool,
        private readonly JobQueue $jobs,
        private readonly PackLocator $packs,
        private readonly IntegrityAlarm $alarm,
    ) {
    }

    /**
     * Vorschau vom Gerät speichern. false, wenn die Variante schon existiert (keine Änderung).
     *
     * @param array<string, mixed> $media Zeile des Mediums (bereits auf den Nutzer geprüft)
     */
    public function putFromDevice(array $media, string $variant, string $contentType, StreamInterface $body, ?int $width, ?int $height): bool
    {
        $mime = strtolower(trim(explode(';', $contentType)[0]));
        $format = self::FORMATS[$mime] ?? null;
        if ($format === null) {
            throw ApiException::validation(['contentType' => 'err.only_image_webp_or_image_jpeg']);
        }
        $data = '';
        while (!$body->eof()) {
            $data .= $body->read(262144);
            if (strlen($data) > self::MAX_BYTES) {
                throw ApiException::payloadTooLarge('err.preview_larger_than_2_mib');
            }
        }
        if (self::detectFormat($data) !== $format) {
            throw ApiException::validation(['body' => 'err.image_data_does_not_match_the_content_type']);
        }
        if ($this->exists((string) $media['id'], $variant)) {
            return false;
        }
        if ($width === null || $height === null) {
            $info = @getimagesizefromstring($data);
            if (is_array($info)) {
                $width ??= (int) $info[0];
                $height ??= (int) $info[1];
            }
        }
        return $this->store($media, $variant, $data, $format, $width, $height, 'device');
    }

    /**
     * Gemeinsamer Speicherweg: Datei atomar in den Spool, Zeile anlegen, Paketbau einplanen.
     *
     * @param array<string, mixed> $media
     */
    public function store(array $media, string $variant, string $data, string $format, ?int $width, ?int $height, string $generatedBy): bool
    {
        $mediaId = (string) $media['id'];
        $userId = (int) $media['user_id'];
        $period = MediaTypes::period((string) $media['taken_at'], $media['taken_at_offset_min'] === null ? null : (int) $media['taken_at_offset_min']);
        $final = $this->spool->path('previews', $mediaId . '.' . $variant);
        $tmp = $this->spool->path('tmp', 'preview-' . bin2hex(random_bytes(8)));
        if (file_put_contents($tmp, $data) === false) {
            throw new \RuntimeException('Vorschau kann nicht in den Spool geschrieben werden');
        }
        Spool::fsyncFile($tmp);
        try {
            $inserted = $this->db->transaction(function (Database $db) use ($mediaId, $variant, $userId, $period, $final, $tmp, $data, $width, $height, $format, $generatedBy): bool {
                $ok = $db->value(
                    'INSERT INTO previews (media_id, variant, user_id, period, spool_path, size, width, height, format, generated_by)
                     SELECT ?, ?, ?, ?, ?, ?, ?, ?, ?, ? WHERE EXISTS (SELECT 1 FROM media WHERE id = ? AND user_id = ?)
                     ON CONFLICT (media_id, variant) DO NOTHING RETURNING 1',
                    [$mediaId, $variant, $userId, $period, $final, strlen($data), $width, $height, $format, $generatedBy, $mediaId, $userId],
                );
                if ($ok === null) {
                    return false;
                }
                Spool::moveDurably($tmp, $final);
                return true;
            });
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
        if ($inserted) {
            $this->schedulePack($userId, $period, $variant);
        }
        return $inserted;
    }

    /**
     * Paketbau einplanen. Läuft gerade ein Bau-Job für diese Gruppe (eindeutiger Schlüssel belegt), hat er
     * seine Vorschauen schon gelesen – dann einen Folgejob mit eigenem Schlüssel einplanen, sonst bliebe
     * die neue Vorschau unverpackt.
     */
    public function schedulePack(int $userId, string $period, string $variant, int $delay = self::PACK_DELAY): void
    {
        $payload = ['user_id' => $userId, 'period' => $period, 'variant' => $variant];
        $key = "packs.build:$userId:$period:$variant";
        if ($this->jobs->enqueue('packs', 'packs.build', $payload, $key, $delay, 100) !== null) {
            return;
        }
        $running = (bool) $this->db->value("SELECT EXISTS (SELECT 1 FROM jobs WHERE unique_key = ? AND state = 'running')", [$key]);
        if ($running) {
            $this->jobs->enqueue('packs', 'packs.build', $payload, "packs.build-next:$userId:$period:$variant", $delay, 100);
        }
    }

    public function exists(string $mediaId, string $variant): bool
    {
        return (bool) $this->db->value('SELECT EXISTS (SELECT 1 FROM previews WHERE media_id = ? AND variant = ?)', [$mediaId, $variant]);
    }

    /**
     * Vorschau lesen (Nutzerfilter!).
     *
     * @return array{data: string, format: string}
     */
    public function read(int $userId, string $mediaId, string $variant): array
    {
        $p = $this->db->one(
            'SELECT p.*, b.id AS blob_id, b.box_id, b.storage_key, b.spool_path AS blob_spool_path
             FROM previews p
             LEFT JOIN preview_packs pp ON pp.id = p.pack_id
             LEFT JOIN blobs b ON b.id = pp.blob_id
             WHERE p.media_id = ? AND p.variant = ? AND p.user_id = ?',
            [$mediaId, $variant, $userId],
        );
        if ($p === null) {
            throw ApiException::notFound();
        }
        $spoolPath = (string) ($p['spool_path'] ?? '');
        if ($spoolPath !== '') {
            $data = @file_get_contents($spoolPath);
            if (is_string($data)) {
                return ['data' => $data, 'format' => (string) $p['format']];
            }
        }
        if ($p['pack_id'] === null || $p['blob_id'] === null) {
            throw ApiException::notFound();
        }
        $reader = $this->packs->open(['id' => $p['blob_id'], 'box_id' => $p['box_id'], 'storage_key' => $p['storage_key'], 'spool_path' => $p['blob_spool_path']]);
        $entry = $reader->entry((int) $p['pack_index'], (int) $p['pack_offset'], (int) $p['pack_length']);
        if ($entry['media_id'] !== $mediaId || $entry['variant'] !== $variant) {
            // Nie fremde Vorschauen ausliefern
            $this->alarm->raise(
                (string) $p['blob_id'],
                Translator::m('notify.blob_mismatch.title'),
                Translator::m('notify.blob_mismatch_entry.body', ['blob' => (string) $p['blob_id'], 'index' => (int) $p['pack_index']]),
                ['media' => $mediaId, 'entry_media' => $entry['media_id'], 'variant' => $variant],
                'blob-mismatch',
            );
            throw new \RuntimeException('Paketeintrag gehört zu anderem Medium');
        }
        return ['data' => $entry['data'], 'format' => (string) $p['format']];
    }

    public static function detectFormat(string $data): ?string
    {
        if (strlen($data) >= 12 && str_starts_with($data, 'RIFF') && substr($data, 8, 4) === 'WEBP') {
            return 'webp';
        }
        if (strlen($data) >= 3 && str_starts_with($data, "\xFF\xD8\xFF")) {
            return 'jpeg';
        }
        return null;
    }

    public static function contentType(string $format): string
    {
        return $format === 'jpeg' ? 'image/jpeg' : 'image/webp';
    }
}
