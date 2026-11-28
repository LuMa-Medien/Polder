<?php

declare(strict_types=1);

namespace Polder\Access;

use Polder\Auth\AuthMiddleware;
use Polder\Http\AppFactory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Rechte der Bereiche Fotos und Dateien an einer Stelle (Pfad → Recht), vor den Controllern: 403 permission_denied
 * mit dem fehlenden Recht. Geräte, Backups, Dashboard und Verwaltung prüfen ihre Rechte in den Controllern (dort
 * hängt es an Gerät, Organisation und Bereich). Läuft nach AuthMiddleware, vor AgentScopeMiddleware.
 */
final class PermissionGate implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        if (str_starts_with($path, AppFactory::BASE_PATH . '/')) {
            $path = substr($path, strlen(AppFactory::BASE_PATH));
        }
        $need = self::permissionsFor($request->getMethod(), $path);
        if ($need !== null) {
            AuthMiddleware::access($request)->requireAny(...$need);
        }
        return $handler->handle($request);
    }

    /**
     * Welches Recht braucht die Anfrage? Mehrere: eines davon genügt. null = keine Prüfung an dieser Stelle.
     *
     * @return list<string>|null
     */
    public static function permissionsFor(string $method, string $path): ?array
    {
        $p = '/' . trim($path, '/');
        $method = strtoupper($method);
        // 360°-Abspielversionen: Fotos und Dateien teilen sich die Proxy-Jobs und das Original dafür
        if (preg_match('#^/devices/self/proxy-jobs(/|$)#', $p) === 1 || preg_match('#^/media/[^/]+/original$#', $p) === 1) {
            return [Permissions::PHOTOS_USE, Permissions::DRIVE_USE];
        }
        // Uploads: neue Foto-Uploads brauchen Fotos, Fortsetzen/Abschließen auch der Dateien (gleiche Endpunkte)
        if ($p === '/uploads' && $method === 'POST') {
            return [Permissions::PHOTOS_USE];
        }
        if (preg_match('#^/uploads/#', $p) === 1) {
            return [Permissions::PHOTOS_USE, Permissions::DRIVE_USE];
        }
        if (preg_match('#^/(media|trash|packs|albums|people|sync|source-rules)(/|$)#', $p) === 1) {
            return [Permissions::PHOTOS_USE];
        }
        if (preg_match('#^/(workspaces|workspace-links)(/|$)#', $p) === 1 || preg_match('#^/files/nodes/[^/]+/workspace-upload$#', $p) === 1) {
            return [Permissions::DRIVE_WORKSPACES];
        }
        if (preg_match('#^/files/nodes/[^/]+/shares$#', $p) === 1 || preg_match('#^/files/shares/#', $p) === 1) {
            return [Permissions::DRIVE_SHARE];
        }
        if (preg_match('#^/(files|invitations)(/|$)#', $p) === 1) {
            return [Permissions::DRIVE_USE];
        }
        // Backup-Passwort: wer Backups sieht oder Geräte koppelt
        if (preg_match('#^/backup(/|$)#', $p) === 1) {
            return [Permissions::BACKUP_VIEW, Permissions::DEVICES_PAIR];
        }
        return null;
    }
}
