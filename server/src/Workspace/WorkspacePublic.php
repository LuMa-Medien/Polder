<?php

declare(strict_types=1);

namespace Polder\Workspace;

use Polder\I18n\Translator;
use Polder\Db\Database;
use Polder\Files\FileAccess;
use Polder\Files\FileContentStore;
use Polder\Files\FileNames;
use Polder\Files\FilePlaybacks;
use Polder\Files\FilePreviews;
use Polder\Files\FileRepository;
use Polder\Files\FileService;
use Polder\Http\ApiException;
use Polder\Http\Input;
use Polder\Http\Time;
use Polder\Storage\DirectBlob;
use Polder\Upload\UploadService;
use Psr\Http\Message\StreamInterface;
use Psr\Log\LoggerInterface;

/**
 * Öffentlicher Zugriff über einen Workspace-Link (docs/API.md „Workspaces“, Öffentlicher Zugriff): Ordner
 * ansehen, signierte Download-URLs ausstellen und Dateien hochladen. Der Link ist bereits geprüft
 * (WorkspaceMiddleware → WorkspaceContext); Knoten kommen ausschließlich über WorkspaceAccess::node().
 *
 * Hochladen: Inhalt immer übertragen (keine „exists“-Abkürzung), nie überschreiben und nie eine neue Version –
 * gleicher Name → „Name (2).ext“ (FileService::placeFile mit on_conflict rename). Unterordner aus relativePath
 * werden sicher angelegt bzw. wiederverwendet (belegt eine Datei den Namen: „Ordner (2)“). Wer nur hochladen darf,
 * erfährt nichts über vorhandene Inhalte: Antworten und Fehlercodes hängen nicht davon ab, und der Abschluss nennt
 * ihm den angefragten statt des tatsächlichen Namens.
 */
final class WorkspacePublic
{
    public const DOWNLOAD_TTL = 600;
    public const MAX_DEPTH = 10;
    public const DAY_MAX_FILES = 2000;
    public const DAY_MAX_BYTES = 214_748_364_800;

    public function __construct(
        private readonly Database $db,
        private readonly WorkspaceAccess $access,
        private readonly WorkspaceTokens $tokens,
        private readonly WorkspaceActivity $activity,
        private readonly WorkspaceNotifier $notifier,
        private readonly FileRepository $repo,
        private readonly FileService $files,
        private readonly FileContentStore $contents,
        private readonly UploadService $uploads,
        private readonly LoggerInterface $log,
        private readonly WorkspaceConsent $consent,
        private readonly WorkspaceUploadRecords $records,
        private readonly FilePlaybacks $playbacks,
    ) {
    }

    /** @return array<string, mixed> GET /public/workspace */
    public function info(WorkspaceContext $ctx): array
    {
        if ($ctx->passwordRequired && !$ctx->unlocked) {
            return ['name' => $ctx->workspaceName, 'passwordRequired' => true, 'unlocked' => false];
        }
        return [
            'name' => $ctx->workspaceName,
            'ownerName' => $ctx->ownerName,
            'canUpload' => $ctx->canUpload,
            'canView' => $ctx->canView,
            'passwordRequired' => $ctx->passwordRequired,
            'unlocked' => true,
            'expiresAt' => $ctx->expiresAt,
            'maxFileBytes' => $ctx->maxFileBytes,
        ] + $this->consent->publicInfo($ctx);
    }

    /**
     * Kinder eines Ordners im Teilbaum („root“ = Zielordner).
     *
     * @return array<string, mixed>
     */
    public function children(WorkspaceContext $ctx, string $arg, ?string $cursor, int $limit, string $sort, string $order): array
    {
        self::assertView($ctx);
        $folder = $this->access->nodeArg($ctx, $arg);
        if ($folder['kind'] !== 'folder') {
            throw ApiException::notFound();
        }
        $page = $this->repo->children($ctx->ownerId, $folder, $cursor, $limit, $sort, $order);
        // Urhebernennung je Datei aus Link-Uploads (ohne Nutzungsrechtstext)
        $credits = $this->records->publicAttribution(array_values(array_map(
            fn (array $r): string => (string) $r['id'],
            array_filter($page['items'], fn (array $r): bool => $r['kind'] === 'file' && $r['origin'] === 'workspace'),
        )));
        return [
            'path' => $this->access->path($folder),
            'items' => array_map(fn (array $r): array => [
                'id' => (string) $r['id'],
                'kind' => (string) $r['kind'],
                'name' => (string) $r['name'],
                'size' => $r['kind'] === 'file' ? (int) $r['size'] : 0,
                'mimeType' => $r['kind'] === 'file' ? (string) ($r['mime'] ?? 'application/octet-stream') : null,
                'modifiedAt' => Time::iso($r['modified_at']),
                'childCount' => $r['child_count'] === null ? null : (int) $r['child_count'],
                'attribution' => $credits[(string) $r['id']] ?? null,
                // wie FileNode.preview, ohne videoCodec
                'preview' => FilePreviews::present($r, false),
            ], $page['items']),
            'nextCursor' => $page['next'],
        ];
    }

    /**
     * Signierte Download-URL (Datei: Inhalt, Ordner: ZIP), 10 min gültig, gebunden an Link, Knoten und Passwortstand.
     * Mit $playbackId: Abspielversion der Datei (LRV bzw. vom PC erzeugt, wie children[].preview.playback).
     *
     * @return array{url: string, expiresAt: string|null}
     */
    public function download(WorkspaceContext $ctx, string $arg, ?string $playbackId = null): array
    {
        self::assertView($ctx);
        $node = $this->access->nodeArg($ctx, $arg);
        $size = $node['kind'] === 'file' ? (int) $node['size'] : null;
        if ($playbackId !== null) {
            if ($node['kind'] !== 'file') {
                throw ApiException::notFound();
            }
            $size = (int) $this->playback($ctx, $node, $playbackId)['version']['size'];
        }
        $expires = time() + self::DOWNLOAD_TTL;
        $signed = $this->tokens->signDownload($ctx->linkId, (string) $node['id'], $expires, $ctx->passwordVersion, $playbackId);
        $isFile = $node['kind'] === 'file';
        $this->activity->record($ctx->workspaceId, $ctx->linkId, $isFile ? 'download' : 'zip', (string) $node['name'], $size);
        return ['url' => '/api/v1/public/workspace/dl/' . $signed, 'expiresAt' => Time::fromUnix($expires)];
    }

    /**
     * Signierte URL auflösen: gültiger Link mit Ansehen-Recht, gleicher Passwortstand, Knoten im Teilbaum (bei einer
     * Abspielversion zusätzlich: noch gültig, eine LRV selbst ebenfalls im Teilbaum). Alles andere → 404.
     *
     * @return array{ctx: WorkspaceContext, node: array<string, mixed>, playback: array<string, mixed>|null}
     */
    public function resolveDownload(string $signed): array
    {
        $claims = $this->tokens->verifyDownload($signed) ?? throw ApiException::notFound();
        $ctx = $this->access->byId($claims['link_id']);
        if ($ctx === null || !$ctx->canView || $ctx->passwordVersion !== $claims['password_version']) {
            throw ApiException::notFound();
        }
        if ($ctx->needsTouch) {
            $this->access->touch($ctx->linkId);
        }
        $node = $this->access->node($ctx, $claims['node_id']);
        $playback = null;
        if ($claims['playback_id'] !== null) {
            if ($node['kind'] !== 'file') {
                throw ApiException::notFound();
            }
            $playback = $this->playback($ctx, $node, $claims['playback_id']);
        }
        return ['ctx' => $ctx, 'node' => $node, 'playback' => $playback];
    }

    /**
     * Abspielversion einer Datei im Teilbaum (wie children[].preview.playback); eine LRV muss selbst im Teilbaum liegen.
     *
     * @param array<string, mixed> $node aus WorkspaceAccess::node()
     * @return array{source: string, lrv_id: ?string, name: string, version: array<string, mixed>}
     */
    private function playback(WorkspaceContext $ctx, array $node, string $playbackId): array
    {
        $row = $this->repo->find($ctx->ownerId, (string) $node['id']) ?? throw ApiException::notFound();
        $p = $this->playbacks->resolve($row, $playbackId);
        if ($p['lrv_id'] !== null) {
            $this->access->node($ctx, $p['lrv_id']);
        }
        return $p;
    }

    // --- Hochladen ---------------------------------------------------------------------------------

    /** @return array<string, mixed> 201 { uploadId, offset, chunkSize, expiresAt } */
    public function openUpload(WorkspaceContext $ctx, Input $in): array
    {
        self::assertUpload($ctx);
        $sha = $in->string('sha256', true, 64, '/^[0-9a-fA-F]{64}$/');
        // Obergrenze ist maxFileBytes des Links (413), nicht die allgemeine Upload-Grenze
        $size = $in->int('size', true, 0);
        $modified = $in->timestamp('modifiedAt');
        $mime = $in->string('mimeType', false, 100, '#^[a-z0-9.+-]+/[a-z0-9.+-]+$#i');
        $uploader = $in->string('uploaderName', false, 100);
        if ($uploader !== null) {
            $uploader = trim($uploader);
            if (preg_match('/\p{Cc}/u', $uploader)) {
                $in->addError('uploaderName', 'err.no_control_characters');
            }
            $uploader = $uploader === '' ? null : $uploader;
        }
        $relative = $in->raw('relativePath');
        if ($relative !== null && !is_string($relative)) {
            $in->addError('relativePath', 'err.text_expected');
        }
        $consent = $this->consent->uploadInput($ctx, $in, $uploader);
        $in->validate();
        $name = FileNames::normalize($in->raw('name'));
        $parts = is_string($relative) ? FileNames::splitPath(str_replace('\\', '/', $relative), 'relativePath') : [];
        if (count($parts) > self::MAX_DEPTH) {
            throw ApiException::validation(['relativePath' => Translator::m('err.max_levels', ['max' => self::MAX_DEPTH])]);
        }
        $sha = strtolower((string) $sha);
        $size = (int) $size;
        if ($size === 0 && $sha !== FileService::EMPTY_SHA256) {
            throw ApiException::validation(['sha256' => 'err.does_not_match_an_empty_file']);
        }
        if ($size > $ctx->maxFileBytes) {
            throw ApiException::payloadTooLarge('err.file_larger_than_this_link_allows');
        }
        $key = 'ws:' . $ctx->linkId . ':' . mb_strtolower(implode('/', $parts)) . ':' . mb_strtolower($name);
        $this->assertDayLimits($ctx, $size, $sha, $key);
        if ($consent['textId'] !== null && $consent['text'] !== null) {
            // Volltext schon jetzt festhalten: eine spätere Textänderung betrifft diesen Upload nicht
            $this->consent->storeText($ctx->ownerId, $consent['textId'], $consent['text']);
        }
        $upload = $this->uploads->openWorkspace($ctx->ownerId, $ctx->linkId, $sha, $size, [
            'key' => $key,
            'name' => $name,
            'path' => $parts,
            'modifiedAt' => $modified?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP'),
            'mimeType' => $mime,
            'uploaderName' => $uploader,
            'attribution' => $consent['attribution'],
            'usageRightsAccepted' => $consent['textId'],
        ]);
        return [
            'uploadId' => (string) $upload['id'],
            'offset' => (int) $upload['received'],
            'chunkSize' => UploadService::CHUNK_SIZE,
            'expiresAt' => Time::iso($upload['expires_at']),
        ];
    }

    /** @return array<string, mixed> offener Upload dieses Links */
    public function upload(WorkspaceContext $ctx, string $uploadId): array
    {
        self::assertUpload($ctx);
        return $this->uploads->get($ctx->ownerId, $uploadId, $ctx->linkId);
    }

    public function append(WorkspaceContext $ctx, string $uploadId, int $offset, StreamInterface $body, ?int $contentLength): int
    {
        self::assertUpload($ctx);
        return $this->uploads->append($ctx->ownerId, $uploadId, $offset, $body, $contentLength, $ctx->linkId);
    }

    /**
     * Abschluss: Hash prüfen (UploadService::finish), Inhalt übernehmen, Unterordner sicherstellen, Datei als
     * „Name (2).ext“ einordnen, Zähler/Aktivität/Push. Der Link wird in derselben Transaktion erneut geprüft.
     *
     * @return array{name: string, size: int}
     */
    public function complete(WorkspaceContext $ctx, string $uploadId): array
    {
        self::assertUpload($ctx);
        $placed = $this->uploads->finish($ctx->ownerId, $uploadId, function (array $upload, string|DirectBlob $path, string $sha) use ($ctx): array {
            $t = json_decode((string) $upload['target'], true);
            if (!is_array($t) || !is_string($t['name'] ?? null)) {
                throw new \RuntimeException('Upload-Ziel fehlt');
            }
            $parts = array_values(array_filter(is_array($t['path'] ?? null) ? $t['path'] : [], 'is_string'));
            $size = (int) $upload['size'];
            $uploader = is_string($t['uploaderName'] ?? null) ? $t['uploaderName'] : null;
            $attribution = is_array($t['attribution'] ?? null) ? $t['attribution'] : null;
            $textId = is_string($t['usageRightsAccepted'] ?? null) ? $t['usageRightsAccepted'] : null;
            $linked = null;
            try {
                return $this->db->transaction(function (Database $db) use ($ctx, $upload, $path, $sha, $t, $parts, $size, $uploader, $attribution, $textId, &$linked): array {
                    // Sperrreihenfolge: Workspace → Link → Inhalt (lockSha) → Baum (lockTree). Widerruf und Löschen
                    // warten auf diesen Abschluss bzw. gewinnen – dann ist der Link hier nicht mehr gültig (404).
                    $db->value('SELECT id FROM workspaces WHERE id = ? FOR NO KEY UPDATE', [$ctx->workspaceId]);
                    $link = $db->one(
                        "SELECT l.label, w.folder_id FROM workspace_links l JOIN workspaces w ON w.id = l.workspace_id
                         JOIN users u ON u.id = w.owner_id AND u.status = 'active'
                         WHERE l.id = ? AND l.can_upload AND l.revoked_at IS NULL AND (l.expires_at IS NULL OR l.expires_at > now())
                         FOR SHARE OF l",
                        [$ctx->linkId],
                    ) ?? throw ApiException::notFound();
                    FileContentStore::lockSha($db, $ctx->ownerId, $sha);
                    $blobId = $this->contents->obtain($db, $ctx->ownerId, $sha, $path, $size, true, $linked)['blob_id'];
                    $db->exec("UPDATE uploads SET state = 'complete', updated_at = now() WHERE id = ? AND state = 'open'", [$upload['id']]);
                    FileAccess::lockTree($db, $ctx->ownerId);
                    $parent = $this->ensureFolders($db, $ctx->ownerId, $link['folder_id'] === null ? null : (string) $link['folder_id'], $parts);
                    $device = 'Workspace-Link: ' . $link['label'] . ($uploader !== null ? ' – ' . $uploader : '');
                    $result = $this->files->placeFile($db, [
                        'owner_id' => $ctx->ownerId,
                        'parent_id' => $parent,
                        'name' => (string) $t['name'],
                        'blob_id' => $blobId,
                        'sha256' => $sha,
                        'size' => $size,
                        'modified_at' => is_string($t['modifiedAt'] ?? null) ? $t['modifiedAt'] : null,
                        'mime' => is_string($t['mimeType'] ?? null) ? $t['mimeType'] : null,
                        'origin' => 'workspace',
                        'on_conflict' => 'rename',
                        'base_version_id' => null,
                        'actor' => $ctx->ownerId,
                        'session_id' => null,
                        'device_name' => $device,
                    ]);
                    $name = (string) $db->value('SELECT name FROM file_nodes WHERE id = ?', [$result['node_id']]);
                    $db->exec('UPDATE workspace_links SET upload_count = upload_count + 1, upload_bytes = upload_bytes + ? WHERE id = ?', [$size, $ctx->linkId]);
                    $db->exec('UPDATE workspaces SET notify_pending = notify_pending + 1 WHERE id = ?', [$ctx->workspaceId]);
                    $this->records->record($db, (string) $result['node_id'], $ctx, (string) $link['label'], $uploader, $attribution, $textId);
                    $this->activity->record($ctx->workspaceId, $ctx->linkId, 'upload', $name, $size, $uploader, $attribution, $textId !== null);
                    return ['name' => $name, 'requested' => (string) $t['name'], 'node_id' => $result['node_id'], 'size' => $size];
                });
            } catch (\Throwable $e) {
                if (is_string($linked) && is_file($linked)) {
                    @unlink($linked);
                }
                throw $e;
            }
        }, $ctx->linkId);
        $this->log->info('Workspace-Upload abgeschlossen', ['workspace' => $ctx->workspaceId, 'link' => $ctx->linkId, 'node' => $placed['node_id']]);
        $this->notifier->uploaded($ctx->workspaceId);
        // Nur wer ansehen darf, erfährt den tatsächlichen Namen (sonst verriete „Name (2)“ eine vorhandene Datei)
        return ['name' => $ctx->canView ? $placed['name'] : $placed['requested'], 'size' => $placed['size']];
    }

    /**
     * Unterordner unterhalb des Zielordners sicherstellen (unter lockTree). Vorhandene Ordner werden
     * wiederverwendet; belegt eine Datei den Namen, wird der nächste freie bzw. vorhandene „Name (n)“-Ordner genommen.
     *
     * @param list<string> $names bereits geprüfte Namen
     */
    private function ensureFolders(Database $db, int $owner, ?string $folderId, array $names): string
    {
        $ok = $folderId !== null && $db->value(
            "SELECT 1 FROM file_nodes WHERE id = ? AND owner_id = ? AND kind = 'folder' AND trashed_at IS NULL",
            [$folderId, $owner],
        ) !== null;
        if (!$ok) {
            throw ApiException::notFound();
        }
        $current = (string) $folderId;
        foreach ($names as $name) {
            for ($n = 1; ; $n++) {
                if ($n > 1000) {
                    throw ApiException::conflict('err.no_free_folder_name_found');
                }
                $candidate = $n === 1 ? $name : FileNames::variant($name, $n, true);
                $existing = $db->one(
                    'SELECT id, kind FROM file_nodes WHERE owner_id = ? AND parent_id = ?::uuid AND lower(name) = lower(?) AND trashed_at IS NULL',
                    [$owner, $current, $candidate],
                );
                if ($existing === null) {
                    $current = (string) $db->value(
                        "INSERT INTO file_nodes (owner_id, parent_id, name, kind, origin, created_by) VALUES (?, ?, ?, 'folder', 'workspace', ?) RETURNING id",
                        [$owner, $current, $candidate, $owner],
                    );
                    break;
                }
                if ($existing['kind'] === 'folder') {
                    $current = (string) $existing['id'];
                    break;
                }
            }
        }
        return $current;
    }

    /** Höchstens DAY_MAX_FILES Dateien und DAY_MAX_BYTES je Link in 24 h (abgeschlossene + offene Uploads). */
    private function assertDayLimits(WorkspaceContext $ctx, int $size, string $sha, string $key): void
    {
        $done = $this->activity->uploadsLastDay($ctx->linkId);
        $open = $this->db->one(
            "SELECT count(*) AS n, coalesce(sum(size), 0) AS bytes FROM uploads
             WHERE workspace_link_id = ? AND state = 'open' AND expires_at > now()
               AND NOT (sha256 = decode(?, 'hex') AND target->>'key' = ?)",
            [$ctx->linkId, $sha, $key],
        );
        $files = $done['count'] + (int) ($open['n'] ?? 0);
        $bytes = $done['bytes'] + (int) ($open['bytes'] ?? 0);
        if ($files >= self::DAY_MAX_FILES || $bytes + $size > self::DAY_MAX_BYTES) {
            throw new ApiException(429, 'rate_limited', 'err.daily_limit_of_this_link_reached_try_again_later', [], ['Retry-After' => '3600']);
        }
    }

    private static function assertView(WorkspaceContext $ctx): void
    {
        if (!$ctx->canView) {
            throw new ApiException(403, 'forbidden', 'err.this_link_does_not_allow_viewing');
        }
    }

    private static function assertUpload(WorkspaceContext $ctx): void
    {
        if (!$ctx->canUpload) {
            throw new ApiException(403, 'forbidden', 'err.this_link_does_not_allow_uploading');
        }
    }
}
