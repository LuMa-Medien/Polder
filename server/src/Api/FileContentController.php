<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\I18n\Translator;
use Polder\Auth\AuthMiddleware;
use Polder\Config\Config;
use Polder\Files\FileAccess;
use Polder\Files\FileRepository;
use Polder\Files\ZipStream;
use Polder\Http\ApiException;
use Polder\Http\GeneratorStream;
use Polder\Http\Input;
use Polder\Http\Range;
use Polder\Media\OriginalReader;
use Polder\Storage\StorageUnavailableException;
use Polder\Workspace\WorkspaceUploadRecords;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Factory\StreamFactory;

/**
 * Herunterladen: einzelne Datei (Range, ETag = SHA-256) und Ordner bzw. mehrere Knoten als ZIP
 * (gestreamt, ohne Zwischendatei). Gelesen wird über die Kette der Originale (OriginalReader: Spool
 * oder Storage Box, LMC1 chunkweise entschlüsselt).
 */
final class FileContentController
{
    /** Obergrenze je ZIP (ZIP_MAX_ENTRIES): ~200 Byte je Eintrag im Speicher (memory_limit 256M) */
    public const ZIP_MAX_ENTRIES = 500_000;

    public function __construct(
        private readonly FileAccess $access,
        private readonly FileRepository $repo,
        private readonly OriginalReader $reader,
        private readonly Config $config,
        private readonly WorkspaceUploadRecords $workspaceUploads,
    ) {
    }

    /** @param array<string, string> $args */
    public function content(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $id = Input::uuidArg($args['id'] ?? null);
        $node = $this->access->node($ctx->userId, $id, 'viewer', true);
        if ($node['kind'] !== 'file') {
            throw ApiException::conflict('err.folders_can_only_be_downloaded_as_a_zip');
        }
        $versionArg = Input::queryString($request, 'version');
        $version = $this->repo->version($id, $versionArg === null ? null : Input::uuidArg($versionArg))
            ?? throw ApiException::notFound();
        return $this->fileResponse($request, $response, $node, $version);
    }

    /**
     * Inhalt einer Datei ausliefern (Range, ETag = SHA-256, If-None-Match/If-Range). Auch für signierte
     * Workspace-Downloads (PublicWorkspaceController).
     *
     * @param array<string, mixed> $node Knoten (name, mime) – Zugriff bereits geprüft
     * @param array<string, mixed> $version aus FileRepository::version()
     * @param bool $inline Content-Disposition „inline“ statt „attachment“ (nur für geprüfte Bild/Video/PDF-Typen)
     * @param string $csp Content-Security-Policy der Antwort
     */
    public function fileResponse(
        Request $request,
        Response $response,
        array $node,
        array $version,
        bool $inline = false,
        string $csp = "default-src 'none'; sandbox",
    ): Response {
        $size = (int) $version['size'];
        $etag = '"' . $version['sha_hex'] . '"';

        $response = $response
            ->withHeader('Accept-Ranges', 'bytes')
            ->withHeader('ETag', $etag)
            ->withHeader('Content-Type', (string) ($node['mime'] ?? 'application/octet-stream'))
            ->withHeader('Content-Disposition', self::disposition((string) $node['name'], $inline))
            ->withHeader('Cache-Control', 'private, max-age=0, must-revalidate')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            // Inhalt und MIME-Typ stammen vom Nutzer: im Browser nie als aktive Seite ausführen
            ->withHeader('Content-Security-Policy', $csp);

        if (in_array($etag, array_map('trim', explode(',', $request->getHeaderLine('If-None-Match'))), true)) {
            return $response->withStatus(304);
        }
        $range = Range::parse($request->getHeaderLine('Range'), $size);
        $ifRange = $request->getHeaderLine('If-Range');
        if ($range !== null && $range !== false && $ifRange !== '' && $ifRange !== $etag) {
            $range = null; // Datei hat sich (laut Client) geändert → ganze Datei
        }
        if ($range === false) {
            return $response
                ->withStatus(416)
                ->withHeader('Content-Range', "bytes */$size")
                ->withHeader('Content-Type', 'application/json; charset=utf-8')
                ->withBody((new StreamFactory())->createStream('{"error":{"code":"bad_request","message":"Bereich nicht erfüllbar"}}'));
        }
        try {
            $open = $this->reader->open(['original_blob_id' => $version['blob_id']]);
        } catch (StorageUnavailableException) {
            throw ApiException::storageUnavailable(30);
        }
        if ($range === null) {
            [$start, $end, $status] = [0, $size - 1, 200];
        } else {
            [$start, $end] = $range;
            $status = 206;
            $response = $response->withHeader('Content-Range', "bytes $start-$end/$size");
        }
        $length = $size === 0 ? 0 : $end - $start + 1;
        $stream = $length === 0 ? new GeneratorStream(null, 0) : new GeneratorStream(static fn (): \Generator => $open($start, $end), $length);
        return $response->withStatus($status)->withHeader('Content-Length', (string) $length)->withBody($stream);
    }

    /** @param array<string, string> $args */
    public function zip(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $id = Input::uuidArg($args['id'] ?? null);
        $node = $this->access->node($ctx->userId, $id, 'viewer');
        return $this->zipResponse($response, [$id], (string) $node['name']);
    }

    /** POST /files/zip { "ids": [...] } – mehrere Knoten desselben Ordners */
    public function zipMany(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        $in = Input::json($request);
        $ids = $in->uuidList('ids', 1000);
        $in->validate();
        if ($ids === []) {
            throw ApiException::validation(['ids' => 'err.at_least_one_entry']);
        }
        $parents = [];
        foreach ($ids as $id) {
            $node = $this->access->node($ctx->userId, $id, 'viewer');
            $parents[(string) ($node['parent_id'] ?? 'root') . ':' . $node['owner_id']] = $node['parent_id'];
        }
        if (count($parents) !== 1) {
            throw ApiException::validation(['ids' => 'err.all_entries_must_be_in_the_same_folder']);
        }
        $parentId = array_values($parents)[0];
        $name = 'Dateien';
        if (is_string($parentId) && $this->access->role($ctx->userId, $parentId) !== null) {
            $name = (string) ($this->repo->find($ctx->userId, $parentId)['name'] ?? $name);
        }
        return $this->zipResponse($response, $ids, $name);
    }

    /** @param list<string> $ids bereits geprüfte Knoten (auch für Workspace-Downloads) */
    public function zipResponse(Response $response, array $ids, string $name): Response
    {
        $reader = $this->reader;
        $zip = new ZipStream(
            new \DateTimeZone($this->config->get('DEFAULT_TIMEZONE', 'Europe/Berlin') ?? 'Europe/Berlin'),
            static fn (string $blobId, int $size): \Generator => ($reader->open(['original_blob_id' => $blobId]))(0, $size - 1),
        );
        $probe = null;
        $max = max(1, $this->config->int('ZIP_MAX_ENTRIES', self::ZIP_MAX_ENTRIES));
        // Link-Uploads im ZIP (für die Beilage mit Urheber- und Nutzungsrechtsangaben) und Namen der obersten Ebene
        $linkUploads = [];
        $topLevel = [];
        foreach ($this->repo->zipEntries($ids) as $e) {
            if ($zip->count() >= $max) {
                throw ApiException::validation(['ids' => Translator::m('err.too_many_entries_for_zip', ['max' => $max])]);
            }
            $mtime = (int) strtotime((string) $e['modified_at']);
            if (!str_contains((string) $e['path'], '/')) {
                $topLevel[mb_strtolower((string) $e['path'])] = true;
            }
            if ($e['kind'] === 'file' && $e['origin'] === 'workspace') {
                $linkUploads[(string) $e['id']] = ['path' => (string) $e['path'], 'size' => (int) $e['size']];
            }
            if ($e['kind'] === 'folder') {
                $zip->addDirectory((string) $e['path'], $mtime);
                continue;
            }
            $size = (int) $e['size'];
            $blobId = (string) $e['blob_id'];
            if ($size > 0 && $probe === null && !(is_string($e['spool_path']) && is_file($e['spool_path']))) {
                $probe = $blobId;
            }
            $zip->addFile((string) $e['path'], $size, $mtime, $blobId);
        }
        // Beilage auf oberster Ebene (zählt nicht zur Obergrenze, steht in der Content-Length)
        foreach ($this->workspaceUploads->zipAttachments($linkUploads, $topLevel) as $extra) {
            $content = $extra['content'];
            $zip->addFile($extra['name'], strlen($content), time(), static fn (): \Generator => yield $content);
        }
        if ($probe !== null) {
            // Liegt etwas nur auf der Storage Box: vor dem ersten Byte prüfen, ob sie erreichbar ist (sonst 503)
            try {
                $this->reader->open(['original_blob_id' => $probe]);
            } catch (StorageUnavailableException) {
                throw ApiException::storageUnavailable(30);
            }
        }
        $length = $zip->size();
        return $response
            ->withStatus(200)
            ->withHeader('Content-Type', 'application/zip')
            ->withHeader('Content-Disposition', self::disposition($name . '.zip'))
            ->withHeader('Content-Length', (string) $length)
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withBody(new GeneratorStream(static fn (): \Generator => $zip->stream(), $length));
    }

    private static function disposition(string $filename, bool $inline = false): string
    {
        return ($inline ? 'inline' : 'attachment') . "; filename*=UTF-8''" . rawurlencode($filename);
    }
}
