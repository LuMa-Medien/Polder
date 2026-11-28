<?php

declare(strict_types=1);

namespace Polder\Files;

use Polder\Crypto\Uuid;
use Polder\Db\Database;
use Polder\Jobs\JobQueue;
use Polder\Storage\DirectBlob;
use Polder\Storage\Spool;
use Polder\Storage\StorageBox;
use Psr\Log\LoggerInterface;

/**
 * Inhalte von Dateien: Deduplizierung je Eigentümer über file_contents (owner_id, sha256) → Blob.
 * Neue Inhalte werden wie Originale im Spool abgelegt (objects/<blob-id>) und laufen durch den
 * bestehenden Speicher-Job (storage.store: LMC1 → Storage Box → Zurücklesen → verified).
 *
 * Ein Blob kann von beliebig vielen Versionen (auch verschiedener Knoten) referenziert werden. Gelöscht
 * wird er erst, wenn keine Version mehr auf ihn zeigt (collect()). Anlegen/Wiederverwenden und
 * Löschen laufen unter derselben Sperre je Eigentümer + SHA-256 (lockSha) – ein gleichzeitiger
 * Dedupe-Upload kann also nie einen Blob erwischen, der gerade gelöscht wird.
 */
final class FileContentStore
{
    public function __construct(
        private readonly Database $db,
        private readonly Spool $spool,
        private readonly JobQueue $jobs,
        private readonly LoggerInterface $log,
        private readonly FilePreviews $previews,
    ) {
    }

    /**
     * Transaktionsweite Sperre je Eigentümer + Inhalt (SHA-256 binär). Vor FileAccess::lockTree nehmen.
     */
    public static function lockSha(Database $db, int $ownerId, string $sha256): void
    {
        $db->exec('SELECT pg_advisory_xact_lock(hashtext(?), hashtext(?))', ['polder-file:' . $ownerId, bin2hex($sha256)]);
    }

    /**
     * Vorhandener, nutzbarer Inhalt (Blob nicht defekt/gelöscht) des Eigentümers oder null. Unter lockSha aufrufen.
     *
     * @return array<string, mixed>|null blob_id, size, blob_state
     */
    public function find(Database $db, int $ownerId, string $sha256): ?array
    {
        $row = $db->one(
            'SELECT c.blob_id, c.size, b.state AS blob_state FROM file_contents c JOIN blobs b ON b.id = c.blob_id
             WHERE c.owner_id = ? AND c.sha256 = ?',
            [$ownerId, Database::bytes($sha256)],
        );
        if ($row === null || in_array($row['blob_state'], ['failed', 'deleting', 'deleted'], true)) {
            return null;
        }
        return $row;
    }

    /**
     * Blob für einen Inhalt liefern (unter lockSha, in einer Transaktion): vorhandenen wiederverwenden,
     * defekten (failed) durch die übergebene Datei ersetzen oder neu anlegen.
     *
     * @param string|DirectBlob $plainPath Klartextdatei im Spool-Dateisystem, oder (Direktmodus) Inhalt, der schon als
     *        Segmente auf der Box liegt: wird als Blob übernommen bzw. bei vorhandenem Inhalt zum Löschen freigegeben
     * @param bool $keepSource Quelle per Hardlink übernehmen (bleibt bestehen; der Aufrufer löscht sie nach dem
     *        Commit). false: verschieben. Ein angelegter Link steht danach in $linked – bricht die
     *        Transaktion ab, muss der Aufrufer ihn entfernen.
     * @return array{blob_id: string, created: bool}
     */
    public function obtain(Database $db, int $ownerId, string $sha256, string|DirectBlob $plainPath, int $size, bool $keepSource, ?string &$linked = null): array
    {
        $row = $db->one(
            'SELECT c.blob_id, b.state AS blob_state FROM file_contents c JOIN blobs b ON b.id = c.blob_id
             WHERE c.owner_id = ? AND c.sha256 = ? FOR UPDATE OF c',
            [$ownerId, Database::bytes($sha256)],
        );
        if ($row !== null && !in_array($row['blob_state'], ['failed', 'deleting', 'deleted'], true)) {
            if ($plainPath instanceof DirectBlob) {
                // Inhalt gibt es schon: die eben geschriebenen Segmente wieder freigeben
                $plainPath->release($db, $this->jobs);
            }
            return ['blob_id' => (string) $row['blob_id'], 'created' => false];
        }
        if ($plainPath instanceof DirectBlob) {
            if ($plainPath->size !== $size) {
                throw new \InvalidArgumentException('Größe passt nicht zum Direkt-Upload');
            }
            $blobId = $plainPath->blobId;
            $plainPath->adopt($db, $ownerId, 'file', $this->jobs, 60);
        } else {
            $blobId = Uuid::v4();
            $target = $this->spool->path('objects', $blobId);
            if ($keepSource) {
                Spool::linkDurably($plainPath, $target);
                $linked = $target;
            } else {
                Spool::moveDurably($plainPath, $target);
            }
            $db->exec(
                "INSERT INTO blobs (id, user_id, storage_key, kind, size_plain, state, spool_path)
                 VALUES (?, ?, ?, 'file', ?, 'spooled', ?)",
                [$blobId, $ownerId, StorageBox::keyFor($blobId), $size, $target],
            );
            $this->jobs->enqueue('storage', 'storage.store', ['blob_id' => $blobId], 'store:' . $blobId, 0, 60);
        }
        if ($row === null) {
            $db->exec(
                'INSERT INTO file_contents (owner_id, sha256, blob_id, size) VALUES (?, ?, ?, ?)',
                [$ownerId, Database::bytes($sha256), $blobId, $size],
            );
        } else {
            // Gesicherte Kopie defekt (bzw. Blob verschwindet gerade): derselbe Inhalt kam erneut →
            // neuen Blob anlegen, alle Versionen umhängen, den alten löschen
            $old = (string) $row['blob_id'];
            $db->exec('UPDATE file_contents SET blob_id = ?, size = ? WHERE owner_id = ? AND sha256 = ?', [$blobId, $size, $ownerId, Database::bytes($sha256)]);
            $db->exec('UPDATE file_versions SET blob_id = ? WHERE blob_id = ?', [$blobId, $old]);
            $this->previews->moveTo($db, $old, $blobId);
            if ($db->exec("UPDATE blobs SET state = 'deleting' WHERE id = ? AND state NOT IN ('deleting', 'deleted')", [$old]) > 0) {
                $this->jobs->enqueue('storage', 'storage.delete', ['blob_id' => $old], 'delete:' . $old, 0, 80);
            }
            $db->exec(
                "INSERT INTO audit_log (user_id, event, details) VALUES (?, 'blob_repaired', ?::jsonb)",
                [$ownerId, ['kind' => 'file', 'old_blob' => $old, 'new_blob' => $blobId]],
            );
        }
        return ['blob_id' => $blobId, 'created' => true];
    }

    /**
     * Blobs löschen, auf die keine Version mehr zeigt (nach endgültigem Löschen, Versionsaufräumen).
     * Nach dem Commit der löschenden Transaktion aufrufen; je Blob eine eigene kurze Transaktion
     * unter lockSha, damit kein gleichzeitiger Dedupe-Upload den Blob wiederverwendet.
     *
     * @param list<string> $blobIds
     * @return int zum Löschen markierte Blobs
     */
    public function collect(array $blobIds): int
    {
        $n = 0;
        foreach (array_values(array_unique($blobIds)) as $blobId) {
            try {
                $n += $this->collectOne($blobId) ? 1 : 0;
            } catch (\Throwable $e) {
                // Der tägliche Lauf (files.cleanup) holt es nach
                $this->log->warning('Datei-Blob nicht aufgeräumt', ['blob' => $blobId, 'error' => $e->getMessage()]);
            }
        }
        return $n;
    }

    private function collectOne(string $blobId): bool
    {
        $content = $this->db->one('SELECT owner_id, sha256 FROM file_contents WHERE blob_id = ?', [$blobId]);
        return $this->db->transaction(function (Database $db) use ($blobId, $content): bool {
            if ($content !== null) {
                self::lockSha($db, (int) $content['owner_id'], (string) $content['sha256']);
            }
            if ((bool) $db->value('SELECT EXISTS (SELECT 1 FROM file_versions WHERE blob_id = ?)', [$blobId])) {
                return false;
            }
            $db->exec('DELETE FROM file_contents WHERE blob_id = ?', [$blobId]);
            // Vorschau gehört zum Inhalt: mit ihm löschen
            $this->previews->discard($db, $blobId);
            $marked = $db->exec(
                "UPDATE blobs SET state = 'deleting' WHERE id = ? AND kind = 'file' AND state NOT IN ('deleting', 'deleted')",
                [$blobId],
            );
            if ($marked === 0) {
                return false;
            }
            $this->jobs->enqueue('storage', 'storage.delete', ['blob_id' => $blobId], 'delete:' . $blobId, 0, 80);
            return true;
        });
    }

    /**
     * Täglicher Lauf: unreferenzierte Inhalte und Datei-Blobs ohne Inhalt/Version (Abbruch, Reparatur)
     * zum Löschen einplanen.
     *
     * @param bool $more true, wenn die Grenze erreicht wurde (weitere Kandidaten möglich)
     * @param-out bool $more
     */
    public function collectUnreferenced(int $limit = 5000, bool &$more = false): int
    {
        $ids = array_column($this->db->all(
            'SELECT c.blob_id FROM file_contents c
             WHERE NOT EXISTS (SELECT 1 FROM file_versions v WHERE v.blob_id = c.blob_id)
             LIMIT ?',
            [$limit],
        ), 'blob_id');
        $orphans = array_column($this->db->all(
            "SELECT b.id FROM blobs b
             WHERE b.kind = 'file' AND b.state NOT IN ('deleting', 'deleted') AND b.created_at < now() - interval '1 hour'
               AND NOT EXISTS (SELECT 1 FROM file_contents c WHERE c.blob_id = b.id)
               AND NOT EXISTS (SELECT 1 FROM file_versions v WHERE v.blob_id = b.id)
             LIMIT ?",
            [$limit],
        ), 'id');
        $more = count($ids) >= $limit || count($orphans) >= $limit;
        $n = $this->collect(array_map('strval', array_merge($ids, $orphans)));
        if ($n > 0) {
            $this->log->info('Unreferenzierte Datei-Inhalte zum Löschen eingeplant', ['count' => $n]);
        }
        return $n;
    }

    /**
     * Metadaten für den verschlüsselten Dateikopf eines Datei-Blobs (Wiederherstellung ohne DB):
     * Eigentümer, SHA-256, Größe und – von der ersten Version, die ihn nutzt – Name, Ordnerpfad, MIME, Herkunft.
     *
     * @return array<string, mixed>
     */
    public static function headerMeta(Database $db, string $blobId): array
    {
        $c = $db->one(
            "SELECT c.owner_id, encode(c.sha256, 'hex') AS sha_hex, c.size, u.google_sub, u.email
             FROM file_contents c JOIN users u ON u.id = c.owner_id WHERE c.blob_id = ?",
            [$blobId],
        );
        if ($c === null) {
            return ['v' => 1, 'kind' => 'file', 'blob_id' => $blobId];
        }
        $n = $db->one(
            "SELECT n.id, n.name, n.mime, n.origin, v.modified_at,
                    (SELECT string_agg(p.name, '/' ORDER BY a.depth DESC) FROM file_ancestors(n.parent_id) a
                     JOIN file_nodes p ON p.id = a.node_id) AS folder
             FROM file_versions v JOIN file_nodes n ON n.id = v.node_id
             WHERE v.blob_id = ? ORDER BY v.created_at LIMIT 1",
            [$blobId],
        );
        return [
            'v' => 1,
            'kind' => 'file',
            'user' => ['id' => $c['owner_id'], 'google_sub' => $c['google_sub'], 'email' => $c['email']],
            'sha256' => $c['sha_hex'],
            'size' => $c['size'],
            'node_id' => $n['id'] ?? null,
            'name' => $n['name'] ?? null,
            'folder' => $n['folder'] ?? null,
            'mime' => $n['mime'] ?? null,
            'origin' => $n['origin'] ?? null,
            'modified_at' => $n['modified_at'] ?? null,
        ];
    }
}
