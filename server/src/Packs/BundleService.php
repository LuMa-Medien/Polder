<?php

declare(strict_types=1);

namespace Polder\Packs;

use Polder\I18n\Translator;
use Polder\Crypto\Uuid;
use Polder\Db\Database;
use Polder\Http\ApiException;
use Polder\Http\Time;
use Polder\Crypto\PackFormat;
use Polder\Storage\IntegrityAlarm;

/**
 * Paketliste und LMB1-Download (entschlüsselt, nur Einträge, deren Vorschau-Zeile noch
 * auf dieses Paket zeigt und deren Medium existiert).
 */
final class BundleService
{
    public const MAGIC = 'LMB1';

    public function __construct(
        private readonly Database $db,
        private readonly PackLocator $locator,
        private readonly IntegrityAlarm $alarm,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(int $userId, string $variant): array
    {
        // Anzahl und Größe beziehen sich auf den LMB1-Download (nur noch vorhandene Medien)
        $rows = $this->db->all(
            // je Paket über den Index previews(pack_id) statt Seq Scan über alle Vorschauen
            "SELECT pp.id, pp.period, pp.variant, pp.segment, pp.created_at, l.entries, l.bytes
             FROM preview_packs pp
             CROSS JOIN LATERAL (
                SELECT count(*) AS entries, coalesce(sum(p.pack_length - 12), 0) AS bytes
                FROM previews p WHERE p.pack_id = pp.id AND p.user_id = pp.user_id
             ) l
             WHERE pp.user_id = ? AND pp.variant = ? AND pp.state = 'active' AND l.entries > 0
             ORDER BY pp.period DESC, pp.segment",
            [$userId, $variant],
        );
        return array_map(fn (array $p): array => [
            'id' => (string) $p['id'],
            'period' => (string) $p['period'],
            'variant' => (string) $p['variant'],
            'segment' => (int) $p['segment'],
            'entryCount' => (int) $p['entries'],
            'size' => strlen(self::MAGIC) + (int) $p['bytes'],
            'createdAt' => Time::iso($p['created_at']),
        ], $rows);
    }

    /**
     * Öffnet das Paket (Fehler wie „Box nicht erreichbar“ vor dem Senden) und liefert
     * Eintragsanzahl, Gesamtlänge und eine Generator-Fabrik für den LMB1-Strom.
     *
     * @return array{count: int, length: int, stream: \Closure(): \Generator<int, string>}
     */
    public function open(int $userId, string $packId): array
    {
        $pack = $this->db->one(
            'SELECT pp.id, b.id AS blob_id, b.box_id, b.storage_key, b.spool_path, b.state
             FROM preview_packs pp JOIN blobs b ON b.id = pp.blob_id
             WHERE pp.id = ? AND pp.user_id = ?',
            [$packId, $userId],
        );
        if ($pack === null || in_array($pack['state'], ['deleting', 'deleted'], true)) {
            throw ApiException::notFound();
        }
        $entries = $this->db->all(
            'SELECT p.media_id, p.variant, p.pack_index, p.pack_offset, p.pack_length
             FROM previews p JOIN media m ON m.id = p.media_id AND m.user_id = p.user_id
             WHERE p.pack_id = ? AND p.user_id = ?
             ORDER BY p.pack_index',
            [$packId, $userId],
        );
        $reader = $entries === [] ? null : $this->locator->open(['id' => $pack['blob_id'], 'box_id' => $pack['box_id'], 'storage_key' => $pack['storage_key'], 'spool_path' => $pack['spool_path']]);
        // LMB1-Datensatz = Chiffrat − Tag (16) − Kopf (17) + Medien-ID (16) + Variante (1) + Länge (4)
        $length = strlen(self::MAGIC);
        foreach ($entries as $e) {
            $length += (int) $e['pack_length'] - 12;
        }
        $alarm = $this->alarm;
        $blobId = (string) $pack['blob_id'];
        $stream = static function () use ($reader, $entries, $alarm, $blobId): \Generator {
            yield self::MAGIC;
            if ($reader === null) {
                return;
            }
            $buffer = '';
            foreach ($entries as $e) {
                $entry = $reader->entry((int) $e['pack_index'], (int) $e['pack_offset'], (int) $e['pack_length']);
                if ($entry['media_id'] !== (string) $e['media_id']) {
                    $alarm->raise($blobId, Translator::m('notify.blob_mismatch.title'),
                        Translator::m('notify.blob_mismatch_entry_aborted.body', ['blob' => $blobId, 'index' => (int) $e['pack_index']]),
                        ['media' => $e['media_id'], 'entry_media' => $entry['media_id']], 'blob-mismatch');
                    throw new \RuntimeException('Paketeintrag gehört zu anderem Medium');
                }
                $buffer .= Uuid::toBytes($entry['media_id']) . chr(PackFormat::VARIANTS[$entry['variant']] ?? 0)
                    . pack('N', strlen($entry['data'])) . $entry['data'];
                if (strlen($buffer) >= 262144) {
                    yield $buffer;
                    $buffer = '';
                }
            }
            if ($buffer !== '') {
                yield $buffer;
            }
        };
        return ['count' => count($entries), 'length' => $length, 'stream' => $stream];
    }
}
