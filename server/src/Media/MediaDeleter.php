<?php

declare(strict_types=1);

namespace Polder\Media;

use Polder\Db\Database;
use Polder\Jobs\JobQueue;
use Psr\Log\LoggerInterface;

/**
 * Endgültiges Löschen (Papierkorb leeren, /trash/{id}, trash.purge):
 * Medium samt Herkunft/Verknüpfungen/Vorschau-Zeilen löschen, Original-Blob auf „deleting“
 * setzen und storage.delete einplanen. Vorschauen in Paketen fallen beim nächsten
 * Zusammenfassen weg; ausgeliefert werden sie nicht mehr.
 */
final class MediaDeleter
{
    public function __construct(
        private readonly Database $db,
        private readonly JobQueue $jobs,
        private readonly LoggerInterface $log,
    ) {
    }

    /**
     * @param bool $onlyTrashed nur löschen, wenn das Medium im Papierkorb liegt
     * @return bool true, wenn gelöscht
     */
    public function purge(int $userId, string $mediaId, bool $onlyTrashed = true, string $reason = 'user'): bool
    {
        // Proxy-Videos (LRV, proxy_of) gehören zum Original und werden mit ihm gelöscht: vor dem Löschen merken
        // (die Verknüpfung entfällt mit ihm)
        $proxies = array_map(fn (array $r): string => (string) $r['id'], $this->db->all(
            "SELECT m.id FROM media_links l JOIN media m ON m.id = l.media_id
             WHERE l.kind = 'proxy_of' AND l.related_media_id = ? AND m.user_id = ? AND m.id <> l.related_media_id",
            [$mediaId, $userId],
        ));
        $spoolFiles = [];
        $deleted = $this->db->transaction(function (Database $db) use ($userId, $mediaId, $onlyTrashed, $reason, &$spoolFiles): bool {
            // Dieselbe Sperre wie IngestService::ingest (Nutzer + SHA-256): ein paralleler Upload
            // derselben Datei wird nicht als „exists“ bestätigt und gleich darauf gelöscht.
            // Reihenfolge: erst Sperre, dann Zeilensperre (wie beim Ingest) – sonst Verklemmung.
            $sha = $db->value('SELECT sha256 FROM media WHERE id = ? AND user_id = ?', [$mediaId, $userId]);
            if ($sha === null) {
                return false;
            }
            IngestService::lockSha($db, $userId, (string) $sha);
            $m = $db->one('SELECT id, original_blob_id, trashed_at FROM media WHERE id = ? AND user_id = ? FOR UPDATE', [$mediaId, $userId]);
            if ($m === null || ($onlyTrashed && $m['trashed_at'] === null)) {
                return false;
            }
            foreach ($db->all('SELECT spool_path FROM previews WHERE media_id = ? AND spool_path IS NOT NULL', [$mediaId]) as $p) {
                $spoolFiles[] = (string) $p['spool_path'];
            }
            $db->exec('DELETE FROM media WHERE id = ? AND user_id = ?', [$mediaId, $userId]);
            $blobId = (string) $m['original_blob_id'];
            // Nur löschen, wenn kein anderes Medium denselben Blob nutzt (z. B. nach Wiederherstellung)
            $shared = (bool) $db->value('SELECT EXISTS (SELECT 1 FROM media WHERE original_blob_id = ?)', [$blobId]);
            if (!$shared) {
                $db->exec("UPDATE blobs SET state = 'deleting' WHERE id = ? AND state <> 'deleted'", [$blobId]);
                $this->jobs->enqueue('storage', 'storage.delete', ['blob_id' => $blobId], 'delete:' . $blobId, 0, 80);
            }
            $db->exec(
                'INSERT INTO audit_log (user_id, event, details) VALUES (?, ?, ?::jsonb)',
                [$userId, 'media_purged', ['media_id' => $mediaId, 'blob_id' => $blobId, 'reason' => $reason]],
            );
            return true;
        });
        foreach ($spoolFiles as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        if ($deleted) {
            $this->log->info('Medium endgültig gelöscht', ['user' => $userId, 'media' => $mediaId, 'reason' => $reason]);
            foreach ($proxies as $proxy) {
                // immer mit: ohne Original ist das Proxy-Video wertlos (auch wenn es – etwa nach einzelnem
                // Wiederherstellen durch einen alten Client – nicht im Papierkorb liegt)
                $this->purge($userId, $proxy, false, $reason);
            }
        }
        return $deleted;
    }
}
