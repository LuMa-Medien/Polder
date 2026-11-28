<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\Auth\AuthMiddleware;
use Polder\Db\Database;
use Polder\Http\ApiException;
use Polder\Http\GeneratorStream;
use Polder\Http\Input;
use Polder\Http\Range;
use Polder\Media\MediaRepository;
use Polder\Media\OriginalReader;
use Polder\Storage\StorageUnavailableException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** GET /media/{id}/original – gestreamt, Range-fähig. */
final class OriginalController
{
    public function __construct(
        private readonly Database $db,
        private readonly MediaRepository $media,
        private readonly OriginalReader $reader,
    ) {
    }

    /** @param array<string, string> $args */
    public function get(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $media = $this->media->get($ctx->userId, Input::uuidArg($args['id'] ?? null));
        $size = (int) $media['size'];
        $etag = '"' . $media['sha_hex'] . '"';
        $filename = (string) ($this->db->value(
            'SELECT original_filename FROM media_sources WHERE media_id = ? AND user_id = ? ORDER BY is_primary DESC, created_at LIMIT 1',
            [$media['id'], $ctx->userId],
        ) ?? ($media['id'] . ($media['file_ext'] ? '.' . $media['file_ext'] : '')));

        $response = $response
            ->withHeader('Accept-Ranges', 'bytes')
            ->withHeader('ETag', $etag)
            ->withHeader('Content-Type', (string) $media['mime'])
            ->withHeader('Content-Disposition', "attachment; filename*=UTF-8''" . rawurlencode($filename))
            ->withHeader('Cache-Control', 'private, max-age=86400')
            ->withHeader('X-Content-Type-Options', 'nosniff');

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
                ->withBody((new \Slim\Psr7\Factory\StreamFactory())->createStream(
                    '{"error":{"code":"bad_request","message":"Bereich nicht erfüllbar"}}',
                ));
        }

        try {
            $open = $this->reader->open($media);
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
        $stream = new GeneratorStream(static fn (): \Generator => $open($start, $end), $length);
        return $response->withStatus($status)->withHeader('Content-Length', (string) $length)->withBody($stream);
    }
}
