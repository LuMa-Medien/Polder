<?php

declare(strict_types=1);

namespace Polder\Storage;

use Polder\Crypto\KeyRing;
use Polder\Crypto\KeyUnavailableException;
use Polder\Crypto\LmcReader;
use Polder\Crypto\PackReader;
use Polder\Crypto\ReadFailedException;
use Polder\Db\Database;

/**
 * Vollständige Prüfung eines gespeicherten Blobs auf der Box (Scrubbing, storage:verify):
 * alles entschlüsseln (prüft jeden Tag), Datei-ID, Größe und SHA-256 vergleichen.
 * Gelesen wird über den Prüf-Mount der Box des Blobs (Box 1: STORAGE_VERIFY_DIR, cache=none). Geteilte Ablage
 * (Direktmodus): Kopfdatei + alle Segmente, Längen jedes Segments und kein angehängtes Segment (LmcReader).
 */
final class BlobVerifier
{
    public const OK = 'ok';
    public const RETRY = 'retry';
    public const FAILED = 'failed';
    public const IGNORED = 'ignored';

    public function __construct(
        private readonly Database $db,
        private readonly StoragePool $pool,
        private readonly KeyRing $keys,
    ) {
    }

    /**
     * @param array<string, mixed> $blob
     * @return int geprüfte Klartext-Bytes (für das Budget)
     * @throws StorageUnavailableException Box des Blobs weg (kein Defekt der Datei)
     * @throws KeyUnavailableException Hauptschlüssel nicht lesbar (kein Defekt der Datei)
     * @throws TransientReadException Datei nicht sichtbar/lesbar – evtl. vorübergehend
     * @throws \Throwable Datei defekt
     */
    public function verify(array $blob): int
    {
        $box = $this->pool->boxFor($blob);
        // Prüf-Mount weg ≠ Datei defekt: StorageUnavailableException, nichts markieren
        $box->assertVerifyAvailable();
        $key = (string) $blob['storage_key'];
        if (!$box->waitVisibleForVerify($key)) {
            $box->assertVerifyAvailable();
            throw new TransientReadException('Datei fehlt auf der Storage Box (bzw. ist über den Prüf-Mount nicht sichtbar)');
        }
        $path = $box->verifyPathFor($key);
        try {
            if ($blob['kind'] !== 'pack') {
                $reader = new LmcReader($path, $this->keys);
                // Sehr große Dateien (Direktmodus, 200 GB) brauchen länger als die Frist für hängende Jobs (2 h):
                // je GiB den laufenden Prüfjob als lebendig markieren
                $sha = $reader->verifyAll(function (int $done): void {
                    if ($done % 1024 === 0) {
                        $this->db->exec("UPDATE jobs SET locked_at = now() WHERE state = 'running' AND type = 'storage.scrub'");
                    }
                });
                if ($reader->fileId() !== (string) $blob['id']) {
                    throw new StorageException('Datei-ID im Kopf passt nicht');
                }
                if ($reader->plainSize() !== (int) $blob['size_plain']) {
                    throw new StorageException('Größe passt nicht');
                }
                $expected = $this->db->value(
                    'SELECT sha256 FROM media WHERE original_blob_id = ? UNION ALL SELECT sha256 FROM file_contents WHERE blob_id = ? LIMIT 1',
                    [$blob['id'], $blob['id']],
                );
                if ($expected !== null && !hash_equals((string) $expected, $sha)) {
                    throw new StorageException('SHA-256 passt nicht');
                }
                return (int) $blob['size_plain'];
            }
            $reader = new PackReader($path, $this->keys);
            if ($reader->packId() !== (string) $blob['id']) {
                throw new StorageException('Paket-ID im Kopf passt nicht');
            }
            $reader->verifyAll();
            return (int) filesize($path);
        } catch (ReadFailedException $e) {
            $box->assertVerifyAvailable();
            throw new TransientReadException('Lesefehler: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Ergebnis in die DB schreiben. Zustandswechsel nur aus passenden Ausgangszuständen
     * (nie „deleting“/„deleted“ überschreiben).
     *
     * @return string self::OK | self::RETRY (vorübergehend, einmal später erneut prüfen) | self::FAILED | self::IGNORED
     */
    public function markResult(string $blobId, ?\Throwable $error): string
    {
        if ($error === null) {
            // Nach Wiederherstellung aus einem Snapshot wird ein „failed“-Blob wieder „verified“
            $n = $this->db->exec(
                "UPDATE blobs SET last_scrubbed_at = now(), scrub_soft_failures = 0,
                        last_error = CASE WHEN state = 'failed' THEN NULL ELSE last_error END,
                        verified_at = CASE WHEN state = 'failed' THEN now() ELSE verified_at END,
                        lmc_head = CASE WHEN state = 'failed' THEN NULL ELSE lmc_head END,
                        state = CASE WHEN state = 'failed' THEN 'verified' ELSE state END
                 WHERE id = ? AND state IN ('stored', 'verified', 'failed')",
                [$blobId],
            );
            return $n > 0 ? self::OK : self::IGNORED;
        }
        $message = mb_substr($error->getMessage(), 0, 2000);
        if ($error instanceof TransientReadException) {
            // Erster vorübergehender Fehler: nicht „failed“, sondern später erneut prüfen
            $n = $this->db->exec(
                "UPDATE blobs SET scrub_soft_failures = scrub_soft_failures + 1, last_error = ?
                 WHERE id = ? AND state IN ('stored', 'verified') AND scrub_soft_failures = 0",
                [$message, $blobId],
            );
            if ($n > 0) {
                return self::RETRY;
            }
        }
        $n = $this->db->exec(
            "UPDATE blobs SET state = 'failed', last_error = ?, last_scrubbed_at = now(), scrub_soft_failures = 0
             WHERE id = ? AND state IN ('stored', 'verified', 'failed')",
            [$message, $blobId],
        );
        return $n > 0 ? self::FAILED : self::IGNORED;
    }
}
