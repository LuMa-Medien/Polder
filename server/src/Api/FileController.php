<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\Auth\AuthContext;
use Polder\Access\Limits;
use Polder\Access\Usage;
use Polder\Auth\AuthMiddleware;
use Polder\Files\FileAccess;
use Polder\Files\FileChanges;
use Polder\Files\FileNames;
use Polder\Files\FilePresenter;
use Polder\Files\FileRepository;
use Polder\Files\FileService;
use Polder\Http\ApiException;
use Polder\Http\Input;
use Polder\Http\Json;
use Polder\Http\Time;
use Polder\Media\CursorInvalidException;
use Polder\Media\SyncService;
use Polder\Upload\UploadRequest;
use Polder\Upload\UploadService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** Dateien: Ordner, Knoten, Papierkorb, Versionen, Suche, Belegung, Hochladen, Änderungen (docs/API.md „Dateien“). */
final class FileController
{
    private const UUID = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/';

    public function __construct(
        private readonly FileAccess $access,
        private readonly FileRepository $repo,
        private readonly FilePresenter $presenter,
        private readonly FileService $files,
        private readonly FileChanges $changes,
        private readonly Usage $usage,
    ) {
    }

    /** @param array<string, string> $args */
    public function children(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $sort = Input::queryString($request, 'sort') ?? 'name';
        $order = Input::queryString($request, 'order') ?? 'asc';
        if (!isset(FileRepository::SORTS[$sort]) || !in_array($order, ['asc', 'desc'], true)) {
            throw ApiException::badRequest('err.invalid_sort_order_parameter');
        }
        $limit = Input::queryInt($request, 'limit', 200, 1, 1000);
        $cursor = Input::queryString($request, 'cursor');
        $arg = $args['id'] ?? '';
        if ($arg === 'root') {
            $folder = $this->access->folder($ctx->userId, null);
            $folderOut = null;
            $path = [];
        } else {
            $id = Input::uuidArg($arg);
            $folder = $this->access->node($ctx->userId, $id, 'viewer', true);
            if ($folder['kind'] !== 'folder') {
                throw ApiException::conflict('err.not_a_folder');
            }
            $folderOut = $this->presenter->present($this->repo->get($ctx->userId, $id));
            $path = $this->repo->path($id, (string) $folder['role']);
        }
        $page = $this->repo->children($ctx->userId, $folder, $cursor, $limit, $sort, $order);
        return Json::write($response, [
            'folder' => $folderOut,
            'path' => $path,
            'items' => $this->presenter->presentMany($page['items']),
            'nextCursor' => $page['next'],
        ]);
    }

    /** @param array<string, string> $args */
    public function get(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        return $this->node($response, $ctx, Input::uuidArg($args['id'] ?? null));
    }

    public function resolve(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        $path = Input::queryString($request, 'path') ?? throw ApiException::badRequest('err.missing_path_parameter');
        try {
            $names = FileNames::splitPath($path);
        } catch (ApiException) {
            throw ApiException::notFound();
        }
        $id = $names === [] ? null : $this->repo->resolve($ctx->userId, $names);
        if ($id === null) {
            throw ApiException::notFound();
        }
        return $this->node($response, $ctx, $id);
    }

    public function createFolder(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        $in = Input::json($request);
        $parentId = self::optionalUuid($in, 'parentId');
        $onConflict = $in->enum('onConflict', FileService::FOLDER_CONFLICTS) ?? 'fail';
        $in->validate();
        $result = $this->files->createFolder($ctx->userId, $parentId, $in->raw('name'), $onConflict);
        return $this->node($response, $ctx, $result['id'], $result['created'] ? 201 : 200);
    }

    public function ensureFolder(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        $in = Input::json($request);
        $parentId = self::optionalUuid($in, 'parentId');
        $path = $in->string('path', true, 4096);
        $in->validate();
        return $this->node($response, $ctx, $this->files->ensurePath($ctx->userId, $parentId, (string) $path));
    }

    /** @param array<string, string> $args */
    public function patch(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $id = Input::uuidArg($args['id'] ?? null);
        $in = Input::json($request);
        $move = $in->has('parentId');
        $parentId = self::optionalUuid($in, 'parentId');
        $onConflict = $in->enum('onConflict', ['fail', 'rename']) ?? 'fail';
        $in->validate();
        $this->files->update($ctx->userId, $id, $in->has('name') ? $in->raw('name') : null, $move, $parentId, $onConflict);
        return $this->node($response, $ctx, $id);
    }

    /** @param array<string, string> $args */
    public function trash(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $id = Input::uuidArg($args['id'] ?? null);
        $this->files->trash($ctx->userId, $id);
        return Json::write($response, $this->presenter->present($this->repo->getJustTrashed($ctx->userId, $id)));
    }

    /** @param array<string, string> $args */
    public function restore(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $id = Input::uuidArg($args['id'] ?? null);
        $in = Input::json($request);
        $onConflict = $in->enum('onConflict', ['rename', 'fail']) ?? 'rename';
        $in->validate();
        $this->files->restore($ctx->userId, $id, $onConflict);
        return $this->node($response, $ctx, $id);
    }

    public function trashList(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        $page = $this->repo->trash($ctx->userId, Input::queryString($request, 'cursor'), Input::queryInt($request, 'limit', 100, 1, 500));
        return Json::write($response, ['items' => $this->presenter->presentMany($page['items']), 'nextCursor' => $page['next']]);
    }

    /** @param array<string, string> $args */
    public function purge(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $this->files->purge($ctx->userId, Input::uuidArg($args['id'] ?? null));
        return Json::noContent($response);
    }

    public function emptyTrash(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        $this->files->emptyTrash($ctx->userId);
        return Json::noContent($response);
    }

    /** @param array<string, string> $args */
    public function versions(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $id = Input::uuidArg($args['id'] ?? null);
        $node = $this->access->node($ctx->userId, $id, 'viewer', true);
        if ($node['kind'] !== 'file') {
            throw ApiException::conflict('err.folders_have_no_versions');
        }
        $versions = array_map(static fn (array $v): array => [
            'id' => (string) $v['id'],
            'size' => (int) $v['size'],
            'sha256' => (string) $v['sha_hex'],
            'modifiedAt' => Time::iso($v['modified_at']),
            'createdAt' => Time::iso($v['created_at']),
            'createdBy' => $v['created_by'] === null ? null : ['id' => (int) $v['created_by'], 'displayName' => $v['created_by_name']],
            'deviceName' => $v['device_name'],
            'current' => (bool) $v['current'],
        ], $this->repo->versions($id));
        return Json::write($response, ['versions' => $versions]);
    }

    /** @param array<string, string> $args */
    public function restoreVersion(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $id = Input::uuidArg($args['id'] ?? null);
        $versionId = Input::uuidArg($args['versionId'] ?? null);
        $this->files->restoreVersion($ctx->userId, $id, $versionId, $ctx->sessionId, self::deviceName($ctx));
        return $this->node($response, $ctx, $id);
    }

    public function search(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        $q = trim(Input::queryString($request, 'q') ?? '');
        if ($q === '' || mb_strlen($q) > 200 || !mb_check_encoding($q, 'UTF-8')) {
            throw ApiException::badRequest('err.parameter_q_is_missing_or_invalid');
        }
        $rows = $this->repo->search($ctx->userId, $q, Input::queryInt($request, 'limit', 50, 1, 200));
        $items = array_map(fn (array $r): array => $this->presenter->present($r) + ['path' => (string) $r['path']], $rows);
        return Json::write($response, ['items' => $items]);
    }

    public function usage(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        return Json::write($response, $this->repo->usage($ctx->userId));
    }

    /** POST /files/uploads */
    public function upload(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        $in = Input::json($request);
        $sha = $in->string('sha256', true, 64, '/^[0-9a-fA-F]{64}$/');
        $size = $in->int('size', true, 0, UploadRequest::MAX_SIZE);
        $parentId = self::optionalUuid($in, 'parentId');
        $modifiedAt = $in->timestamp('modifiedAt');
        $mime = $in->string('mimeType', false, 100, '#^[a-z0-9.+-]+/[a-z0-9.+-]+$#i');
        $onConflict = $in->enum('onConflict', FileService::UPLOAD_CONFLICTS) ?? 'version';
        $base = self::optionalUuid($in, 'baseVersionId');
        $origin = $in->enum('origin', FileService::ORIGINS) ?? 'upload';
        $device = $in->string('deviceName', false, 200);
        $in->validate();
        $name = FileNames::normalize($in->raw('name'));
        $this->usage->check(AuthMiddleware::access($request), Limits::STORAGE_DRIVE, (int) $size);
        $result = $this->files->startUpload($ctx->userId, $ctx->sessionId, self::deviceName($ctx), [
            'sha256' => strtolower((string) $sha),
            'size' => (int) $size,
            'parentId' => $parentId,
            'name' => $name,
            'modifiedAt' => $modifiedAt?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP'),
            'mimeType' => $mime,
            'onConflict' => $onConflict,
            'baseVersionId' => $base,
            'origin' => $origin,
            'deviceName' => $device,
        ]);
        if ($result['status'] === 'exists') {
            return Json::write($response, [
                'status' => 'exists',
                'file' => $this->presenter->present($this->repo->get($ctx->userId, (string) ($result['node_id'] ?? ''))),
            ]);
        }
        $upload = $result['upload'] ?? [];
        return Json::write($response, [
            'status' => 'upload',
            'uploadId' => (string) $upload['id'],
            'offset' => (int) $upload['received'],
            'chunkSize' => UploadService::CHUNK_SIZE,
            'expiresAt' => Time::iso($upload['expires_at']),
        ], 201);
    }

    public function changes(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        $cursor = Input::queryString($request, 'cursor');
        if ($cursor === null) {
            // Ohne Cursor: aktueller Stand, ab dem der Client mitliest (Ersteinlesen über die Ordnerlisten)
            return Json::write($response, ['cursor' => $this->changes->currentCursor($ctx->userId), 'hasMore' => false, 'nodes' => [], 'deleted' => []]);
        }
        if (!SyncService::isValidCursor($cursor)) {
            throw ApiException::badRequest('err.invalid_cursor');
        }
        try {
            return Json::write($response, $this->changes->changes($ctx->userId, $cursor, Input::queryInt($request, 'limit', 500, 1, 1000)));
        } catch (CursorInvalidException $e) {
            throw new ApiException(409, 'cursor_invalid', $e->getMessage());
        }
    }

    private function node(Response $response, AuthContext $ctx, string $id, int $status = 200): Response
    {
        return Json::write($response, $this->presenter->present($this->repo->get($ctx->userId, $id)), $status);
    }

    /** UUID oder null; fehlt das Feld, ebenfalls null. */
    private static function optionalUuid(Input $in, string $key): ?string
    {
        $v = $in->string($key, false, 36, self::UUID);
        return $v === null ? null : strtolower($v);
    }

    public static function deviceName(AuthContext $ctx): ?string
    {
        $name = $ctx->user['session_device_name'] ?? null;
        return is_string($name) && $name !== '' ? $name : null;
    }
}
