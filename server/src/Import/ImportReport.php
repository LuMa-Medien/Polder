<?php

declare(strict_types=1);

namespace Polder\Import;

use Polder\Db\Database;
use Polder\Import\Source\DirectorySource;
use Polder\Import\Source\SourceFinder;
use Polder\I18n\Translator;

/** Statistik und Bericht eines Importlaufs (für Abschluss, import:status und import:report). */
final class ImportReport
{
    // Übersetzungsschlüssel (Marker): Ausgabe über Translator::render()/t() in der Sprache des Empfängers
    public const ZIPS_DELETABLE = 'import.zips_deletable';

    public const CAT_ERROR = 'import.cat.error';
    public const CAT_NO_JSON = 'import.cat.no_json';
    public const CAT_AMBIGUOUS = 'import.cat.ambiguous';
    public const CAT_NOTE = 'import.cat.note';
    public const CAT_SKIPPED = 'import.cat.skipped';
    public const CAT_ORPHAN_JSON = 'import.cat.orphan_json';

    /** Bezeichnung einer Produktgruppe (photos, drive, other) in der aktuellen Sprache. */
    public static function groupLabel(string $group): string
    {
        return Translator::t('import.group.' . $group);
    }

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return array{total: int, imported: int, duplicates: int, without_json: int, errors: int, bytes: int, ambiguous: int, skipped: int, orphan_json: int, albums: int}
     */
    public function computeStats(string $runId): array
    {
        $r = $this->db->one(
            "SELECT
                count(*) FILTER (WHERE kind = 'media') AS total,
                count(*) FILTER (WHERE kind = 'media' AND state = 'imported') AS imported,
                count(*) FILTER (WHERE kind = 'media' AND state = 'duplicate') AS duplicates,
                count(*) FILTER (WHERE kind = 'media' AND json_entry_id IS NULL AND state IN ('imported', 'duplicate')) AS without_json,
                count(*) FILTER (WHERE state = 'error' AND coalesce(product_group, 'photos') = 'photos') AS errors,
                coalesce(sum(size) FILTER (WHERE kind = 'media' AND state = 'imported'), 0) AS bytes,
                count(*) FILTER (WHERE kind = 'media' AND json_entry_id IS NULL AND (message LIKE 'import.msg.ambiguous%' OR message LIKE 'Mehrdeutig%')) AS ambiguous,
                count(*) FILTER (WHERE kind = 'other' AND state = 'skipped' AND message IS NOT NULL AND coalesce(product_group, 'photos') = 'photos') AS skipped,
                count(*) FILTER (WHERE kind = 'json' AND state = 'skipped') AS orphan_json
             FROM import_entries WHERE run_id = ?",
            [$runId],
        ) ?? [];
        $albums = (int) $this->db->value(
            "SELECT count(*) FROM albums a JOIN import_runs r ON r.user_id = a.user_id
             WHERE r.id = ? AND a.origin = 'google_takeout'
               AND a.external_ref IN (SELECT folder FROM import_entries WHERE run_id = ? AND kind = 'media')",
            [$runId, $runId],
        );
        return [
            'total' => (int) ($r['total'] ?? 0),
            'imported' => (int) ($r['imported'] ?? 0),
            'duplicates' => (int) ($r['duplicates'] ?? 0),
            'without_json' => (int) ($r['without_json'] ?? 0),
            'errors' => (int) ($r['errors'] ?? 0),
            'bytes' => (int) ($r['bytes'] ?? 0),
            'ambiguous' => (int) ($r['ambiguous'] ?? 0),
            'skipped' => (int) ($r['skipped'] ?? 0),
            'orphan_json' => (int) ($r['orphan_json'] ?? 0),
            'albums' => $albums,
        ];
    }

    /**
     * Fortschritt je Produktgruppe.
     *
     * entries/done/open/errors/bytes/bytes_done: Einträge der Gruppe (Fotos: nur Mediendateien), done = übernommen
     * (bzw. als Duplikat erkannt), open = noch zu tun; staged: übrige Produkte im TAR, noch nicht gepackt;
     * excluded/excluded_bytes: Einträge der Gruppe, die der Lauf nicht übernimmt (nicht ausgewählt);
     * parts/parts_done: TAR-Teile der übrigen Produkte.
     *
     * @return array<string, array{selected: bool, entries: int, done: int, open: int, staged: int, errors: int, bytes: int, bytes_done: int, excluded: int, excluded_bytes: int, parts: int, parts_done: int}>
     */
    public function groupStats(string $runId): array
    {
        $products = ImportRunner::parseProducts($this->db->value('SELECT products FROM import_runs WHERE id = ?', [$runId]));
        $rows = $this->db->all(
            "SELECT CASE WHEN e.kind IN ('drive', 'drive_folder') THEN 'drive' WHEN e.kind = 'takeout' THEN 'other'
                         WHEN e.kind = 'other' AND e.state = 'skipped' AND e.product_group IS NOT NULL
                              AND NOT (r.products @> ARRAY[e.product_group]) THEN e.product_group || ':excluded'
                         WHEN e.kind = 'media' THEN 'photos' ELSE 'photos:rest' END AS g,
                    count(*) AS n,
                    count(*) FILTER (WHERE e.state IN ('imported', 'duplicate')) AS done,
                    count(*) FILTER (WHERE e.state IN ('indexed', 'matched', 'staged')) AS open,
                    count(*) FILTER (WHERE e.state = 'staged') AS staged,
                    count(*) FILTER (WHERE e.state = 'error') AS errors,
                    coalesce(sum(e.size), 0) AS bytes,
                    coalesce(sum(e.size) FILTER (WHERE e.state IN ('imported', 'duplicate')), 0) AS bytes_done
             FROM import_entries e JOIN import_runs r ON r.id = e.run_id
             WHERE e.run_id = ? AND e.entry_name <> ''
             GROUP BY 1",
            [$runId],
        );
        $out = [];
        foreach (TakeoutPaths::GROUPS as $g) {
            $out[$g] = ['selected' => in_array($g, $products, true), 'entries' => 0, 'done' => 0, 'open' => 0, 'staged' => 0, 'errors' => 0,
                'bytes' => 0, 'bytes_done' => 0, 'excluded' => 0, 'excluded_bytes' => 0, 'parts' => 0, 'parts_done' => 0];
        }
        foreach ($rows as $r) {
            [$g, $sub] = array_pad(explode(':', (string) $r['g'], 2), 2, '');
            if ($sub === 'excluded') {
                $out[$g]['excluded'] += (int) $r['n'];
                $out[$g]['excluded_bytes'] += (int) $r['bytes'];
            } elseif ($sub === 'rest') {
                // JSON/Album-Metadaten der Fotos zählen nur bei den Fehlern mit
                $out[$g]['errors'] += (int) $r['errors'];
            } else {
                foreach (['done', 'open', 'staged', 'errors', 'bytes', 'bytes_done'] as $k) {
                    $out[$g][$k] += (int) $r[$k];
                }
                $out[$g]['entries'] += (int) $r['n'];
            }
        }
        $packs = $this->db->one(
            "SELECT count(*) AS parts, count(*) FILTER (WHERE state = 'imported') AS done FROM import_packs WHERE run_id = ?",
            [$runId],
        ) ?? [];
        $out[TakeoutPaths::GROUP_OTHER]['parts'] = (int) ($packs['parts'] ?? 0);
        $out[TakeoutPaths::GROUP_OTHER]['parts_done'] = (int) ($packs['done'] ?? 0);
        return $out;
    }

    /**
     * Dürfen die ZIP-Dateien gelöscht werden? Nur wenn der Lauf abgeschlossen ist, alle drei Produktgruppen
     * übernommen sind (oder im Export nicht vorkommen), keine Fehler und keine unlesbaren Quellen bestehen.
     *
     * @return array{complete: bool, missing: list<string>, notes: list<string>}
     * @phpstan-impure
     */
    public function completion(string $runId): array
    {
        $run = $this->db->one('SELECT state FROM import_runs WHERE id = ?', [$runId]);
        $missing = [];
        $notes = [];
        if ($run === null) {
            return ['complete' => false, 'missing' => [Translator::t('import.rep.run_missing')], 'notes' => []];
        }
        if ($run['state'] !== 'done') {
            $missing[] = Translator::t('import.rep.not_done', ['state' => (string) $run['state']]);
        }
        $legacy = (bool) $this->db->value("SELECT EXISTS (SELECT 1 FROM import_entries WHERE run_id = ? AND product_group IS NULL AND entry_name <> '')", [$runId]);
        foreach ($this->groupStats($runId) as $g => $s) {
            $label = self::groupLabel($g);
            if (!$s['selected']) {
                if ($s['excluded'] > 0) {
                    $missing[] = Translator::t('import.rep.not_selected_n', ['label' => $label, 'n' => $s['excluded'], 'size' => self::size($s['excluded_bytes'])]);
                } elseif ($legacy) {
                    $missing[] = Translator::t('import.rep.not_selected', ['label' => $label]);
                }
                continue;
            }
            if ($s['open'] > 0) {
                $missing[] = Translator::t('import.rep.open', ['label' => $label, 'n' => $s['open']]);
            }
            if ($s['errors'] > 0) {
                $missing[] = Translator::t('import.rep.errors', ['label' => $label, 'n' => $s['errors']]);
            }
            if ($g === TakeoutPaths::GROUP_OTHER && $s['parts_done'] < $s['parts']) {
                $missing[] = Translator::t('import.rep.parts', ['label' => $label, 'n' => $s['parts'] - $s['parts_done'], 'total' => $s['parts']]);
            }
        }
        $bad = (int) $this->db->value("SELECT count(*) FROM import_entries WHERE run_id = ? AND entry_name = '' AND state = 'error'", [$runId]);
        if ($bad > 0) {
            $missing[] = Translator::t('import.rep.bad_zips', ['n' => $bad]);
        }
        // ZIP-Dateien, die erst nach dem Indizieren in die Quelle kamen (Kopieren noch nicht fertig), hat der Lauf nie gesehen
        $unread = $this->unreadSources($runId);
        if ($unread === null) {
            $notes[] = Translator::t('import.rep.source_unreachable');
        } elseif ($unread !== []) {
            $names = array_map(static fn (string $s): string => $s === DirectorySource::ID ? Translator::t('import.rep.loose_files') : $s, array_slice($unread, 0, 3));
            $missing[] = Translator::t('import.rep.unread', ['n' => count($unread), 'names' => implode(', ', $names)]);
        }
        // Übernommen heißt auch: verschlüsselt auf der Storage Box und dort geprüft. Solange importierte Originale/Dateien
        // nur im Spool (Server-SSD) liegen, sind die ZIPs die einzige zweite Kopie. (Nur Takeout-Daten des Kontos zählen,
        // laufende Handy-Uploads nicht.)
        $unsafe = (int) $this->db->value(
            "SELECT count(*) FROM blobs b JOIN import_runs r ON r.user_id = b.user_id
             WHERE r.id = ? AND b.kind IN ('original', 'file') AND b.state NOT IN ('verified', 'deleting', 'deleted')
               AND (EXISTS (SELECT 1 FROM media m JOIN media_sources s ON s.media_id = m.id
                            WHERE m.original_blob_id = b.id AND s.origin = 'google_takeout')
                 OR EXISTS (SELECT 1 FROM file_versions v JOIN file_nodes n ON n.id = v.node_id
                            WHERE v.blob_id = b.id AND n.origin IN ('google_drive', 'google_takeout')))",
            [$runId],
        );
        if ($unsafe > 0) {
            $missing[] = Translator::t('import.rep.unsafe', ['n' => $unsafe]);
        }
        $skipped = $this->computeStats($runId)['skipped'];
        if ($skipped > 0) {
            $notes[] = Translator::t('import.rep.skipped_note', ['n' => $skipped]);
        }
        return ['complete' => $missing === [], 'missing' => $missing, 'notes' => $notes];
    }

    /**
     * Quellen (ZIP-Dateien, lose Dateien) im Importverzeichnis, die der Lauf weder gelesen noch als unlesbar vermerkt hat.
     *
     * @return list<string>|null Quell-Kennungen; null = Importverzeichnis nicht erreichbar
     * @phpstan-impure
     */
    public function unreadSources(string $runId): ?array
    {
        $run = $this->db->one('SELECT source_dir, stats FROM import_runs WHERE id = ?', [$runId]);
        if ($run === null) {
            return [];
        }
        try {
            $sources = (new SourceFinder((string) $run['source_dir']))->discover();
        } catch (\RuntimeException) {
            return null;
        }
        $stats = json_decode((string) $run['stats'], true);
        $known = array_flip(array_map('strval', (array) (is_array($stats) ? ($stats['indexed_sources'] ?? []) : [])));
        foreach ($this->db->all("SELECT zip_path FROM import_entries WHERE run_id = ? AND entry_name = '' AND state = 'error'", [$runId]) as $r) {
            $known[(string) $r['zip_path']] = true;
        }
        $out = [];
        foreach ($sources as $s) {
            if (!isset($known[$s->id()])) {
                $out[] = $s->id();
            }
        }
        return $out;
    }

    /**
     * Abschlusszeilen für import:status/import:report.
     *
     * @return list<string>
     */
    public function completionLines(string $runId): array
    {
        $c = $this->completion($runId);
        $lines = $c['complete'] ? [Translator::t(self::ZIPS_DELETABLE)] : [Translator::t('import.rep.not_finished')];
        foreach ($c['missing'] as $m) {
            $lines[] = '  - ' . $m;
        }
        foreach ($c['notes'] as $n) {
            $lines[] = Translator::t('import.rep.note_line', ['note' => $n]);
        }
        return $lines;
    }

    /**
     * Tabellenzeilen „Produktgruppe | Einträge | übernommen | offen | Fehler | Daten“.
     *
     * @return list<list<string|int>>
     */
    public function groupTable(string $runId): array
    {
        $rows = [];
        foreach ($this->groupStats($runId) as $g => $s) {
            $label = self::groupLabel($g);
            if (!$s['selected']) {
                $rows[] = [$label, $s['excluded'], Translator::t('import.rep.not_selected_cell'), '', '', self::size($s['excluded_bytes'])];
                continue;
            }
            $open = (string) $s['open'];
            if ($g === TakeoutPaths::GROUP_OTHER && $s['parts'] > 0) {
                $open .= Translator::t('import.rep.tar_hint', ['staged' => $s['staged'], 'done' => $s['parts_done'], 'total' => $s['parts']]);
            }
            $rows[] = [$label, $s['entries'], $s['done'], $open, $s['errors'], self::size($s['bytes_done']) . ' / ' . self::size($s['bytes'])];
        }
        return $rows;
    }

    public static function size(int $bytes): string
    {
        return $bytes >= 1073741824 ? sprintf('%.2f GB', $bytes / 1073741824) : sprintf('%.1f MB', $bytes / 1048576);
    }

    /** @return array<string, int> Anzahl Einträge je Zustand (nur Medien) */
    public function stateCounts(string $runId): array
    {
        $out = [];
        foreach ($this->db->all("SELECT state, count(*) AS n FROM import_entries WHERE run_id = ? AND kind = 'media' GROUP BY state ORDER BY state", [$runId]) as $r) {
            $out[(string) $r['state']] = (int) $r['n'];
        }
        return $out;
    }

    /**
     * Alle Problemfälle mit Pfad und Grund.
     *
     * @return list<array{category: string, zip: string, entry: string, reason: string}>
     */
    public function problems(string $runId): array
    {
        $rows = $this->db->all(
            "SELECT zip_path, entry_name, kind, state, json_entry_id, message FROM import_entries
             WHERE run_id = ? AND (
                    state = 'error'
                 OR (kind = 'media' AND (json_entry_id IS NULL OR message IS NOT NULL) AND state IN ('imported', 'duplicate', 'matched'))
                 OR (kind = 'other' AND state = 'skipped' AND message IS NOT NULL)
                 OR (kind = 'json' AND state = 'skipped')
                 OR (kind IN ('drive', 'drive_folder', 'takeout') AND message IS NOT NULL))
             ORDER BY zip_path, entry_name",
            [$runId],
        );
        $out = [];
        foreach ($rows as $r) {
            $msg = (string) ($r['message'] ?? '');
            if ($r['state'] === 'error') {
                $cat = self::CAT_ERROR;
            } elseif ($r['kind'] === 'json') {
                $cat = self::CAT_ORPHAN_JSON;
            } elseif ($r['kind'] === 'other') {
                $cat = self::CAT_SKIPPED;
            } elseif (in_array($r['kind'], ['drive', 'drive_folder', 'takeout'], true)) {
                $cat = self::CAT_NOTE;
            } elseif ($r['json_entry_id'] === null) {
                $cat = str_starts_with($msg, 'import.msg.ambiguous') || str_starts_with($msg, 'Mehrdeutig') ? self::CAT_AMBIGUOUS : self::CAT_NO_JSON;
                $msg = $msg !== '' ? $msg : 'import.rep.no_json_assigned';
            } else {
                $cat = self::CAT_NOTE;
            }
            // In der DB stehen Marker (Schlüssel + Parameter); hier in der Sprache des Empfängers
            $out[] = ['category' => $cat, 'zip' => (string) $r['zip_path'], 'entry' => (string) $r['entry_name'], 'reason' => Translator::render($msg)];
        }
        return $out;
    }
}
