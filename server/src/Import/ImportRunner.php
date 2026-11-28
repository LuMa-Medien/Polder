<?php

declare(strict_types=1);

namespace Polder\Import;

use Polder\Db\Database;
use Polder\Import\Matching\FolderMatcher;
use Polder\Import\Matching\MatchResult;
use Polder\Import\Source\DirectorySource;
use Polder\Import\Source\ImportSource;
use Polder\Import\Source\SourceEntry;
use Polder\Import\Source\SourceFinder;
use Polder\Media\IngestService;
use Polder\Media\SandboxUnavailableException;
use Polder\Notify\Notifier;
use Polder\Storage\DirectBlob;
use Polder\Storage\DirectStore;
use Polder\Storage\Spool;
use Polder\Storage\StorageUnavailableException;
use Psr\Log\LoggerInterface;
use Polder\I18n\Translator;

/**
 * Takeout-Import (Konzept Kapitel 10, Konzept Dateien/Backup Abschnitt 4). Phasen laut import_runs.state:
 *   indexing → matching → importing → linking → packing → done
 * Produktgruppen (import_runs.products): photos (Google Fotos → Medien), drive (→ Dateien/Google Drive/),
 * other (übrige Produkte → TAR in der Arbeitsfläche → Dateien/Google Takeout/<Produkt>.tar.xz).
 * Die ZIPs werden einmal indiziert; „importing“ übernimmt Fotos, dann Drive, dann hängt es die übrigen
 * Produkte an ihre TARs; „packing“ komprimiert und übernimmt die TARs, wenn alle Quellen gelesen sind.
 * Jede Phase ist idempotent und fortsetzbar; der Zustand je Datei steht in import_entries.
 * Ein Abbruch an beliebiger Stelle verliert nichts und legt nichts doppelt an: der IngestService
 * dedupliziert per SHA-256, die Zuordnungen (Album, Personen, Links) sind ON CONFLICT DO NOTHING,
 * Dateien werden je Eigentümer dedupliziert (gleicher Pfad + Inhalt = unverändert).
 */
final class ImportRunner
{
    /** Erster Schlüssel der Advisory-Lock je Lauf („LUMA“, unverändert). */
    private const LOCK_KEY = 1280134465;
    private const MAX_JSON_BYTES = 8_388_608;
    private const INSERT_BATCH = 500;
    public const MOTION_MAX_SECONDS = 3;
    public const MOTION_MAX_DURATION_MS = 10_000;

    public function __construct(
        private readonly Database $db,
        private readonly Spool $spool,
        private readonly IngestService $ingest,
        private readonly Notifier $notifier,
        private readonly LoggerInterface $log,
        private readonly ExifDateProbe $exif,
        private readonly SpoolGuard $guard,
        private readonly DriveImporter $drive,
        private readonly TakeoutPacker $packer,
        private readonly DirectStore $direct,
    ) {
    }

    /**
     * Legt einen neuen Lauf an.
     *
     * @param list<string>|null $products Produktgruppen (photos, drive, other); null = alle drei
     * @param string|null $stagingDir Arbeitsfläche der übrigen Produkte; null = <quelle>/.luma-staging/<run-id>
     * @param float|null $partGb größter TAR-Teil (unkomprimiert) der übrigen Produkte; null = 20 GB
     */
    public function createRun(int $userId, string $sourceDir, ?float $maxPendingGb = null, ?array $products = null, ?string $stagingDir = null, ?float $partGb = null): string
    {
        $products = self::normalizeProducts($products ?? TakeoutPaths::GROUPS);
        $stats = ['options' => [
            'max_pending_gb' => $maxPendingGb ?? ImportOptions::DEFAULT_MAX_PENDING_GB,
            'part_gb' => $partGb ?? ImportOptions::DEFAULT_PART_GB,
        ]];
        return (string) $this->db->transaction(function (Database $db) use ($userId, $sourceDir, $stats, $products, $stagingDir): string {
            $id = (string) $db->value(
                "INSERT INTO import_runs (user_id, source_dir, state, stats, products) VALUES (?, ?, 'indexing', ?::jsonb, ?::text[]) RETURNING id",
                [$userId, $sourceDir, $stats, '{' . implode(',', $products) . '}'],
            );
            if (in_array(TakeoutPaths::GROUP_OTHER, $products, true)) {
                $db->exec('UPDATE import_runs SET staging_dir = ? WHERE id = ?', [
                    $stagingDir !== null ? rtrim($stagingDir, '/') : TakeoutPacker::defaultStagingDir($sourceDir, $id),
                    $id,
                ]);
            }
            return $id;
        });
    }

    /**
     * Produktgruppen prüfen und in feste Reihenfolge bringen.
     *
     * @param list<string> $products
     * @return list<string>
     */
    public static function normalizeProducts(array $products): array
    {
        $products = array_values(array_unique(array_map(static fn (string $p): string => strtolower(trim($p)), $products)));
        $bad = array_diff($products, TakeoutPaths::GROUPS);
        if ($products === [] || $bad !== []) {
            throw new \InvalidArgumentException('Unbekannte Produktgruppe: ' . implode(', ', $bad) . ' (erlaubt: ' . implode(', ', TakeoutPaths::GROUPS) . ')');
        }
        return array_values(array_intersect(TakeoutPaths::GROUPS, $products));
    }

    /**
     * Führt den Lauf aus bzw. setzt ihn fort.
     *
     * @throws ImportLocked wenn ein anderer Prozess denselben Lauf bearbeitet
     * @throws ImportFailed bei nicht behebbaren Fehlern (Lauf steht dann auf 'failed')
     * @throws ImportInterrupted wenn angehalten (Zustand bleibt konsistent)
     */
    public function run(string $runId, ?ImportOptions $opts = null): void
    {
        $opts ??= new ImportOptions();
        $run = $this->loadRun($runId);
        if ($run === null) {
            throw new \InvalidArgumentException(Translator::t('import.err.run_missing', ['id' => $runId]));
        }
        $unread = $run['state'] === 'done' && $opts->retryErrors ? ((new ImportReport($this->db))->unreadSources($runId) ?? []) : [];
        if ($run['state'] === 'done' && !($opts->retryErrors && ($this->retryableErrors($runId) > 0 || $unread !== []))) {
            return;
        }
        if (!(bool) $this->db->value('SELECT pg_try_advisory_lock(?::int, hashtext(?))', [self::LOCK_KEY, $runId])) {
            throw new ImportLocked(Translator::t('import.err.locked', ['id' => $runId]));
        }
        $finder = new SourceFinder((string) $run['source_dir']);
        try {
            $state = (string) $run['state'];
            if ($state === 'done') {
                // abgeschlossener Lauf mit Fehlern in Drive/übrigen Produkten: diese erneut versuchen (--resume);
                // später hinzugekommene ZIP-Dateien: ab dem Indizieren (alle Phasen bearbeiten nur Offenes)
                $state = $unread !== [] ? 'indexing' : 'importing';
                $this->db->exec("UPDATE import_runs SET state = ?, finished_at = NULL WHERE id = ?", [$state, $runId]);
                $opts->log($unread !== []
                    ? Translator::t('import.log.reopened_unread', ['n' => count($unread)])
                    : Translator::t('import.log.reopened_errors'));
            }
            if ($state === 'failed') {
                $state = (string) ($run['stats']['failed_state'] ?? 'indexing');
                $this->db->exec("UPDATE import_runs SET state = ?, finished_at = NULL WHERE id = ?", [$state, $runId]);
                $this->patchStats($runId, ['error' => null, 'failed_state' => null]);
            }
            $this->cleanTmp($runId);
            $this->assertSourceReachable($run);
            $maxPending = $opts->maxPendingBytes
                ?? (int) ((float) ($run['stats']['options']['max_pending_gb'] ?? ImportOptions::DEFAULT_MAX_PENDING_GB) * 1073741824);

            if ($state === 'indexing') {
                $this->indexPhase($run, $finder, $opts);
                $this->setState($runId, 'matching');
                $state = 'matching';
            }
            if ($state === 'matching') {
                $this->matchPhase($run, $finder, $opts);
                $this->setState($runId, 'importing');
                $state = 'importing';
            }
            if ($state === 'importing') {
                if (in_array(TakeoutPaths::GROUP_PHOTOS, $run['products'], true)) {
                    $this->importPhase($run, $finder, $opts, $maxPending);
                }
                if (in_array(TakeoutPaths::GROUP_DRIVE, $run['products'], true)) {
                    $this->drive->run($run, $finder, $opts, $maxPending, $this->ticker($runId, 'drive'));
                }
                if (in_array(TakeoutPaths::GROUP_OTHER, $run['products'], true)) {
                    $this->packer->stage($run, $finder, $opts, $this->partBytes($run, $opts), $this->ticker($runId, 'staging'));
                }
                $this->setState($runId, 'linking');
                $state = 'linking';
            }
            if ($state === 'linking') {
                $this->linkPhase($runId, $opts);
                $this->setState($runId, 'packing');
                $state = 'packing';
            }
            if ($state === 'packing') {
                $this->packPhase($run, $finder, $opts, $maxPending);
                $this->finish($run);
            }
        } catch (ImportFailed $e) {
            $this->failRun($runId, $e->getMessage());
            throw $e;
        } finally {
            $finder->closeAll();
            $this->db->exec('SELECT pg_advisory_unlock(?::int, hashtext(?))', [self::LOCK_KEY, $runId]);
        }
    }

    // ---------------------------------------------------------------------------------------------------------
    // Phase 1: Indizieren
    // ---------------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $run */
    private function indexPhase(array $run, SourceFinder $finder, ImportOptions $o): void
    {
        $runId = (string) $run['id'];
        try {
            $sources = $finder->discover();
        } catch (\RuntimeException $e) {
            throw new ImportFailed($e->getMessage(), 0, $e);
        }
        $done = array_values(array_map('strval', (array) ($this->loadRun($runId)['stats']['indexed_sources'] ?? [])));
        if ($sources === []) {
            throw new ImportFailed(Translator::t('import.err.no_zips', ['dir' => $finder->root()]));
        }
        $o->log(Translator::t('import.log.phase1', ['n' => count($sources)]));
        foreach ($sources as $src) {
            if (in_array($src->id(), $done, true)) {
                continue;
            }
            if ($o->stopRequested()) {
                throw new ImportInterrupted(Translator::t('import.err.aborted'));
            }
            $count = 0;
            $batch = [];
            $failed = false;
            try {
                foreach ($src->entries(true) as $entry) {
                    $row = $this->classifyEntry($src, $entry, $run['products']);
                    if ($row === null) {
                        continue;
                    }
                    $batch[] = $row;
                    $count++;
                    if (count($batch) >= self::INSERT_BATCH) {
                        $this->insertEntries($runId, $batch);
                        $batch = [];
                    }
                }
                $this->insertEntries($runId, $batch);
            } catch (\Throwable $e) {
                if ($e instanceof \PDOException) {
                    throw $e;
                }
                // Quelle (z. B. defektes ZIP) NICHT als indiziert führen: Fehlereintrag für den Bericht, Wiederholung bei --resume.
                // Bereits gelesene Einträge bleiben erhalten (ON CONFLICT DO NOTHING beim nächsten Versuch).
                $failed = true;
                $this->log->warning('Quelle nicht lesbar', ['source' => $src->id(), 'error' => $e->getMessage()]);
                $this->insertEntries($runId, $batch);
                $this->insertEntries($runId, [[$src->id(), '', '', basename($src->id()), 0, 'other', 'error', Translator::m('import.msg.error_source', ['msg' => mb_substr($e->getMessage(), 0, 300)]), null, null, null]]);
            }
            $src->close();
            if ($failed) {
                $o->log(Translator::t('import.log.source_unreadable', ['src' => $src->id()]));
                continue;
            }
            // frühere Fehlermeldung zu dieser Quelle entfernen (erneuter Versuch war erfolgreich)
            $this->db->exec("DELETE FROM import_entries WHERE run_id = ? AND zip_path = ? AND entry_name = '' AND state = 'error'", [$runId, $src->id()]);
            $done[] = $src->id();
            $this->patchStats($runId, ['indexed_sources' => $done]);
            $o->log(Translator::t('import.log.source_entries', ['src' => $src->id(), 'n' => $count]));
        }
    }

    /**
     * Eintrag einer Produktgruppe zuordnen; null = nicht aufnehmen (Verzeichniseintrag ohne Bedeutung).
     *
     * @param list<string> $products gewählte Produktgruppen des Laufs
     * @return array{0: string, 1: string, 2: string, 3: string, 4: int, 5: string, 6: string, 7: string|null, 8: string|null, 9: string|null, 10: int|null}|null
     */
    private function classifyEntry(ImportSource $src, SourceEntry $e, array $products): ?array
    {
        $name = $e->name;
        $nameNote = null;
        if (!mb_check_encoding($name, 'UTF-8')) {
            // Nicht-UTF-8-Name: ISO-8859-1 → UTF-8 (umkehrbar, die Quelle findet die Datei wieder); Original-Bytes landen in raw_json
            $name = mb_convert_encoding($name, 'UTF-8', 'ISO-8859-1');
            $nameNote = Translator::m('import.msg.name_not_utf8');
        }
        $prod = TakeoutPaths::product($name);
        $group = $prod['group'];
        if ($group === TakeoutPaths::GROUP_PHOTOS) {
            if ($prod['dir']) {
                return null;
            }
            if (!in_array($group, $products, true)) {
                $p = TakeoutPaths::parse($name);
                return [$src->id(), $name, $p['folder'], $p['basename'], $e->size, 'other', 'skipped', null, $group, $prod['product'], $e->mtime];
            }
            $row = $this->classifyPhoto($src, $e, $name, $nameNote);
            if ($row[5] === 'other' && $row[3] !== '' && in_array(TakeoutPaths::GROUP_OTHER, $products, true)) {
                // Datei im Fotos-Ordner, die weder Foto/Video noch JSON-Begleiter ist (nicht unterstützter Dateityp,
                // print-subscriptions.json …): nicht verwerfen, sondern mit den übrigen Produkten archivieren
                // („Google Fotos.tar.xz“) – sonst wäre sie nach dem Löschen der ZIPs verloren.
                $product = $prod['product'] !== '' ? $prod['product'] : TakeoutPaths::PRODUCT_MISC;
                $folder = $prod['product'] !== '' ? rtrim($product . '/' . $row[2], '/') : $row[2];
                return [$src->id(), $name, $folder, $row[3], $e->size, 'takeout', 'indexed', $nameNote, TakeoutPaths::GROUP_OTHER, $product, $e->mtime];
            }
            return [...$row, $group, $prod['product'], $e->mtime];
        }
        $rest = $prod['rest'];
        if ($rest === '' && $group === TakeoutPaths::GROUP_OTHER) {
            return null; // der Ordner „Takeout/“ selbst
        }
        if ($prod['dir']) {
            $folder = $rest;
            $base = '';
        } else {
            $p = strrpos($rest, '/');
            $folder = $p === false ? '' : substr($rest, 0, $p);
            $base = $p === false ? $rest : substr($rest, $p + 1);
        }
        if (!in_array($group, $products, true)) {
            // Gruppe nicht gewählt: nur vermerken (Bericht: „nicht übernommen“)
            return $prod['dir'] ? null : [$src->id(), $name, $folder, $base, $e->size, 'other', 'skipped', null, $group, $prod['product'], $e->mtime];
        }
        $kind = $group === TakeoutPaths::GROUP_DRIVE ? ($prod['dir'] ? 'drive_folder' : 'drive') : 'takeout';
        return [$src->id(), $name, $folder, $base, $prod['dir'] ? 0 : $e->size, $kind, 'indexed', $nameNote, $group, $prod['product'], $e->mtime];
    }

    /**
     * Google-Fotos-Eintrag (unverändertes Verhalten).
     *
     * @return array{0: string, 1: string, 2: string, 3: string, 4: int, 5: string, 6: string, 7: string|null}
     */
    private function classifyPhoto(ImportSource $src, SourceEntry $e, string $name, ?string $nameNote): array
    {
        $msg = null;
        $p = TakeoutPaths::parse($name);
        $base = $p['basename'];
        $kind = 'other';
        $state = 'skipped';
        if (!$p['in_product']) {
            // anderes Takeout-Produkt: nicht Teil des Imports, keine Meldung
        } elseif (strtolower(pathinfo($base, PATHINFO_EXTENSION)) === 'json') {
            $kind = 'json';
            $state = 'indexed';
            $stem = substr($base, 0, -5);
            if (!str_contains($stem, '.')) {
                // Kandidat für Album-Metadaten (metadata.json, „Metadaten.json“ …): am Inhalt erkennen
                try {
                    $json = $this->readJson($src, $e->name)[0];
                    if (isset($json['photoTakenTime'])) {
                        $kind = 'json';
                    } elseif (isset($json['title']) && is_string($json['title'])) {
                        $kind = 'album_meta';
                    } else {
                        $kind = 'other';
                        $state = 'skipped';
                    }
                } catch (\Throwable $ex) {
                    if ($ex instanceof \PDOException) {
                        throw $ex;
                    }
                    $kind = 'other';
                    $state = 'skipped';
                    $msg = Translator::m('import.msg.json_unreadable', ['msg' => $ex->getMessage()]);
                }
            }
        } elseif (TakeoutPaths::isMedia($base)) {
            $kind = 'media';
            $state = 'indexed';
        } elseif ($base !== '' && !str_starts_with($base, '.') && !in_array(strtolower($base), ['thumbs.db', 'desktop.ini'], true)) {
            $msg = Translator::m('import.msg.type_unsupported', ['ext' => strtolower(pathinfo($base, PATHINFO_EXTENSION))]);
        }
        return [$src->id(), $name, $p['folder'], $base, $e->size, $kind, $state, $msg ?? $nameNote];
    }

    /** @param list<array{0: string, 1: string, 2: string, 3: string, 4: int, 5: string, 6: string, 7: string|null, 8: string|null, 9: string|null, 10: int|null}> $rows */
    private function insertEntries(string $runId, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $vals = [];
        $params = [];
        foreach ($rows as $r) {
            $vals[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
            array_push($params, $runId, ...$r);
        }
        $this->db->exec(
            'INSERT INTO import_entries (run_id, zip_path, entry_name, folder, basename, size, kind, state, message, product_group, product, mtime) VALUES '
            . implode(', ', $vals) . ' ON CONFLICT (run_id, zip_path, entry_name) DO NOTHING',
            $params,
        );
    }

    // ---------------------------------------------------------------------------------------------------------
    // Phase 2: JSON zuordnen, Alben anlegen
    // ---------------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $run */
    private function matchPhase(array $run, SourceFinder $finder, ImportOptions $o): void
    {
        $runId = (string) $run['id'];
        $folders = $this->db->all(
            "SELECT DISTINCT folder FROM import_entries WHERE run_id = ? AND state = 'indexed' AND kind IN ('media', 'json', 'album_meta') ORDER BY folder",
            [$runId],
        );
        $o->log(Translator::t('import.log.phase2', ['n' => count($folders)]));
        $matcher = new FolderMatcher();
        $i = 0;
        foreach ($folders as $f) {
            if ($o->stopRequested()) {
                throw new ImportInterrupted(Translator::t('import.err.aborted'));
            }
            $this->matchFolder($run, (string) $f['folder'], $finder, $matcher);
            $i++;
            if ($i % 50 === 0) {
                $this->heartbeat($runId);
                $this->patchStats($runId, ['progress' => ['phase' => 'matching', 'done' => $i, 'total' => count($folders)]]);
                $o->log(Translator::t('import.log.folders_progress', ['i' => $i, 'n' => count($folders)]));
            }
        }
    }

    /** @param array<string, mixed> $run */
    private function matchFolder(array $run, string $folder, SourceFinder $finder, FolderMatcher $matcher): void
    {
        $runId = (string) $run['id'];
        $rows = $this->db->all(
            "SELECT id, zip_path, entry_name, basename, kind FROM import_entries
             WHERE run_id = ? AND folder = ? AND kind IN ('media', 'json', 'album_meta') AND (
                    state = 'indexed'
                 OR (kind = 'json' AND state = 'skipped' AND message IN ('import.msg.no_media', 'Kein Medium zugeordnet'))  -- Waise: passendes Medium kann aus einer nachgelieferten Quelle kommen
                 OR kind = 'album_meta')
             ORDER BY zip_path, id",
            [$runId, $folder],
        );
        $media = [];
        $json = [];
        $metaRows = [];
        $jsonErrors = [];
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            if ($r['kind'] === 'media') {
                $media[$id] = (string) $r['basename'];
            } elseif ($r['kind'] === 'json') {
                try {
                    $title = $this->readJson($finder->get((string) $r['zip_path']), (string) $r['entry_name'])[0]['title'] ?? null;
                    $json[$id] = ['name' => (string) $r['basename'], 'title' => is_string($title) ? $title : null];
                } catch (\Throwable $e) {
                    if ($e instanceof \PDOException) {
                        throw $e;
                    }
                    // Freigabe weggefallen: anhalten (Ordner bleibt offen), sonst kämen die Fotos ohne ihre Metadaten
                    $finder->assertReachable((string) $r['zip_path']);
                    $jsonErrors[$id] = Translator::m('import.msg.error_json', ['msg' => $e->getMessage()]);
                }
            } elseif ($r['kind'] === 'album_meta') {
                $metaRows[] = $r;
            }
        }
        $albumMeta = null;
        foreach ($metaRows as $r) {
            try {
                $d = $this->readJson($finder->get((string) $r['zip_path']), (string) $r['entry_name'])[0];
                if (isset($d['title']) && is_string($d['title'])) {
                    $albumMeta = $d;
                    break;
                }
            } catch (\Throwable $e) {
                if ($e instanceof \PDOException) {
                    throw $e;
                }
                $finder->assertReachable((string) $r['zip_path']);
            }
        }
        $kind = TakeoutPaths::classifyFolder($folder, $albumMeta !== null);
        $results = $media === [] ? [] : $matcher->match($media, $json);

        $this->db->transaction(function (Database $db) use ($run, $folder, $results, $json, $jsonErrors, $metaRows, $albumMeta, $kind, $media): void {
            $usedJson = [];
            foreach ($results as $id => $res) {
                $db->exec(
                    "UPDATE import_entries SET json_entry_id = ?, main_entry_id = ?, variant = ?, state = 'matched', message = COALESCE(?, message) WHERE id = ?",
                    [$res->jsonId, $res->mainId, $res->variant, $res->hasJson() ? null : $res->note, $id],
                );
                if ($res->jsonId !== null) {
                    $usedJson[$res->jsonId] = true;
                }
            }
            foreach (array_keys($json) as $jid) {
                if (isset($usedJson[$jid])) {
                    $db->exec("UPDATE import_entries SET state = 'matched', message = NULL WHERE id = ?", [$jid]);
                } else {
                    $db->exec("UPDATE import_entries SET state = 'skipped', message = 'import.msg.no_media' WHERE id = ?", [$jid]);
                }
            }
            foreach ($jsonErrors as $jid => $msg) {
                $db->exec("UPDATE import_entries SET state = 'error', message = ? WHERE id = ?", [$msg, $jid]);
            }
            foreach ($metaRows as $r) {
                $db->exec("UPDATE import_entries SET state = ? WHERE id = ?", [$kind === TakeoutPaths::FOLDER_ALBUM ? 'matched' : 'skipped', (int) $r['id']]);
            }
            if ($kind === TakeoutPaths::FOLDER_ALBUM && $media !== []) {
                $title = $albumMeta !== null && trim((string) $albumMeta['title']) !== '' ? trim((string) $albumMeta['title']) : TakeoutPaths::folderTitle($folder);
                $desc = $albumMeta !== null && isset($albumMeta['description']) && is_string($albumMeta['description']) && trim($albumMeta['description']) !== ''
                    ? $albumMeta['description'] : null;
                $db->exec(
                    "INSERT INTO albums (user_id, origin, external_ref, title, description) VALUES (?, 'google_takeout', ?, ?, ?)
                     ON CONFLICT (user_id, origin, external_ref) DO UPDATE
                        SET title = EXCLUDED.title, description = coalesce(EXCLUDED.description, albums.description), updated_at = now()
                        WHERE albums.title IS DISTINCT FROM EXCLUDED.title
                           OR (EXCLUDED.description IS NOT NULL AND albums.description IS DISTINCT FROM EXCLUDED.description)",
                    [(int) $run['user_id'], $folder, $title, $desc],
                );
            }
        });
    }

    // ---------------------------------------------------------------------------------------------------------
    // Phase 3: Importieren
    // ---------------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $run */
    private function importPhase(array $run, SourceFinder $finder, ImportOptions $o, int $maxPending): void
    {
        $runId = (string) $run['id'];
        if ($o->retryErrors) {
            $n = $this->db->exec("UPDATE import_entries SET state = 'matched' WHERE run_id = ? AND kind = 'media' AND state = 'error'", [$runId]);
            if ($n > 0) {
                $o->log(Translator::t('import.log.retry_files', ['n' => $n]));
            }
        }
        $total = (int) $this->db->value("SELECT count(*) FROM import_entries WHERE run_id = ? AND kind = 'media'", [$runId]);
        $done = (int) $this->db->value("SELECT count(*) FROM import_entries WHERE run_id = ? AND kind = 'media' AND state <> 'matched'", [$runId]);
        $o->log(Translator::t('import.log.phase3', ['open' => $total - $done, 'total' => $total]));
        $cache = ['people' => [], 'album' => []];
        $last = 0;
        while (true) {
            $rows = $this->db->all(
                "SELECT e.*, j.zip_path AS j_zip, j.entry_name AS j_entry, m.json_entry_id AS main_json
                 FROM import_entries e
                 LEFT JOIN import_entries j ON j.id = e.json_entry_id
                 LEFT JOIN import_entries m ON m.id = e.main_entry_id
                 WHERE e.run_id = ? AND e.kind = 'media' AND e.state = 'matched' AND e.id > ?
                 ORDER BY e.id LIMIT 100",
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
                $state = $this->importEntry($run, $e, $finder, $o, $cache, $maxPending);
                $done++;
                $o->log(sprintf('[%d/%d] %s → %s', $done, $total, ($e['folder'] !== '' ? $e['folder'] . '/' : '') . $e['basename'], $state));
                if ($done % 25 === 0) {
                    $this->heartbeat($runId);
                    $this->patchStats($runId, ['progress' => ['phase' => 'importing', 'done' => $done, 'total' => $total]]);
                }
                if (is_callable($o->afterEntry)) {
                    ($o->afterEntry)($e);
                }
            }
        }
        $this->patchStats($runId, ['progress' => ['phase' => 'importing', 'done' => $total, 'total' => $total]]);
    }

    /**
     * Eine Datei importieren; Fehler (defekter ZIP-Eintrag u. a.) landen im Eintrag, der Import läuft weiter.
     *
     * @param array<string, mixed> $run
     * @param array<string, mixed> $e
     * @param array{people: array<string, string>, album: array<string, array{id: string, title: string}|null>} $cache
     * @return string neuer Zustand des Eintrags
     */
    private function importEntry(array $run, array $e, SourceFinder $finder, ImportOptions $o, array &$cache, int $maxPending): string
    {
        try {
            return $this->importEntryUnchecked($run, $e, $finder, $o, $cache, $maxPending);
        } catch (ImportInterrupted | SandboxUnavailableException $ex) {
            // Abbruch bzw. Infrastrukturfehler (Sandbox) – kein Defekt dieser Datei
            throw $ex;
        } catch (\Throwable $ex) {
            // Verbindungsverlust nicht als Dateifehler verbuchen
            try {
                $this->db->value('SELECT 1');
            } catch (\PDOException) {
                $this->db->disconnect();
                $this->db->value('SELECT 1');
                // Die Sitzungssperre des Laufs hing an der alten Verbindung: neu holen, sonst könnte
                // ein zweiter Prozess denselben Lauf parallel bearbeiten
                if (!(bool) $this->db->value('SELECT pg_try_advisory_lock(?::int, hashtext(?))', [self::LOCK_KEY, (string) $run['id']])) {
                    throw new ImportLocked(Translator::t('import.err.lock_lost'));
                }
            }
            // Freigabe weggefallen: kein Defekt dieser Datei – anhalten statt jede weitere Datei als Fehler zu vermerken
            $finder->assertReachable((string) $e['zip_path']);
            if ($e['j_zip'] !== null) {
                $finder->assertReachable((string) $e['j_zip']);
            }
            $msg = Translator::m('import.msg.error', ['msg' => mb_substr($ex->getMessage(), 0, 500)]);
            $this->log->warning('Takeout-Datei fehlgeschlagen', ['entry' => $e['entry_name'], 'zip' => $e['zip_path'], 'error' => $ex->getMessage()]);
            $this->db->exec("UPDATE import_entries SET state = 'error', message = ? WHERE id = ?", [$msg, (int) $e['id']]);
            return 'error (' . $ex->getMessage() . ')';
        }
    }

    /**
     * @param array<string, mixed> $run
     * @param array<string, mixed> $e
     * @param array{people: array<string, string>, album: array<string, array{id: string, title: string}|null>} $cache
     */
    private function importEntryUnchecked(array $run, array $e, SourceFinder $finder, ImportOptions $o, array &$cache, int $maxPending): string
    {
        $runId = (string) $run['id'];
        $userId = (int) $run['user_id'];
        $size = (int) $e['size'];
        $folder = (string) $e['folder'];
        $basename = (string) $e['basename'];

        // Sehr große Einträge (Direktmodus): beim Lesen verschlüsselt direkt auf die Box, nie als Ganzes in den Spool
        $useDirect = $this->direct->wants($size);
        if (!$useDirect) {
            $this->guard->waitForRoom($size, $maxPending, $o, fn () => $this->heartbeat($runId));
        }
        $src = $finder->get((string) $e['zip_path']);
        $tmp = $this->spool->path('tmp', 'imp-' . $runId . '-' . bin2hex(random_bytes(6)));
        $content = $tmp;
        try {
            if ($useDirect) {
                ['direct' => $content, 'sha' => $sha] = self::copyDirect(
                    fn () => EntryCopy::toDirect($src, (string) $e['entry_name'], $size, $this->direct, $userId, fn () => $this->heartbeat($runId)),
                );
            } else {
                $sha = $this->copyWithHash($src, (string) $e['entry_name'], $tmp, $size);
            }

            // JSON (eigenes oder von der Hauptdatei geerbtes)
            $md = null;
            $raw = null;
            if ($e['j_entry'] !== null) {
                [$arr, $raw] = $this->readJson($finder->get((string) $e['j_zip']), (string) $e['j_entry']);
                $md = TakeoutMetadata::fromArray($arr);
            }
            $inherited = $e['main_entry_id'] !== null && $e['json_entry_id'] === $e['main_json'];

            $album = $this->albumFor((int) $run['user_id'], $folder, $cache);
            $folderKind = $album !== null ? TakeoutPaths::FOLDER_ALBUM : TakeoutPaths::classifyFolder($folder, false);

            $meta = [
                'archived' => ($md->archived ?? false) || $folderKind === TakeoutPaths::FOLDER_ARCHIVE,
                'trashed' => ($md->trashed ?? false) || $folderKind === TakeoutPaths::FOLDER_TRASH,
                'is_favorite' => $md->favorited ?? false,
                'description' => $md?->description,
                'latitude' => $md?->latitude,
                'longitude' => $md?->longitude,
                'altitude' => $md?->altitude,
            ];
            if ($md !== null && $md->takenTimestamp !== null) {
                $meta['taken_at'] = gmdate('Y-m-d\TH:i:s\Z', $md->takenTimestamp);
                $meta['taken_at_source'] = 'json';
            } else {
                // Direktmodus: keine lokale Datei – das EXIF-Datum ergänzt media.extract (Dateidatum gilt als unsicher)
                $probe = $useDirect ? null : $this->exif->probe($tmp);
                if ($probe !== null) {
                    $meta['taken_at'] = $probe['taken_at'];
                    $meta['taken_at_source'] = 'exif';
                    if ($probe['offset_min'] !== null) {
                        $meta['taken_at_offset_min'] = $probe['offset_min'];
                    }
                } else {
                    $mtime = $src->stat((string) $e['entry_name'])->mtime ?? 0;
                    $meta['taken_at'] = gmdate('Y-m-d\TH:i:s\Z', $mtime > 0 ? $mtime : time());
                    $meta['taken_at_source'] = 'file';
                }
            }

            $origName = $basename;
            if ($md !== null && $md->title !== null && !$inherited
                && TakeoutPaths::mediaExt($md->title) === TakeoutPaths::mediaExt($basename)) {
                $origName = $md->title;
            }
            $takeoutPath = ($folder !== '' ? $folder . '/' : '') . $basename;
            $source = [
                'origin' => 'google_takeout',
                'original_filename' => TakeoutPaths::ingestFilename($origName),
                'takeout_path' => $takeoutPath,
                'takeout_album' => $album['title'] ?? null,
                'takeout_device_folder' => $md?->deviceFolder,
            ];
            $realName = $src->rawName((string) $e['entry_name']);
            if ($realName !== (string) $e['entry_name']) {
                // Name war kein gültiges UTF-8: Original-Bytes in raw_json vermerken
                $raw = $raw instanceof \stdClass ? $raw : new \stdClass();
                $raw->_luma = ['original_name_hex' => bin2hex($realName), 'name_conversion' => 'ISO-8859-1 nach UTF-8'];
            }
            if ($raw !== null) {
                $source['raw_json'] = $raw;
            }

            // previewDelay 0: der Server erzeugt die Vorschauen sofort selbst (Job preview.ensure)
            $res = $this->ingest->ingest($userId, $content, $sha, $meta, $source, null, 0);
        } catch (\Throwable $ex) {
            if ($content instanceof DirectBlob) {
                // nicht übernommen: Segmente wieder freigeben (ein späterer Versuch beginnt von vorn)
                $this->direct->discard([$content->blobId]);
            }
            throw $ex;
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
        if (is_callable($o->afterIngest)) {
            ($o->afterIngest)($e);
        }

        $mediaId = $res['media_id'];
        $state = $res['created'] ? 'imported' : 'duplicate';
        if (!$res['created'] && $this->isOwnEarlierImport($runId, (int) $e['id'], $mediaId, $takeoutPath)) {
            // Abbruch zwischen Ingest und Statusvermerk: die Datei wurde von diesem Lauf bereits angelegt
            $state = 'imported';
        }

        $notTrashed = !$meta['trashed'];
        $notArchived = !$meta['archived'];
        $this->db->transaction(function (Database $db) use ($res, $mediaId, $md, $userId, $album, $sha, $state, $e, $runId, $notTrashed, $notArchived, &$cache): void {
            if (!$res['created']) {
                $this->mergeIntoExisting($mediaId, $md, $runId, (int) $e['id'], $notTrashed, $notArchived);
            }
            if ($md !== null && $md->people !== []) {
                $this->linkPeople($userId, $mediaId, $md->people, $cache);
            }
            if ($album !== null) {
                $db->exec('INSERT INTO album_items (album_id, media_id) VALUES (?, ?) ON CONFLICT DO NOTHING', [$album['id'], $mediaId]);
            }
            $db->exec(
                "UPDATE import_entries SET sha256 = ?, media_id = ?, state = ?,
                        message = CASE WHEN (message LIKE 'import.msg.error%' OR message LIKE 'Fehler:%') THEN NULL ELSE message END WHERE id = ?",
                [Database::bytes($sha), $mediaId, $state, (int) $e['id']],
            );
        });
        return $state;
    }

    /**
     * Streamt den Eintrag nach $tmp und rechnet dabei SHA-256 (und CRC-32 gegen die ZIP-Angabe).
     *
     * @return string SHA-256 binär
     */
    private function copyWithHash(ImportSource $src, string $entryName, string $tmp, int $expectedSize): string
    {
        return EntryCopy::toFile($src, $entryName, $tmp, $expectedSize);
    }

    /**
     * Direktmodus-Kopie: Storage Box nicht erreichbar → Lauf anhalten (später an derselben Stelle fortsetzen) statt
     * jeden weiteren großen Eintrag als Fehler zu vermerken.
     *
     * @param callable(): array{direct: DirectBlob, sha: string} $copy
     * @return array{direct: DirectBlob, sha: string}
     */
    public static function copyDirect(callable $copy): array
    {
        try {
            return $copy();
        } catch (StorageUnavailableException $e) {
            throw new ImportInterrupted(Translator::t('import.err.storage_unreachable', ['msg' => $e->getMessage()]), 0, $e);
        }
    }

    /** Hat ein früherer (abgebrochener) Versuch dieses Laufs die Datei bereits als erste Quelle angelegt? */
    private function isOwnEarlierImport(string $runId, int $entryId, string $mediaId, string $takeoutPath): bool
    {
        return (bool) $this->db->value(
            "SELECT EXISTS (SELECT 1 FROM media_sources WHERE media_id = ? AND is_primary AND origin = 'google_takeout' AND takeout_path = ?)
                AND NOT EXISTS (SELECT 1 FROM import_entries WHERE run_id = ? AND media_id = ? AND state = 'imported' AND id <> ?)",
            [$mediaId, $takeoutPath, $runId, $mediaId, $entryId],
        );
    }

    /**
     * Duplikat: Favorit per ODER, Beschreibung/Ort nur wenn noch leer.
     *
     * Kommt das Duplikat aus einem normalen Ordner (nicht Papierkorb/Archiv) und hat DIESER Lauf das Medium selbst
     * in Papierkorb bzw. Archiv gelegt (es gibt einen 'imported'-Eintrag dieses Laufs), wird das zurückgenommen:
     * Das Ergebnis hängt so nicht von der Reihenfolge der ZIPs ab. Von früheren Läufen, vom Handy oder vom Nutzer
     * gesetzte Zustände bleiben unangetastet.
     */
    private function mergeIntoExisting(string $mediaId, ?TakeoutMetadata $md, string $runId, int $entryId, bool $notTrashed, bool $notArchived): void
    {
        $ownCreation = "EXISTS (SELECT 1 FROM import_entries WHERE run_id = ? AND media_id = ? AND state = 'imported' AND id <> ?)";
        if ($notTrashed) {
            $this->db->exec("UPDATE media SET trashed_at = NULL WHERE id = ? AND trashed_at IS NOT NULL AND $ownCreation", [$mediaId, $runId, $mediaId, $entryId]);
        }
        if ($notArchived) {
            $this->db->exec("UPDATE media SET archived_at = NULL WHERE id = ? AND archived_at IS NOT NULL AND $ownCreation", [$mediaId, $runId, $mediaId, $entryId]);
        }
        if ($md === null) {
            return;
        }
        $sets = [];
        $params = [];
        if ($md->favorited) {
            $sets[] = 'is_favorite = true';
        }
        if ($md->description !== null) {
            $sets[] = "description = CASE WHEN description IS NULL OR description = '' THEN ? ELSE description END";
            $params[] = $md->description;
        }
        if ($md->latitude !== null && $md->longitude !== null) {
            $sets[] = 'latitude = CASE WHEN latitude IS NULL OR longitude IS NULL THEN ?::float8 ELSE latitude END';
            $sets[] = 'longitude = CASE WHEN latitude IS NULL OR longitude IS NULL THEN ?::float8 ELSE longitude END';
            $sets[] = 'altitude = CASE WHEN latitude IS NULL OR longitude IS NULL THEN ?::float8 ELSE altitude END';
            array_push($params, $md->latitude, $md->longitude, $md->altitude);
        }
        if ($sets === []) {
            return;
        }
        // latitude/longitude werden in einer Anweisung gelesen (alte Werte) – Reihenfolge der SET-Klauseln ist unkritisch
        $params[] = $mediaId;
        $this->db->exec('UPDATE media SET ' . implode(', ', $sets) . ' WHERE id = ?', $params);
    }

    /**
     * @param list<string> $names
     * @param array{people: array<string, string>, album: array<string, array{id: string, title: string}|null>} $cache
     */
    private function linkPeople(int $userId, string $mediaId, array $names, array &$cache): void
    {
        foreach ($names as $name) {
            $pid = $cache['people'][$name] ?? null;
            if ($pid === null) {
                $pid = $this->db->value('SELECT id FROM people WHERE user_id = ? AND name = ?', [$userId, $name]);
                if ($pid === null) {
                    $this->db->exec('INSERT INTO people (user_id, name) VALUES (?, ?) ON CONFLICT (user_id, name) DO NOTHING', [$userId, $name]);
                    $pid = $this->db->value('SELECT id FROM people WHERE user_id = ? AND name = ?', [$userId, $name]);
                }
                $pid = (string) $pid;
                $cache['people'][$name] = $pid;
            }
            $this->db->exec('INSERT INTO media_people (media_id, person_id) VALUES (?, ?) ON CONFLICT DO NOTHING', [$mediaId, $pid]);
        }
    }

    /**
     * @param array{people: array<string, string>, album: array<string, array{id: string, title: string}|null>} $cache
     * @return array{id: string, title: string}|null
     */
    private function albumFor(int $userId, string $folder, array &$cache): ?array
    {
        if (!array_key_exists($folder, $cache['album'])) {
            $row = $this->db->one(
                "SELECT id, title FROM albums WHERE user_id = ? AND origin = 'google_takeout' AND external_ref = ?",
                [$userId, $folder],
            );
            $cache['album'][$folder] = $row === null ? null : ['id' => (string) $row['id'], 'title' => (string) $row['title']];
        }
        return $cache['album'][$folder];
    }

    // ---------------------------------------------------------------------------------------------------------
    // Phase 4: Verknüpfen
    // ---------------------------------------------------------------------------------------------------------

    /**
     * Bearbeitete Versionen immer; Bewegungsfoto-Teile nur, wenn das Video zeitlich zum Foto passt
     * (≤ MOTION_MAX_SECONDS auseinander, geerbtes JSON = gleicher Zeitpunkt) und kurz ist (Dauer
     * unbekannt oder ≤ MOTION_MAX_DURATION_MS) – sonst würde ein eigenständiges Video gleichen
     * Namens (anderes Gerät, Frame-Export) in der App ausgeblendet.
     */
    private function linkPhase(string $runId, ImportOptions $o): void
    {
        $o->log(Translator::t('import.log.phase4'));
        $n = $this->db->exec(
            "INSERT INTO media_links (media_id, related_media_id, kind)
             SELECT e.media_id, m.media_id, CASE e.variant WHEN 'edited' THEN 'edited_from' ELSE 'motion_part' END
             FROM import_entries e JOIN import_entries m ON m.id = e.main_entry_id
             JOIN media me ON me.id = e.media_id
             JOIN media mm ON mm.id = m.media_id
             WHERE e.run_id = ? AND e.variant IN ('edited', 'motion')
               AND e.media_id <> m.media_id
               AND (e.variant = 'edited' OR (
                    abs(extract(epoch FROM me.taken_at - mm.taken_at)) <= ?
                    AND (me.duration_ms IS NULL OR me.duration_ms <= ?)))
             ON CONFLICT DO NOTHING",
            [$runId, self::MOTION_MAX_SECONDS, self::MOTION_MAX_DURATION_MS],
        );
        $o->log(Translator::t('import.log.links', ['n' => $n]));
    }

    // ---------------------------------------------------------------------------------------------------------
    // Phase 5: Packen (übrige Produkte)
    // ---------------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $run */
    private function packPhase(array $run, SourceFinder $finder, ImportOptions $o, int $maxPending): void
    {
        if (!in_array(TakeoutPaths::GROUP_OTHER, $run['products'], true)) {
            return;
        }
        $this->packer->pack($run, $finder, $o, $this->partBytes($run, $o), $maxPending, $this->ticker((string) $run['id'], 'packing'));
    }

    /** @param array<string, mixed> $run */
    private function partBytes(array $run, ImportOptions $o): int
    {
        return $o->partBytes ?? (int) ((float) ($run['stats']['options']['part_gb'] ?? ImportOptions::DEFAULT_PART_GB) * 1073741824);
    }

    /** @return callable(int, int): void Lebenszeichen + Fortschritt einer Teilphase */
    private function ticker(string $runId, string $phase): callable
    {
        return function (int $done, int $total) use ($runId, $phase): void {
            $this->heartbeat($runId);
            $this->patchStats($runId, ['progress' => ['phase' => $phase, 'done' => $done, 'total' => $total]]);
        };
    }

    // ---------------------------------------------------------------------------------------------------------
    // Abschluss
    // ---------------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $run */
    private function finish(array $run): void
    {
        $runId = (string) $run['id'];
        $stats = (new ImportReport($this->db))->computeStats($runId);
        // Nicht lesbare Quellen (defekte ZIPs): der Lauf ist unvollständig und gilt NICHT als abgeschlossen.
        // Die lesbaren Daten sind importiert; der Lauf steht auf 'failed' (Wiederaufnahme ab 'indexing'), Details im Bericht.
        $badSources = (int) $this->db->value("SELECT count(*) FROM import_entries WHERE run_id = ? AND entry_name = '' AND state = 'error'", [$runId]);
        if ($badSources > 0) {
            $this->patchStats($runId, $stats + ['progress' => null, 'failed_state' => 'indexing']);
            $this->db->exec("UPDATE import_runs SET state = 'failed', finished_at = now() WHERE id = ?", [$runId]);
            throw new ImportFailed(Translator::t('import.err.bad_sources', ['n' => $badSources]));
        }
        $this->patchStats($runId, $stats + ['progress' => null]);
        $groups = (new ImportReport($this->db))->groupStats($runId);
        $problems = $stats['errors'] + $stats['without_json'] + $groups['drive']['errors'] + $groups['other']['errors'];
        $archives = (int) $this->db->value("SELECT count(*) FROM import_packs WHERE run_id = ? AND state = 'imported' AND product <> ?", [$runId, TakeoutPaths::PRODUCT_TAKEOUT]);
        // Marker: Titel und Text werden erst beim Versand in der Sprache des Empfängers übersetzt
        $body = Translator::m('import.notify.done_body', [
            'imported' => $stats['imported'],
            'duplicates' => $stats['duplicates'],
            'problems' => $problems,
            'drive' => $groups['drive']['entries'] > 0 ? max(1, (int) $groups['drive']['done']) : 0,
            'archives' => $archives,
        ]);
        // erst benachrichtigen (mit Entprellung), dann abschließen: bei Abbruch dazwischen wird nichts doppelt gesendet
        $this->notifier->send(
            Notifier::INFO,
            Translator::m('import.notify.done_title'),
            $body,
            'takeout-import:' . $runId,
            86400,
        );
        $this->db->exec("UPDATE import_runs SET state = 'done', finished_at = now() WHERE id = ?", [$runId]);
        $this->log->info('Takeout-Import abgeschlossen', ['run' => $runId] + $stats);
    }

    private function failRun(string $runId, string $message): void
    {
        $current = (string) $this->db->value('SELECT state FROM import_runs WHERE id = ?', [$runId]);
        $this->patchStats($runId, ['error' => $message, 'failed_state' => $current === 'failed' ? 'indexing' : $current]);
        $this->db->exec("UPDATE import_runs SET state = 'failed', finished_at = now() WHERE id = ?", [$runId]);
    }

    // ---------------------------------------------------------------------------------------------------------
    // Hilfen
    // ---------------------------------------------------------------------------------------------------------

    /** @return array<string, mixed>|null */
    private function loadRun(string $runId): ?array
    {
        $r = $this->db->one('SELECT * FROM import_runs WHERE id = ?', [$runId]);
        if ($r === null) {
            return null;
        }
        $r['stats'] = json_decode((string) $r['stats'], true) ?: [];
        $r['products'] = self::parseProducts($r['products'] ?? null);
        return $r;
    }

    /**
     * Fehlerhafte Einträge in Drive bzw. den übrigen Produkten, die --resume bei einem abgeschlossenen Lauf erneut
     * versucht (Fotos-Fehler allein öffnen einen abgeschlossenen Lauf nicht wieder – Verhalten wie bisher).
     */
    public function retryableErrors(string $runId): int
    {
        return (int) $this->db->value(
            "SELECT count(*) FROM import_entries WHERE run_id = ? AND kind IN ('drive', 'drive_folder', 'takeout') AND state = 'error'",
            [$runId],
        );
    }

    /**
     * text[] aus PostgreSQL („{photos,drive}“) als Liste.
     *
     * @return list<string>
     */
    public static function parseProducts(mixed $value): array
    {
        if (!is_string($value) || $value === '{}' || $value === '') {
            return [TakeoutPaths::GROUP_PHOTOS];
        }
        return array_values(array_filter(explode(',', trim($value, '{}')), static fn (string $s): bool => $s !== ''));
    }

    /**
     * Lebenszeichen für die Jobqueue: lange Läufe sollen von releaseStale() (Standard 2 h) nicht als hängend gelten.
     */
    private function heartbeat(string $runId): void
    {
        $this->db->exec("UPDATE jobs SET locked_at = now() WHERE type = 'import.run' AND state = 'running' AND payload->>'run_id' = ?", [$runId]);
    }

    private function setState(string $runId, string $state): void
    {
        $this->db->exec('UPDATE import_runs SET state = ? WHERE id = ?', [$state, $runId]);
        $this->log->info('Takeout-Import: Phase', ['run' => $runId, 'state' => $state]);
    }

    /** @param array<string, mixed> $patch */
    private function patchStats(string $runId, array $patch): void
    {
        $this->db->exec('UPDATE import_runs SET stats = stats || ?::jsonb WHERE id = ?', [$patch, $runId]);
    }

    /**
     * Ist die Quelle eingebunden? Nach einem Neustart ohne eingebundene Freigabe ist /mnt/import ein leeres Verzeichnis
     * auf der SSD: der Lauf (als Job automatisch fortgesetzt) würde sonst jede Datei als Fehler vermerken, die Arbeitsfläche
     * als verloren behandeln und noch nicht indizierte ZIPs gar nicht sehen. Dann lieber anhalten, bis sie wieder da ist.
     *
     * @param array<string, mixed> $run
     */
    private function assertSourceReachable(array $run): void
    {
        $root = rtrim((string) $run['source_dir'], '/');
        if (is_file($root)) {
            return;
        }
        $hint = Translator::t('import.hint.mount');
        if (!is_dir($root)) {
            throw new ImportFailed(Translator::t('import.err.dir_missing', ['dir' => $root, 'hint' => $hint]));
        }
        $done = array_map('strval', (array) ($run['stats']['indexed_sources'] ?? []));
        if ($done === []) {
            return; // noch nichts gelesen: das Indizieren meldet ein leeres Verzeichnis selbst
        }
        foreach ($done as $id) {
            if ($id !== DirectorySource::ID && file_exists($root . '/' . $id)) {
                return;
            }
            if ($id === DirectorySource::ID && array_diff(scandir($root) ?: [], ['.', '..', SourceFinder::STAGING_DIR]) !== []) {
                return; // entpackter Export: irgendetwas außer der Arbeitsfläche liegt da
            }
        }
        throw new ImportFailed(Translator::t('import.err.dir_no_zips', ['dir' => $root, 'hint' => $hint]));
    }

    /** Übrig gebliebene Arbeitsdateien eines abgebrochenen Laufs entfernen. */
    private function cleanTmp(string $runId): void
    {
        foreach (glob($this->spool->root() . '/tmp/imp-' . $runId . '-*') ?: [] as $f) {
            @unlink($f);
        }
    }

    /**
     * JSON-Datei eines Eintrags lesen.
     *
     * @return array{0: array<string, mixed>, 1: mixed} [assoziativ, Objektfassung für raw_json]
     */
    private function readJson(ImportSource $src, string $entryName): array
    {
        $h = $src->open($entryName);
        try {
            $raw = stream_get_contents($h, self::MAX_JSON_BYTES + 1);
        } finally {
            fclose($h);
        }
        if ($raw === false || $raw === '') {
            throw new \RuntimeException(Translator::t('import.err.json_empty'));
        }
        if (strlen($raw) > self::MAX_JSON_BYTES) {
            throw new \RuntimeException(Translator::t('import.err.json_big'));
        }
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        $raw = str_replace('\u0000', '', $raw); // jsonb verträgt kein NUL
        try {
            $assoc = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            $obj = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException(Translator::t('import.err.json_invalid', ['msg' => $e->getMessage()]), 0, $e);
        }
        if (!is_array($assoc)) {
            throw new \RuntimeException(Translator::t('import.err.json_not_object'));
        }
        return [$assoc, $obj];
    }
}
