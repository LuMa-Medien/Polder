<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\Auth\AuthMiddleware;
use Polder\Files\FileAccess;
use Polder\Files\FilePreviews;
use Polder\Files\FileRepository;
use Polder\Http\ApiException;
use Polder\Http\Input;
use Polder\Storage\StorageUnavailableException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * GET /files/nodes/{id}/preview/{thumb|large}?version= (docs/API.md „Vorschauen für Dateien“): Zugriff wie
 * /files/nodes/{id} (Eigentümer auch im Papierkorb, Mitglieder angenommener Freigaben), sonst 404.
 */
final class FilePreviewController
{
    public function __construct(
        private readonly FileAccess $access,
        private readonly FileRepository $repo,
        private readonly FilePreviews $previews,
    ) {
    }

    /** @param array<string, string> $args */
    public function get(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $id = Input::uuidArg($args['id'] ?? null);
        $variant = (string) ($args['variant'] ?? '');
        $node = $this->access->node($ctx->userId, $id, 'viewer', true);
        if ($node['kind'] !== 'file') {
            throw ApiException::notFound('err.no_preview_available');
        }
        $versionArg = Input::queryString($request, 'version');
        $version = $this->repo->version($id, $versionArg === null ? null : Input::uuidArg($versionArg))
            ?? throw ApiException::notFound();
        return $this->respond($request, $response, (string) $version['blob_id'], $variant, 'private, max-age=31536000, immutable');
    }

    /**
     * Vorschaubild eines Inhalts ausliefern (auch für Workspace-Links, PublicWorkspaceController). Zugriff geprüft.
     * ETag = ID des Vorschau-Blobs (unveränderlich): passt If-None-Match, kommt 304, ohne das Bild zu lesen.
     */
    public function respond(Request $request, Response $response, string $contentBlobId, string $variant, string $cacheControl): Response
    {
        $preview = $this->previews->find($contentBlobId, $variant);
        $response = $response->withHeader('Cache-Control', $cacheControl)->withHeader('ETag', $preview['etag']);
        if (in_array($preview['etag'], array_map('trim', explode(',', $request->getHeaderLine('If-None-Match'))), true)) {
            return $response->withStatus(304);
        }
        try {
            $data = $this->previews->data($preview);
        } catch (StorageUnavailableException) {
            throw ApiException::storageUnavailable(30);
        }
        $response->getBody()->write($data);
        return $response
            ->withStatus(200)
            ->withHeader('Content-Type', 'image/webp')
            ->withHeader('Content-Length', (string) strlen($data))
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }
}
