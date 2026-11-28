<?php

declare(strict_types=1);

namespace Polder\Media;

use Polder\Db\Database;

/**
 * Änderungs-Feed: Einträge aus „changes“ nach dem Cursor, je Entität dedupliziert,
 * mit dem aktuellen Zustand (oder als gelöscht).
 *
 * Lückenlos auch bei parallelen Transaktionen: seq wird beim Einfügen vergeben, sichtbar wird
 * eine Zeile erst beim Commit – in anderer Reihenfolge. Daher werden nur Zeilen abgeschlossener
 * Transaktionen ausgeliefert (txid < xmin des aktuellen Snapshots, d. h. alle älteren
 * Transaktionen sind beendet), sortiert nach (txid, seq). Später sichtbar werdende Zeilen
 * gehören zu Transaktionen mit txid ≥ xmin und liegen damit immer hinter dem Cursor.
 *
 * Cursor (für die App undurchsichtig): "<txid>-<seq>". Ältere rein numerische Cursor
 * (nur seq) werden weiter angenommen. Cursor aus der Zukunft (z. B. nach einer Wiederherstellung
 * der Datenbank) oder vor dem bereinigten Teil des Protokolls → CursorInvalidException (409 cursor_invalid).
 */
final class SyncService
{
    public const PRUNED_KEY = 'changes:pruned';

    public function __construct(
        private readonly Database $db,
        private readonly MediaRepository $media,
        private readonly MediaPresenter $presenter,
        private readonly CollectionRepository $collections,
        private readonly SourceRules $rules,
    ) {
    }

    public static function isValidCursor(string $cursor): bool
    {
        return $cursor === '' || (bool) preg_match('/^(\d{1,18}|\d{1,19}-\d{1,18})$/', $cursor);
    }

    /** Alles vor diesem Cursor ist abgeschlossen und in einem danach gelesenen Stand enthalten. */
    public function currentCursor(int $userId): string
    {
        return $this->snapshotXmin() . '-0';
    }

    /**
     * @return array<string, mixed>
     * @throws CursorInvalidException Cursor aus der Zukunft (z. B. nach DB-Wiederherstellung) oder älter als das
     *         bereinigte Änderungsprotokoll → die App macht eine Erstsynchronisierung
     */
    public function changes(int $userId, string $cursor, int $limit): array
    {
        // Dateien haben einen eigenen Feed (GET /files/changes, Polder\Files\FileChanges)
        ['rows' => $rows, 'cursor' => $newCursor, 'hasMore' => $hasMore] = $this->read($userId, $cursor, $limit, ['media', 'album', 'person']);

        $ids = ['media' => [], 'album' => [], 'person' => []];
        foreach ($rows as $r) {
            $ids[(string) $r['entity']][(string) $r['entity_id']] = true;
        }
        $mediaIds = array_keys($ids['media']);
        $albumIds = array_keys($ids['album']);
        $personIds = array_keys($ids['person']);

        $mediaRows = $this->media->findMany($userId, $mediaIds);
        $presentMedia = $this->presenter->presentMany($userId, $mediaRows);
        $foundMedia = array_column($presentMedia, 'id');
        $albums = $this->collections->albums($userId, $albumIds);
        $people = $this->collections->people($userId, $personIds);

        return [
            'cursor' => $newCursor,
            'hasMore' => $hasMore,
            'media' => $presentMedia,
            'deletedMedia' => array_values(array_diff($mediaIds, $foundMedia)),
            'albums' => $albums,
            'deletedAlbums' => array_values(array_diff($albumIds, array_column($albums, 'id'))),
            'people' => $people,
            'deletedPeople' => array_values(array_diff($personIds, array_column($people, 'id'))),
            'sourceRulesVersion' => $this->rules->version(),
        ];
    }

    /**
     * Einträge des Änderungsprotokolls nach dem Cursor (nur abgeschlossene Transaktionen, sortiert nach
     * (txid, seq)) für die angegebenen Entitäten, samt neuem Cursor. Gemeinsam für /sync/changes und
     * /files/changes.
     *
     * @param list<string> $entities
     * @return array{rows: list<array<string, mixed>>, cursor: string, hasMore: bool} rows: seq, entity, entity_id, txid_s
     * @throws CursorInvalidException
     */
    public function read(int $userId, string $cursor, int $limit, array $entities): array
    {
        if (!self::isValidCursor($cursor)) {
            throw new \InvalidArgumentException('Cursor ungültig');
        }
        $legacySeq = null;
        if ($cursor === '') {
            [$txid, $seq] = ['0', 0];
        } elseif (!str_contains($cursor, '-')) {
            // alter Cursor = reine seq: ab dort, neue Position (txid, seq) beginnt vorne
            [$txid, $seq, $legacySeq] = ['0', 0, (int) $cursor];
        } else {
            [$txid, $seqStr] = explode('-', $cursor, 2);
            $seq = (int) $seqStr;
            $txid = ltrim($txid, '0') ?: '0';
        }
        // Grenze vor dem Lesen bestimmen: alle Transaktionen mit txid < xmin sind beendet
        $xmin = $this->snapshotXmin();
        $this->assertCursorUsable($userId, $txid, $legacySeq, $xmin);
        // Sortierung über die xid8-Spalte selbst (nicht über die Textform: „10001“ < „9998“)
        $rows = $this->db->all(
            'SELECT c.seq, c.entity, c.entity_id, c.txid::text AS txid_s FROM changes c
             WHERE c.user_id = ? AND (c.txid, c.seq) > (?::xid8, ?) AND c.txid < ?::xid8 AND c.seq > ?
               AND c.entity = ANY(?::text[])
             ORDER BY c.txid, c.seq LIMIT ?',
            [$userId, $txid, $seq, $xmin, $legacySeq ?? 0, '{' . implode(',', $entities) . '}', $limit + 1],
        );
        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            array_pop($rows);
        }
        if ($hasMore) {
            $last = $rows[count($rows) - 1];
            $newCursor = $last['txid_s'] . '-' . (int) $last['seq'];
        } elseif (self::compareXid($xmin, $txid) > 0 || $legacySeq !== null) {
            // Alles bis zur Grenze geliefert: Cursor auf die Grenze vorrücken
            $newCursor = $xmin . '-0';
        } else {
            $newCursor = $txid . '-' . $seq;
        }
        return ['rows' => $rows, 'cursor' => $newCursor, 'hasMore' => $hasMore];
    }

    /**
     * Ein gültiger Cursor liegt nie hinter der aktuellen Grenze (xmin wächst monoton) und nie vor dem
     * bereinigten Teil des Protokolls.
     */
    private function assertCursorUsable(int $userId, string $txid, ?int $legacySeq, string $xmin): void
    {
        if (self::compareXid($txid, $xmin) > 0) {
            throw new CursorInvalidException('Cursor liegt in der Zukunft');
        }
        if ($legacySeq !== null && $legacySeq > (int) $this->db->value('SELECT coalesce(max(seq), 0) FROM changes')) {
            throw new CursorInvalidException('Cursor liegt in der Zukunft');
        }
        $pruned = $this->db->value("SELECT value->>'txid' FROM system_state WHERE key = ?", [self::PRUNED_KEY . ':' . $userId]);
        if (is_string($pruned) && $pruned !== '' && self::compareXid($pruned, $txid) >= 0) {
            throw new CursorInvalidException('Cursor ist älter als das aufbewahrte Änderungsprotokoll');
        }
    }

    /**
     * Änderungsprotokoll bereinigen: Einträge außerhalb der Aufbewahrungsfrist löschen – nur solche vor
     * der ältesten noch aufzubewahrenden Transaktion, damit die Reihenfolge (txid, seq) lückenlos bleibt.
     * Je Nutzer wird die höchste gelöschte txid gemerkt; ältere Cursor dieses Nutzers → cursor_invalid.
     *
     * @return int gelöschte Zeilen
     */
    public function prune(int $retentionDays, int $batch = 50000): int
    {
        $boundary = (string) ($this->db->value(
            'SELECT min(txid)::text FROM changes WHERE created_at >= now() - make_interval(days => ?)',
            [$retentionDays],
        ) ?? $this->snapshotXmin());
        // Grenze je Nutzer zuerst merken (lieber einmal zu früh cursor_invalid als eine Lücke)
        foreach ($this->db->all(
            'SELECT user_id, max(txid)::text AS t FROM changes WHERE txid < ?::xid8 GROUP BY user_id',
            [$boundary],
        ) as $r) {
            $this->db->exec(
                "INSERT INTO system_state (key, value, updated_at) VALUES (?, jsonb_build_object('txid', ?::text), now())
                 ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()
                 WHERE (system_state.value->>'txid')::xid8 < (EXCLUDED.value->>'txid')::xid8",
                [self::PRUNED_KEY . ':' . (int) $r['user_id'], (string) $r['t']],
            );
        }
        $total = 0;
        do {
            $n = $this->db->exec(
                'DELETE FROM changes WHERE seq IN (SELECT seq FROM changes WHERE txid < ?::xid8 LIMIT ?)',
                [$boundary, $batch],
            );
            $total += $n;
        } while ($n === $batch);
        return $total;
    }

    private function snapshotXmin(): string
    {
        return (string) $this->db->value('SELECT pg_snapshot_xmin(pg_current_snapshot())::text');
    }

    /** Vergleich zweier xid8-Werte als Dezimalzeichenketten (ohne führende Nullen). */
    private static function compareXid(string $a, string $b): int
    {
        return strlen($a) <=> strlen($b) ?: strcmp($a, $b);
    }
}
