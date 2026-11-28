<?php

declare(strict_types=1);

namespace Polder\Import\Matching;

use Polder\Import\TakeoutPaths;
use Polder\Media\MediaTypes;
use Polder\I18n\Translator;

/**
 * Ordnet Mediendateien eines Ordners (über alle ZIPs hinweg) ihren JSON-Dateien zu. Rein, ohne DB/IO.
 *
 * Reihenfolge (nur noch nicht zugeordnete Dateien/JSONs nehmen an späteren Durchgängen teil):
 *   1. JSON-Feld title == Dateiname
 *   2. exakte Namen <datei>.json / <datei>.supplemental-metadata.json
 *   3. gekürzte Namen (Google kürzt auf ~51 Zeichen): eindeutiger Präfixabgleich
 *   4. Duplikatzähler: IMG(1).jpg ↔ IMG.jpg(1).json / IMG.jpg.supplemental-metadata(1).json
 *   5. Begleitdateien erben das JSON der Hauptdatei (bearbeitete Versionen, Bewegungsfoto-Videos)
 * Mehrdeutigkeit (mehrere Kandidaten oder ein JSON für mehrere Dateien) → kein Match.
 */
final class FolderMatcher
{
    /** Endungen von „bearbeitet“-Versionen vor der Dateiendung („IMG_1-bearbeitet.jpg“). Leicht erweiterbar. */
    public const EDITED_SUFFIXES = [
        'bearbeitet', 'edited', 'modifié', 'modifie', 'modificato', 'editado', 'bewerkt', 'redigerad', 'redigeret',
        'muokattu', 'edytowane', 'düzenlendi', 'editat', 'upravené', 'szerkesztett', 'отредактировано', '編集済み',
    ];

    /** Videoendungen, die neben einem gleichnamigen Foto als Bewegungs-/Live-Foto-Teil gelten. */
    public const MOTION_VIDEO_EXT = ['mp4', 'mov', 'mp'];

    public const SUPPLEMENTAL = '.supplemental-metadata';

    /** Kürzeste Präfixlänge (Zeichen) für gekürzte JSON-Namen. */
    public const PREFIX_MIN = 10;

    /** Wird sogar der Mediennamen selbst gekürzt, ist der JSON-Name (ohne „.json“) mindestens so lang. */
    public const NAME_CUT_MIN = 40;

    /**
     * @param array<int, string> $media id => Dateiname (basename) der Mediendateien im Ordner
     * @param array<int, array{name: string, title: ?string}> $json id => JSON-Dateiname und Inhalt des Feldes title
     * @return array<int, MatchResult> je Medien-ID
     */
    public function match(array $media, array $json): array
    {
        // --- Indizes -------------------------------------------------------------------------------------------
        /** @var array<int, array{b: string, stem: string, ext: string, base: string, n: int, t: string}> $parsed */
        $parsed = [];
        $names = [];
        foreach ($media as $id => $name) {
            $p = self::parseMedia(TakeoutPaths::nfc($name));
            $parsed[$id] = $p;
            $names[$p['b']] = true;
        }
        /** @var array<string, array<int, list<int>>> $byCore */
        $byCore = [];
        /** @var array<string, list<int>> $byTitle */
        $byTitle = [];
        /** @var array<int, array{core: string, m: int, name: string}> $jinfo */
        $jinfo = [];
        foreach ($json as $jid => $j) {
            $name = TakeoutPaths::nfc($j['name']);
            if (strcasecmp(substr($name, -5), '.json') !== 0) {
                continue;
            }
            $k = substr($name, 0, -5);
            $m = 0;
            if (preg_match('/^(.*)\((\d+)\)$/su', $k, $mm) === 1) {
                $k = $mm[1];
                $m = (int) $mm[2];
            }
            $jinfo[$jid] = ['core' => $k, 'm' => $m, 'name' => $name];
            $byCore[$k][$m][] = $jid;
            if ($j['title'] !== null && $j['title'] !== '') {
                $byTitle[TakeoutPaths::nfc($j['title'])][] = $jid;
            }
        }

        $unmatched = array_fill_keys(array_keys($media), true);
        /** @var array<int, true> $claimed */
        $claimed = [];
        /** @var array<int, array{0: int, 1: string}> $assigned media id => [json id, how] */
        $assigned = [];
        /** @var array<int, string> $notes */
        $notes = [];

        // --- 1. Titel ------------------------------------------------------------------------------------------
        $this->pass(MatchResult::HOW_TITLE, $parsed, $unmatched, $claimed, $assigned, $notes, function (array $m) use ($byTitle, $jinfo, $names): array {
            $ids = $byTitle[$m['b']] ?? [];
            if ($ids === []) {
                return [];
            }
            $same = array_values(array_filter($ids, static fn (int $j): bool => $jinfo[$j]['m'] === $m['n']));
            if ($same === []) {
                // ein JSON mit Zähler gehört zur „(n)“-Datei, falls es diese gibt
                $same = array_values(array_filter($ids, static function (int $j) use ($jinfo, $m, $names): bool {
                    $c = $jinfo[$j]['m'];
                    return !($c > 0 && $c !== $m['n'] && isset($names[self::withCounter($m['b'], $c)]));
                }));
            }
            $out = [];
            foreach ($same as $j) {
                $core = $jinfo[$j]['core'];
                $out[] = [$j, $core === $m['b'] . self::SUPPLEMENTAL ? 0 : ($core === $m['b'] ? 1 : 2)];
            }
            return $out;
        });

        // --- 2. exakte Namen -----------------------------------------------------------------------------------
        $this->pass(MatchResult::HOW_EXACT, $parsed, $unmatched, $claimed, $assigned, $notes, function (array $m) use ($byCore): array {
            $out = [];
            foreach ([$m['b'] . self::SUPPLEMENTAL, $m['b']] as $rank => $core) {
                foreach ($byCore[$core][0] ?? [] as $j) {
                    $out[] = [$j, $rank];
                }
            }
            return $out;
        });

        // --- 3. gekürzte Namen ---------------------------------------------------------------------------------
        $this->pass(MatchResult::HOW_TRUNCATED, $parsed, $unmatched, $claimed, $assigned, $notes, function (array $m) use ($byCore): array {
            return self::prefixCandidates($byCore, [$m['b'] . self::SUPPLEMENTAL, $m['b']], 0, $m['b']);
        });

        // --- 4. Duplikatzähler ---------------------------------------------------------------------------------
        $this->pass(MatchResult::HOW_COUNTER, $parsed, $unmatched, $claimed, $assigned, $notes, function (array $m) use ($byCore): array {
            if ($m['n'] === 0) {
                return [];
            }
            $out = [];
            foreach ([$m['t'] . self::SUPPLEMENTAL, $m['t']] as $rank => $core) {
                foreach ($byCore[$core][$m['n']] ?? [] as $j) {
                    $out[] = [$j, $rank];
                }
            }
            foreach (self::prefixCandidates($byCore, [$m['t'] . self::SUPPLEMENTAL, $m['t']], $m['n'], $m['t']) as [$j, $rank]) {
                $out[] = [$j, $rank + 2];
            }
            return $out;
        });

        // --- 5. Begleitdateien ---------------------------------------------------------------------------------
        [$mains, $variants, $mainNotes] = $this->companions($parsed);

        $results = [];
        foreach ($parsed as $id => $_) {
            $json = null;
            $how = MatchResult::HOW_NONE;
            $note = null;
            if (isset($assigned[$id])) {
                [$json, $how] = $assigned[$id];
            } elseif (isset($mains[$id], $assigned[$mains[$id]])) {
                $json = $assigned[$mains[$id]][0];
                $how = MatchResult::HOW_INHERITED;
            }
            if ($json === null) {
                if (isset($notes[$id])) {
                    $how = MatchResult::HOW_AMBIGUOUS;
                    $note = $notes[$id];
                } elseif (isset($mainNotes[$id])) {
                    $how = MatchResult::HOW_AMBIGUOUS;
                    $note = $mainNotes[$id];
                } else {
                    $note = Translator::m('import.msg.no_json_found');
                }
            }
            $results[$id] = new MatchResult($json, $mains[$id] ?? null, $variants[$id] ?? null, $how, $note);
        }
        return $results;
    }

    /**
     * @param array<int, array{b: string, stem: string, ext: string, base: string, n: int, t: string}> $parsed
     * @param array<int, true> $unmatched
     * @param array<int, true> $claimed
     * @param array<int, array{0: int, 1: string}> $assigned
     * @param array<int, string> $notes
     * @param callable(array{b: string, stem: string, ext: string, base: string, n: int, t: string}): list<array{0: int, 1: int}> $candidates
     */
    private function pass(string $how, array $parsed, array &$unmatched, array &$claimed, array &$assigned, array &$notes, callable $candidates): void
    {
        /** @var array<int, list<int>> $proposals */
        $proposals = [];
        foreach (array_keys($unmatched) as $mid) {
            $best = null;
            $ids = [];
            foreach ($candidates($parsed[$mid]) as [$j, $rank]) {
                if (isset($claimed[$j])) {
                    continue;
                }
                if ($best === null || $rank < $best) {
                    $best = $rank;
                    $ids = [$j => true];
                } elseif ($rank === $best) {
                    $ids[$j] = true;
                }
            }
            if ($ids === []) {
                continue;
            }
            if (count($ids) === 1) {
                $proposals[(int) array_key_first($ids)][] = $mid;
            } else {
                $notes[$mid] = Translator::m('import.msg.ambiguous_json', ['n' => count($ids)]);
            }
        }
        foreach ($proposals as $j => $mids) {
            if (count($mids) === 1) {
                $mid = $mids[0];
                $assigned[$mid] = [$j, $how];
                $claimed[$j] = true;
                unset($unmatched[$mid], $notes[$mid]);
            } else {
                foreach ($mids as $mid) {
                    $notes[$mid] = Translator::m('import.msg.ambiguous_media', ['n' => count($mids)]);
                }
            }
        }
    }

    /**
     * JSON-Kandidaten, deren Kern ein echtes Präfix (Kürzung) einer erwarteten Namensform ist.
     *
     * @param array<string, array<int, list<int>>> $byCore
     * @param list<string> $forms erwartete Namensformen, bevorzugte zuerst
     * @return list<array{0: int, 1: int}>
     */
    private static function prefixCandidates(array $byCore, array $forms, int $counter, string $mediaName): array
    {
        $out = [];
        $mediaLen = mb_strlen($mediaName);
        foreach ($forms as $rank => $form) {
            $chars = preg_split('//u', $form, -1, PREG_SPLIT_NO_EMPTY);
            if ($chars === false) {
                continue;
            }
            $len = count($chars);
            $prefix = '';
            for ($i = 1; $i < $len; $i++) {
                $prefix .= $chars[$i - 1];
                if ($i < self::PREFIX_MIN || !isset($byCore[$prefix][$counter])) {
                    continue;
                }
                if ($i < $mediaLen && $i < self::NAME_CUT_MIN) {
                    continue; // Mediennamen selbst gekürzt: nur plausibel bei langen Namen
                }
                foreach ($byCore[$prefix][$counter] as $j) {
                    $out[] = [$j, $rank];
                }
            }
        }
        return $out;
    }

    /**
     * Begleitdateien: bearbeitete Versionen und Bewegungsfoto-Videos → Hauptdatei.
     *
     * @param array<int, array{b: string, stem: string, ext: string, base: string, n: int, t: string}> $parsed
     * @return array{0: array<int, int>, 1: array<int, string>, 2: array<int, string>} [mainId, variant, Hinweis bei Mehrdeutigkeit]
     */
    private function companions(array $parsed): array
    {
        $re = '/^(.+)-(' . implode('|', array_map(static fn (string $s): string => preg_quote($s, '/'), self::EDITED_SUFFIXES)) . ')(\(\d+\))?$/iu';
        /** @var array<string, list<int>> $byStem */
        $byStem = [];
        /** @var array<int, string> $editedOf id => Stamm der Hauptdatei */
        $editedOf = [];
        foreach ($parsed as $id => $p) {
            $byStem[$p['stem']][] = $id;
            if (preg_match($re, $p['stem'], $m) === 1) {
                $editedOf[$id] = $m[1];
            }
        }
        $mains = [];
        $variants = [];
        $notes = [];
        foreach ($parsed as $id => $p) {
            if (isset($editedOf[$id])) {
                $cands = array_values(array_filter(
                    $byStem[$editedOf[$id]] ?? [],
                    static fn (int $c): bool => $c !== $id && !isset($editedOf[$c]),
                ));
                $same = array_values(array_filter($cands, static fn (int $c): bool => strtolower($parsed[$c]['ext']) === strtolower($p['ext'])));
                $pick = $same !== [] ? $same : $cands;
                if (count($pick) === 1) {
                    $mains[$id] = $pick[0];
                    $variants[$id] = MatchResult::VARIANT_EDITED;
                } elseif (count($pick) > 1) {
                    $notes[$id] = Translator::m('import.msg.ambiguous_edit');
                }
                continue;
            }
            if (in_array(TakeoutPaths::mediaExt($p['b']), self::MOTION_VIDEO_EXT, true)) {
                $cands = [];
                foreach (array_unique([$p['stem'], $p['b']]) as $stem) {
                    foreach ($byStem[$stem] ?? [] as $c) {
                        if ($c !== $id && !isset($editedOf[$c]) && MediaTypes::typeForExt(TakeoutPaths::mediaExt($parsed[$c]['b'])) === 'image') {
                            $cands[$c] = true;
                        }
                    }
                }
                if (count($cands) === 1) {
                    $mains[$id] = (int) array_key_first($cands);
                    $variants[$id] = MatchResult::VARIANT_MOTION;
                }
            }
        }
        return [$mains, $variants, $notes];
    }

    /**
     * @return array{b: string, stem: string, ext: string, base: string, n: int, t: string}
     */
    public static function parseMedia(string $basename): array
    {
        $ext = pathinfo($basename, PATHINFO_EXTENSION);
        $stem = pathinfo($basename, PATHINFO_FILENAME);
        $base = $stem;
        $n = 0;
        if (preg_match('/^(.*)\((\d+)\)$/su', $stem, $m) === 1 && $m[1] !== '') {
            $base = $m[1];
            $n = (int) $m[2];
        }
        return ['b' => $basename, 'stem' => $stem, 'ext' => $ext, 'base' => $base, 'n' => $n, 't' => $ext === '' ? $base : $base . '.' . $ext];
    }

    /** „IMG_1.jpg“ + 2 → „IMG_1(2).jpg“ */
    public static function withCounter(string $basename, int $n): string
    {
        $ext = pathinfo($basename, PATHINFO_EXTENSION);
        $stem = pathinfo($basename, PATHINFO_FILENAME);
        return $stem . '(' . $n . ')' . ($ext === '' ? '' : '.' . $ext);
    }
}
