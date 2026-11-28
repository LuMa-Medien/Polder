<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\Auth\AuthMiddleware;
use Polder\Files\FilePlaybacks;
use Polder\Files\FileRepository;
use Polder\Http\Input;
use Polder\Media\MediaRepository;
use Polder\Playback\PlaybackVersions;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Abspielen von 360°-Abspielversionen (docs/API.md „360°-Abspielversionen“), Range/ETag wie der Inhalt einer Datei
 * (FileContentController::fileResponse), Content-Type video/mp4, inline:
 * - GET /files/nodes/{id}/playback/{playbackId}: LRV (Knoten-ID) bzw. erzeugte Version; Rechte wie /files/nodes/{id}
 * - GET /media/{id}/playback/{playbackId}: erzeugte Version eines eigenen Mediums
 */
final class PlaybackController
{
    public function __construct(
        private readonly FileRepository $repo,
        private readonly FilePlaybacks $playbacks,
        private readonly FileContentController $content,
        private readonly MediaRepository $media,
        private readonly PlaybackVersions $versions,
    ) {
    }

    /** @param array<string, string> $args */
    public function file(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $row = $this->repo->get($ctx->userId, Input::uuidArg($args['id'] ?? null));
        $p = $this->playbacks->resolve($row, Input::uuidArg($args['playbackId'] ?? null));
        return $this->content->fileResponse($request, $response, ['name' => $p['name'], 'mime' => FilePlaybacks::MIME], $p['version'], true);
    }

    /** @param array<string, string> $args */
    public function media(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $media = $this->media->get($ctx->userId, Input::uuidArg($args['id'] ?? null));
        $v = $this->versions->forMediaPlayback($ctx->userId, (string) $media['id'], Input::uuidArg($args['playbackId'] ?? null));
        $name = (string) $media['id'] . ' (Abspielversion).mp4';
        return $this->content->fileResponse($request, $response, ['name' => $name, 'mime' => (string) $v['mime']], $v, true);
    }
}
