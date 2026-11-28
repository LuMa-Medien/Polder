<?php

declare(strict_types=1);

namespace Polder\Files;

use Polder\Crypto\Uuid;
use Polder\Db\Database;
use Polder\Jobs\JobQueue;
use Polder\Storage\DirectBlob;
use Polder\Storage\Spool;
use Polder\Storage\StorageException;
use Psr\Log\LoggerInterface;

/**
 * Dateien serverseitig übernehmen (Takeout-Import: „Google Drive/…“, „Google Takeout/<Produkt>.tar.xz“).
 *
 * Gleicher Weg wie ein Upload: Deduplizierung je Eigentümer (file_contents), Blob im Spool, Speicher-Job
 * (Spool → LMC1 auf der Storage Box → Zurücklesen → verified), Knoten und Version, Änderungsprotokoll.
 * Keine Zugriffsprüfung (Server-Dienst, handelt für den Eigentümer); kein Spool-Schutz – den regelt der
 * Aufrufer (Import in Portionen, siehe SpoolGuard).
 *
 * Fehler: \InvalidArgumentException (ungültige Argumente), Polder\Http\ApiException (ungültiger Name im
 * Pfad → 422 validation_failed; Pfadteil ist eine Datei bzw. Datei ist ein Ordner → 409 name_exists),
 * Polder\Storage\StorageException (Datei nicht übernehmbar, SHA-256 passt nicht). Alle sind \RuntimeException
 * bzw. \LogicException; bei jedem Fehler bleibt die Datei unter $tmpPath unverändert liegen.
 */
final class FileImportService
{
    private const COPY_BLOCK = 4_194_304;

    public function __construct(
        private readonly Database $db,
        private readonly FileService $files,
        private readonly FileContentStore $contents,
        private readonly Spool $spool,
        private readonly LoggerInterface $log,
        private readonly JobQueue $jobs,
    ) {
    }

    /**
     * Eine Datei unter einem Pfad relativ zur Wurzel des Eigentümers ablegen.
     *
     * - Fehlende Ordner werden angelegt ($relativePath z. B. „Google Drive/Belege/2023/Rechnung.pdf“;
     *   Groß-/Kleinschreibung vorhandener Ordner wird übernommen, Namen werden NFC-normalisiert).
     * - Gleicher Pfad + gleicher Inhalt → nichts Neues (outcome „unchanged“, z. B. bei Wiederaufnahme);
     *   gleicher Pfad + anderer Inhalt → neue Version („version“); sonst neue Datei („created“).
     * - Inhalt dedupliziert je Eigentümer: gibt es ihn schon (auch an anderer Stelle), wird nichts gespeichert.
     * - Die Datei unter $tmpPath wird übernommen: in den Spool verschoben, wenn sie auf derselben
     *   Partition liegt, sonst kopiert (dabei wird der SHA-256 geprüft) und danach gelöscht. Nach
     *   erfolgreicher Rückkehr existiert $tmpPath nicht mehr; bei einer Ausnahme bleibt sie unverändert.
     *   Beim Verschieben wird der SHA-256 nicht erneut gelesen – $sha256Hex muss aus genau dieser Datei stammen.
     * - Änderungszeit $modifiedAt (z. B. aus dem ZIP-Eintrag) wird zur Änderungszeit der Datei/Version.
     * - Direktmodus: $tmpPath ist ein DirectBlob (Inhalt liegt schon als Segmente auf der Box, EntryCopy::toDirect);
     *   er wird als Blob übernommen bzw. bei vorhandenem Inhalt zum Löschen freigegeben. $sha256Hex stammt dann aus
     *   dem Lesen des Eintrags.
     *
     * @param string $origin upload | web | android_backup | sync | google_drive | google_takeout (auch für neue Ordner)
     * @param string|null $mimeType null → aus der Dateiendung
     * @return array<string, mixed> Zeile aus file_nodes (id, owner_id, parent_id, name, kind, current_version_id,
     *         size, mime, modified_at, origin, …) plus „outcome“: created | version | unchanged
     */
    public function importFile(
        int $ownerId,
        string $relativePath,
        string|DirectBlob $tmpPath,
        string $sha256Hex,
        int $size,
        \DateTimeImmutable $modifiedAt,
        string $origin,
        ?string $mimeType = null,
    ): array {
        if (!in_array($origin, FileService::ORIGINS, true)) {
            throw new \InvalidArgumentException("Unbekannte Herkunft: $origin");
        }
        if (!preg_match('/^[0-9a-fA-F]{64}$/', $sha256Hex) || $size < 0) {
            throw new \InvalidArgumentException('SHA-256 (hex) oder Größe ungültig');
        }
        if ($tmpPath instanceof DirectBlob) {
            if ($tmpPath->size !== $size) {
                throw new \InvalidArgumentException('Größe passt nicht zum Direkt-Upload');
            }
        } else {
            clearstatcache(true, $tmpPath);
            if (!is_file($tmpPath) || (int) filesize($tmpPath) !== $size) {
                throw new \InvalidArgumentException('Datei fehlt oder Größe passt nicht: ' . basename($tmpPath));
            }
        }
        $names = FileNames::splitPath($relativePath);
        $name = array_pop($names);
        if ($name === null) {
            throw new \InvalidArgumentException('Pfad ohne Dateinamen');
        }
        $sha = (string) hex2bin(strtolower($sha256Hex));
        $place = [
            'owner_id' => $ownerId,
            'parent_id' => $this->files->ensureOwnerPath($ownerId, $names, $origin),
            'name' => $name,
            'blob_id' => null,
            'sha256' => $sha,
            'size' => $size,
            'modified_at' => $modifiedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP'),
            'mime' => $mimeType,
            'origin' => $origin,
            'on_conflict' => 'version',
            'base_version_id' => null,
            'actor' => null,
            'session_id' => null,
            'device_name' => null,
        ];

        // Inhalt schon vorhanden? Dann nichts übertragen.
        $placed = $this->db->transaction(function (Database $db) use ($ownerId, $sha, $place, $tmpPath): ?array {
            FileContentStore::lockSha($db, $ownerId, $sha);
            $content = $this->contents->find($db, $ownerId, $sha);
            if ($content === null) {
                return null;
            }
            if ($tmpPath instanceof DirectBlob) {
                $tmpPath->release($db, $this->jobs);
            }
            return $this->files->placeFile($db, ['blob_id' => (string) $content['blob_id']] + $place);
        });
        if ($placed !== null) {
            if (is_string($tmpPath)) {
                @unlink($tmpPath);
            }
            return $this->row($placed);
        }
        if ($tmpPath instanceof DirectBlob) {
            $placed = $this->db->transaction(function (Database $db) use ($ownerId, $sha, $size, $tmpPath, $place): array {
                FileContentStore::lockSha($db, $ownerId, $sha);
                $blobId = $this->contents->obtain($db, $ownerId, $sha, $tmpPath, $size, false)['blob_id'];
                return $this->files->placeFile($db, ['blob_id' => $blobId] + $place);
            });
            return $this->row($placed);
        }

        // In den Spool übernehmen (verschieben oder kopieren), dann wie ein Upload einordnen
        $spoolPath = $this->spool->path('tmp', 'import-' . Uuid::v4());
        // Nur auf derselben Partition verschieben (PHPs rename() kopiert sonst stillschweigend, ohne fsync)
        $from = @stat($tmpPath);
        $to = @stat(dirname($spoolPath));
        $moved = $from !== false && $to !== false && $from['dev'] === $to['dev'] && @rename($tmpPath, $spoolPath);
        if (!$moved) {
            $this->copyVerified($tmpPath, $spoolPath, $sha);
        }
        $linked = null;
        try {
            $placed = $this->db->transaction(function (Database $db) use ($ownerId, $sha, $size, $spoolPath, &$linked, $place): array {
                FileContentStore::lockSha($db, $ownerId, $sha);
                $blobId = $this->contents->obtain($db, $ownerId, $sha, $spoolPath, $size, true, $linked)['blob_id'];
                return $this->files->placeFile($db, ['blob_id' => $blobId] + $place);
            });
        } catch (\Throwable $e) {
            if (is_string($linked) && is_file($linked)) {
                @unlink($linked);
            }
            if ($moved) {
                @rename($spoolPath, $tmpPath);
            } else {
                @unlink($spoolPath);
            }
            throw $e;
        }
        @unlink($spoolPath);
        if (!$moved) {
            @unlink($tmpPath);
        }
        return $this->row($placed);
    }

    /**
     * Ordnerpfad relativ zur Wurzel des Eigentümers sicherstellen (fehlende Ordner anlegen).
     *
     * @param string $origin Herkunft neu angelegter Ordner
     * @return string ID des letzten Ordners
     */
    public function ensureFolder(int $ownerId, string $relativePath, string $origin = 'upload'): string
    {
        if (!in_array($origin, FileService::ORIGINS, true)) {
            throw new \InvalidArgumentException("Unbekannte Herkunft: $origin");
        }
        $names = FileNames::splitPath($relativePath);
        if ($names === []) {
            throw new \InvalidArgumentException('Leerer Ordnerpfad');
        }
        return (string) $this->files->ensureOwnerPath($ownerId, $names, $origin);
    }

    /**
     * @param array{node_id: string, outcome: string} $placed
     * @return array<string, mixed>
     */
    private function row(array $placed): array
    {
        $row = $this->db->one('SELECT * FROM file_nodes WHERE id = ?', [$placed['node_id']]);
        if ($row === null) {
            throw new \RuntimeException('Knoten nach dem Import nicht gefunden');
        }
        return $row + ['outcome' => $placed['outcome']];
    }

    /** Kopie über Partitionsgrenzen mit fsync; dabei SHA-256 prüfen. */
    private function copyVerified(string $from, string $to, string $sha): void
    {
        $in = @fopen($from, 'rb');
        $out = $in === false ? false : @fopen($to, 'xb');
        if ($in === false || $out === false) {
            if ($in !== false) {
                fclose($in);
            }
            throw new StorageException('Datei kann nicht in den Spool übernommen werden');
        }
        $ctx = hash_init('sha256');
        try {
            while (!feof($in)) {
                $data = fread($in, self::COPY_BLOCK);
                if ($data === false) {
                    throw new StorageException('Lesefehler beim Übernehmen in den Spool');
                }
                hash_update($ctx, $data);
                $off = 0;
                while ($off < strlen($data)) {
                    $n = fwrite($out, $off === 0 ? $data : substr($data, $off));
                    if ($n === false || $n === 0) {
                        throw new StorageException('Schreiben in den Spool fehlgeschlagen');
                    }
                    $off += $n;
                }
            }
            if (!fflush($out) || !fsync($out)) {
                throw new StorageException('fsync im Spool fehlgeschlagen');
            }
            if (!hash_equals($sha, hash_final($ctx, true))) {
                throw new StorageException('SHA-256 passt nicht zum Inhalt der Datei');
            }
        } catch (\Throwable $e) {
            fclose($out);
            @unlink($to);
            throw $e;
        } finally {
            fclose($in);
        }
        fclose($out);
        $this->log->debug('Import-Datei in den Spool kopiert', ['bytes' => filesize($to)]);
    }
}
