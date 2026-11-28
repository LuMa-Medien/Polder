<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\Access\Permissions;
use Polder\Auth\AuthMiddleware;
use Polder\Http\ApiException;
use Polder\Http\Json;
use Polder\Storage\StoragePool;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** GET /admin/storage: Storage Boxen mit Belegung (Recht admin.storage, sonst 404). */
final class AdminStorageController
{
    public function __construct(private readonly StoragePool $pool)
    {
    }

    public function storage(Request $request, Response $response): Response
    {
        AuthMiddleware::access($request)->require(Permissions::ADMIN_STORAGE);
        // Veraltete Messwerte (älter als 10 Minuten) vorher erneuern
        $this->pool->refreshStats(StoragePool::STATS_INTERVAL);
        $boxes = array_map(fn (array $b): array => [
            'id' => $b['id'],
            'name' => $b['name'],
            'capacityBytes' => $b['capacity_bytes'],
            'usedBytes' => $b['used_bytes'],
            'acceptsNew' => $b['accepts_new'],
            'online' => $b['online'],
            'blobCount' => $b['blob_count'],
            'repoCount' => $b['repo_count'],
        ], $this->pool->overview());
        return Json::write($response, ['boxes' => $boxes]);
    }
}
