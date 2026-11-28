<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\Auth\AuthMiddleware;
use Polder\Db\Database;
use Polder\Http\ApiException;
use Polder\Http\Input;
use Polder\Http\Json;
use Polder\Jobs\JobQueue;
use Polder\Media\MediaDeleter;
use Polder\Media\MediaRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class TrashController
{
    public function __construct(
        private readonly Database $db,
        private readonly MediaRepository $media,
        private readonly MediaDeleter $deleter,
        private readonly JobQueue $jobs,
    ) {
    }

    /** So viele Medien werden direkt im Request gelöscht, der Rest im Hintergrund (trash.empty). */
    public const EMPTY_INLINE_MAX = 50;
    public const EMPTY_INLINE_SECONDS = 5.0;

    /**
     * Endgültig löschen – nur aus dem Papierkorb.
     *
     * @param array<string, string> $args
     */
    public function purge(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $id = Input::uuidArg($args['id'] ?? null);
        $row = $this->media->get($ctx->userId, $id);
        if ($row['trashed_at'] === null) {
            throw ApiException::conflict('err.item_is_not_in_the_trash');
        }
        $this->deleter->purge($ctx->userId, $id);
        return Json::noContent($response);
    }

    public function empty(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        $before = (string) $this->db->value('SELECT now()::text');
        $ids = $this->db->all(
            'SELECT id FROM media WHERE user_id = ? AND trashed_at IS NOT NULL ORDER BY trashed_at LIMIT ?',
            [$ctx->userId, self::EMPTY_INLINE_MAX + 1],
        );
        $start = microtime(true);
        $rest = false;
        foreach ($ids as $i => $r) {
            if ($i >= self::EMPTY_INLINE_MAX || microtime(true) - $start > self::EMPTY_INLINE_SECONDS) {
                $rest = true;
                break;
            }
            $this->deleter->purge($ctx->userId, (string) $r['id']);
        }
        if ($rest) {
            // Großer Papierkorb: Rest im Hintergrund; die Löschungen kommen über /sync/changes
            $this->jobs->enqueue('media', 'trash.empty', ['user_id' => $ctx->userId, 'before' => $before], 'trash.empty:' . $ctx->userId, 0, 90);
        }
        return Json::noContent($response);
    }
}
