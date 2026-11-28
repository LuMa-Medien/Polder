<?php

declare(strict_types=1);

namespace Polder\Import;

use Polder\Db\Database;
use Polder\Files\FileImportService;
use Polder\Import\Source\SourceFinder;
use Polder\Storage\Spool;
use Psr\Log\LoggerInterface;
use Polder\I18n\Translator;

/**
 * Takeout-Import, übrige Produkte (alles außer Fotos und Drive): je Produkt ein TAR (POSIX/pax) auf der
 * Arbeitsfläche der Import-Quelle, dann `xz -9` → `Dateien/Google Takeout/<Produkt>.tar.xz`
 * (über 20 GB unkomprimiert: `<Produkt> Teil N.tar.xz`). Konzept Dateien/Backup, Abschnitt 4.
 *
 * Ablauf und Wiederaufnahme:
 * - stage() (Phase importing): Einträge in ZIP-Reihenfolge an das offene TAR ihres Produkts anhängen. Nach
 *   jeweils einigen hundert Einträgen bzw. 256 MB: fsync der TARs, dann in einer Transaktion Einträge auf
 *   „staged“ (Teil, Ende im TAR) und die bestätigte TAR-Länge in import_packs. Nach einem Absturz wird jedes
 *   TAR auf die bestätigte Länge gekürzt (= letzter vollständig verbuchter Eintrag) und dort fortgesetzt.
 *   Fehlt ein TAR oder ist es kürzer, werden seine Einträge erneut gelesen.
 * - Gleicher Pfad mehrfach (z. B. archive_browser.html in jedem ZIP-Teil): gleicher Inhalt → nur einmal im
 *   TAR (Eintrag „duplicate“), anderer Inhalt → „Name (2).ext“ mit Hinweis im Bericht.
 * - pack() (Phase packing, alle Quellen gelesen): offene Teile schließen, je Teil xz (Fortschritt im Log),
 *   .tar.xz über FileImportService übernehmen (Kopie in den Spool, Spool-Grenze beachten), Einträge
 *   „imported“, Arbeitsdateien löschen; am Ende die Arbeitsfläche entfernen.
 */
final class TakeoutPacker
{
    public const ROOT = 'Google Takeout';
    private const FLUSH_ENTRIES = 250;
    private const FLUSH_BYTES = 268_435_456;
    /** so viel muss auf der Arbeitsfläche über den nächsten Eintrag hinaus frei bleiben */
    private const SPACE_RESERVE = 268_435_456;
    private static function writeError(): string
    {
        return Translator::t('import.io.write_staging');
    }
    /** Endungen bereits komprimierter Formate (xz -9 bringt dort nichts) */
    private const COMPRESSED_EXT = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'heif', 'avif', 'mp4', 'm4v', 'mov', 'mkv', 'webm', 'avi', '3gp', '3g2',
        'mts', 'm2ts', 'mpg', 'mpeg', 'wmv', 'flv', 'mp3', 'm4a', 'aac', 'ogg', 'oga', 'opus', 'flac', 'wma', 'zip', 'gz',
        'tgz', 'xz', 'bz2', '7z', 'rar', 'zst', 'apk', 'jar', 'docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp', 'epub', 'pdf',
    ];

    /** @var array<string, array{part: int, fh: resource, bytes: int, entries: int, content: int, max_mtime: int|null, dirty: bool}> */
    private array $tars = [];
    /** @var list<array{id: int, state: string, part: int|null, end: int|null, sha: string|null, target: string|null, message: string|null}> */
    private array $pending = [];
    /** @var array<string, array<string, list<string>>> Produkt → Ziel → SHA-256 (hex, '' für Ordner) noch nicht verbuchter Einträge */
    private array $pendingTargets = [];
    private int $pendingBytes = 0;

    public function __construct(
        private readonly Database $db,
        private readonly FileImportService $files,
        private readonly SpoolGuard $guard,
        private readonly XzCompressor $xz,
        private readonly LoggerInterface $log,
        private readonly Spool $spool,
    ) {
    }

    /** Standard-Arbeitsfläche: `<quelle>/.luma-staging/<run-id>` (bei einer einzelnen ZIP-Datei daneben). */
    public static function defaultStagingDir(string $sourceDir, string $runId): string
    {
        $base = is_file($sourceDir) ? dirname($sourceDir) : rtrim($sourceDir, '/');
        return $base . '/' . SourceFinder::STAGING_DIR . '/' . $runId;
    }

    /** @param array<string, mixed> $run */
    public static function stagingDir(array $run): string
    {
        $dir = $run['staging_dir'] ?? null;
        return is_string($dir) && $dir !== '' ? rtrim($dir, '/') : self::defaultStagingDir((string) $run['source_dir'], (string) $run['id']);
    }

    // ---------------------------------------------------------------------------------------------------------
    // Arbeitsfläche füllen
    // ---------------------------------------------------------------------------------------------------------

    /**
     * Offene Einträge der übrigen Produkte an die TARs anhängen.
     *
     * @param array<string, mixed> $run
     * @param callable(int, int): void $tick Lebenszeichen/Fortschritt (erledigt, gesamt)
     */
    public function stage(array $run, SourceFinder $finder, ImportOptions $o, int $partBytes, callable $tick): void
    {
        $runId = (string) $run['id'];
        $dir = self::stagingDir($run);
        if ($o->retryErrors) {
            $n = $this->db->exec("UPDATE import_entries SET state = 'indexed' WHERE run_id = ? AND kind = 'takeout' AND state = 'error'", [$runId]);
            if ($n > 0) {
                $o->log(Translator::t('import.log.other_retry', ['n' => $n]));
            }
        }
        $this->recover($runId, $dir, $o);
        $total = (int) $this->db->value("SELECT count(*) FROM import_entries WHERE run_id = ? AND kind = 'takeout'", [$runId]);
        $open = (int) $this->db->value("SELECT count(*) FROM import_entries WHERE run_id = ? AND kind = 'takeout' AND state = 'indexed'", [$runId]);
        if ($open === 0) {
            return;
        }
        $this->prepareDir($dir, $o);
        $done = $total - $open;
        $o->log(Translator::t('import.log.other_open', ['open' => $open, 'total' => $total, 'dir' => $dir]));
        $this->tars = [];
        $this->pending = [];
        $this->pendingTargets = [];
        $this->pendingBytes = 0;
        $last = 0;
        try {
            while (true) {
                $rows = $this->db->all(
                    "SELECT id, zip_path, entry_name, folder, basename, size, mtime, product FROM import_entries
                     WHERE run_id = ? AND kind = 'takeout' AND state = 'indexed' AND id > ?
                     ORDER BY id LIMIT 200",
                    [$runId, $last],
                );
                if ($rows === []) {
                    break;
                }
                foreach ($rows as $e) {
                    if ($o->stopRequested()) {
                        $this->flush($runId);
                        throw new ImportInterrupted(Translator::t('import.err.aborted'));
                    }
                    $last = (int) $e['id'];
                    $state = $this->stageEntry($runId, $dir, $e, $finder, $partBytes);
                    $done++;
                    $o->log(Translator::t('import.log.other_progress', ['done' => $done, 'total' => $total, 'path' => self::tarPathOf($e), 'state' => $state]));
                    if ($this->flushDue()) {
                        $this->flush($runId);
                    }
                    if ($done % 25 === 0) {
                        $tick($done, $total);
                    }
                    if (is_callable($o->afterEntry)) {
                        ($o->afterEntry)($e);
                    }
                }
            }
            $this->flush($runId);
            $tick($total, $total);
        } finally {
            // Bei Ausnahmen nicht verbuchen: das TAR wird bei der Wiederaufnahme auf den bestätigten Stand gekürzt
            foreach ($this->tars as $t) {
                @fclose($t['fh']);
            }
            $this->tars = [];
            $this->pending = [];
            $this->pendingTargets = [];
        }
    }

    /**
     * @param array<string, mixed> $e
     * @return string Zustand für das Protokoll
     */
    private function stageEntry(string $runId, string $dir, array $e, SourceFinder $finder, int $partBytes): string
    {
        $id = (int) $e['id'];
        $product = (string) $e['product'];
        $isDir = str_ends_with((string) $e['entry_name'], '/');
        $target = self::tarPathOf($e);
        $size = $isDir ? 0 : (int) $e['size'];
        $mtime = $e['mtime'] !== null ? (int) $e['mtime'] : 0;
        $src = $finder->get((string) $e['zip_path']);
        $sha = null;
        $note = null;
        try {
            // Gleicher Pfad schon im Archiv?
            if ($this->knownShas($runId, $product, $target) !== []) {
                if ($isDir) {
                    $this->pending[] = ['id' => $id, 'state' => 'duplicate', 'part' => null, 'end' => null, 'sha' => null, 'target' => $target, 'message' => null];
                    return 'duplicate';
                }
                $sha = bin2hex(EntryCopy::hash($src, (string) $e['entry_name'], $size));
                for ($n = 1; ; $n++) {
                    $cand = $n === 1 ? $target : self::variantPath($target, $n);
                    $known = $this->knownShas($runId, $product, $cand);
                    if (in_array($sha, $known, true)) {
                        $this->pending[] = ['id' => $id, 'state' => 'duplicate', 'part' => null, 'end' => null, 'sha' => $sha, 'target' => $cand, 'message' => null];
                        return 'duplicate';
                    }
                    if ($known === []) {
                        if ($n > 1) {
                            $note = Translator::m('import.msg.pack_same_path', ['name' => $cand]);
                        }
                        $target = $cand;
                        break;
                    }
                    if ($n > 1000) {
                        throw new \RuntimeException(Translator::t('import.err.no_alias'));
                    }
                }
            }
        } catch (ImportInterrupted | ImportFailed | \PDOException $ex) {
            throw $ex;
        } catch (\Throwable $ex) {
            $finder->assertReachable((string) $e['zip_path']);
            return $this->entryError($id, $ex);
        }

        $need = TarWriter::entryBytes($target, $size, $mtime, $isDir);
        $t = $this->tar($runId, $dir, $product);
        if ($t['bytes'] > 0 && $t['bytes'] + $need + 2 * TarWriter::BLOCK > $partBytes) {
            $this->flush($runId);
            $this->closePart($runId, $product);
            $t = $this->tar($runId, $dir, $product);
        }
        $free = @disk_free_space($dir);
        if ($free !== false && $free < $need + self::SPACE_RESERVE) {
            $this->flush($runId);
            throw new ImportFailed(Translator::t('import.err.staging_full', [
                'dir' => $dir,
                'free' => number_format($free / 1073741824, 1, '.', ''),
                'need' => number_format(($need + self::SPACE_RESERVE) / 1073741824, 1, '.', ''),
                'target' => $target,
            ]));
        }
        $fh = $t['fh'];
        $start = $t['bytes'];
        try {
            EntryCopy::writeAll($fh, TarWriter::header($target, $size, $mtime, $isDir), self::writeError());
            if (!$isDir) {
                $written = bin2hex(EntryCopy::stream($src, (string) $e['entry_name'], $fh, $size, self::writeError()));
                if ($sha !== null && $written !== $sha) {
                    throw new \RuntimeException(Translator::t('import.err.content_changed'));
                }
                $sha = $written;
                EntryCopy::writeAll($fh, TarWriter::padding($size), self::writeError());
            }
        } catch (ImportInterrupted | \PDOException $ex) {
            throw $ex;
        } catch (WriteFailed $ex) {
            throw new ImportFailed(Translator::t('import.err.staging', ['dir' => $dir, 'msg' => $ex->getMessage()]), 0, $ex);
        } catch (\Throwable $ex) {
            // Eintrag defekt: Teilstück wieder abschneiden, weiter mit dem nächsten
            if (!ftruncate($fh, $start) || fseek($fh, $start) !== 0) {
                throw new ImportFailed(Translator::t('import.err.staging_truncate_dir', ['dir' => $dir]), 0, $ex);
            }
            $finder->assertReachable((string) $e['zip_path']);
            return $this->entryError($id, $ex);
        }
        $end = $start + $need;
        if (ftell($fh) !== $end) {
            throw new ImportFailed(Translator::t('import.err.tar_length', ['dir' => $dir, 'got' => (string) ftell($fh), 'want' => $end]));
        }
        $this->tars[$product]['bytes'] = $end;
        $this->tars[$product]['entries']++;
        $this->tars[$product]['content'] += $size;
        $this->tars[$product]['max_mtime'] = max($this->tars[$product]['max_mtime'] ?? 0, $mtime);
        $this->tars[$product]['dirty'] = true;
        $this->pending[] = ['id' => $id, 'state' => 'staged', 'part' => $t['part'], 'end' => $end, 'sha' => $sha, 'target' => $target, 'message' => $note];
        $this->pendingTargets[$product][$target][] = $sha ?? '';
        $this->pendingBytes += $need;
        return 'staged (Teil ' . $t['part'] . ')';
    }

    /** Genug unverbuchte Einträge bzw. Bytes für ein fsync + Verbuchen? */
    private function flushDue(): bool
    {
        return count($this->pending) >= self::FLUSH_ENTRIES || $this->pendingBytes >= self::FLUSH_BYTES;
    }

    private function entryError(int $id, \Throwable $ex): string
    {
        $this->log->warning('Takeout-Eintrag (übrige Produkte) fehlgeschlagen', ['entry_id' => $id, 'error' => $ex->getMessage()]);
        $this->pending[] = ['id' => $id, 'state' => 'error', 'part' => null, 'end' => null, 'sha' => null, 'target' => null, 'message' => Translator::m('import.msg.error', ['msg' => mb_substr($ex->getMessage(), 0, 500)])];
        return 'error (' . $ex->getMessage() . ')';
    }

    /**
     * SHA-256 (hex; '' bei Ordnern) aller Einträge eines Produkts mit genau diesem Pfad im Archiv.
     *
     * @return list<string>
     */
    private function knownShas(string $runId, string $product, string $target): array
    {
        $out = $this->pendingTargets[$product][$target] ?? [];
        foreach ($this->db->all(
            "SELECT coalesce(encode(sha256, 'hex'), '') AS h FROM import_entries
             WHERE run_id = ? AND lower(target) = lower(?) AND target = ? AND kind = 'takeout' AND product = ? AND state IN ('staged', 'imported')",
            [$runId, $target, $target, $product],
        ) as $r) {
            $out[] = (string) $r['h'];
        }
        return $out;
    }

    /**
     * Offenes TAR eines Produkts (bei Bedarf öffnen bzw. neuen Teil anlegen).
     *
     * @return array{part: int, fh: resource, bytes: int, entries: int, content: int, max_mtime: int|null, dirty: bool}
     */
    private function tar(string $runId, string $dir, string $product): array
    {
        if (isset($this->tars[$product])) {
            return $this->tars[$product];
        }
        $row = $this->db->one("SELECT * FROM import_packs WHERE run_id = ? AND product = ? AND state = 'open'", [$runId, $product]);
        if ($row === null) {
            $part = 1 + (int) $this->db->value('SELECT coalesce(max(part), 0) FROM import_packs WHERE run_id = ? AND product = ?', [$runId, $product]);
            $this->db->exec('INSERT INTO import_packs (run_id, product, part) VALUES (?, ?, ?)', [$runId, $product, $part]);
            $row = ['part' => $part, 'tar_bytes' => 0, 'entries' => 0, 'content_bytes' => 0, 'max_mtime' => null];
        }
        $part = (int) $row['part'];
        $path = self::tarFile($dir, $product, $part);
        $fh = @fopen($path, 'c+b');
        if ($fh === false) {
            throw new ImportFailed(Translator::t('import.err.tar_open', ['path' => $path]));
        }
        $confirmed = (int) $row['tar_bytes'];
        // recover() hat die Länge geprüft; hier nur auf den bestätigten Stand setzen
        if (!ftruncate($fh, $confirmed) || fseek($fh, $confirmed) !== 0) {
            fclose($fh);
            throw new ImportFailed(Translator::t('import.err.tar_truncate', ['path' => $path]));
        }
        return $this->tars[$product] = [
            'part' => $part,
            'fh' => $fh,
            'bytes' => $confirmed,
            'entries' => (int) $row['entries'],
            'content' => (int) $row['content_bytes'],
            'max_mtime' => $row['max_mtime'] === null ? null : (int) $row['max_mtime'],
            'dirty' => false,
        ];
    }

    private function closePart(string $runId, string $product): void
    {
        $t = $this->tars[$product];
        fclose($t['fh']);
        unset($this->tars[$product]);
        $this->db->exec("UPDATE import_packs SET state = 'closed' WHERE run_id = ? AND product = ? AND part = ?", [$runId, $product, $t['part']]);
    }

    /** TARs auf die Platte bringen, dann Einträge und TAR-Längen in einer Transaktion verbuchen. */
    private function flush(string $runId): void
    {
        if ($this->pending === []) {
            return;
        }
        foreach ($this->tars as $t) {
            if ($t['dirty'] && (!fflush($t['fh']) || !fsync($t['fh']))) {
                throw new ImportFailed(Translator::t('import.err.fsync', ['why' => self::writeError()]));
            }
        }
        $pending = $this->pending;
        $tars = $this->tars;
        $this->db->transaction(function (Database $db) use ($runId, $pending, $tars): void {
            foreach ($pending as $p) {
                $db->exec(
                    "UPDATE import_entries SET state = ?, pack_part = ?, tar_end = ?, sha256 = CASE WHEN ?::text IS NULL THEN NULL ELSE decode(?, 'hex') END,
                            target = ?, message = ? WHERE id = ?",
                    [$p['state'], $p['part'], $p['end'], $p['sha'], $p['sha'], $p['target'], $p['message'], $p['id']],
                );
            }
            foreach ($tars as $product => $t) {
                if ($t['dirty']) {
                    $db->exec(
                        'UPDATE import_packs SET tar_bytes = ?, entries = ?, content_bytes = ?, max_mtime = ? WHERE run_id = ? AND product = ? AND part = ?',
                        [$t['bytes'], $t['entries'], $t['content'], $t['max_mtime'], $runId, (string) $product, $t['part']],
                    );
                }
            }
        });
        foreach (array_keys($this->tars) as $product) {
            $this->tars[$product]['dirty'] = false;
        }
        $this->pending = [];
        $this->pendingTargets = [];
        $this->pendingBytes = 0;
    }

    /**
     * Nach Abbruch: TARs auf die bestätigte Länge kürzen. Fehlt eine Datei oder ist sie kürzer (Arbeitsfläche
     * gelöscht, Freigabe gewechselt), werden die Einträge dieses Teils erneut gelesen.
     */
    private function recover(string $runId, string $dir, ImportOptions $o): void
    {
        $parts = $this->db->all("SELECT * FROM import_packs WHERE run_id = ? AND state IN ('open', 'closed') ORDER BY product, part", [$runId]);
        clearstatcache(true, $dir);
        if (!is_dir($dir) && array_filter($parts, static fn (array $p): bool => (int) $p['tar_bytes'] > 0) !== []) {
            // Ganze Arbeitsfläche weg: meist ist nur die Freigabe nicht eingebunden (Neustart). Nicht stillschweigend
            // alles neu lesen (bei TB-Exporten ein Tag Arbeit), sondern anhalten.
            throw new ImportFailed(Translator::t('import.err.staging_gone', ['dir' => $dir]));
        }
        foreach ($parts as $p) {
            $product = (string) $p['product'];
            $part = (int) $p['part'];
            $path = self::tarFile($dir, $product, $part);
            clearstatcache(true, $path);
            $size = is_file($path) ? (int) filesize($path) : -1;
            $confirmed = (int) $p['tar_bytes'];
            if ($size >= $confirmed && $size !== -1) {
                if ($size > $confirmed) {
                    $fh = @fopen($path, 'r+b');
                    if ($fh === false || !ftruncate($fh, $confirmed)) {
                        throw new ImportFailed(Translator::t('import.err.tar_truncate', ['path' => $path]));
                    }
                    fsync($fh);
                    fclose($fh);
                    $o->log(Translator::t('import.log.tar_truncated', ['product' => $product, 'part' => $part, 'bytes' => $confirmed]));
                }
                continue;
            }
            if ($confirmed === 0) {
                continue;
            }
            $this->log->warning('Takeout-Arbeitsfläche: TAR fehlt oder ist zu kurz, Einträge werden erneut gelesen', ['run' => $runId, 'product' => $product, 'part' => $part]);
            $o->log(Translator::t('import.log.tar_missing', ['product' => $product, 'part' => $part]));
            $this->db->transaction(function (Database $db) use ($runId, $product, $part, $path): void {
                $db->exec(
                    "UPDATE import_entries SET state = 'indexed', pack_part = NULL, tar_end = NULL, target = NULL, sha256 = NULL, message = NULL
                     WHERE run_id = ? AND kind = 'takeout' AND product = ? AND pack_part = ? AND state = 'staged'",
                    [$runId, $product, $part],
                );
                $db->exec('DELETE FROM import_packs WHERE run_id = ? AND product = ? AND part = ?', [$runId, $product, $part]);
                @unlink($path);
                @unlink($path . '.xz');
            });
        }
    }

    private function prepareDir(string $dir, ImportOptions $o): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new ImportFailed(Translator::t('import.err.staging_create', ['dir' => $dir]));
        }
        if (!is_writable($dir)) {
            throw new ImportFailed(Translator::t('import.err.staging_unwritable', ['dir' => $dir]));
        }
    }

    // ---------------------------------------------------------------------------------------------------------
    // Packen und übernehmen
    // ---------------------------------------------------------------------------------------------------------

    /**
     * Alle Teile schließen, mit xz komprimieren und nach „Dateien/Google Takeout/“ übernehmen.
     *
     * @param array<string, mixed> $run
     * @param callable(int, int): void $tick Lebenszeichen/Fortschritt (erledigte Teile, Teile gesamt)
     */
    public function pack(array $run, SourceFinder $finder, ImportOptions $o, int $partBytes, int $maxPending, callable $tick): void
    {
        $runId = (string) $run['id'];
        $dir = self::stagingDir($run);
        // Einträge, die durch recover() oder eine nachgelesene Quelle offen sind, zuerst ins TAR
        $this->stage($run, $finder, $o, $partBytes, $tick);
        $this->recover($runId, $dir, $o);
        $this->db->exec("UPDATE import_packs SET state = 'closed' WHERE run_id = ? AND state = 'open' AND entries > 0", [$runId]);
        foreach ($this->db->all("SELECT product, part FROM import_packs WHERE run_id = ? AND state = 'open'", [$runId]) as $p) {
            @unlink(self::tarFile($dir, (string) $p['product'], (int) $p['part']));
            $this->db->exec('DELETE FROM import_packs WHERE run_id = ? AND product = ? AND part = ?', [$runId, $p['product'], $p['part']]);
        }
        $parts = $this->db->all("SELECT * FROM import_packs WHERE run_id = ? AND state = 'closed' ORDER BY product, part", [$runId]);
        $total = (int) $this->db->value('SELECT count(*) FROM import_packs WHERE run_id = ?', [$runId]);
        if ($parts !== []) {
            if (!$this->xz->available()) {
                throw new ImportFailed(Translator::t('import.err.xz_missing'));
            }
            $o->log(Translator::t('import.log.packing', ['n' => count($parts), 'root' => self::ROOT]));
        }
        $done = $total - count($parts);
        $tooBig = [];
        foreach ($parts as $p) {
            if ($o->stopRequested()) {
                throw new ImportInterrupted(Translator::t('import.err.aborted'));
            }
            $problem = $this->packPart($run, $dir, $p, $o, $maxPending, fn () => $tick($done, $total));
            if ($problem !== null) {
                $tooBig[] = $problem;
                continue;
            }
            $done++;
            $tick($done, $total);
        }
        if ($tooBig !== []) {
            // die übrigen Teile sind übernommen; die zu großen bleiben gepackt in der Arbeitsfläche
            throw new ImportFailed(Translator::t('import.err.too_big', ['list' => implode(' ', $tooBig)]));
        }
        $this->cleanup($runId, $dir, $o);
    }

    /**
     * @param array<string, mixed> $run
     * @param array<string, mixed> $p Zeile aus import_packs
     * @param callable(): void $heartbeat
     * @return string|null null = übernommen; sonst Meldung: gepackte Datei passt nicht in den Spool (bleibt in der Arbeitsfläche)
     */
    private function packPart(array $run, string $dir, array $p, ImportOptions $o, int $maxPending, callable $heartbeat): ?string
    {
        $runId = (string) $run['id'];
        $product = (string) $p['product'];
        $part = (int) $p['part'];
        $tar = self::tarFile($dir, $product, $part);
        $tarBytes = (int) $p['tar_bytes'];
        clearstatcache(true, $tar);
        if (!is_file($tar) || (int) filesize($tar) < $tarBytes) {
            throw new ImportFailed(Translator::t('import.err.tar_short', ['tar' => $tar]));
        }
        $fileName = $p['file_name'] !== null ? (string) $p['file_name'] : null;
        if ($fileName === null) {
            $parts = (int) $this->db->value('SELECT count(*) FROM import_packs WHERE run_id = ? AND product = ?', [$runId, $product]);
            $base = TakeoutPaths::safeName($product);
            $fileName = TakeoutPaths::safeName($parts === 1 && $part === 1 ? "$base.tar.xz" : "$base Teil $part.tar.xz");
            $this->db->exec('UPDATE import_packs SET file_name = ? WHERE run_id = ? AND product = ? AND part = ?', [$fileName, $runId, $product, $part]);
        }
        $xzPath = $tar . '.xz';
        $sha = $p['sha256'] !== null ? bin2hex((string) $p['sha256']) : null;
        $xzBytes = $p['xz_bytes'] !== null ? (int) $p['xz_bytes'] : null;
        $pieceBytes = $p['piece_bytes'] !== null ? (int) $p['piece_bytes'] : null;
        $piecesDone = (int) $p['pieces_done'];
        if ($pieceBytes !== null && $xzBytes !== null && $p['file_node_id'] !== null && $piecesDone >= self::pieceCount($xzBytes, $pieceBytes)) {
            // alle Stücke übernommen, Abbruch vor dem Vermerk
            $this->markImported($runId, $product, $part, (string) $p['file_node_id']);
            @unlink($tar);
            @unlink($xzPath);
            return null;
        }
        clearstatcache(true, $xzPath);
        $reuse = $sha !== null && $xzBytes !== null && is_file($xzPath) && (int) filesize($xzPath) === $xzBytes && hash_file('sha256', $xzPath) === $sha;
        if (!$reuse && $sha !== null) {
            // Abbruch nach der Übernahme, vor dem Vermerk: die .tar.xz ist schon in „Dateien“ (importFile hat sie
            // aus der Arbeitsfläche entfernt) – nicht noch einmal stundenlang komprimieren
            $nodeId = $this->importedNode((int) $run['user_id'], $fileName, $sha);
            if ($nodeId !== null) {
                $this->markImported($runId, $product, $part, $nodeId);
                @unlink($tar);
                @unlink($xzPath);
                $o->log(Translator::t('import.log.pack_done_already', ['root' => self::ROOT, 'name' => $fileName]));
                return null;
            }
        }
        if (!$reuse) {
            $fast = $this->mostlyCompressed($runId, $product, $part);
            $o->log(Translator::t('import.log.xz_running', ['name' => $fileName, 'size' => self::gb($tarBytes), 'n' => (int) $p['entries'],
                'fast' => $fast ? Translator::t('import.log.xz_fast') : '']));
            $t0 = microtime(true);
            $res = $this->xz->compress($tar, $tarBytes, TarWriter::end(), $xzPath, $o, function (int $fed, int $all, int $written) use ($fileName, $o, $heartbeat): void {
                $o->log(Translator::t('import.log.xz_progress', ['name' => $fileName, 'pct' => $all > 0 ? intdiv($fed * 100, $all) : 100, 'read' => self::gb($fed), 'written' => self::gb($written)]));
                $heartbeat();
            }, $fast);
            if ($sha !== $res['sha256']) {
                // anderer Inhalt als beim früheren Versuch: schon übernommene Stücke gehören nicht dazu
                $piecesDone = 0;
            }
            $sha = $res['sha256'];
            $xzBytes = $res['bytes'];
            $this->db->exec(
                "UPDATE import_packs SET xz_bytes = ?, sha256 = decode(?, 'hex'), pieces_done = ? WHERE run_id = ? AND product = ? AND part = ?",
                [$xzBytes, $sha, $piecesDone, $runId, $product, $part],
            );
            $o->log(Translator::t('import.log.xz_done', ['name' => $fileName, 's' => (int) (microtime(true) - $t0), 'size' => self::gb($xzBytes), 'pct' => number_format($tarBytes > 0 ? $xzBytes * 100 / $tarBytes : 0, 0, '.', '')]));
        }

        if ($pieceBytes === null) {
            if ($o->spoolFileBytes !== null && $xzBytes > $o->spoolFileBytes) {
                $pieceBytes = $o->spoolFileBytes;
            } else {
                try {
                    $this->guard->waitForRoom($xzBytes, $maxPending, $o, $heartbeat);
                } catch (ImportInterrupted $e) {
                    throw $e;
                } catch (\RuntimeException $e) {
                    // Passt als Ganzes nicht (z. B. großes Postfach, Videos): in Stücke teilen, die in den Spool passen.
                    // Der Spool ist an dieser Stelle leer (waitForRoom wirft nur dann), roomBytes() also der ganze Platz.
                    $pieceBytes = self::pieceSize($this->spool->roomBytes());
                    if ($pieceBytes === null || $pieceBytes >= $xzBytes) {
                        $msg = Translator::t('import.msg.no_room_file', ['name' => $fileName, 'size' => self::gb($xzBytes), 'msg' => $e->getMessage()]);
                        $this->log->error('Takeout: ' . $msg, ['run' => $runId]);
                        $o->log('  ' . $msg);
                        return $msg;
                    }
                }
            }
            if ($pieceBytes !== null) {
                $this->db->exec(
                    'UPDATE import_packs SET piece_bytes = ? WHERE run_id = ? AND product = ? AND part = ?',
                    [$pieceBytes, $runId, $product, $part],
                );
                $o->log(Translator::t('import.log.pieces', ['name' => $fileName, 'size' => self::gb($xzBytes), 'n' => self::pieceCount($xzBytes, $pieceBytes),
                    'piece' => self::gb($pieceBytes), 'first' => self::pieceName($fileName, 1, self::pieceCount($xzBytes, $pieceBytes))]));
            }
        }
        if ($pieceBytes !== null) {
            return $this->importPieces($run, $p, $fileName, $tar, $xzPath, $xzBytes, $pieceBytes, $piecesDone, $o, $maxPending, $heartbeat);
        }
        $mtime = $p['max_mtime'] !== null && (int) $p['max_mtime'] > 0 ? (int) $p['max_mtime'] : time();
        try {
            $row = $this->files->importFile(
                (int) $run['user_id'],
                self::ROOT . '/' . $fileName,
                $xzPath,
                $sha,
                $xzBytes,
                new \DateTimeImmutable('@' . $mtime),
                'google_takeout',
                'application/x-xz',
            );
        } catch (\RuntimeException | \LogicException $e) {
            throw new ImportFailed(Translator::t('import.err.cannot_import', ['path' => self::ROOT . '/' . $fileName, 'msg' => $e->getMessage()]), 0, $e);
        }
        if (is_callable($o->afterIngest)) {
            ($o->afterIngest)(['product' => $product, 'part' => $part, 'file_node_id' => $row['id']]);
        }
        $this->markImported($runId, $product, $part, (string) $row['id']);
        @unlink($tar);
        @unlink($xzPath);
        $o->log(Translator::t('import.log.pack_done', ['root' => self::ROOT, 'name' => $fileName, 'what' => Translator::t($row['outcome'] === 'unchanged' ? 'import.log.outcome_unchanged' : 'import.log.outcome_imported')]));
        return null;
    }

    /**
     * Gepackte Datei, die als Ganzes nicht in den Spool passt, in Stücken übernehmen: „<Datei>.001“, „.002“ … (Byte-Bereiche
     * der .tar.xz, wiederherstellen mit `cat Datei.tar.xz.0* > Datei.tar.xz`). Jedes Stück wird aus der Arbeitsfläche in
     * den Spool kopiert (SHA-256 beim Kopieren) und wie jede Datei übernommen; pieces_done hält den Stand für die
     * Wiederaufnahme (ein Stück, das vor dem Vermerk schon übernommen war, ist beim zweiten Mal „unverändert“).
     *
     * @param array<string, mixed> $run
     * @param array<string, mixed> $p Zeile aus import_packs
     * @param callable(): void $heartbeat
     * @return string|null null = alle Stücke übernommen; sonst Meldung (Stück passt nicht in den Spool)
     */
    private function importPieces(array $run, array $p, string $fileName, string $tar, string $xzPath, int $xzBytes, int $pieceBytes, int $done, ImportOptions $o, int $maxPending, callable $heartbeat): ?string
    {
        $runId = (string) $run['id'];
        $product = (string) $p['product'];
        $part = (int) $p['part'];
        $n = self::pieceCount($xzBytes, $pieceBytes);
        $mtime = $p['max_mtime'] !== null && (int) $p['max_mtime'] > 0 ? (int) $p['max_mtime'] : time();
        $first = $done > 0 && $p['file_node_id'] !== null ? (string) $p['file_node_id'] : null;
        for ($i = $done; $i < $n; $i++) {
            if ($o->stopRequested()) {
                throw new ImportInterrupted(Translator::t('import.err.aborted'));
            }
            $offset = $i * $pieceBytes;
            $len = min($pieceBytes, $xzBytes - $offset);
            $name = self::pieceName($fileName, $i + 1, $n);
            try {
                $this->guard->waitForRoom($len, $maxPending, $o, $heartbeat);
            } catch (ImportInterrupted $e) {
                throw $e;
            } catch (\RuntimeException $e) {
                $msg = Translator::t('import.msg.no_room_file', ['name' => $name, 'size' => self::gb($len), 'msg' => $e->getMessage()]);
                $this->log->error('Takeout: ' . $msg, ['run' => $runId]);
                $o->log('  ' . $msg);
                return $msg;
            }
            $tmp = $this->spool->path('tmp', 'imp-' . $runId . '-' . bin2hex(random_bytes(6)));
            try {
                $sha = self::copyRange($xzPath, $offset, $len, $tmp);
                $row = $this->files->importFile((int) $run['user_id'], self::ROOT . '/' . $name, $tmp, $sha, $len, new \DateTimeImmutable('@' . $mtime), 'google_takeout', 'application/octet-stream');
            } catch (\RuntimeException | \LogicException $e) {
                throw new ImportFailed(Translator::t('import.err.cannot_import', ['path' => self::ROOT . '/' . $name, 'msg' => $e->getMessage()]), 0, $e);
            } finally {
                if (is_file($tmp)) {
                    @unlink($tmp);
                }
            }
            if (is_callable($o->afterIngest)) {
                ($o->afterIngest)(['product' => $product, 'part' => $part, 'piece' => $i + 1, 'file_node_id' => $row['id']]);
            }
            $first ??= (string) $row['id'];
            $this->db->exec(
                'UPDATE import_packs SET pieces_done = ?, file_node_id = ? WHERE run_id = ? AND product = ? AND part = ?',
                [$i + 1, $first, $runId, $product, $part],
            );
            $o->log(Translator::t('import.log.piece_done', ['root' => self::ROOT, 'name' => $name, 'size' => self::gb($len), 'i' => $i + 1, 'n' => $n]));
            $heartbeat();
        }
        if ($first === null) {
            throw new ImportFailed(Translator::t('import.err.no_piece', ['name' => $fileName]));
        }
        $this->markImported($runId, $product, $part, $first);
        @unlink($tar);
        @unlink($xzPath);
        return null;
    }

    /**
     * Besteht ein Teil (nach Bytes) zu mindestens 90 % aus Dateien, die schon komprimiert sind (Videos, Fotos, Audio,
     * Archive, Office-Dateien, PDF)? Dann lohnt xz -9 nicht (siehe XzCompressor::FAST_ARGS).
     */
    private function mostlyCompressed(string $runId, string $product, int $part): bool
    {
        $r = $this->db->one(
            "SELECT coalesce(sum(size), 0) AS total,
                    coalesce(sum(size) FILTER (WHERE lower(substring(basename from '\.([^.]+)$')) = ANY(?::text[])), 0) AS packed
             FROM import_entries WHERE run_id = ? AND kind = 'takeout' AND product = ? AND pack_part = ? AND state = 'staged'",
            ['{' . implode(',', self::COMPRESSED_EXT) . '}', $runId, $product, $part],
        ) ?? [];
        $total = (int) ($r['total'] ?? 0);
        return $total > 0 && (int) ($r['packed'] ?? 0) >= 0.9 * $total;
    }

    /** Stückgröße für den freien Platz im Spool: die Hälfte (Reserve für Datenbank, andere Uploads), auf MiB gerundet; null = zu wenig Platz. */
    private static function pieceSize(int $roomBytes): ?int
    {
        $piece = intdiv(intdiv($roomBytes, 2), 1_048_576) * 1_048_576;
        return $piece >= 64 * 1_048_576 ? $piece : null;
    }

    private static function pieceCount(int $bytes, int $pieceBytes): int
    {
        return max(1, intdiv($bytes + $pieceBytes - 1, $pieceBytes));
    }

    /** „Mail.tar.xz“, Stück 2 von 12 → „Mail.tar.xz.002“ (mindestens dreistellig, damit `cat Mail.tar.xz.*` richtig sortiert). */
    public static function pieceName(string $fileName, int $piece, int $count): string
    {
        return sprintf('%s.%0' . max(3, strlen((string) $count)) . 'd', $fileName, $piece);
    }

    /**
     * Byte-Bereich einer Datei nach $tmp kopieren (neu angelegt, mit fsync).
     *
     * @return string SHA-256 (hex)
     */
    private static function copyRange(string $from, int $offset, int $len, string $tmp): string
    {
        $in = @fopen($from, 'rb');
        if ($in === false || fseek($in, $offset) !== 0) {
            throw new \RuntimeException(Translator::t('import.io.packed_unreadable', ['path' => $from]));
        }
        $out = @fopen($tmp, 'xb');
        if ($out === false) {
            fclose($in);
            throw new \RuntimeException(Translator::t('import.io.spool_create', ['path' => $tmp]));
        }
        $sha = hash_init('sha256');
        try {
            $left = $len;
            while ($left > 0) {
                $buf = fread($in, min(EntryCopy::CHUNK, $left));
                if ($buf === false || $buf === '') {
                    throw new \RuntimeException(Translator::t('import.io.packed_short', ['path' => $from]));
                }
                hash_update($sha, $buf);
                EntryCopy::writeAll($out, $buf, Translator::t('import.io.write_spool'));
                $left -= strlen($buf);
            }
            if (!fflush($out) || !fsync($out)) {
                throw new \RuntimeException(Translator::t('import.io.fsync_spool'));
            }
        } finally {
            fclose($in);
            fclose($out);
        }
        return hash_final($sha);
    }

    private function markImported(string $runId, string $product, int $part, string $nodeId): void
    {
        $this->db->transaction(function (Database $db) use ($runId, $product, $part, $nodeId): void {
            $db->exec(
                "UPDATE import_packs SET state = 'imported', file_node_id = ?, finished_at = now() WHERE run_id = ? AND product = ? AND part = ?",
                [$nodeId, $runId, $product, $part],
            );
            $db->exec(
                "UPDATE import_entries SET state = 'imported', file_node_id = ? WHERE run_id = ? AND kind = 'takeout' AND product = ? AND pack_part = ? AND state = 'staged'",
                [$nodeId, $runId, $product, $part],
            );
        });
    }

    /** Liegt „Google Takeout/<Datei>“ des Eigentümers mit genau diesem Inhalt (aktuelle Version) schon in „Dateien“? */
    private function importedNode(int $owner, string $fileName, string $sha256Hex): ?string
    {
        $id = $this->db->value(
            "SELECT n.id FROM file_nodes n
             JOIN file_nodes d ON d.id = n.parent_id
             JOIN file_versions v ON v.id = n.current_version_id
             WHERE n.owner_id = ? AND n.kind = 'file' AND n.trashed_at IS NULL AND lower(n.name) = lower(?)
               AND d.parent_id IS NULL AND d.kind = 'folder' AND d.trashed_at IS NULL AND lower(d.name) = lower(?)
               AND v.sha256 = decode(?, 'hex')",
            [$owner, $fileName, self::ROOT, $sha256Hex],
        );
        return $id === null || $id === false ? null : (string) $id;
    }

    /** Arbeitsfläche entfernen, wenn nichts mehr offen ist. */
    private function cleanup(string $runId, string $dir, ImportOptions $o): void
    {
        $left = (int) $this->db->value("SELECT count(*) FROM import_packs WHERE run_id = ? AND state <> 'imported'", [$runId]);
        $open = (int) $this->db->value("SELECT count(*) FROM import_entries WHERE run_id = ? AND kind = 'takeout' AND state IN ('indexed', 'staged')", [$runId]);
        if ($left > 0 || $open > 0 || !is_dir($dir)) {
            return;
        }
        foreach (glob($dir . '/*.tar{,.xz}', GLOB_BRACE) ?: [] as $f) {
            @unlink($f);
        }
        if (@rmdir($dir)) {
            $o->log(Translator::t('import.log.staging_removed', ['dir' => $dir]));
            $parent = dirname($dir);
            if (basename($parent) === SourceFinder::STAGING_DIR) {
                @rmdir($parent); // nur wenn leer
            }
        }
    }

    // ---------------------------------------------------------------------------------------------------------
    // Hilfen
    // ---------------------------------------------------------------------------------------------------------

    /**
     * Pfad eines Eintrags im TAR („<Produkt>/…“, Ordner mit „/“ am Ende).
     *
     * @param array<string, mixed> $e
     */
    public static function tarPathOf(array $e): string
    {
        $folder = (string) $e['folder'];
        $base = (string) $e['basename'];
        if (str_ends_with((string) $e['entry_name'], '/')) {
            return $folder . '/';
        }
        return $folder === '' ? $base : $folder . '/' . $base;
    }

    /** Dateiname des TARs eines Produkts in der Arbeitsfläche (nur sichere Zeichen, eindeutig je Produkt). */
    public static function tarFile(string $dir, string $product, int $part): string
    {
        $safe = (string) preg_replace('/[^A-Za-z0-9._-]+/', '_', TakeoutPaths::nfc($product));
        return sprintf('%s/%s-%s.%d.tar', $dir, substr($safe, 0, 60), substr(hash('sha256', $product), 0, 10), $part);
    }

    /** „Ordner/Name.ext“ → „Ordner/Name (n).ext“ */
    private static function variantPath(string $path, int $n): string
    {
        $p = strrpos($path, '/');
        $dir = $p === false ? '' : substr($path, 0, $p + 1);
        $name = $p === false ? $path : substr($path, $p + 1);
        $dot = strrpos($name, '.');
        if ($dot !== false && $dot > 0 && strlen($name) - $dot <= 16) {
            return $dir . substr($name, 0, $dot) . " ($n)" . substr($name, $dot);
        }
        return $dir . $name . " ($n)";
    }

    private static function gb(int $bytes): string
    {
        return $bytes >= 1073741824 ? sprintf('%.2f GB', $bytes / 1073741824) : sprintf('%.1f MB', $bytes / 1048576);
    }
}
