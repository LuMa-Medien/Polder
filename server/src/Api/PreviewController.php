<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\Auth\AuthMiddleware;
use Polder\Http\ApiException;
use Polder\Http\Input;
use Polder\Http\Json;
use Polder\Media\MediaRepository;
use Polder\Media\PreviewStore;
use Polder\Storage\StorageUnavailableException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PreviewController
{
    public function __construct(private readonly MediaRepository $media, private readonly PreviewStore $previews)
    {
    }

    /** @param array<string, string> $args */
    public function put(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $variant = self::variant($args);
        $media = $this->media->get($ctx->userId, Input::uuidArg($args['id'] ?? null));
        $cl = trim($request->getHeaderLine('Content-Length'));
        if (preg_match('/^\d+$/', $cl) && (int) $cl > PreviewStore::MAX_BYTES) {
            throw ApiException::payloadTooLarge('err.preview_larger_than_2_mib');
        }
        $this->previews->putFromDevice(
            $media,
            $variant,
            $request->getHeaderLine('Content-Type'),
            $request->getBody(),
            self::dimension($request->getHeaderLine('X-Width')),
            self::dimension($request->getHeaderLine('X-Height')),
        );
        return Json::noContent($response);
    }

    /** @param array<string, string> $args */
    public function get(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $variant = self::variant($args);
        $mediaId = Input::uuidArg($args['id'] ?? null);
        $etag = '"' . $mediaId . '-' . $variant . '"';
        $response = $response
            ->withHeader('Cache-Control', 'private, max-age=31536000, immutable')
            ->withHeader('ETag', $etag);
        try {
            $preview = $this->previews->read($ctx->userId, $mediaId, $variant);
        } catch (StorageUnavailableException) {
            throw ApiException::storageUnavailable(30);
        }
        if (in_array($etag, array_map('trim', explode(',', $request->getHeaderLine('If-None-Match'))), true)) {
            return $response->withStatus(304);
        }
        $response->getBody()->write($preview['data']);
        return $response
            ->withStatus(200)
            ->withHeader('Content-Type', PreviewStore::contentType($preview['format']))
            ->withHeader('Content-Length', (string) strlen($preview['data']));
    }

    /** @param array<string, string> $args */
    private static function variant(array $args): string
    {
        $v = $args['variant'] ?? '';
        if (!in_array($v, PreviewStore::VARIANTS, true)) {
            throw ApiException::notFound();
        }
        return $v;
    }

    private static function dimension(string $header): ?int
    {
        $header = trim($header);
        return preg_match('/^\d{1,5}$/', $header) && (int) $header > 0 ? (int) $header : null;
    }
}
