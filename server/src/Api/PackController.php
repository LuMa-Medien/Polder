<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\Auth\AuthMiddleware;
use Polder\Http\ApiException;
use Polder\Http\GeneratorStream;
use Polder\Http\Input;
use Polder\Http\Json;
use Polder\Packs\BundleService;
use Polder\Storage\StorageUnavailableException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PackController
{
    public function __construct(private readonly BundleService $bundles)
    {
    }

    public function list(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        $variant = Input::queryString($request, 'variant') ?? 'thumb';
        if (!in_array($variant, ['thumb', 'large'], true)) {
            throw ApiException::validation(['variant' => 'err.allowed_thumb_large']);
        }
        return Json::write($response, ['packs' => $this->bundles->list($ctx->userId, $variant)]);
    }

    /** @param array<string, string> $args */
    public function get(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        try {
            $bundle = $this->bundles->open($ctx->userId, Input::uuidArg($args['id'] ?? null));
        } catch (StorageUnavailableException) {
            throw ApiException::storageUnavailable(30);
        }
        return $response
            ->withStatus(200)
            ->withHeader('Content-Type', 'application/vnd.luma.bundle')
            ->withHeader('X-Entry-Count', (string) $bundle['count'])
            ->withHeader('Content-Length', (string) $bundle['length'])
            ->withHeader('Cache-Control', 'private, no-store')
            ->withBody(new GeneratorStream($bundle['stream'], $bundle['length']));
    }
}
