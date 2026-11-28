<?php

declare(strict_types=1);

namespace Polder\Import;

use Polder\Db\Database;
use Polder\Files\FileImportService;
use Polder\Files\FileNames;
use Polder\Http\ApiException;
use Polder\Import\Source\SourceFinder;
use Polder\Storage\DirectBlob;
use Polder\Storage\DirectStore;
use Polder\Storage\Spool;
use Psr\Log\LoggerInterface;
use Polder\I18n\Translator;

/**
 * Takeout-Import, Produktgruppe Drive: jeder Eintrag unter `Takeout/Drive/<rest>` wird zu
 * `Dateien/Google Drive/<rest>` (Konzept Dateien/Backup, Abschnitt 4).
 *
 * - Datei: aus dem ZIP in den Spool streamen (SHA-256 beim Kopieren), dann FileImportService::importFile
 *   (Deduplizierung, Speicher-Job, Änderungszeit aus dem ZIP-Eintrag, origin google_drive).
 * - Ordner-Eintrag (leerer Ordner): FileImportService::ensureFolder.
 * - Namen, die in „Dateien“ ungültig wären, werden verlustarm bereinigt (TakeoutPaths::safeName); Namen, die
 *   sich nur in Groß-/Kleinschreibung unterscheiden, und Datei/Ordner gleichen Namens bekommen einen
 *   Ausweichnamen „Name (2).ext“. Beides steht als Hinweis im Bericht.
 * - Gleicher Pfad in zwei ZIP-Teilen: gleicher Inhalt → nichts Neues, anderer Inhalt → neue Version.
 * - Zustand je Eintrag in import_entries (indexed → imported/duplicate/error); Wiederaufnahme ohne Doppelarbeit.
 */
final class DriveImporter
{
    public const ROOT = 'Google Drive';
    private const ZERO = '00000000-0000-0000-0000-000000000000';
    private const MAX_RENAMES = 50;

    public function __construct(
        private readonly Database $db,
        private readonly Spool $spool,
        private readonly FileImportService $files,
        private readonly SpoolGuard $guard,
        private readonly LoggerInterface $log,
        private readonly DirectStore $direct,
    ) {
    }

    /**
     * Alle offenen Drive-Einträge eines Laufs übernehmen.
     *
     * @param array<string, mixed> $run
     * @param callable(int, int): void $tick Lebenszeichen/Fortschritt (erledigt, gesamt)
     */
    public function run(array $run, SourceFinder $finder, ImportOptions $o, int $maxPending, callable $tick): void
    {
        $runId = (string) $run['id'];
        if ($o->retryErrors) {
            $n = $this->db->exec("UPDATE import_entries SET state = 'indexed' WHERE run_id = ? AND kind IN ('drive', 'drive_folder') AND state = 'error'", [$runId]);
            if ($n > 0) {
                $o->log(Translator::t('import.log.drive_retry', ['n' => $n]));
            }
        }
        $total = (int) $this->db->value("SELECT count(*) FROM import_entries WHERE run_id = ? AND kind IN ('drive', 'drive_folder')", [$runId]);
        if ($total === 0) {
            return;
        }
        $done = (int) $this->db->value("SELECT count(*) FROM import_entries WHERE run_id = ? AND kind IN ('drive', 'drive_folder') AND state <> 'indexed'", [$runId]);
        $o->log(Translator::t('import.log.drive_open', ['open' => $total - $done, 'total' => $total, 'root' => self::ROOT]));
        $last = 0;
        while (true) {
            $rows = $this->db->all(
                "SELECT id, zip_path, entry_name, folder, basename, size, kind, mtime FROM import_entries
                 WHERE run_id = ? AND kind IN ('drive', 'drive_folder') AND state = 'indexed' AND id > ?
                 ORDER BY id LIMIT 100",
                [$runId, $last],
            );
            if ($rows === []) {
                break;
            }
            foreach ($rows as $e) {
                if ($o->stopRequested()) {
                    throw new ImportInterrupted(Translator::t('import.err.aborted'));
                }
                $last = (int) $e['id'];
                $state = $this->importEntry($run, $e, $finder, $o, $maxPending, $tick, $done, $total);
                $done++;
                $o->log(sprintf('[Drive %d/%d] %s → %s', $done, $total, self::originalPath($e), $state));
                if ($done % 25 === 0) {
                    $tick($done, $total);
                }
                if (is_callable($o->afterEntry)) {
                    ($o->afterEntry)($e);
                }
            }
        }
        $tick($total, $total);
    }

    /**
     * @param array<string, mixed> $run
     * @param array<string, mixed> $e
     * @param callable(int, int): void $tick
     */
    private function importEntry(array $run, array $e, SourceFinder $finder, ImportOptions $o, int $maxPending, callable $tick, int $done, int $total): string
    {
        $tmp = null;
        try {
            $owner = (int) $run['user_id'];
            $isFolder = $e['kind'] === 'drive_folder';
            $orig = self::originalPath($e);
            $safe = TakeoutPaths::safePath($orig);
            $notes = [];
            if ($safe['changed']) {
                $notes[] = Translator::t('import.note.name_adjusted', ['orig' => $orig, 'path' => $safe['path']]);
            }
            $segs = $safe['path'] === '' ? [self::ROOT] : [self::ROOT, ...explode('/', $safe['path'])];
            if (!$isFolder) {
                $segs = $this->avoidSiblingClash((string) $run['id'], (int) $e['id'], $orig, $segs, $notes);
            }

            if ($isFolder) {
                $nodeId = $this->withConflictRetry($owner, (string) $run['id'], $orig, $segs, true, $notes, fn (array $s): string => $this->files->ensureFolder($owner, implode('/', $s), 'google_drive'));
                $this->db->exec(
                    "UPDATE import_entries SET state = 'imported', target = ?, file_node_id = ?, message = ? WHERE id = ?",
                    [implode('/', $segs), $nodeId, $notes === [] ? null : implode('; ', $notes), (int) $e['id']],
                );
                return 'imported';
            }

            $size = (int) $e['size'];
            // Sehr große Dateien (Direktmodus): beim Lesen verschlüsselt direkt auf die Box, nie als Ganzes in den Spool
            $useDirect = $this->direct->wants($size);
            if (!$useDirect) {
                $this->guard->waitForRoom($size, $maxPending, $o, fn () => $tick($done, $total));
            }
            $src = $finder->get((string) $e['zip_path']);
            if ($useDirect) {
                ['direct' => $tmp, 'sha' => $sha] = ImportRunner::copyDirect(
                    fn () => EntryCopy::toDirect($src, (string) $e['entry_name'], $size, $this->direct, $owner, fn () => $tick($done, $total)),
                );
            } else {
                $tmp = $this->spool->path('tmp', 'imp-' . $run['id'] . '-' . bin2hex(random_bytes(6)));
                $sha = EntryCopy::toFile($src, (string) $e['entry_name'], $tmp, $size);
            }
            $mtime = $e['mtime'] !== null ? (int) $e['mtime'] : ($src->stat((string) $e['entry_name'])->mtime ?? 0);
            $when = new \DateTimeImmutable('@' . max(0, $mtime));
            $tmpPath = $tmp;
            $row = [];
            $this->withConflictRetry($owner, (string) $run['id'], $orig, $segs, false, $notes, function (array $s) use ($owner, $tmpPath, $sha, $size, $when, &$row): string {
                $row = $this->files->importFile($owner, implode('/', $s), $tmpPath, bin2hex($sha), $size, $when, 'google_drive');
                return (string) $row['id'];
            });
            if (is_callable($o->afterIngest)) {
                ($o->afterIngest)($e);
            }
            $nodeId = (string) $row['id'];
            $outcome = (string) $row['outcome'];
            // Zustand aus den Einträgen dieses Laufs, nicht aus dem Ergebnis von importFile: so ist er nach einem
            // Abbruch zwischen importFile und diesem Vermerk derselbe wie ohne Abbruch.
            // duplicate = derselbe Inhalt kam in diesem Lauf schon unter demselben Pfad (z. B. in einem anderen ZIP-Teil)
            $earlier = array_map('strval', array_column($this->db->all(
                "SELECT encode(sha256, 'hex') AS h FROM import_entries
                 WHERE run_id = ? AND file_node_id = ? AND id <> ? AND state IN ('imported', 'duplicate') AND sha256 IS NOT NULL",
                [(string) $run['id'], $nodeId, (int) $e['id']],
            ), 'h'));
            $state = in_array(bin2hex($sha), $earlier, true) ? 'duplicate' : 'imported';
            if ($earlier !== [] && $state === 'imported') {
                $notes[] = Translator::t('import.note.same_path');
            }
            $this->db->exec(
                'UPDATE import_entries SET state = ?, sha256 = ?, target = ?, file_node_id = ?, message = ? WHERE id = ?',
                [$state, Database::bytes($sha), implode('/', $segs), $nodeId, $notes === [] ? null : implode('; ', $notes), (int) $e['id']],
            );
            return $state . ($outcome === 'unchanged' ? ' (unverändert)' : ($outcome === 'version' ? ' (neue Version)' : ''));
        } catch (ImportInterrupted | ImportFailed | \PDOException $ex) {
            $this->discardDirect($tmp);
            throw $ex;
        } catch (\Throwable $ex) {
            $this->discardDirect($tmp);
            // Freigabe weggefallen: kein Defekt dieses Eintrags – anhalten statt alle weiteren als Fehler zu vermerken
            $finder->assertReachable((string) $e['zip_path']);
            $msg = $ex->getMessage();
            if ($ex instanceof ApiException && isset($ex->extra['fields']) && is_array($ex->extra['fields'])) {
                $msg .= ': ' . implode(', ', array_map('strval', $ex->extra['fields']));
            }
            if ($ex instanceof SpoolTooSmall) {
                // wie bei Fotos: nur diese Datei scheitert, der Lauf geht weiter (Bericht; --resume versucht sie erneut)
                $msg .= Translator::t('import.hint.make_room_resume');
            }
            $this->log->warning('Drive-Eintrag fehlgeschlagen', ['entry' => $e['entry_name'], 'zip' => $e['zip_path'], 'error' => $msg]);
            $this->db->exec("UPDATE import_entries SET state = 'error', message = ? WHERE id = ?", [Translator::m('import.msg.error', ['msg' => mb_substr($msg, 0, 500)]), (int) $e['id']]);
            return 'error (' . $msg . ')';
        } finally {
            if (is_string($tmp) && is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /** Direktmodus: nicht übernommene Segmente freigeben (übernommene gehören schon dem Blob – dann ohne Wirkung). */
    private function discardDirect(string|DirectBlob|null $content): void
    {
        if ($content instanceof DirectBlob) {
            $this->direct->discard([$content->blobId]);
        }
    }

    /**
     * Pfad unterhalb des Drive-Ordners, wie er im Export steht.
     *
     * @param array<string, mixed> $e
     */
    private static function originalPath(array $e): string
    {
        $folder = (string) $e['folder'];
        $base = (string) $e['basename'];
        if ($base === '') {
            return $folder;
        }
        return $folder === '' ? $base : $folder . '/' . $base;
    }

    /**
     * Zwei verschiedene Export-Pfade, die in „Dateien“ zusammenfielen (nur Groß-/Kleinschreibung verschieden oder
     * erst durch die Bereinigung gleich): der spätere bekommt einen Ausweichnamen. Gleicher Export-Pfad (z. B. in
     * zwei ZIP-Teilen) bleibt gleich → gleicher Inhalt „unverändert“, sonst neue Version.
     *
     * @param list<string> $segs
     * @param list<string> $notes
     * @return list<string>
     */
    private function avoidSiblingClash(string $runId, int $entryId, string $orig, array $segs, array &$notes): array
    {
        $name = (string) end($segs);
        $dir = array_slice($segs, 0, -1);
        $key = TakeoutPaths::nfc($orig);
        for ($n = 1; $n <= self::MAX_RENAMES; $n++) {
            $cand = $n === 1 ? $name : FileNames::variant($name, $n, false);
            $target = implode('/', [...$dir, $cand]);
            $others = $this->db->all(
                "SELECT folder, basename FROM import_entries
                 WHERE run_id = ? AND kind = 'drive' AND lower(target) = lower(?) AND id <> ? AND state IN ('imported', 'duplicate')",
                [$runId, $target, $entryId],
            );
            $clash = false;
            foreach ($others as $o) {
                if (TakeoutPaths::nfc(self::originalPath($o)) !== $key) {
                    $clash = true;
                    break;
                }
            }
            if (!$clash) {
                if ($n > 1) {
                    $notes[] = Translator::t('import.note.same_name', ['name' => $cand]);
                }
                return [...$dir, $cand];
            }
        }
        throw new \RuntimeException(Translator::t('import.err.no_alias_name'));
    }

    /**
     * Anlegen mit Ausweichnamen bei Konflikt Datei ↔ Ordner („name_exists“): der betroffene Pfadteil bekommt
     * „Name (2)“ usw. – Ordner werden dabei wiederverwendet, damit alle Dateien desselben Export-Ordners
     * zusammenbleiben.
     *
     * @param list<string> $segs wird auf den tatsächlich verwendeten Pfad gesetzt
     * @param list<string> $notes
     * @param callable(list<string>): string $create
     */
    private function withConflictRetry(int $owner, string $runId, string $orig, array &$segs, bool $isFolder, array &$notes, callable $create): string
    {
        for ($attempt = 0; ; $attempt++) {
            try {
                return $create($segs);
            } catch (ApiException $e) {
                if ($e->errorCode !== 'name_exists' || $attempt >= self::MAX_RENAMES) {
                    throw $e;
                }
                $resolved = $this->resolveNodeClash($owner, $runId, $orig, $segs, $isFolder);
                if ($resolved === $segs) {
                    throw $e;
                }
                $notes[] = Translator::t('import.note.file_folder', ['path' => implode('/', array_slice($resolved, 1))]);
                $segs = $resolved;
            }
        }
    }

    /**
     * Pfad so anpassen, dass jeder Ordner-Teil ein Ordner (oder frei) ist und der letzte Teil frei bzw. passend.
     *
     * @param list<string> $segs
     * @return list<string>
     */
    private function resolveNodeClash(int $owner, string $runId, string $orig, array $segs, bool $isFolder): array
    {
        $parent = null;
        $last = count($segs) - 1;
        foreach ($segs as $i => $name) {
            $wantFolder = $i < $last || $isFolder;
            $node = $this->lookup($owner, $parent, $name);
            if ($node === null) {
                return $segs;
            }
            if ($wantFolder && $node['kind'] === 'folder') {
                $parent = (string) $node['id'];
                continue;
            }
            if (!$wantFolder && $node['kind'] === 'file') {
                return $segs;
            }
            for ($n = 2; $n <= self::MAX_RENAMES; $n++) {
                $cand = FileNames::variant($name, $n, $wantFolder);
                $other = $this->lookup($owner, $parent, $cand);
                $ok = $other === null
                    || ($wantFolder && $other['kind'] === 'folder')
                    || (!$wantFolder && $other['kind'] === 'file' && !$this->claimedByOther($runId, $orig, implode('/', [...array_slice($segs, 0, $i), $cand])));
                if ($ok) {
                    $segs[$i] = $cand;
                    if ($other === null || !$wantFolder) {
                        return $segs;
                    }
                    $parent = (string) $other['id'];
                    continue 2;
                }
            }
            throw new \RuntimeException(Translator::t('import.err.no_alias_name'));
        }
        return $segs;
    }

    /** Gehört der Zielpfad schon einer anderen Datei dieses Laufs? */
    private function claimedByOther(string $runId, string $orig, string $target): bool
    {
        foreach ($this->db->all(
            "SELECT folder, basename FROM import_entries WHERE run_id = ? AND kind = 'drive' AND lower(target) = lower(?) AND state IN ('imported', 'duplicate')",
            [$runId, $target],
        ) as $o) {
            if (TakeoutPaths::nfc(self::originalPath($o)) !== TakeoutPaths::nfc($orig)) {
                return true;
            }
        }
        return false;
    }

    /** @return array{id: string, kind: string}|null */
    private function lookup(int $owner, ?string $parentId, string $name): ?array
    {
        $row = $this->db->one(
            'SELECT id, kind FROM file_nodes
             WHERE owner_id = ? AND coalesce(parent_id, ?::uuid) = coalesce(?::uuid, ?::uuid) AND lower(name) = lower(?) AND trashed_at IS NULL',
            [$owner, self::ZERO, $parentId, self::ZERO, $name],
        );
        return $row === null ? null : ['id' => (string) $row['id'], 'kind' => (string) $row['kind']];
    }
}
