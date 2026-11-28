<?php

declare(strict_types=1);

namespace Polder\Storage;

use Polder\I18n\Translator;
use Polder\Crypto\KeyRing;
use Polder\Crypto\KeyUnavailableException;
use Polder\Crypto\LmcFormat;
use Polder\Crypto\LmcReader;
use Polder\Crypto\PackFormat;
use Polder\Crypto\PackReader;
use Polder\Crypto\ReadFailedException;
use Polder\Config\Config;
use Polder\Db\Database;
use Polder\Files\FileContentStore;
use Polder\Files\FilePreviews;
use Polder\Jobs\JobHandler;
use Polder\Jobs\JobQueue;
use Polder\Jobs\RetryLater;
use Polder\Jobs\StopSignal;
use Polder\Playback\PlaybackVersions;
use Psr\Log\LoggerInterface;

/**
 * Job „storage.store“ (Queue storage): Spool → verschlüsselt auf die Storage Box →
 * vollständig zurücklesen (über den Prüf-Mount) und prüfen → erst dann Spool-Datei löschen.
 *
 * Die Box wählt der Speicherpool beim ersten Speicherversuch (meister freier Platz); sie wird in
 * blobs.box_id eingetragen, BEVOR die Datei geschrieben wird. Spätere Versuche (Absturz, Prüffehler)
 * nutzen dieselbe Box. Ist nur diese Box weg, wartet nur dieser Blob (RetryLater), andere Boxen arbeiten weiter.
 *
 * Grundsatz: Eine Box-Datei wird nur entfernt, wenn eine Spool-Kopie existiert UND die
 * Box-Datei in genau diesem Lauf neu geschrieben wurde. Ohne Spool-Kopie ist die Box-Datei
 * die einzige Kopie – dann nie löschen, sondern „failed“ + kritischer Alarm.
 *
 * Geteilte Ablage (Direktmodus, segment_exp gesetzt): Die Segmente liegen schon auf der Box, es gibt keine
 * Spool-Kopie. Der Job schreibt die Kopfdatei mit den endgültigen Metadaten (aus lmc_head) und prüft dann alles
 * über den Prüf-Mount – stückweise (STORAGE_VERIFY_SLICE_SECONDS je Durchgang, gedrosselt auf STORAGE_VERIFY_MBPS),
 * mit gespeichertem Zwischenstand, damit andere Speicher-Jobs dazwischen laufen und ein Neustart nichts verliert.
 * Erst nach vollständiger Prüfung „verified“.
 */
final class StoreBlobHandler implements JobHandler
{
    public function __construct(
        private readonly Database $db,
        private readonly StoragePool $pool,
        private readonly KeyRing $keys,
        private readonly LoggerInterface $log,
        private readonly IntegrityAlarm $alarm,
        private readonly JobQueue $jobs,
        private readonly SpoolRelease $spoolRelease,
        private readonly Config $config,
        private readonly StopSignal $stop,
    ) {
    }

    public function handle(array $payload): void
    {
        $blobId = (string) ($payload['blob_id'] ?? '');
        $blob = $this->db->one('SELECT * FROM blobs WHERE id = ?', [$blobId]);
        if ($blob === null || in_array($blob['state'], ['verified', 'deleting', 'deleted'], true)) {
            return;
        }
        if ($blob['segment_exp'] !== null) {
            $this->handleSegmented($blob);
            return;
        }
        $spool = (string) $blob['spool_path'];
        if ($blob['box_id'] === null && ($spool === '' || !is_file($spool))) {
            // Keine Spool-Kopie und noch keine Box eingetragen. Vor dem Speicherpool (Migration 0007) konnte die
            // Datei schon auf Box 1 liegen, ohne dass der Zustand nachgezogen war – dann dort prüfen.
            if (!$this->pool->isAvailable(StoragePool::PRIMARY)) {
                throw new RetryLater('Storage Box 1 nicht erreichbar', 30);
            }
            if (!$this->pool->box(StoragePool::PRIMARY)->exists((string) $blob['storage_key'])) {
                $this->failWithoutSpool($blob, new StorageException('Spool-Datei fehlt und nichts auf der Storage Box'));
                return;
            }
            $this->db->exec('UPDATE blobs SET box_id = ? WHERE id = ? AND box_id IS NULL', [StoragePool::PRIMARY, $blobId]);
            $blob['box_id'] = StoragePool::PRIMARY;
        }
        $blob = $this->withBox($blob);
        if ($blob === null) {
            return;
        }
        $box = $this->pool->boxFor($blob);
        if (!$box->isAvailable()) {
            throw new RetryLater('Storage Box ' . $blob['box_id'] . ' nicht erreichbar', 30);
        }
        if (!$box->isVerifyAvailable()) {
            // Ohne Prüf-Mount kann nicht geprüft werden: NICHT schreiben (sonst bei jedem Versuch die ganze
            // Datei erneut auf die Box), nichts markieren. Der Watchdog meldet den Ausfall.
            throw new RetryLater('Prüf-Mount der Storage Box ' . $blob['box_id'] . ' nicht erreichbar', 120);
        }
        if ($spool === '' || !is_file($spool)) {
            // Möglicherweise schon gespeichert, aber Prüfung unterbrochen – Box-Datei ist dann die einzige Kopie
            if ($box->exists((string) $blob['storage_key']) || $box->waitVisibleForVerify((string) $blob['storage_key'])) {
                $this->verifyAndFinish($box, $blob, false);
                return;
            }
            $this->failWithoutSpool($blob, new StorageException('Spool-Datei fehlt und nichts auf der Storage Box'));
            return;
        }

        if ($blob['state'] === 'stored' && $blob['size_enc'] !== null && $box->exists((string) $blob['storage_key'])) {
            // Frühere Runde hat fertig geschrieben, die Prüfung stand noch aus: nur prüfen. Die Spool-Kopie
            // existiert – schlägt die Prüfung fehl, wird die Box-Datei verworfen und neu geschrieben.
            clearstatcache(true, $box->pathFor((string) $blob['storage_key']));
            if ((int) filesize($box->pathFor((string) $blob['storage_key'])) === (int) $blob['size_enc']) {
                $this->verifyAndFinish($box, $blob, true);
                return;
            }
        }

        try {
            if ($blob['kind'] !== 'pack') {
                // Originale, Dateien und Datei-Vorschauen: LMC1 mit eigenem Metadatenblock
                $meta = match ($blob['kind']) {
                    'file' => FileContentStore::headerMeta($this->db, $blobId),
                    'file_preview' => FilePreviews::headerMeta($blobId),
                    'playback' => PlaybackVersions::headerMeta($this->db, $blobId),
                    default => $this->headerMeta($blobId),
                };
                $result = null;
                $box->writeAtomically($blob['storage_key'], function ($fh) use ($spool, $blobId, $meta, &$result): void {
                    $result = LmcFormat::encrypt($spool, $fh, $blobId, $meta, $this->keys);
                });
                $sizeEnc = $result['size_enc'];
            } else {
                $box->writeAtomically($blob['storage_key'], function ($fh) use ($spool): void {
                    $in = fopen($spool, 'rb');
                    if ($in === false) {
                        throw new StorageException("Paket im Spool nicht lesbar: $spool");
                    }
                    try {
                        if (stream_copy_to_stream($in, $fh) === false) {
                            throw new StorageException('Kopieren auf die Storage Box fehlgeschlagen');
                        }
                    } finally {
                        fclose($in);
                    }
                });
                $sizeEnc = (int) filesize($spool);
            }
            // KEK-Version immer aus dem geschriebenen Kopf (Bytes 6..8) übernehmen
            $kekVersion = $blob['kind'] !== 'pack'
                ? LmcFormat::kekVersion($box->pathFor((string) $blob['storage_key']))
                : PackFormat::kekVersion($spool);
        } catch (StorageUnavailableException $e) {
            throw new RetryLater($e->getMessage(), 30);
        } catch (KeyUnavailableException $e) {
            $this->alarm->keyUnavailable($e);
            throw new RetryLater('Hauptschlüssel nicht lesbar', 600);
        }

        $updated = $this->db->exec(
            "UPDATE blobs SET state = 'stored', stored_at = now(), size_enc = ?, kek_version = ?, last_error = NULL
             WHERE id = ? AND state IN ('spooled', 'stored', 'failed')",
            [$sizeEnc, $kekVersion, $blobId],
        );
        if ($updated === 0) {
            // Während des Schreibens gelöscht (Medium endgültig gelöscht): keine verwaiste Box-Datei hinterlassen
            $this->removeAfterConcurrentDelete($box, $blob);
            return;
        }
        $blob['state'] = 'stored';
        $this->verifyAndFinish($box, $blob, true);
    }

    /**
     * Geteilte Ablage: Kopfdatei schreiben (falls noch nicht geschehen), dann stückweise über den Prüf-Mount prüfen.
     *
     * @param array<string, mixed> $blob
     */
    private function handleSegmented(array $blob): void
    {
        $box = $this->pool->boxFor($blob);
        if (!$box->isAvailable()) {
            throw new RetryLater('Storage Box ' . $blob['box_id'] . ' nicht erreichbar', 30);
        }
        if (!$box->isVerifyAvailable()) {
            throw new RetryLater('Prüf-Mount der Storage Box ' . $blob['box_id'] . ' nicht erreichbar', 120);
        }
        $key = (string) $blob['storage_key'];
        if (!$box->exists($key)) {
            $pre = (string) ($blob['lmc_head'] ?? '');
            if (strlen($pre) !== LmcFormat::PRE_HEADER) {
                $this->failSegmented($blob, new StorageException('Kopfdatei fehlt auf der Storage Box und in der Datenbank'));
                return;
            }
            $meta = match ($blob['kind']) {
                'file' => FileContentStore::headerMeta($this->db, (string) $blob['id']),
                'playback' => PlaybackVersions::headerMeta($this->db, (string) $blob['id']),
                default => $this->headerMeta((string) $blob['id']),
            };
            try {
                $head = LmcFormat::openHead($pre, $this->keys);
                $box->writeAtomically($key, function ($fh) use ($pre, $head, $meta): void {
                    LmcFormat::writeHead($fh, $pre, $head['dek'], $meta);
                });
                sodium_memzero($head['dek']);
            } catch (StorageUnavailableException $e) {
                throw new RetryLater($e->getMessage(), 30);
            } catch (KeyUnavailableException $e) {
                $this->alarm->keyUnavailable($e);
                throw new RetryLater('Hauptschlüssel nicht lesbar', 600);
            }
            clearstatcache(true, $box->pathFor($key));
            $sizeEnc = (int) filesize($box->pathFor($key));
            $segments = LmcFormat::segmentCount((int) $blob['size_plain'], LmcFormat::DEFAULT_CHUNK, (int) $blob['segment_exp']);
            for ($k = 0; $k < $segments; $k++) {
                $sizeEnc += LmcFormat::segmentSize((int) $blob['size_plain'], LmcFormat::DEFAULT_CHUNK, (int) $blob['segment_exp'], $k);
            }
            $updated = $this->db->exec(
                "UPDATE blobs SET size_enc = ?, kek_version = ?, verify_next_chunk = NULL, verify_hash_state = NULL, last_error = NULL
                 WHERE id = ? AND state IN ('stored', 'failed')",
                [$sizeEnc, LmcFormat::kekVersion($box->pathFor($key)), $blob['id']],
            );
            if ($updated === 0) {
                $this->removeAfterConcurrentDelete($box, $blob);
                return;
            }
            $blob['verify_next_chunk'] = null;
            $blob['verify_hash_state'] = null;
            $this->log->info('Kopfdatei eines Direkt-Uploads geschrieben', ['blob' => $blob['id'], 'box' => $blob['box_id']]);
        }
        $this->verifySegmented($box, $blob);
    }

    /**
     * Einen Durchgang der Zurücklese-Prüfung einer geteilten Ablage. Nicht fertig → Zwischenstand speichern und
     * RetryLater (kurz), fertig → „verified“. Ein Defekt ohne Spool-Kopie → „failed“ + Alarm (Box-Dateien bleiben).
     *
     * @param array<string, mixed> $blob
     */
    private function verifySegmented(StorageBox $box, array $blob): void
    {
        $key = (string) $blob['storage_key'];
        if (!$box->waitVisibleForVerify($key)) {
            if (!$box->isVerifyAvailable()) {
                throw new RetryLater('Prüf-Mount der Storage Box nicht erreichbar', 120);
            }
            throw new RetryLater('Datei über den Prüf-Mount noch nicht sichtbar', 60);
        }
        $from = (int) ($blob['verify_next_chunk'] ?? 0);
        $hash = $from > 0 ? self::unserializeHash($blob['verify_hash_state'] ?? null) : null;
        if ($hash === null) {
            $from = 0;
            $hash = hash_init('sha256');
        }
        $slice = max(1, $this->config->int('STORAGE_VERIFY_SLICE_SECONDS', 60));
        $maxRate = max(0, $this->config->int('STORAGE_VERIFY_MBPS', 50)) * 1_000_000;
        try {
            try {
                $reader = new LmcReader($box->verifyPathFor($key), $this->keys);
            } catch (KeyUnavailableException | ReadFailedException $e) {
                throw $e;
            } catch (\Throwable $e) {
                $this->headBroken($box, $blob, $e);
                return;
            }
            if ($reader->fileId() !== (string) $blob['id'] || $reader->plainSize() !== (int) $blob['size_plain']
                || $reader->segmentExp() !== (int) $blob['segment_exp']) {
                throw new StorageException('Prüfung fehlgeschlagen: Kopf passt nicht zum Datensatz');
            }
            $n = $reader->chunkCount();
            $started = microtime(true);
            $bytes = 0;
            $i = $from;
            while ($i < $n) {
                $reader->verifyChunks($i, $i + 1, $hash);
                $i++;
                $bytes += $reader->chunkSize();
                if ($maxRate > 0) {
                    // Drosselung: nicht schneller als STORAGE_VERIFY_MBPS lesen (Box und Downloads schonen)
                    $ahead = $bytes / $maxRate - (microtime(true) - $started);
                    if ($ahead > 0) {
                        usleep((int) ($ahead * 1_000_000));
                    }
                }
                if ($i < $n && (microtime(true) - $started >= $slice || $this->stop->requested())) {
                    break;
                }
            }
            if ($i < $n) {
                $this->db->exec(
                    "UPDATE blobs SET verify_next_chunk = ?, verify_hash_state = ? WHERE id = ? AND state IN ('stored', 'failed')",
                    [$i, base64_encode(serialize($hash)), $blob['id']],
                );
                unset($reader);
                // Nächster Durchgang gleich danach; andere Speicher-Jobs kommen dazwischen dran
                throw new RetryLater(sprintf('Prüfung läuft (%.1f %%)', $i / $n * 100), 1);
            }
            $reader->verifyLayout();
            $sha = hash_final($hash, true);
            unset($reader);
            $expected = $this->db->value(
                'SELECT sha256 FROM media WHERE original_blob_id = ? UNION ALL SELECT sha256 FROM file_contents WHERE blob_id = ? LIMIT 1',
                [$blob['id'], $blob['id']],
            );
            if ($expected !== null && !hash_equals((string) $expected, $sha)) {
                throw new StorageException('Prüfung fehlgeschlagen: Inhalt weicht ab');
            }
        } catch (RetryLater $e) {
            throw $e;
        } catch (KeyUnavailableException $e) {
            $this->alarm->keyUnavailable($e);
            throw new RetryLater('Hauptschlüssel nicht lesbar', 600);
        } catch (\Throwable $e) {
            if (!$box->isAvailable() || !$box->isVerifyAvailable()) {
                // Mount während des Lesens weggefallen: kein Befund, Zwischenstand bleibt
                throw new RetryLater('Storage Box bzw. Prüf-Mount während der Prüfung weggefallen', 120);
            }
            if ($e instanceof ReadFailedException && (int) $blob['attempts'] < 3) {
                // Lesefehler bei erreichbarer Box: einige Male später erneut (gezählt), dann Befund
                $this->db->exec('UPDATE blobs SET attempts = attempts + 1, last_error = ? WHERE id = ?', [mb_substr($e->getMessage(), 0, 2000), $blob['id']]);
                throw new RetryLater('Lesefehler bei der Prüfung: ' . $e->getMessage(), 300, true);
            }
            $this->failSegmented($blob, $e);
            return;
        }

        $updated = $this->db->exec(
            "UPDATE blobs SET state = 'verified', verified_at = now(), last_scrubbed_at = now(), scrub_soft_failures = 0,
                    lmc_head = NULL, verify_next_chunk = NULL, verify_hash_state = NULL, last_error = NULL
             WHERE id = ? AND state IN ('stored', 'failed')",
            [$blob['id']],
        );
        if ($updated === 0) {
            $this->removeAfterConcurrentDelete($box, $blob);
            return;
        }
        $this->log->info('Blob gesichert und geprüft (geteilte Ablage)', ['blob' => $blob['id'], 'kind' => $blob['kind'], 'box' => $blob['box_id'], 'size' => $blob['size_plain']]);
    }

    /**
     * Kopfdatei unlesbar: solange der Kopf noch in der Datenbank steht, Kopfdatei entfernen und neu schreiben lassen
     * (höchstens dreimal), sonst Befund.
     *
     * @param array<string, mixed> $blob
     */
    private function headBroken(StorageBox $box, array $blob, \Throwable $e): void
    {
        if (strlen((string) ($blob['lmc_head'] ?? '')) === LmcFormat::PRE_HEADER && (int) $blob['attempts'] < 3) {
            @unlink($box->pathFor((string) $blob['storage_key']));
            $this->db->exec(
                'UPDATE blobs SET attempts = attempts + 1, verify_next_chunk = NULL, verify_hash_state = NULL, last_error = ? WHERE id = ?',
                [mb_substr('Kopfdatei unlesbar: ' . $e->getMessage(), 0, 2000), $blob['id']],
            );
            throw new RetryLater('Kopfdatei unlesbar, wird neu geschrieben', 60, true);
        }
        $this->failSegmented($blob, $e);
    }

    /**
     * Prüfung einer geteilten Ablage fehlgeschlagen (keine Spool-Kopie): „failed“ + kritischer Alarm. Die Box-Dateien
     * bleiben liegen; gleicher Inhalt, der erneut hochgeladen wird, ersetzt den Blob (Reparatur wie bei Originalen).
     *
     * @param array<string, mixed> $blob
     */
    private function failSegmented(array $blob, \Throwable $e): void
    {
        $blobId = (string) $blob['id'];
        $this->db->exec(
            "UPDATE blobs SET state = 'failed', last_error = ? WHERE id = ? AND state IN ('stored', 'failed')",
            [mb_substr($e->getMessage(), 0, 2000), $blobId],
        );
        $this->alarm->raise(
            $blobId,
            Translator::m('notify.store_check_failed.title'),
            Translator::m('notify.store_check_failed_direct.body', ['blob' => $blobId, 'kind' => (string) $blob['kind'], 'gb' => round((int) $blob['size_plain'] / 1e9, 1), 'error' => IntegrityAlarm::errorClass($e)]),
            ['kind' => $blob['kind'], 'error' => $e->getMessage()],
            'store-failed',
        );
    }

    private static function unserializeHash(mixed $raw): ?\HashContext
    {
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $bin = base64_decode($raw, true);
        $ctx = $bin === false ? false : @unserialize($bin, ['allowed_classes' => [\HashContext::class]]);
        return $ctx instanceof \HashContext ? $ctx : null;
    }

    /**
     * Box des Blobs sicherstellen: vorhandene box_id weiterverwenden (Wiederaufnahme), sonst über den
     * Speicherpool wählen und eintragen, bevor geschrieben wird. null = Blob inzwischen gelöscht.
     *
     * @param array<string, mixed> $blob
     * @return array<string, mixed>|null
     */
    private function withBox(array $blob): ?array
    {
        if ($blob['box_id'] !== null) {
            return $blob;
        }
        $size = (int) ($blob['size_enc'] ?? $blob['size_plain']);
        try {
            $boxId = $this->pool->placeNew($size);
        } catch (StorageUnavailableException $e) {
            // Keine Box erreichbar bzw. alle voll: Datei bleibt im Spool (monitor.check meldet „Speicher voll“)
            throw new RetryLater($e->getMessage(), 300);
        }
        $this->db->exec(
            "UPDATE blobs SET box_id = ? WHERE id = ? AND box_id IS NULL AND state IN ('spooled', 'stored', 'failed')",
            [$boxId, $blob['id']],
        );
        // Neu lesen: ein paralleler Lauf kann schneller gewesen sein, oder der Blob wurde gelöscht
        $fresh = $this->db->one('SELECT * FROM blobs WHERE id = ?', [$blob['id']]);
        if ($fresh === null || $fresh['box_id'] === null || in_array($fresh['state'], ['verified', 'deleting', 'deleted'], true)) {
            return null;
        }
        if ((int) $fresh['box_id'] === $boxId) {
            $this->log->debug('Storage Box für Blob gewählt', ['blob' => $blob['id'], 'box' => $boxId]);
        }
        return $fresh;
    }

    /**
     * @param array<string, mixed> $blob
     * @param bool $freshlyWritten Box-Datei wurde in diesem Lauf aus der (noch vorhandenen) Spool-Datei geschrieben
     */
    private function verifyAndFinish(StorageBox $box, array $blob, bool $freshlyWritten): void
    {
        $key = (string) $blob['storage_key'];
        // Über den Prüf-Mount (cache=none) lesen; neue Dateien können dort kurz verzögert auftauchen
        if (!$box->waitVisibleForVerify($key)) {
            if (!$box->isVerifyAvailable()) {
                throw new RetryLater('Prüf-Mount der Storage Box nicht erreichbar', 120);
            }
            throw new RetryLater('Datei über den Prüf-Mount noch nicht sichtbar', 60);
        }
        $path = $box->verifyPathFor($key);
        $spool = (string) ($blob['spool_path'] ?? '');
        try {
            if ($blob['kind'] !== 'pack') {
                $reader = new LmcReader($path, $this->keys);
                $sha = $reader->verifyAll();
                $expected = $this->db->value(
                    'SELECT sha256 FROM media WHERE original_blob_id = ? UNION ALL SELECT sha256 FROM file_contents WHERE blob_id = ? LIMIT 1',
                    [$blob['id'], $blob['id']],
                );
                if ($reader->fileId() !== $blob['id'] || $reader->plainSize() !== (int) $blob['size_plain']
                    || ($expected !== null && !hash_equals((string) $expected, $sha))) {
                    throw new StorageException('Prüfung fehlgeschlagen: Inhalt weicht ab');
                }
                unset($reader);
            } else {
                $reader = new PackReader($path, $this->keys);
                if ($reader->packId() !== (string) $blob['id']) {
                    throw new StorageException('Prüfung fehlgeschlagen: Paket-ID im Kopf passt nicht');
                }
                $reader->verifyAll();
                unset($reader);
                if ($spool !== '' && is_file($spool)
                    && !hash_equals((string) hash_file('sha256', $spool, true), (string) hash_file('sha256', $path, true))) {
                    throw new StorageException('Prüfung fehlgeschlagen: Paket weicht von der Spool-Kopie ab');
                }
            }
        } catch (KeyUnavailableException $e) {
            // Schlüssel fehlt ≠ Datei defekt: nichts löschen, nichts markieren
            $this->alarm->keyUnavailable($e);
            throw new RetryLater('Hauptschlüssel nicht lesbar', 600);
        } catch (\Throwable $e) {
            if (!$box->isAvailable() || !$box->isVerifyAvailable()) {
                // Mount während des Lesens weggefallen: kein Befund über die Datei
                throw new RetryLater('Storage Box bzw. Prüf-Mount während der Prüfung weggefallen', 120);
            }
            if ($freshlyWritten && $spool !== '' && is_file($spool)) {
                // Eben geschriebene, defekte Kopie entfernen; Spool-Datei bleibt → nächster Versuch schreibt neu
                @unlink($box->pathFor($key));
                $this->db->exec(
                    "UPDATE blobs SET state = 'spooled', last_error = ?, attempts = attempts + 1 WHERE id = ? AND state IN ('spooled', 'stored')",
                    [mb_substr($e->getMessage(), 0, 2000), $blob['id']],
                );
                throw $e;
            }
            // Keine Spool-Kopie: die Box-Datei ist die einzige Kopie → niemals löschen
            $this->failWithoutSpool($blob, $e);
            return;
        }

        // Metadaten/Vorschauen stehen noch aus → Spool-Kopie kurz behalten (spart das Entschlüsseln von der Box)
        $hold = $spool !== '' && is_file($spool) && $blob['kind'] === 'original' && $this->spoolRelease->shouldHold((string) $blob['id']);
        $updated = $this->db->exec(
            "UPDATE blobs SET state = 'verified', verified_at = now(), last_scrubbed_at = now(), scrub_soft_failures = 0,
                    spool_path = CASE WHEN ? THEN spool_path END, last_error = NULL
             WHERE id = ? AND state IN ('spooled', 'stored', 'failed')",
            [$hold, $blob['id']],
        );
        if ($updated === 0) {
            // Währenddessen zum Löschen markiert: Box-Datei nicht verwaist zurücklassen
            $this->removeAfterConcurrentDelete($box, $blob);
            return;
        }
        if (!$hold && $spool !== '' && is_file($spool)) {
            @unlink($spool);
        }
        $this->log->info('Blob gesichert und geprüft', ['blob' => $blob['id'], 'kind' => $blob['kind'], 'box' => $blob['box_id']]);
    }

    /**
     * Prüfung ohne Spool-Kopie fehlgeschlagen: „failed“ + kritischer Alarm (je Blob entprellt).
     *
     * @param array<string, mixed> $blob
     */
    private function failWithoutSpool(array $blob, \Throwable $e): void
    {
        $blobId = (string) $blob['id'];
        $this->db->exec(
            "UPDATE blobs SET state = 'failed', last_error = ? WHERE id = ? AND state IN ('spooled', 'stored')",
            [mb_substr($e->getMessage(), 0, 2000), $blobId],
        );
        $this->alarm->raise(
            $blobId,
            Translator::m('notify.store_check_failed.title'),
            Translator::m('notify.store_check_failed.body', ['blob' => $blobId, 'kind' => (string) $blob['kind'], 'error' => IntegrityAlarm::errorClass($e)]),
            ['kind' => $blob['kind'], 'error' => $e->getMessage()],
            'store-failed',
        );
    }

    /**
     * Blob wurde während des Speicherns auf „deleting“/„deleted“ gesetzt: eben geschriebene
     * Box-Datei entfernen und Löschjob sicherstellen.
     *
     * @param array<string, mixed> $blob
     */
    private function removeAfterConcurrentDelete(StorageBox $box, array $blob): void
    {
        $state = $this->db->value('SELECT state FROM blobs WHERE id = ?', [$blob['id']]);
        if (!in_array($state, ['deleting', 'deleted', null], true)) {
            return;
        }
        try {
            if ($blob['segment_exp'] !== null) {
                $box->deleteSegmented(
                    (string) $blob['storage_key'],
                    LmcFormat::segmentCount((int) $blob['size_plain'], LmcFormat::DEFAULT_CHUNK, (int) $blob['segment_exp']),
                );
            } else {
                $box->delete((string) $blob['storage_key']);
            }
        } catch (StorageException $e) {
            $this->log->warning('Box-Datei eines gelöschten Blobs nicht entfernt', ['blob' => $blob['id'], 'error' => $e->getMessage()]);
        }
        if ($state === 'deleting') {
            $this->jobs->enqueue('storage', 'storage.delete', ['blob_id' => $blob['id']], 'delete:' . $blob['id'], 0, 80);
        }
        $this->log->info('Blob während des Speicherns gelöscht – Box-Datei entfernt', ['blob' => $blob['id']]);
    }

    /**
     * Metadaten für den verschlüsselten Dateikopf – genug, um die Bibliothek ohne DB wiederherzustellen.
     *
     * @return array<string, mixed>
     */
    private function headerMeta(string $blobId): array
    {
        $m = $this->db->one(
            'SELECT m.*, encode(m.sha256, \'hex\') AS sha_hex, u.google_sub, u.email
             FROM media m JOIN users u ON u.id = m.user_id WHERE m.original_blob_id = ?',
            [$blobId],
        );
        if ($m === null) {
            return ['blob_id' => $blobId];
        }
        $sources = $this->db->all(
            'SELECT origin, device_name, relative_path, bucket_display_name, owner_package_name, original_filename,
                    mediastore_date_added, mediastore_date_modified, takeout_path, takeout_album, takeout_device_folder, is_primary
             FROM media_sources WHERE media_id = ? ORDER BY created_at',
            [$m['id']],
        );
        return [
            'v' => 1,
            'media_id' => $m['id'],
            'user' => ['id' => $m['user_id'], 'google_sub' => $m['google_sub'], 'email' => $m['email']],
            'sha256' => $m['sha_hex'],
            'mime' => $m['mime'],
            'media_type' => $m['media_type'],
            'is_raw' => $m['is_raw'],
            'size' => $m['size'],
            'taken_at' => $m['taken_at'],
            'taken_at_offset_min' => $m['taken_at_offset_min'],
            'taken_at_source' => $m['taken_at_source'],
            'is_favorite' => $m['is_favorite'],
            'archived_at' => $m['archived_at'],
            'trashed_at' => $m['trashed_at'],
            'latitude' => $m['latitude'],
            'longitude' => $m['longitude'],
            'description' => $m['description'],
            'sources' => $sources,
        ];
    }
}
