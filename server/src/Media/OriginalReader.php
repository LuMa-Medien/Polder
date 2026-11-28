<?php

declare(strict_types=1);

namespace Polder\Media;

use Polder\I18n\Translator;
use Polder\Crypto\KeyRing;
use Polder\Crypto\LmcReader;
use Polder\Db\Database;
use Polder\Storage\IntegrityAlarm;
use Polder\Storage\StoragePool;
use Polder\Storage\StorageUnavailableException;

/**
 * Liefert Byte-Bereiche eines Originals: aus dem Spool (Klartext), solange es dort liegt,
 * sonst entschlüsselt von seiner Storage Box (nur die betroffenen Chunks). Geteilte Ablage (Direktmodus, LMC1
 * Version 2) liest LmcReader genauso – je Chunk aus der passenden Segmentdatei, Bereiche auch über Segmentgrenzen.
 */
final class OriginalReader
{
    private const BLOCK = 1_048_576;

    public function __construct(
        private readonly Database $db,
        private readonly StoragePool $pool,
        private readonly KeyRing $keys,
        private readonly IntegrityAlarm $alarm,
    ) {
    }

    /**
     * Öffnet die Quelle sofort (Fehler wie „Box nicht erreichbar“ fallen vor dem Senden auf)
     * und liefert eine Fabrik für einen Generator über [start, end].
     *
     * @param array<string, mixed> $media Zeile des Mediums (bereits auf den Nutzer geprüft)
     * @return \Closure(int, int): \Generator<int, string>
     * @throws StorageUnavailableException
     */
    public function open(array $media): \Closure
    {
        $blob = $this->db->one('SELECT id, box_id, storage_key, spool_path, state, size_plain, segment_exp, lmc_head IS NOT NULL AS head_pending FROM blobs WHERE id = ?', [$media['original_blob_id']]);
        if ($blob === null) {
            throw new \RuntimeException('Blob zum Medium fehlt');
        }
        $spool = (string) ($blob['spool_path'] ?? '');
        if ($spool !== '') {
            // Handle sofort öffnen: wird die Datei danach vom Worker gelöscht, bleibt sie lesbar
            $fh = @fopen($spool, 'rb');
            if ($fh !== false) {
                return static function (int $start, int $end) use ($fh): \Generator {
                    try {
                        if (fseek($fh, $start) !== 0) {
                            return;
                        }
                        $remaining = $end - $start + 1;
                        while ($remaining > 0) {
                            $data = fread($fh, min(self::BLOCK, $remaining));
                            if ($data === false || $data === '') {
                                return;
                            }
                            $remaining -= strlen($data);
                            yield $data;
                        }
                    } finally {
                        fclose($fh);
                    }
                };
            }
        }
        if ($blob['box_id'] === null) {
            // weder im Spool lesbar noch auf einer Box (z. B. gerade gelöscht)
            throw new \RuntimeException('Original liegt auf keiner Storage Box: ' . $blob['id']);
        }
        $box = $this->pool->boxFor($blob);
        $box->assertAvailable();
        $path = $box->pathFor((string) $blob['storage_key']);
        clearstatcache(true, $path);
        if (!is_file($path)) {
            $box->assertAvailable();
            if ($blob['segment_exp'] !== null && $blob['head_pending']) {
                // Direktmodus: Segmente liegen schon auf der Box, die Kopfdatei schreibt der Storage-Worker gleich
                throw new StorageUnavailableException('Datei wird gerade gespeichert (Kopfdatei folgt)');
            }
            throw new \RuntimeException('Original fehlt auf der Storage Box: ' . $blob['id']);
        }
        $reader = new LmcReader($path, $this->keys);
        self::assertMatches($reader, $blob, $this->alarm);
        return static fn (int $start, int $end): \Generator => $reader->iterateRange($start, $end);
    }

    /**
     * Nie fremde Daten ausliefern: Datei-ID im Kopf und Klartextgröße müssen zum Blob passen.
     *
     * @param array<string, mixed> $blob braucht id, size_plain
     */
    public static function assertMatches(LmcReader $reader, array $blob, IntegrityAlarm $alarm): void
    {
        if ($reader->fileId() === (string) $blob['id'] && $reader->plainSize() === (int) $blob['size_plain']) {
            return;
        }
        $alarm->raise(
            (string) $blob['id'],
            Translator::m('notify.blob_mismatch.title'),
            Translator::m('notify.blob_mismatch_original.body', ['blob' => (string) $blob['id']]),
            ['file_id' => $reader->fileId(), 'plain_size' => $reader->plainSize(), 'expected_size' => (int) $blob['size_plain']],
            'blob-mismatch',
        );
        throw new \RuntimeException('Original passt nicht zum Datensatz (Datei-ID/Größe): ' . $blob['id']);
    }
}
