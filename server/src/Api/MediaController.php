<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\Auth\AuthMiddleware;
use Polder\Http\ApiException;
use Polder\Http\Input;
use Polder\Http\Json;
use Polder\Media\MediaDeleter;
use Polder\Media\MediaPresenter;
use Polder\Media\MediaRepository;
use Polder\Media\Projection;
use Polder\Media\ProjectionPreviews;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class MediaController
{
    public const MAX_LIMIT = 1000;
    public const DEFAULT_LIMIT = 200;
    private const BATCH_ACTIONS = ['trash', 'restore', 'purge', 'favorite', 'unfavorite', 'archive', 'unarchive'];

    public function __construct(
        private readonly MediaRepository $media,
        private readonly MediaPresenter $presenter,
        private readonly MediaDeleter $deleter,
        private readonly ProjectionPreviews $projectionPreviews,
    ) {
    }

    public function list(Request $request, Response $response): Response
    {
        return $this->page($request, $response);
    }

    /** @param array<string, string> $args */
    public function albumMedia(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $albumId = Input::uuidArg($args['id'] ?? null);
        if (!$this->media->albumExists($ctx->userId, $albumId)) {
            throw ApiException::notFound();
        }
        return $this->page($request, $response, $albumId);
    }

    /** @param array<string, string> $args */
    public function personMedia(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $personId = Input::uuidArg($args['id'] ?? null);
        if (!$this->media->personExists($ctx->userId, $personId)) {
            throw ApiException::notFound();
        }
        return $this->page($request, $response, null, $personId);
    }

    private function page(Request $request, Response $response, ?string $albumId = null, ?string $personId = null): Response
    {
        $ctx = AuthMiddleware::context($request);
        $limit = Input::queryInt($request, 'limit', self::DEFAULT_LIMIT, 1, self::MAX_LIMIT);
        $cursor = Input::queryString($request, 'cursor');
        $page = $this->media->page($ctx->userId, $cursor, $limit, $albumId, $personId);
        return Json::write($response, [
            'items' => $this->presenter->presentMany($ctx->userId, $page['items']),
            'nextCursor' => $page['next'],
        ]);
    }

    /** @param array<string, string> $args */
    public function get(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $row = $this->media->get($ctx->userId, Input::uuidArg($args['id'] ?? null));
        return Json::write($response, $this->presenter->presentOne($ctx->userId, $row));
    }

    /** @param array<string, string> $args */
    public function patch(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $id = Input::uuidArg($args['id'] ?? null);
        $row = $this->media->get($ctx->userId, $id);
        $in = Input::json($request);
        $changes = [];
        $fav = $in->bool('isFavorite');
        if ($fav !== null) {
            $changes['favorite'] = $fav;
        }
        $archived = $in->bool('archived');
        if ($archived !== null) {
            $changes['archived'] = $archived;
        }
        if ($in->has('description')) {
            $d = $in->string('description', false, 10000);
            $changes['description'] = $d;
        }
        $projection = $this->projectionChange($in, $row);
        $in->validate();
        $this->media->update($ctx->userId, [$id], $changes);
        if ($projection !== null) {
            $this->media->setProjection($ctx->userId, $id, $projection['projection'], $projection['params']);
            // Server-Vorschau zeigt die alte Umrechnung (Dual-Fisheye) → verwerfen, neu erzeugen
            $this->projectionPreviews->afterChange($row);
        }
        return Json::write($response, $this->presenter->presentOne($ctx->userId, $this->media->get($ctx->userId, $id)));
    }

    /**
     * 360°-Darstellung manuell setzen (docs/API.md „PATCH /media/{id}“): projection (equirectangular | dual_fisheye | null)
     * und/oder projectionParams (fovDeg, yawDeg, pitchDeg, rollDeg) zum Korrigieren. Gilt danach als „manual“.
     *
     * @param array<string, mixed> $row
     * @return array{projection: ?string, params: ?array<string, mixed>}|null
     */
    private function projectionChange(Input $in, array $row): ?array
    {
        $hasProjection = $in->has('projection');
        if (!$hasProjection && !$in->has('projectionParams')) {
            return null;
        }
        $projection = $hasProjection ? $in->enum('projection', Projection::TYPES) : ($row['projection'] ?? null);
        $current = is_string($row['projection_params'] ?? null) ? json_decode($row['projection_params'], true) : null;
        $current = is_array($current) ? $current : [];
        if ($hasProjection && $projection !== ($row['projection'] ?? null)) {
            // anderer Typ: Typ-spezifische Werte nicht übernehmen
            $current = array_intersect_key($current, array_flip(['yawDeg', 'pitchDeg', 'rollDeg']));
        }
        $p = $in->object('projectionParams');
        foreach (['yawDeg', 'pitchDeg', 'rollDeg'] as $k) {
            $v = $p->float($k, -360.0, 360.0);
            if ($v !== null) {
                $current[$k] = $v;
            }
        }
        $fov = $p->float('fovDeg', 150.0, 240.0);
        if ($fov !== null) {
            $current['fovDeg'] = $fov;
        }
        $layout = $p->enum('layout', ['side_by_side', 'two_tracks']);
        if ($layout !== null) {
            $current['layout'] = $layout;
        }
        $in->merge('projectionParams', $p);
        if ($projection === null) {
            if ($in->has('projectionParams') && !$hasProjection) {
                $in->addError('projectionParams', 'err.item_has_no_360_projection');
            }
            return ['projection' => null, 'params' => null];
        }
        return ['projection' => $projection, 'params' => Projection::manualParams($projection, $current, (string) $row['media_type'])];
    }

    /**
     * In den Papierkorb.
     *
     * @param array<string, string> $args
     */
    public function trash(Request $request, Response $response, array $args): Response
    {
        return $this->setTrashed($request, $response, $args, true);
    }

    /** @param array<string, string> $args */
    public function restore(Request $request, Response $response, array $args): Response
    {
        return $this->setTrashed($request, $response, $args, false);
    }

    /** @param array<string, string> $args */
    private function setTrashed(Request $request, Response $response, array $args, bool $trashed): Response
    {
        $ctx = AuthMiddleware::context($request);
        $id = Input::uuidArg($args['id'] ?? null);
        $this->media->get($ctx->userId, $id);
        $this->media->update($ctx->userId, [$id], ['trashed' => $trashed]);
        return Json::write($response, $this->presenter->presentOne($ctx->userId, $this->media->get($ctx->userId, $id)));
    }

    public function check(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        $in = Input::json($request);
        $hashes = $in->stringList('sha256', '/^[0-9a-fA-F]{64}$/', 1000);
        $in->validate();
        $existing = $this->media->existingByHashes($ctx->userId, array_values(array_unique(array_map('strtolower', $hashes))));
        return Json::write($response, ['existing' => $existing === [] ? new \stdClass() : $existing]);
    }

    public function batch(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        $in = Input::json($request);
        $ids = $in->uuidList('ids', 500);
        $action = $in->enum('action', self::BATCH_ACTIONS, true);
        $in->validate();

        $deleted = [];
        $affected = [];
        if ($action === 'purge') {
            foreach ($this->media->findMany($ctx->userId, $ids) as $row) {
                if ($row['trashed_at'] !== null && $this->deleter->purge($ctx->userId, (string) $row['id'])) {
                    $deleted[] = (string) $row['id'];
                }
            }
        } else {
            $changes = match ($action) {
                'trash' => ['trashed' => true],
                'restore' => ['trashed' => false],
                'favorite' => ['favorite' => true],
                'unfavorite' => ['favorite' => false],
                'archive' => ['archived' => true],
                default => ['archived' => false],
            };
            // betroffen sind ggf. auch Proxy-Videos bzw. (beim Wiederherstellen eines Proxys) sein Original
            $affected = $this->media->update($ctx->userId, $ids, $changes);
            if ($action === 'trash' || $action === 'restore') {
                // Originale bearbeiteter Versionen bzw. von Proxys: ihre Darstellung (Ausblenden, playback) hängt am
                // Papierkorb-Zustand – gleich mitliefern, nicht erst über den Sync-Feed
                $affected = array_merge($affected, $this->media->linkedOriginals($ctx->userId, $affected));
            }
        }
        $remaining = array_values(array_unique(array_merge(array_diff($ids, $deleted), $affected)));
        return Json::write($response, [
            'media' => $this->presenter->presentMany($ctx->userId, $this->media->findMany($ctx->userId, $remaining)),
            'deleted' => $deleted,
        ]);
    }
}
