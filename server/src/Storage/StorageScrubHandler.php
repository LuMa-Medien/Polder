<?php

declare(strict_types=1);

namespace Polder\Storage;

use Polder\I18n\Translator;
use Polder\Crypto\KeyUnavailableException;
use Polder\Db\Database;
use Polder\Jobs\JobHandler;
use Polder\Jobs\JobQueue;
use Polder\Jobs\RetryLater;
use Polder\Notify\Notifier;
use Psr\Log\LoggerInterface;

/**
 * Job „storage.scrub“ (Queue maintenance, wöchentlich): geprüfte Blobs mit dem ältesten
 * last_scrubbed_at vollständig entschlüsseln und vergleichen. Budget je Lauf:
 * max_bytes (Standard 20 GB) bzw. max_files (Standard 2000). Mit blob_ids nur diese Blobs
 * (Wiederholung nach einem vorübergehenden Lesefehler), mit box_ids nur Blobs dieser Boxen.
 *
 * Je Box: Ist eine Box (bzw. ihr Prüf-Mount) nicht erreichbar, werden nur ihre Blobs übersprungen und
 * für diese Box ein Nachholauf in einer Stunde eingeplant; die übrigen Boxen werden geprüft.
 */
final class StorageScrubHandler implements JobHandler
{
    public const DEFAULT_BYTES = 20_000_000_000;
    public const DEFAULT_FILES = 2000;
    public const RECHECK_DELAY = 3600;
    /** Bis zu so vielen Befunden je Lauf eine Meldung je Blob, darüber eine Sammelmeldung. */
    public const ALERTS_PER_BLOB_MAX = 3;

    public function __construct(
        private readonly Database $db,
        private readonly StoragePool $pool,
        private readonly BlobVerifier $verifier,
        private readonly Notifier $notifier,
        private readonly LoggerInterface $log,
        private readonly JobQueue $jobs,
    ) {
    }

    public function handle(array $payload): void
    {
        $maxBytes = (int) ($payload['max_bytes'] ?? self::DEFAULT_BYTES);
        $maxFiles = (int) ($payload['max_files'] ?? self::DEFAULT_FILES);
        $blobIds = null;
        if (isset($payload['blob_ids']) && is_array($payload['blob_ids'])) {
            $blobIds = array_values(array_filter(array_map('strval', $payload['blob_ids']), fn (string $id): bool => \Polder\Crypto\Uuid::isValid($id)));
            if ($blobIds === []) {
                return;
            }
        }
        $boxIds = null;
        if (isset($payload['box_ids']) && is_array($payload['box_ids'])) {
            $boxIds = array_values(array_filter(array_map('intval', $payload['box_ids']), fn (int $id): bool => $this->pool->has($id)));
            if ($boxIds === []) {
                return;
            }
        }
        $reachable = array_filter($boxIds ?? $this->pool->ids(), fn (int $id): bool => $this->reachable($id));
        if ($reachable === []) {
            throw new RetryLater('Storage Box bzw. Prüf-Mount nicht erreichbar', 900);
        }
        $result = $this->run($maxBytes, $maxFiles, $blobIds, false, $boxIds);
        if ($result['skipped_boxes'] !== []) {
            // Nur die ausgefallenen Boxen später nachholen (bzw. die betroffenen Einzelprüfungen)
            $this->jobs->enqueue(
                'maintenance',
                'storage.scrub',
                $blobIds !== null
                    ? ['blob_ids' => $blobIds]
                    : ['box_ids' => $result['skipped_boxes'], 'max_bytes' => $maxBytes, 'max_files' => $maxFiles],
                $blobIds !== null
                    ? 'scrub-recheck-boxes:' . md5(implode(',', $blobIds))
                    : 'scrub-boxes:' . implode(',', $result['skipped_boxes']),
                self::RECHECK_DELAY,
                150,
            );
            $this->log->warning('Scrubbing: Storage Box nicht erreichbar, Nachholauf eingeplant', ['boxes' => $result['skipped_boxes']]);
        }
        $this->log->info('Scrubbing beendet', array_diff_key($result, ['failures' => 1, 'rechecks' => 1]) + [
            'failures' => count($result['failures']), 'rechecks' => count($result['rechecks']),
        ]);
    }

    /**
     * @param list<string>|null $blobIds nur diese Blobs (storage:verify --blob)
     * @param list<int>|null $boxIds nur Blobs dieser Boxen (storage:verify --box)
     * @return array{checked: int, bytes: int, failed: int, failures: list<string>, rechecks: list<string>, skipped_boxes: list<int>}
     */
    public function run(int $maxBytes, int $maxFiles, ?array $blobIds = null, bool $all = false, ?array $boxIds = null): array
    {
        $checked = 0;
        $bytes = 0;
        $failures = [];
        $rechecks = [];
        $down = [];
        try {
            $this->scan($maxBytes, $maxFiles, $blobIds, $all, $boxIds, $checked, $bytes, $failures, $rechecks, $down);
        } finally {
            // auch wenn der Lauf abbricht: bisherige Befunde melden
            $this->alert($failures);
        }
        sort($down);
        return [
            'checked' => $checked, 'bytes' => $bytes, 'failed' => count($failures), 'failures' => array_column($failures, 'id'),
            'rechecks' => $rechecks, 'skipped_boxes' => $down,
        ];
    }

    /**
     * @param list<string>|null $blobIds
     * @param list<int>|null $boxIds
     * @param list<array{id: string, kind: string, error: string}> $failures
     * @param list<string> $rechecks
     * @param list<int> $down Boxen, die in diesem Lauf nicht erreichbar waren (ihre Blobs werden übersprungen)
     */
    private function scan(int $maxBytes, int $maxFiles, ?array $blobIds, bool $all, ?array $boxIds, int &$checked, int &$bytes, array &$failures, array &$rechecks, array &$down): void
    {
        $lastId = '00000000-0000-0000-0000-000000000000';
        while ($checked < $maxFiles && $bytes < $maxBytes) {
            // Blobs ausgefallener Boxen nicht mehr auswählen; mit box_ids nur diese Boxen
            $boxFilter = ' AND (box_id IS NULL OR NOT (box_id = ANY(?::smallint[])))'
                . ($boxIds !== null ? ' AND box_id = ANY(?::smallint[])' : '');
            $boxParams = ['{' . implode(',', $down) . '}'];
            if ($boxIds !== null) {
                $boxParams[] = '{' . implode(',', $boxIds) . '}';
            }
            if ($blobIds !== null) {
                $batch = $this->db->all(
                    "SELECT * FROM blobs WHERE id = ANY(?::uuid[]) AND state IN ('stored', 'verified', 'failed') AND id > ? $boxFilter
                     ORDER BY id LIMIT 100",
                    array_merge(['{' . implode(',', $blobIds) . '}', $lastId], $boxParams),
                );
            } elseif ($all) {
                $batch = $this->db->all(
                    "SELECT * FROM blobs WHERE state = 'verified' AND id > ? $boxFilter ORDER BY id LIMIT 100",
                    array_merge([$lastId], $boxParams),
                );
            } else {
                // rotierend: zuerst nie bzw. am längsten nicht geprüfte (Index blobs_scrub_idx)
                // Blobs mit vorübergehendem Fehler in diesem Lauf nicht sofort erneut prüfen
                $batch = $this->db->all(
                    "SELECT * FROM blobs WHERE state = 'verified' AND (last_scrubbed_at IS NULL OR last_scrubbed_at < now() - interval '1 hour')
                       AND NOT (id = ANY(?::uuid[])) $boxFilter
                     ORDER BY last_scrubbed_at NULLS FIRST, id LIMIT 100",
                    array_merge(['{' . implode(',', $rechecks) . '}'], $boxParams),
                );
            }
            if ($batch === []) {
                break;
            }
            foreach ($batch as $blob) {
                $lastId = (string) $blob['id'];
                $boxId = $blob['box_id'] === null ? null : (int) $blob['box_id'];
                if ($boxId !== null && in_array($boxId, $down, true)) {
                    continue;
                }
                if ($boxId !== null && !$this->reachable($boxId)) {
                    $down[] = $boxId;
                    continue;
                }
                try {
                    $bytes += $this->verifier->verify($blob);
                    $this->verifier->markResult((string) $blob['id'], null);
                } catch (StorageUnavailableException $e) {
                    // nur diese Box ist weg: ihre Blobs überspringen, die anderen weiter prüfen
                    if ($boxId !== null) {
                        $down[] = $boxId;
                    }
                    continue;
                } catch (KeyUnavailableException $e) {
                    // Schlüssel fehlt ≠ Datei defekt: nichts markieren
                    (new IntegrityAlarm($this->notifier, $this->log))->keyUnavailable($e);
                    throw new RetryLater('Hauptschlüssel nicht lesbar', 3600);
                } catch (\Throwable $e) {
                    if ($boxId !== null && !$this->reachable($boxId)) {
                        // Box während der Prüfung weggefallen: kein Befund über die Datei
                        $down[] = $boxId;
                        continue;
                    }
                    $this->handleFailure($blob, $e, $failures, $rechecks);
                }
                $checked++;
                if ($checked >= $maxFiles || $bytes >= $maxBytes) {
                    break;
                }
            }
        }
    }

    /** Box und ihr Prüf-Mount erreichbar? */
    private function reachable(int $boxId): bool
    {
        return $this->pool->isAvailable($boxId) && $this->pool->box($boxId)->isVerifyAvailable();
    }

    /**
     * @param array<string, mixed> $blob
     * @param list<array{id: string, kind: string, error: string}> $failures
     * @param list<string> $rechecks
     */
    private function handleFailure(array $blob, \Throwable $e, array &$failures, array &$rechecks): void
    {
        $blobId = (string) $blob['id'];
        $result = $this->verifier->markResult($blobId, $e);
        if ($result === BlobVerifier::RETRY) {
            // Vorübergehender Lesefehler bei erreichbarer Box: einmal später erneut prüfen
            $rechecks[] = $blobId;
            $this->log->warning('Prüfung: vorübergehender Lesefehler, erneute Prüfung eingeplant', ['blob' => $blobId, 'error' => $e->getMessage()]);
            $this->jobs->enqueue('maintenance', 'storage.scrub', ['blob_ids' => [$blobId]], 'scrub-recheck:' . $blobId, self::RECHECK_DELAY, 150);
            return;
        }
        if ($result !== BlobVerifier::FAILED) {
            return; // inzwischen gelöscht o. Ä.
        }
        $failures[] = ['id' => $blobId, 'kind' => (string) $blob['kind'], 'error' => IntegrityAlarm::errorClass($e)];
        $this->log->critical('Prüfung fehlgeschlagen', ['blob' => $blobId, 'kind' => $blob['kind'], 'error' => $e->getMessage()]);
    }

    /**
     * Befunde eines Laufs melden: wenige einzeln (je Blob entprellt), viele als eine Sammelmeldung –
     * ein Infrastrukturproblem darf keine Flut von Push-Nachrichten und Mails auslösen.
     *
     * @param list<array{id: string, kind: string, error: string}> $failures
     */
    private function alert(array $failures): void
    {
        if ($failures === []) {
            return;
        }
        if (count($failures) <= self::ALERTS_PER_BLOB_MAX) {
            foreach ($failures as $f) {
                $this->notifier->send(
                    Notifier::CRITICAL,
                    Translator::m('notify.scrub_failed.title'),
                    Translator::m('notify.scrub_failed_blob.body', ['blob' => $f['id'], 'kind' => $f['kind'], 'error' => $f['error']]),
                    'scrub-failed:' . $f['id'],
                    86400,
                );
            }
            return;
        }
        $ids = array_column($failures, 'id');
        $this->notifier->send(
            Notifier::CRITICAL,
            Translator::m('notify.scrub_failed.title'),
            Translator::m('notify.scrub_failed_batch.body', ['count' => count($failures), 'examples' => implode(', ', array_slice($ids, 0, 3))]),
            'scrub-failed-batch',
            6 * 3600,
        );
    }
}
