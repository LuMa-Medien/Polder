<?php

declare(strict_types=1);

namespace Polder\Media;

use Polder\Config\Config;
use Polder\Crypto\KeyRing;
use Polder\Crypto\LmcReader;
use Polder\Db\Database;
use Polder\Jobs\RetryLater;
use Polder\Storage\IntegrityAlarm;
use Polder\Storage\Spool;
use Polder\Storage\StoragePool;
use Psr\Log\LoggerInterface;

/**
 * Stellt die Klartextdatei eines Originals für Werkzeuge bereit: direkt aus dem Spool oder
 * – falls nur noch auf der Box – temporär entschlüsselt nach spool/tmp (danach gelöscht).
 *
 * Sehr große Dateien (über MEDIA_FULL_DECRYPT_MAX_GB, Standard 2, oder wenn eine volle Kopie den Spool unter die
 * Mindestreserve drücken würde) werden nie vollständig entschlüsselt: Die Arbeitsdatei hat die volle Größe, der Rest
 * ist eine Lücke (sparse, belegt keinen Platz, liest sich als Nullbytes). Klartext enthält sie
 *   - bei MP4/MOV (auch Insta360 .insv): gezielt die Boxköpfe, das ganze moov, den Insta360-Anhang (soweit gelesen),
 *     die Proben der ersten Sekunden jeder Spur und – so weit das Budget reicht – Anfang und Ende (Mp4PartialCopy),
 *     zusammen höchstens MEDIA_PARTIAL_MAX_MB (Standard 512). So bleiben Metadaten und Standbild auch dann lesbar,
 *     wenn das moov hinter einem großen Kamera-Anhang steht (lange Insta360-Aufnahmen: Bewegungsdaten > 64 MB);
 *   - sonst (und wenn der MP4-Aufbau unlesbar ist): die ersten MEDIA_PARTIAL_HEAD_MB (Standard 256) und die letzten
 *     MEDIA_PARTIAL_TAIL_MB (Standard 64). Was dort nicht steht, fehlt eben (ohne Vorschau bzw. ohne diese Angaben).
 */
final class PlainFileProvider
{
    public function __construct(
        private readonly Database $db,
        private readonly Spool $spool,
        private readonly StoragePool $pool,
        private readonly KeyRing $keys,
        private readonly IntegrityAlarm $alarm,
        private readonly Config $config,
        private readonly LoggerInterface $log,
    ) {
    }

    /**
     * @template T
     * @param array<string, mixed> $media Zeile aus media
     * @param callable(string): T $fn erhält den Pfad der Klartextdatei
     * @return T
     * @throws RetryLater wenn die Box gerade nicht erreichbar ist
     * @throws SandboxUnavailableException aus $fn (Medienwerkzeuge)
     */
    public function with(array $media, callable $fn): mixed
    {
        $blob = $this->db->one(
            'SELECT id, box_id, storage_key, spool_path, size_plain, segment_exp, lmc_head IS NOT NULL AS head_pending FROM blobs WHERE id = ?',
            [$media['original_blob_id']],
        );
        if ($blob === null) {
            throw new \RuntimeException('Blob zum Medium fehlt');
        }
        $spool = (string) ($blob['spool_path'] ?? '');
        if ($spool !== '' && is_file($spool)) {
            // Wird die Datei währenddessen vom Storage-Worker gelöscht, schlägt das Werkzeug fehl
            // und der Job wird später (dann von der Box) wiederholt.
            return $fn($spool);
        }
        if ($blob['box_id'] === null) {
            // Spool-Datei weg, aber noch auf keiner Box: Speicherung abwarten
            throw new RetryLater('Original liegt noch auf keiner Storage Box', 300, true);
        }
        $box = $this->pool->boxFor($blob);
        if (!$box->isAvailable()) {
            throw new RetryLater('Storage Box ' . $blob['box_id'] . ' nicht erreichbar', 120);
        }
        if ($blob['segment_exp'] !== null && $blob['head_pending'] && !$box->exists((string) $blob['storage_key'])) {
            // Direktmodus: Kopfdatei schreibt der Storage-Worker gleich
            throw new RetryLater('Kopfdatei des Direkt-Uploads noch nicht geschrieben', 120);
        }
        $size = (int) $blob['size_plain'];
        $headBytes = max(1, $this->config->int('MEDIA_PARTIAL_HEAD_MB', 256)) * 1048576;
        $tailBytes = max(0, $this->config->int('MEDIA_PARTIAL_TAIL_MB', 64)) * 1048576;
        $fullMax = (int) round((float) ($this->config->get('MEDIA_FULL_DECRYPT_MAX_GB', '2') ?? '2') * 1_000_000_000);
        $maxBytes = max(1, $this->config->int('MEDIA_PARTIAL_MAX_MB', 512)) * 1048576;
        $partial = $size > $headBytes + $tailBytes && ($size > $fullMax || !$this->spool->acceptsUploads($size));
        // Temporäre Klartextkopie nur, wenn der Spool danach nicht unter die Mindestreserve fällt
        // (Spool und Datenbank teilen sich ggf. die Platte)
        if (!$this->spool->acceptsUploads($partial ? max($headBytes + $tailBytes, $maxBytes) : $size)) {
            throw new RetryLater('Zu wenig Platz im Spool für die temporäre Entschlüsselung', 900);
        }
        $ext = (string) ($media['file_ext'] ?? '');
        $tmp = $this->spool->path('tmp', 'plain-' . bin2hex(random_bytes(8)) . ($ext !== '' && preg_match('/^[a-z0-9]{1,8}$/', $ext) ? '.' . $ext : ''));
        try {
            $reader = new LmcReader($box->pathFor((string) $blob['storage_key']), $this->keys);
            OriginalReader::assertMatches($reader, $blob, $this->alarm);
            if ($partial) {
                $this->decryptPartial($reader, $tmp, $headBytes, $tailBytes, $maxBytes, (string) $blob['id']);
            } else {
                $reader->decryptTo($tmp);
            }
            unset($reader);
            return $fn($tmp);
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /** MP4/MOV gezielt (Mp4PartialCopy), sonst bzw. bei unlesbarem Aufbau Anfang und Ende. */
    private function decryptPartial(LmcReader $reader, string $tmp, int $headBytes, int $tailBytes, int $maxBytes, string $blobId): void
    {
        try {
            $r = Mp4PartialCopy::write($reader, $tmp, $headBytes, $tailBytes, $maxBytes);
            if ($r !== null) {
                $this->log->info('Teil-Entschlüsselung (MP4)', ['blob' => $blobId] + $r);
                return;
            }
        } catch (Mp4Exception $e) {
            $this->log->info('Teil-Entschlüsselung: MP4-Aufbau nicht nutzbar, nur Anfang und Ende', ['blob' => $blobId, 'error' => $e->getMessage()]);
        }
        $reader->decryptPartialTo($tmp, $headBytes, $tailBytes);
    }
}
