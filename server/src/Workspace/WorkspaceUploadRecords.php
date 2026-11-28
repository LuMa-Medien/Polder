<?php

declare(strict_types=1);

namespace Polder\Workspace;

use Polder\Db\Database;
use Polder\Db\Sql;
use Polder\Files\FileAccess;
use Polder\Http\ApiException;
use Polder\Http\Time;

/**
 * Nachweis je über einen Workspace-Link hochgeladener Datei (docs/API.md „Urhebernennung und Nutzungsrechte bei
 * Link-Uploads“): Zeitpunkt, Link, Name, Urhebernennung und bestätigtes Nutzungsrecht. Dauerhaft, solange die
 * Datei existiert (file_workspace_uploads, ON DELETE CASCADE am Knoten), unabhängig von der Aktivität.
 *
 * Sichtbar für Eigentümer und Mitglieder (FileNode.workspaceUpload, Detail-Endpunkt, CSV, ZIP-Beilage);
 * Betrachter über Ansehen-Links bekommen nur die Urhebernennung (ohne Nutzungsrechtstext).
 */
final class WorkspaceUploadRecords
{
    public const ZIP_CSV = 'Urheber und Nutzungsrechte.csv';
    public const ZIP_TXT = 'Nutzungsrechte.txt';
    public const CSV_HEADER = ['Zeitpunkt', 'Pfad', 'Dateiname', 'Größe', 'Link', 'Name', 'Urhebernennung', 'Instagram', 'TikTok', 'Weitere Plattform', 'Nutzungsrecht bestätigt', 'Text-ID'];
    private const BATCH = 500;
    private const SELECT = "SELECT r.node_id, r.workspace_id, r.link_id, r.link_label, r.at, r.uploader_name, r.attribution,
            encode(r.usage_text_id, 'hex') AS text_hex";

    /** @var array<string, array<string, mixed>|null> vorab geladene Nachweise (FilePresenter::presentMany) */
    private array $preloaded = [];

    public function __construct(private readonly Database $db, private readonly FileAccess $access)
    {
    }

    /**
     * Nachweis anlegen (in der Transaktion des Upload-Abschlusses).
     *
     * @param array<string, mixed>|null $attribution
     */
    public function record(Database $db, string $nodeId, WorkspaceContext $ctx, string $linkLabel, ?string $uploaderName, ?array $attribution, ?string $textId): void
    {
        $db->exec(
            "INSERT INTO file_workspace_uploads (node_id, owner_id, workspace_id, link_id, link_label, uploader_name, attribution, usage_text_id)
             VALUES (?, ?, ?, ?, ?, ?, ?::jsonb, decode(?, 'hex'))",
            [$nodeId, $ctx->ownerId, $ctx->workspaceId, $ctx->linkId, $linkLabel, $uploaderName,
             $attribution === null ? null : json_encode($attribution, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $textId],
        );
    }

    // --- FileNode ----------------------------------------------------------------------------------

    /**
     * Nachweise für mehrere Knoten vorab laden (ein Aufruf je Seite statt je Knoten).
     *
     * @param list<string> $nodeIds
     */
    public function preload(array $nodeIds): void
    {
        foreach ($nodeIds as $id) {
            $this->preloaded[$id] = null;
        }
        foreach ($this->rows($nodeIds) as $id => $r) {
            $this->preloaded[$id] = $r;
        }
    }

    public function clearPreloaded(): void
    {
        $this->preloaded = [];
    }

    /**
     * FileNode.workspaceUpload (Eigentümer und Mitglieder; der Zugriff ist bereits geprüft) oder null.
     *
     * @return array<string, mixed>|null
     */
    public function summary(string $nodeId): ?array
    {
        $r = array_key_exists($nodeId, $this->preloaded) ? $this->preloaded[$nodeId] : ($this->rows([$nodeId])[$nodeId] ?? null);
        return $r === null ? null : self::present($r);
    }

    /**
     * GET /files/nodes/{id}/workspace-upload: wie FileNode.workspaceUpload plus Volltext. Papierkorb nur für den
     * Eigentümer (FileAccess::node), kein Zugriff bzw. kein Nachweis → 404.
     *
     * @return array<string, mixed>
     */
    public function detail(int $userId, string $nodeId): array
    {
        $node = $this->access->node($userId, $nodeId, 'viewer', true);
        $r = $this->db->one(
            self::SELECT . ", t.text FROM file_workspace_uploads r
             LEFT JOIN workspace_consent_texts t ON t.owner_id = r.owner_id AND t.text_id = r.usage_text_id
             WHERE r.node_id = ? AND r.owner_id = ?",
            [$node['id'], $node['owner_id']],
        ) ?? throw ApiException::notFound();
        $out = self::present($r);
        $out['usageRights']['text'] = is_string($r['text'] ?? null) ? $r['text'] : null;
        return $out;
    }

    /**
     * Urhebernennung für Betrachter über Ansehen-Links (children): ohne Nutzungsrecht. null, wenn weder Name noch
     * Urhebernennung angegeben wurde.
     *
     * @param list<string> $nodeIds Knoten im Teilbaum (bereits geprüft)
     * @return array<string, array{creditRequired: bool, uploaderName: ?string, instagram: ?string, tiktok: ?string, other: ?string}>
     */
    public function publicAttribution(array $nodeIds): array
    {
        $out = [];
        foreach ($this->rows($nodeIds) as $id => $r) {
            $a = self::attribution($r['attribution']);
            $name = $r['uploader_name'] === null ? null : (string) $r['uploader_name'];
            if ($a === null && $name === null) {
                continue;
            }
            $out[$id] = [
                'creditRequired' => $a['creditRequired'] ?? false,
                'uploaderName' => $name,
                'instagram' => $a['instagram'] ?? null,
                'tiktok' => $a['tiktok'] ?? null,
                'other' => $a['other'] ?? null,
            ];
        }
        return $out;
    }

    // --- CSV ---------------------------------------------------------------------------------------

    /**
     * GET /workspaces/{id}/uploads.csv: alle noch vorhandenen (nicht im Papierkorb liegenden) Link-Uploads des
     * Workspace, älteste zuerst. Pfad = Ordner der Datei ab der eigenen Wurzel („/Workspaces/…“).
     *
     * @return \Generator<int, string>
     */
    public function workspaceCsv(int $ownerId, string $workspaceId): \Generator
    {
        yield "\u{FEFF}" . self::csvLine(self::CSV_HEADER);
        $after = ['1970-01-01T00:00:00Z', '00000000-0000-0000-0000-000000000000'];
        do {
            $rows = $this->db->all(
                self::SELECT . ", n.name, n.size,
                    (SELECT coalesce(string_agg(p.name, '/' ORDER BY a.depth DESC), '') FROM file_ancestors(n.parent_id) a
                     JOIN file_nodes p ON p.id = a.node_id) AS folder_path
                 FROM file_workspace_uploads r JOIN file_nodes n ON n.id = r.node_id
                 WHERE r.workspace_id = ? AND r.owner_id = ? AND n.trashed_at IS NULL AND (r.at, r.node_id) > (?::timestamptz, ?::uuid)
                 ORDER BY r.at, r.node_id LIMIT ?",
                [$workspaceId, $ownerId, $after[0], $after[1], self::BATCH],
            );
            $lines = '';
            foreach ($rows as $r) {
                $lines .= self::csvLine(self::csvRow($r, '/' . (string) $r['folder_path'], (string) $r['name'], (int) $r['size']));
                $after = [(string) $r['at'], (string) $r['node_id']];
            }
            if ($lines !== '') {
                yield $lines;
            }
        } while (count($rows) === self::BATCH);
    }

    /**
     * Beilagen für ein ZIP: CSV der enthaltenen Link-Uploads (Pfade relativ zum ZIP) und die bestätigten Volltexte.
     * Leer, wenn keine Datei im ZIP einen Nachweis hat. Namen weichen belegten Namen der obersten Ebene aus („(2)“).
     *
     * @param array<string, array{path: string, size: int}> $files Knoten-ID → Pfad im ZIP und Größe (nur Link-Uploads)
     * @param array<string, true> $topLevel belegte Namen der obersten Ebene (klein geschrieben)
     * @return list<array{name: string, content: string}>
     */
    public function zipAttachments(array $files, array $topLevel): array
    {
        if ($files === []) {
            return [];
        }
        $rows = $this->rows(array_keys($files));
        if ($rows === []) {
            return [];
        }
        uasort($rows, fn (array $a, array $b): int => strcmp($files[(string) $a['node_id']]['path'], $files[(string) $b['node_id']]['path']));
        $csv = "\u{FEFF}" . self::csvLine(self::CSV_HEADER);
        $texts = [];
        $owner = null;
        foreach ($rows as $id => $r) {
            $path = $files[$id]['path'];
            $slash = strrpos($path, '/');
            $csv .= self::csvLine(self::csvRow($r, $slash === false ? '' : substr($path, 0, $slash), $slash === false ? $path : substr($path, $slash + 1), $files[$id]['size']));
            if ($r['text_hex'] !== null) {
                $texts[(string) $r['text_hex']] = true;
            }
            $owner ??= (int) $r['owner_id'];
        }
        $out = [['name' => self::freeName(self::ZIP_CSV, $topLevel), 'content' => $csv]];
        if ($texts !== []) {
            $body = '';
            foreach ($this->db->all(
                "SELECT encode(text_id, 'hex') AS id, text FROM workspace_consent_texts WHERE owner_id = ? AND encode(text_id, 'hex') = ANY(?::text[])
                 ORDER BY created_at, text_id",
                [$owner, '{' . implode(',', array_keys($texts)) . '}'],
            ) as $t) {
                $body .= 'Text-ID: ' . $t['id'] . "\r\n\r\n" . str_replace("\n", "\r\n", (string) $t['text']) . "\r\n\r\n";
            }
            $out[] = ['name' => self::freeName(self::ZIP_TXT, $topLevel), 'content' => "\u{FEFF}" . $body];
        }
        return $out;
    }

    /**
     * Zelle gegen CSV-Injection absichern: beginnt sie mit =, +, -, @, Tab oder CR, wird ein ' vorangestellt.
     */
    public static function csvCell(string $v): string
    {
        if ($v !== '' && str_contains("=+-@\t\r", $v[0])) {
            $v = "'" . $v;
        }
        return '"' . str_replace('"', '""', $v) . '"';
    }

    // --- intern ------------------------------------------------------------------------------------

    /** @param list<string> $cells */
    private static function csvLine(array $cells): string
    {
        return implode(';', array_map(self::csvCell(...), $cells)) . "\r\n";
    }

    /**
     * @param array<string, mixed> $r
     * @return list<string>
     */
    private static function csvRow(array $r, string $folder, string $name, int $size): array
    {
        $a = self::attribution($r['attribution']);
        return [
            (string) Time::iso($r['at']),
            $folder,
            $name,
            (string) $size,
            (string) $r['link_label'],
            (string) ($r['uploader_name'] ?? ''),
            ($a['creditRequired'] ?? false) ? 'ja' : 'nein',
            (string) ($a['instagram'] ?? ''),
            (string) ($a['tiktok'] ?? ''),
            (string) ($a['other'] ?? ''),
            $r['text_hex'] !== null ? 'ja' : 'nein',
            (string) ($r['text_hex'] ?? ''),
        ];
    }

    /** @param array<string, true> $taken */
    private static function freeName(string $name, array $taken): string
    {
        $dot = (int) strrpos($name, '.');
        for ($n = 1; ; $n++) {
            $candidate = $n === 1 ? $name : substr($name, 0, $dot) . " ($n)" . substr($name, $dot);
            if (!isset($taken[mb_strtolower($candidate)])) {
                return $candidate;
            }
        }
    }

    /**
     * @param list<string> $nodeIds
     * @return array<string, array<string, mixed>> Knoten-ID → Zeile
     */
    private function rows(array $nodeIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($nodeIds)), self::BATCH) as $chunk) {
            foreach ($this->db->all(self::SELECT . ', r.owner_id FROM file_workspace_uploads r WHERE r.node_id = ANY(?::uuid[])', [Sql::uuidArray($chunk)]) as $r) {
                $out[(string) $r['node_id']] = $r;
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private static function present(array $r): array
    {
        return [
            'at' => Time::iso($r['at']),
            'workspaceId' => (string) $r['workspace_id'],
            'linkId' => (string) $r['link_id'],
            'linkLabel' => (string) $r['link_label'],
            'uploaderName' => $r['uploader_name'] === null ? null : (string) $r['uploader_name'],
            'attribution' => self::attribution($r['attribution']),
            'usageRights' => ['accepted' => $r['text_hex'] !== null, 'textId' => $r['text_hex'] === null ? null : (string) $r['text_hex']],
        ];
    }

    /** @return array{creditRequired: bool, instagram: ?string, tiktok: ?string, other: ?string}|null */
    public static function attribution(mixed $json): ?array
    {
        $a = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($a)) {
            return null;
        }
        $s = fn (string $k): ?string => is_string($a[$k] ?? null) ? $a[$k] : null;
        return ['creditRequired' => ($a['creditRequired'] ?? false) === true, 'instagram' => $s('instagram'), 'tiktok' => $s('tiktok'), 'other' => $s('other')];
    }
}
