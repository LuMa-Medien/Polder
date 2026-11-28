<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\Access\Permissions;
use Polder\Auth\AuthMiddleware;
use Polder\Clients\MacosBuild;
use Polder\Config\Config;
use Polder\Http\Json;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * GET /clients: Clients, die dieser Server selbst gebaut hat (deploy/bin/polder-build-clients), für „Gerät
 * hinzufügen“. Quelle: CLIENTS_DIR/manifest.json (Standard /var/www/polder-clients); nginx liefert die Dateien
 * unter /downloads/ aus. Nur gültige Einträge (Dateiname, SHA-256) werden weitergegeben. „notices“: Hinweise zu
 * Drittkomponenten (THIRD_PARTY_NOTICES.txt, ebenfalls unter /downloads/) oder null.
 */
final class ClientsController
{
    public function __construct(private readonly Config $config, private readonly MacosBuild $macos)
    {
    }

    public function list(Request $request, Response $response): Response
    {
        // Programme zum Koppeln (devices.pair) bzw. Verwaltung der Builds (admin.clients)
        AuthMiddleware::access($request)->requireAny(Permissions::DEVICES_PAIR, Permissions::ADMIN_CLIENTS);
        $dir = rtrim($this->config->get('CLIENTS_DIR', '/var/www/polder-clients') ?? '/var/www/polder-clients', '/');
        $raw = @file_get_contents($dir . '/manifest.json');
        $data = is_string($raw) ? json_decode($raw, true) : null;
        $files = [];
        foreach (is_array($data['files'] ?? null) ? $data['files'] : [] as $f) {
            if (!is_array($f)) {
                continue;
            }
            $file = $f['file'] ?? null;
            $sha = $f['sha256'] ?? null;
            $platform = $f['platform'] ?? null;
            if (!is_string($file) || !preg_match('/^[A-Za-z0-9._-]{1,128}$/', $file) || str_starts_with($file, '.')
                || !is_string($sha) || !preg_match('/^[0-9a-f]{64}$/', $sha)
                || !in_array($platform, ['windows', 'macos', 'linux', 'android'], true)) {
                continue;
            }
            $files[] = [
                'platform' => $platform,
                'kind' => is_string($f['kind'] ?? null) ? $f['kind'] : null,
                'arch' => is_string($f['arch'] ?? null) ? $f['arch'] : null,
                'file' => $file,
                'sha256' => $sha,
                'size' => is_int($f['size'] ?? null) ? $f['size'] : null,
                'version' => is_string($f['version'] ?? null) ? $f['version'] : null,
                'builtAt' => is_string($f['builtAt'] ?? null) ? $f['builtAt'] : null,
            ];
        }
        // macOS-App: auf einem Mac gebaut und hochgeladen (MacosBuild), ausgeliefert über die API
        $mac = $this->macos->published();
        if ($mac !== null) {
            $files = array_values(array_filter($files, fn (array $f): bool => !($f['platform'] === 'macos' && $f['kind'] === 'desktop')));
            $files[] = [
                'platform' => 'macos', 'kind' => 'desktop', 'arch' => is_string($mac['arch'] ?? null) ? $mac['arch'] : 'universal',
                'file' => MacosBuild::FILE, 'sha256' => $mac['sha256'], 'size' => is_int($mac['size'] ?? null) ? $mac['size'] : null,
                'version' => is_string($mac['version'] ?? null) ? $mac['version'] : null,
                'builtAt' => is_string($mac['builtAt'] ?? null) ? $mac['builtAt'] : null,
                'url' => '/api/v1/clients/macos/' . MacosBuild::FILE,
            ];
        }
        $notices = null;
        $n = is_array($data['notices'] ?? null) ? $data['notices'] : null;
        if ($n !== null && is_string($n['file'] ?? null) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/', $n['file'])
            && is_string($n['sha256'] ?? null) && preg_match('/^[0-9a-f]{64}$/', $n['sha256'])) {
            $notices = ['file' => $n['file'], 'sha256' => $n['sha256']];
        }
        return Json::write($response, ['files' => $files, 'notices' => $notices])->withHeader('Cache-Control', 'no-store');
    }
}
