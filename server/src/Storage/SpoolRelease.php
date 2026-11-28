<?php

declare(strict_types=1);

namespace Polder\Storage;

use Polder\Db\Database;
use Polder\Media\MediaTypes;
use Psr\Log\LoggerInterface;

/**
 * Spool-Kopie eines bereits gesicherten Takeout-Originals kurz behalten, solange Metadaten oder Vorschauen
 * noch fehlen: sonst müssten media.extract und preview.ensure die Datei jeweils vollständig von der
 * Storage Box entschlüsseln (Takeout-Import: 150 GB × 2 zusätzlich über SMB).
 *
 * Gehalten wird nur, wenn im Spool genug Platz ist (über der Warnschwelle). Freigegeben wird, sobald
 * die Arbeit erledigt ist (Handler rufen releaseForMedia), spätestens nach MAX_HOLD Sekunden
 * (maintenance.cleanup) oder wenn der Spool knapp wird.
 */
final class SpoolRelease
{
    public const MAX_HOLD = 7200;

    public function __construct(
        private readonly Database $db,
        private readonly Spool $spool,
        private readonly LoggerInterface $log,
    ) {
    }

    /** Spool-Kopie dieses (gerade geprüften) Blobs behalten? */
    public function shouldHold(string $blobId): bool
    {
        if ($this->spool->isLow()) {
            return false;
        }
        $m = $this->db->one(
            // nur Takeout-Importe: dort erzeugt der Server Metadaten und Vorschauen sofort selbst;
            // Handy-Uploads liefern Vorschauen selbst, ihr Spool wird wie bisher gleich freigegeben
            "SELECT m.id, m.metadata_extracted, m.file_ext, m.mime FROM media m JOIN blobs b ON b.id = m.original_blob_id
             WHERE b.id = ? AND b.kind = 'original'
               AND EXISTS (SELECT 1 FROM media_sources s WHERE s.media_id = m.id AND s.is_primary AND s.origin = 'google_takeout')
             LIMIT 1",
            [$blobId],
        );
        return $m !== null && $this->workPending($m);
    }

    /**
     * Nach media.extract / preview.ensure: Spool-Kopie freigeben, wenn nichts mehr fehlt.
     * $previewsDone: preview.ensure hat es versucht – fehlende Vorschauen nicht mehr abwarten.
     */
    public function releaseForMedia(string $mediaId, bool $previewsDone = false): bool
    {
        $m = $this->db->one(
            "SELECT m.id, m.metadata_extracted, m.file_ext, m.mime, m.original_blob_id FROM media m
             JOIN blobs b ON b.id = m.original_blob_id
             WHERE m.id = ? AND b.state = 'verified' AND b.spool_path IS NOT NULL",
            [$mediaId],
        );
        if ($m === null || ($previewsDone ? !$m['metadata_extracted'] : $this->workPending($m))) {
            return false;
        }
        return $this->release((string) $m['original_blob_id']);
    }

    /** Spool-Kopie eines geprüften Blobs löschen (nur im Zustand „verified“). */
    public function release(string $blobId): bool
    {
        $path = $this->db->value(
            "UPDATE blobs b SET spool_path = NULL FROM (SELECT id, spool_path FROM blobs WHERE id = ? FOR UPDATE) old
             WHERE b.id = old.id AND b.state = 'verified' AND b.spool_path IS NOT NULL
             RETURNING old.spool_path",
            [$blobId],
        );
        if (!is_string($path) || $path === '') {
            return false;
        }
        if (is_file($path)) {
            @unlink($path);
        }
        return true;
    }

    /**
     * Gehaltene Spool-Kopien freigeben: älter als $maxAge Sekunden oder – bei knappem Spool – alle.
     *
     * @return int freigegebene Dateien
     */
    public function releaseExpired(int $maxAge = self::MAX_HOLD): int
    {
        $all = $this->spool->isLow();
        $ids = array_column($this->db->all(
            "SELECT id FROM blobs WHERE kind = 'original' AND state = 'verified' AND spool_path IS NOT NULL
               AND (? OR verified_at < now() - make_interval(secs => ?))
             LIMIT 5000",
            [$all, $maxAge],
        ), 'id');
        $n = 0;
        foreach ($ids as $id) {
            $n += $this->release((string) $id) ? 1 : 0;
        }
        if ($n > 0) {
            $this->log->info('Gehaltene Spool-Kopien freigegeben', ['count' => $n, 'spool_low' => $all]);
        }
        return $n;
    }

    /** @param array<string, mixed> $media braucht id, metadata_extracted, file_ext, mime */
    private function workPending(array $media): bool
    {
        if (!$media['metadata_extracted']) {
            return true;
        }
        $have = array_column($this->db->all('SELECT variant FROM previews WHERE media_id = ?', [$media['id']]), 'variant');
        return array_diff(MediaTypes::neededPreviewVariants((string) $media['file_ext'], (string) $media['mime']), $have) !== [];
    }
}
