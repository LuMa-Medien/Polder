<?php

declare(strict_types=1);

namespace Polder\Packs;

use Polder\Crypto\KeyRing;
use Polder\Crypto\PackWriter;
use Polder\Crypto\Uuid;
use Polder\Db\Database;
use Polder\Jobs\JobHandler;
use Polder\Jobs\JobQueue;
use Polder\Jobs\RetryLater;
use Polder\Storage\Spool;
use Polder\Storage\StorageBox;
use Polder\Storage\StorageUnavailableException;
use Psr\Log\LoggerInterface;

/**
 * Job „packs.compact“ (Queue packs, nächtlich): kleine Segmente eines Monats und einer Variante
 * zu einem neuen Paket zusammenfassen (höchstens PacksBuildHandler::MAX_ENTRIES/MAX_BYTES) und
 * Segmente mit Einträgen endgültig gelöschter Medien neu schreiben – auch wenn es das einzige ist.
 * Fehler einer Gruppe werden protokolliert, die übrigen Gruppen laufen weiter.
 *
 * Ablauf (robust gegen Abbruch):
 *  1. Neues Paket mit allen noch existierenden Vorschauen schreiben, Blob „spooled“ anlegen,
 *     Vorhaben in system_state („compact:<blob>“) merken, storage.store einplanen.
 *  2. Erst wenn der neue Blob „verified“ ist: preview_packs-Zeile anlegen, Vorschauen umhängen,
 *     alte Segmente „superseded“, deren Blobs löschen (storage.delete).
 * Schritt 2 läuft bei jedem Aufruf für alle offenen Vorhaben; bis dahin bleiben die alten
 * Pakete unverändert in Gebrauch.
 */
final class PacksCompactHandler implements JobHandler
{
    private const STATE_PREFIX = 'compact:';

    public function __construct(
        private readonly Database $db,
        private readonly Spool $spool,
        private readonly KeyRing $keys,
        private readonly JobQueue $jobs,
        private readonly PackLocator $locator,
        private readonly LoggerInterface $log,
    ) {
    }

    public function handle(array $payload): void
    {
        $pending = $this->finalizePending();
        if (!empty($payload['finalize_only'])) {
            if ($pending > 0) {
                throw new RetryLater('Neue Pakete noch nicht geprüft', 600);
            }
            return;
        }
        $packs = $this->db->all(
            "SELECT pp.id, pp.user_id, pp.period, pp.variant, pp.segment, pp.entry_count,
                    b.id AS blob_id, b.box_id, b.storage_key, b.spool_path, b.state AS blob_state,
                    coalesce(l.n, 0) AS live, coalesce(l.bytes, 0) AS live_bytes
             FROM preview_packs pp
             JOIN blobs b ON b.id = pp.blob_id
             LEFT JOIN LATERAL (SELECT count(*) AS n, sum(p.pack_length) AS bytes FROM previews p WHERE p.pack_id = pp.id) l ON true
             WHERE pp.state = 'active'
             ORDER BY pp.user_id, pp.period, pp.variant, pp.segment",
        );
        $groups = [];
        foreach ($packs as $p) {
            $groups[$p['user_id'] . '|' . $p['period'] . '|' . $p['variant']][] = $p;
        }
        $started = 0;
        foreach ($groups as $segments) {
            $first = $segments[0];
            $userId = (int) $first['user_id'];
            $period = (string) $first['period'];
            $variant = (string) $first['variant'];
            if ($this->hasPending($userId, $period, $variant)) {
                continue;
            }
            try {
                $started += $this->compactSegments($userId, $period, $variant, $segments);
            } catch (StorageUnavailableException $e) {
                throw new RetryLater('Storage Box nicht erreichbar', 600);
            } catch (\Throwable $e) {
                // Eine defekte Gruppe darf die übrigen nicht blockieren
                $this->log->error('Zusammenfassen einer Gruppe fehlgeschlagen', [
                    'user' => $userId, 'period' => $period, 'variant' => $variant, 'error' => $e->getMessage(),
                ]);
            }
        }
        if ($started > 0) {
            $this->jobs->enqueue('packs', 'packs.compact', ['finalize_only' => true], 'packs.compact.finalize', 900, 150);
        }
    }

    /**
     * Auswahl je Gruppe: leere Segmente sofort ablösen; Segmente mit gelöschten Einträgen (Datenschutz:
     * Vorschauen endgültig gelöschter Medien sollen nicht auf der Box bleiben) oder kleine Segmente
     * zusammenfassen – höchstens bis MAX_ENTRIES / MAX_BYTES je neuem Paket. Volle Segmente bleiben.
     *
     * @param list<array<string, mixed>> $segments aktive Segmente einer Gruppe (nach Segmentnummer)
     * @return int 1, wenn ein neues Paket geschrieben wurde
     */
    private function compactSegments(int $userId, string $period, string $variant, array $segments): int
    {
        foreach ($segments as $seg) {
            if ($seg['blob_state'] !== 'verified') {
                return 0; // erst wenn alles gesichert ist
            }
        }
        $empty = [];
        $candidates = [];
        foreach ($segments as $seg) {
            $live = (int) $seg['live'];
            $stale = (int) $seg['entry_count'] > $live;
            $small = $live < intdiv(PacksBuildHandler::MAX_ENTRIES, 2) && (int) $seg['live_bytes'] < intdiv(PacksBuildHandler::MAX_BYTES, 2);
            if ($live === 0) {
                $empty[] = (string) $seg['id'];
            } elseif ($stale || $small) {
                $candidates[] = $seg + ['stale' => $stale];
            }
        }
        if ($empty !== []) {
            $this->retire($empty);
        }
        $selected = [];
        $n = 0;
        $bytes = 0;
        foreach ($candidates as $c) {
            if ($selected !== [] && ($n + (int) $c['live'] > PacksBuildHandler::MAX_ENTRIES || $bytes + (int) $c['live_bytes'] > PacksBuildHandler::MAX_BYTES)) {
                continue;
            }
            $selected[] = $c;
            $n += (int) $c['live'];
            $bytes += (int) $c['live_bytes'];
        }
        if (count($selected) < 2 && !($selected !== [] && $selected[0]['stale'])) {
            return 0;
        }
        return $this->compactGroup($userId, $period, $variant, $selected);
    }

    /**
     * Schritt 1 für ausgewählte Segmente einer Gruppe.
     *
     * @param list<array<string, mixed>> $old Segmente (id, blob_id, box_id, storage_key, spool_path)
     * @return int 1, wenn ein neues Paket geschrieben wurde
     */
    private function compactGroup(int $userId, string $period, string $variant, array $old): int
    {
        $oldIds = array_map(fn (array $r): string => (string) $r['id'], $old);
        $entries = $this->db->all(
            'SELECT p.media_id, p.pack_id, p.pack_index, p.pack_offset, p.pack_length
             FROM previews p JOIN media m ON m.id = p.media_id
             WHERE p.user_id = ? AND p.variant = ? AND p.pack_id = ANY(?::uuid[])
             ORDER BY m.taken_at, p.media_id',
            [$userId, $variant, '{' . implode(',', $oldIds) . '}'],
        );
        $blobId = Uuid::v4();
        $path = $this->spool->path('packs', $blobId);
        $writer = new PackWriter($path, $blobId, $this->keys);
        $readers = [];
        $placed = [];
        $used = array_flip(array_map('strval', array_column($entries, 'pack_id')));
        foreach ($old as $o) {
            if (isset($used[(string) $o['id']])) {
                $readers[(string) $o['id']] = $this->locator->open(['id' => $o['blob_id'], 'box_id' => $o['box_id'], 'storage_key' => $o['storage_key'], 'spool_path' => $o['spool_path']]);
            }
        }
        foreach ($entries as $e) {
            $entry = $readers[(string) $e['pack_id']]->entry((int) $e['pack_index'], (int) $e['pack_offset'], (int) $e['pack_length']);
            if ($entry['media_id'] !== (string) $e['media_id']) {
                throw new \RuntimeException('Paketeintrag passt nicht zum Index');
            }
            $placed[] = ['m' => $entry['media_id'], 'from' => (string) $e['pack_id']] + $writer->add($entry['media_id'], $variant, $entry['data']);
        }
        unset($readers);
        if ($placed === []) {
            // Alle Medien gelöscht: alte Segmente einfach entfernen
            unset($writer);
            $this->retire($oldIds);
            return 0;
        }
        $size = $writer->finish();
        Spool::fsyncDir(dirname($path));
        try {
            $this->db->transaction(function (Database $db) use ($blobId, $userId, $period, $variant, $path, $size, $oldIds, $placed): void {
                $db->exec(
                    "INSERT INTO blobs (id, user_id, storage_key, kind, size_plain, state, spool_path)
                     VALUES (?, ?, ?, 'pack', ?, 'spooled', ?)",
                    [$blobId, $userId, StorageBox::keyFor($blobId), $size, $path],
                );
                $db->exec(
                    'INSERT INTO system_state (key, value) VALUES (?, ?::jsonb)',
                    [self::STATE_PREFIX . $blobId, [
                        'user_id' => $userId, 'period' => $period, 'variant' => $variant, 'size' => $size,
                        'old' => $oldIds, 'entries' => $placed,
                    ]],
                );
                $this->jobs->enqueue('storage', 'storage.store', ['blob_id' => $blobId], 'store:' . $blobId, 0, 70);
            });
        } catch (\Throwable $e) {
            @unlink($path);
            throw $e;
        }
        $this->log->info('Pakete werden zusammengefasst', ['user' => $userId, 'period' => $period, 'variant' => $variant, 'segments' => count($oldIds), 'entries' => count($placed)]);
        return 1;
    }

    /** Schritt 2 für alle offenen Vorhaben. @return int noch offene Vorhaben */
    public function finalizePending(): int
    {
        $open = 0;
        foreach ($this->db->all("SELECT key, value FROM system_state WHERE key LIKE 'compact:%' ORDER BY updated_at") as $row) {
            $blobId = substr((string) $row['key'], strlen(self::STATE_PREFIX));
            $plan = json_decode((string) $row['value'], true);
            $blob = $this->db->one('SELECT state FROM blobs WHERE id = ?', [$blobId]);
            if (!is_array($plan) || $blob === null || in_array($blob['state'], ['failed', 'deleting', 'deleted'], true)) {
                // Neues Paket unbrauchbar: verwerfen, alte bleiben aktiv
                $this->db->transaction(function (Database $db) use ($blobId, $blob, $row): void {
                    if ($blob !== null && !in_array($blob['state'], ['deleting', 'deleted'], true)) {
                        $db->exec("UPDATE blobs SET state = 'deleting' WHERE id = ?", [$blobId]);
                        $this->jobs->enqueue('storage', 'storage.delete', ['blob_id' => $blobId], 'delete:' . $blobId, 0, 80);
                    }
                    $db->exec('DELETE FROM system_state WHERE key = ?', [$row['key']]);
                });
                $this->log->warning('Zusammenfassen verworfen', ['pack' => $blobId]);
                continue;
            }
            if ($blob['state'] !== 'verified') {
                // Noch nicht gesichert; falls der Speicher-Job verloren ging, erneut einplanen
                $this->jobs->enqueue('storage', 'storage.store', ['blob_id' => $blobId], 'store:' . $blobId, 0, 70);
                $open++;
                continue;
            }
            $this->activate($blobId, $plan, (string) $row['key']);
        }
        return $open;
    }

    /** @param array<string, mixed> $plan */
    private function activate(string $blobId, array $plan, string $stateKey): void
    {
        $userId = (int) $plan['user_id'];
        $period = (string) $plan['period'];
        $variant = (string) $plan['variant'];
        /** @var list<string> $oldIds */
        $oldIds = array_values(array_map('strval', (array) $plan['old']));
        $this->db->transaction(function (Database $db) use ($blobId, $plan, $userId, $period, $variant, $stateKey): void {
            $db->exec('SELECT pg_advisory_xact_lock(hashtext(?))', ["pack:$userId:$period:$variant"]);
            $segment = (int) $db->value(
                'SELECT coalesce(max(segment), 0) + 1 FROM preview_packs WHERE user_id = ? AND period = ? AND variant = ?',
                [$userId, $period, $variant],
            );
            $entries = (array) $plan['entries'];
            $db->exec(
                'INSERT INTO preview_packs (id, user_id, period, variant, segment, blob_id, entry_count, size_plain)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT (id) DO NOTHING',
                [$blobId, $userId, $period, $variant, $segment, $blobId, count($entries), (int) $plan['size']],
            );
            foreach ($entries as $e) {
                // Nur umhängen, was noch im alten Paket steht (inzwischen gelöschte Medien fallen weg)
                $db->exec(
                    'UPDATE previews SET pack_id = ?, pack_index = ?, pack_offset = ?, pack_length = ?
                     WHERE media_id = ? AND variant = ? AND user_id = ? AND pack_id = ?',
                    [$blobId, (int) $e['index'], (int) $e['offset'], (int) $e['length'], (string) $e['m'], $variant, $userId, (string) $e['from']],
                );
            }
            $db->exec('DELETE FROM system_state WHERE key = ?', [$stateKey]);
        });
        $this->retire($oldIds);
        $this->log->info('Pakete zusammengefasst', ['pack' => $blobId, 'superseded' => count($oldIds)]);
    }

    /**
     * Alte Segmente ablösen. Ein Segment, auf das noch Vorschauen zeigen (neu hinzugekommen,
     * nicht Teil des Vorhabens), bleibt aktiv.
     *
     * @param list<string> $packIds
     */
    private function retire(array $packIds): void
    {
        foreach ($packIds as $packId) {
            $this->db->transaction(function (Database $db) use ($packId): void {
                $inUse = (bool) $db->value('SELECT EXISTS (SELECT 1 FROM previews WHERE pack_id = ?)', [$packId]);
                if ($inUse) {
                    return;
                }
                $blobId = $db->value("UPDATE preview_packs SET state = 'superseded' WHERE id = ? AND state = 'active' RETURNING blob_id", [$packId]);
                if ($blobId === null) {
                    return;
                }
                $db->exec("UPDATE blobs SET state = 'deleting' WHERE id = ? AND state NOT IN ('deleting', 'deleted')", [$blobId]);
                $this->jobs->enqueue('storage', 'storage.delete', ['blob_id' => (string) $blobId], 'delete:' . $blobId, 0, 80);
            });
        }
    }

    private function hasPending(int $userId, string $period, string $variant): bool
    {
        return (bool) $this->db->value(
            "SELECT EXISTS (SELECT 1 FROM system_state WHERE key LIKE 'compact:%'
                AND (value->>'user_id')::bigint = ? AND value->>'period' = ? AND value->>'variant' = ?)",
            [$userId, $period, $variant],
        );
    }
}
