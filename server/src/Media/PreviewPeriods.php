<?php

declare(strict_types=1);

namespace Polder\Media;

use Polder\Db\Database;
use Polder\Packs\PackLocator;
use Polder\Storage\Spool;
use Psr\Log\LoggerInterface;

/**
 * Vorschauen folgen dem Aufnahmedatum: Ändert sich taken_at bzw. der Offset (media.extract), gehört
 * die Vorschau in einen anderen Monat (previews.period). Unverpackte Vorschauen werden umgehängt;
 * bereits verpackte aus dem alten Paket gelesen, wieder in den Spool gelegt und für den neuen Monat
 * zum Paketbau eingeplant. Der verwaiste Eintrag im alten Paket fällt beim Zusammenfassen weg.
 */
final class PreviewPeriods
{
    public function __construct(
        private readonly Database $db,
        private readonly Spool $spool,
        private readonly PackLocator $packs,
        private readonly PreviewStore $store,
        private readonly LoggerInterface $log,
    ) {
    }

    /** @return int umgehängte Vorschauen */
    public function follow(string $mediaId): int
    {
        $m = $this->db->one('SELECT id, user_id, taken_at, taken_at_offset_min FROM media WHERE id = ?', [$mediaId]);
        if ($m === null) {
            return 0;
        }
        $userId = (int) $m['user_id'];
        $period = MediaTypes::period((string) $m['taken_at'], $m['taken_at_offset_min'] === null ? null : (int) $m['taken_at_offset_min']);
        $rows = $this->db->all(
            'SELECT p.variant, p.period, p.pack_id, p.pack_index, p.pack_offset, p.pack_length, p.spool_path,
                    b.id AS blob_id, b.box_id, b.storage_key, b.spool_path AS blob_spool_path
             FROM previews p
             LEFT JOIN preview_packs pp ON pp.id = p.pack_id
             LEFT JOIN blobs b ON b.id = pp.blob_id
             WHERE p.media_id = ? AND p.period <> ?',
            [$mediaId, $period],
        );
        $moved = 0;
        foreach ($rows as $p) {
            $variant = (string) $p['variant'];
            if ($p['pack_id'] === null) {
                $moved += $this->db->exec(
                    'UPDATE previews SET period = ? WHERE media_id = ? AND variant = ? AND pack_id IS NULL',
                    [$period, $mediaId, $variant],
                );
                $this->store->schedulePack($userId, $period, $variant);
                continue;
            }
            try {
                $reader = $this->packs->open(['id' => $p['blob_id'], 'box_id' => $p['box_id'], 'storage_key' => $p['storage_key'], 'spool_path' => $p['blob_spool_path']]);
                $entry = $reader->entry((int) $p['pack_index'], (int) $p['pack_offset'], (int) $p['pack_length']);
                unset($reader);
                if ($entry['media_id'] !== $mediaId || $entry['variant'] !== $variant) {
                    throw new \RuntimeException('Paketeintrag gehört zu anderem Medium');
                }
                $final = $this->spool->path('previews', $mediaId . '.' . $variant);
                $tmp = $this->spool->path('tmp', 'repack-' . bin2hex(random_bytes(8)));
                if (file_put_contents($tmp, $entry['data']) === false) {
                    throw new \RuntimeException('Vorschau nicht in den Spool schreibbar');
                }
                Spool::fsyncFile($tmp);
                Spool::moveDurably($tmp, $final);
                $n = $this->db->exec(
                    'UPDATE previews SET period = ?, pack_id = NULL, pack_index = NULL, pack_offset = NULL, pack_length = NULL, spool_path = ?
                     WHERE media_id = ? AND variant = ? AND pack_id = ?',
                    [$period, $final, $mediaId, $variant, $p['pack_id']],
                );
                if ($n === 0) {
                    @unlink($final);
                    continue;
                }
                $moved += $n;
                $this->store->schedulePack($userId, $period, $variant);
            } catch (\Throwable $e) {
                // z. B. Box gerade weg: Vorschau bleibt im Paket des alten Monats (Anzeige funktioniert weiter)
                $this->db->exec('UPDATE previews SET period = ? WHERE media_id = ? AND variant = ?', [$period, $mediaId, $variant]);
                $this->log->warning('Vorschau nicht in den neuen Monat umgepackt', ['media' => $mediaId, 'variant' => $variant, 'error' => $e->getMessage()]);
            }
        }
        return $moved;
    }
}
