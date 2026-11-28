<?php

declare(strict_types=1);

namespace Polder\Packs;

use Polder\Crypto\KeyRing;
use Polder\Crypto\PackWriter;
use Polder\Crypto\Uuid;
use Polder\Db\Database;
use Polder\Jobs\JobHandler;
use Polder\Jobs\JobQueue;
use Polder\Media\PreviewStore;
use Polder\Storage\Spool;
use Polder\Storage\StorageBox;
use Psr\Log\LoggerInterface;

/**
 * Job „packs.build“ (Queue packs): alle noch nicht verpackten Vorschauen eines
 * (Nutzer, Monat, Variante) in ein neues LMP1-Segment schreiben (höchstens MAX_ENTRIES Einträge bzw.
 * MAX_BYTES). Die Spool-Dateien der Vorschauen bleiben, bis der Paket-Blob „verified“ ist
 * (previews.cleanup räumt dann auf).
 *
 * Bleiben danach unverpackte Vorschauen übrig (Rest über der Grenze oder währenddessen eingetroffen –
 * der eindeutige Job-Schlüssel ist dann noch belegt), wird ein Folgejob mit eigenem Schlüssel eingeplant.
 */
final class PacksBuildHandler implements JobHandler
{
    public const MAX_ENTRIES = 5000;
    /** Obergrenze je Segment (Summe der Vorschauen): LMB1-Download und Neuschreiben bleiben überschaubar. */
    public const MAX_BYTES = 134_217_728;

    public function __construct(
        private readonly Database $db,
        private readonly Spool $spool,
        private readonly KeyRing $keys,
        private readonly JobQueue $jobs,
        private readonly LoggerInterface $log,
    ) {
    }

    public function handle(array $payload): void
    {
        $userId = (int) ($payload['user_id'] ?? 0);
        $period = (string) ($payload['period'] ?? '');
        $variant = (string) ($payload['variant'] ?? '');
        if ($userId <= 0 || !preg_match('/^\d{4}-\d{2}$/', $period) || !in_array($variant, ['thumb', 'large'], true)) {
            throw new \InvalidArgumentException('packs.build: ungültige Nutzlast');
        }
        $previews = $this->db->all(
            'SELECT media_id, spool_path, size FROM previews
             WHERE user_id = ? AND period = ? AND variant = ? AND pack_id IS NULL AND spool_path IS NOT NULL
             ORDER BY created_at, media_id LIMIT ?',
            [$userId, $period, $variant, self::MAX_ENTRIES],
        );
        if ($previews === []) {
            return;
        }
        $bytes = 0;
        foreach ($previews as $i => $p) {
            $bytes += (int) $p['size'];
            if ($bytes > self::MAX_BYTES && $i > 0) {
                $previews = array_slice($previews, 0, $i);
                break;
            }
        }

        $blobId = Uuid::v4();
        $path = $this->spool->path('packs', $blobId);
        $writer = new PackWriter($path, $blobId, $this->keys);
        $placed = [];
        foreach ($previews as $p) {
            $data = @file_get_contents((string) $p['spool_path']);
            if (!is_string($data) || $data === '') {
                $this->log->warning('Vorschau fehlt im Spool, wird neu erzeugt', ['media' => $p['media_id'], 'variant' => $variant]);
                $this->db->exec('DELETE FROM previews WHERE media_id = ? AND variant = ? AND pack_id IS NULL', [$p['media_id'], $variant]);
                $this->jobs->enqueue('media', 'preview.ensure', ['media_id' => $p['media_id']], 'ensure:' . $p['media_id'], 0, 120);
                continue;
            }
            $placed[(string) $p['media_id']] = $writer->add((string) $p['media_id'], $variant, $data);
        }
        if ($placed === []) {
            unset($writer); // löscht die halbe Datei
            $this->scheduleFollowUp($userId, $period, $variant);
            return;
        }
        $size = $writer->finish();
        Spool::fsyncDir(dirname($path));

        try {
            $this->db->transaction(function (Database $db) use ($userId, $period, $variant, $blobId, $path, $size, $placed): void {
                // Segmentnummern je (Nutzer, Monat, Variante) serialisieren
                $db->exec('SELECT pg_advisory_xact_lock(hashtext(?))', ["pack:$userId:$period:$variant"]);
                $segment = (int) $db->value(
                    'SELECT coalesce(max(segment), 0) + 1 FROM preview_packs WHERE user_id = ? AND period = ? AND variant = ?',
                    [$userId, $period, $variant],
                );
                $db->exec(
                    "INSERT INTO blobs (id, user_id, storage_key, kind, size_plain, state, spool_path)
                     VALUES (?, ?, ?, 'pack', ?, 'spooled', ?)",
                    [$blobId, $userId, StorageBox::keyFor($blobId), $size, $path],
                );
                $db->exec(
                    'INSERT INTO preview_packs (id, user_id, period, variant, segment, blob_id, entry_count, size_plain)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [$blobId, $userId, $period, $variant, $segment, $blobId, count($placed), $size],
                );
                foreach ($placed as $mediaId => $pos) {
                    $db->exec(
                        'UPDATE previews SET pack_id = ?, pack_index = ?, pack_offset = ?, pack_length = ?
                         WHERE media_id = ? AND variant = ? AND user_id = ? AND pack_id IS NULL',
                        [$blobId, $pos['index'], $pos['offset'], $pos['length'], $mediaId, $variant, $userId],
                    );
                }
                $this->jobs->enqueue('storage', 'storage.store', ['blob_id' => $blobId], 'store:' . $blobId, 0, 60);
            });
        } catch (\Throwable $e) {
            @unlink($path);
            throw $e;
        }
        $this->log->info('Vorschau-Paket gebaut', ['user' => $userId, 'period' => $period, 'variant' => $variant, 'pack' => $blobId, 'entries' => count($placed)]);
        $this->scheduleFollowUp($userId, $period, $variant);
    }

    /** Noch unverpackte Vorschauen dieser Gruppe? Dann Folgejob (eigener Schlüssel, der eigene ist noch belegt). */
    private function scheduleFollowUp(int $userId, string $period, string $variant): void
    {
        $left = $this->db->one(
            'SELECT count(*) AS n, coalesce(sum(size), 0) AS bytes FROM previews
             WHERE user_id = ? AND period = ? AND variant = ? AND pack_id IS NULL AND spool_path IS NOT NULL',
            [$userId, $period, $variant],
        );
        $n = (int) ($left['n'] ?? 0);
        if ($n === 0) {
            return;
        }
        // Volles Segment sofort, sonst mit der üblichen Sammelverzögerung
        $full = $n >= self::MAX_ENTRIES || (int) ($left['bytes'] ?? 0) >= self::MAX_BYTES;
        $payload = ['user_id' => $userId, 'period' => $period, 'variant' => $variant];
        $delay = $full ? 0 : PreviewStore::PACK_DELAY;
        // Der laufende Job belegt einen der beiden Schlüssel; einer ist immer frei oder wartet bereits
        if ($this->jobs->enqueue('packs', 'packs.build', $payload, "packs.build:$userId:$period:$variant", $delay, 100) === null) {
            $this->jobs->enqueue('packs', 'packs.build', $payload, "packs.build-next:$userId:$period:$variant", $delay, 100);
        }
    }
}
