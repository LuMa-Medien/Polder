<?php

declare(strict_types=1);

namespace Polder\Http;

use Polder\Api\AccessController;
use Polder\Api\AdminController;
use Polder\Api\AdminStorageController;
use Polder\Api\AgentController;
use Polder\Api\AuthController;
use Polder\Api\ClientsController;
use Polder\Api\BackupController;
use Polder\Api\BrowseController;
use Polder\Api\CollectionController;
use Polder\Api\DashboardController;
use Polder\Api\DatabaseController;
use Polder\Api\DeviceController;
use Polder\Api\DisplayController;
use Polder\Api\FileRoutes;
use Polder\Api\HealthController;
use Polder\Api\MediaController;
use Polder\Api\OpsController;
use Polder\Api\OriginalController;
use Polder\Api\PackController;
use Polder\Api\PairingController;
use Polder\Api\PlaybackController;
use Polder\Api\PreviewController;
use Polder\Api\ProxyJobController;
use Polder\Api\ResticAuthController;
use Polder\Api\SessionController;
use Polder\Api\SetupController;
use Polder\Api\SyncController;
use Polder\Api\TrashController;
use Polder\Api\UploadController;
use Polder\Api\WorkspaceRoutes;
use Polder\Access\PermissionGate;
use Polder\Auth\AgentScopeMiddleware;
use Polder\Auth\AuthMiddleware;
use Polder\Backup\AgentMiddleware;
use Polder\Metrics\DisplayMiddleware;
use Polder\Modules\ModuleMiddleware;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Slim\App;
use Slim\Factory\AppFactory as SlimAppFactory;
use Slim\Interfaces\RouteCollectorProxyInterface;
use Slim\Psr7\Factory\ResponseFactory;

/** Baut die Slim-App mit allen Routen aus docs/API.md (Basis /api/v1). */
final class AppFactory
{
    public const BASE_PATH = '/api/v1';
    private const UUID = '{id:[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}}';

    /** @return App<ContainerInterface> */
    public static function create(ContainerInterface $container): App
    {
        $app = SlimAppFactory::createFromContainer($container);
        $app->setBasePath(self::BASE_PATH);
        $u = self::UUID;

        // Ohne Anmeldung
        $app->post('/auth/google', [AuthController::class, 'google']);
        $app->post('/auth/password', [AuthController::class, 'password']);
        $app->post('/auth/register', [AuthController::class, 'register']);
        $app->get('/auth/config', [SetupController::class, 'config']);
        $app->get('/setup', [SetupController::class, 'status']);
        $app->post('/setup/verify', [SetupController::class, 'verify']);
        $app->post('/setup', [SetupController::class, 'complete']);
        $app->get('/health', [HealthController::class, 'health']);
        // macOS-App auf einem Mac bauen (Einmal-Token statt Anmeldung; Polder\Clients\MacosBuild)
        $app->get('/clients/macos/build.sh', [\Polder\Api\MacosBuildController::class, 'script']);
        $app->get('/clients/macos/source', [\Polder\Api\MacosBuildController::class, 'source']);
        $app->put('/clients/macos/upload', [\Polder\Api\MacosBuildController::class, 'upload']);
        $app->get('/clients/macos/Polder.pkg', [\Polder\Api\MacosBuildController::class, 'download']);

        // Mit Anmeldung (Agent-Tokens nur für das, was polder-agent braucht: AgentScopeMiddleware)
        $app->group('', function (RouteCollectorProxyInterface $g) use ($u): void {
            $g->post('/auth/logout', [AuthController::class, 'logout']);
            $g->get('/me', [AuthController::class, 'me']);
            $g->patch('/me', [AuthController::class, 'updateMe']);

            $g->get('/sessions', [SessionController::class, 'list']);
            $g->put('/sessions/current/fcm-token', [SessionController::class, 'fcmToken']);
            $g->delete("/sessions/$u", [SessionController::class, 'delete']);

            $g->post('/media/check', [MediaController::class, 'check']);
            $g->post('/media/batch', [MediaController::class, 'batch']);
            $g->get('/media', [MediaController::class, 'list']);
            $g->get("/media/$u", [MediaController::class, 'get']);
            $g->patch("/media/$u", [MediaController::class, 'patch']);
            $g->delete("/media/$u", [MediaController::class, 'trash']);
            $g->post("/media/$u/restore", [MediaController::class, 'restore']);
            $g->get("/media/$u/original", [OriginalController::class, 'get']);
            $g->get("/media/$u/playback/{playbackId:[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}}", [PlaybackController::class, 'media']);
            $g->put("/media/$u/previews/{variant}", [PreviewController::class, 'put']);
            $g->get("/media/$u/previews/{variant}", [PreviewController::class, 'get']);

            $g->post('/trash/empty', [TrashController::class, 'empty']);
            $g->delete("/trash/$u", [TrashController::class, 'purge']);

            $g->post('/uploads', [UploadController::class, 'create']);
            $g->map(['GET', 'HEAD'], "/uploads/$u", [UploadController::class, 'status']);
            $g->patch("/uploads/$u", [UploadController::class, 'patch']);
            $g->delete("/uploads/$u", [UploadController::class, 'delete']);
            $g->post("/uploads/$u/complete", [UploadController::class, 'complete']);

            $g->get('/packs', [PackController::class, 'list']);
            $g->get("/packs/$u", [PackController::class, 'get']);

            $g->get('/albums', [CollectionController::class, 'albums']);
            $g->get("/albums/$u/media", [MediaController::class, 'albumMedia']);
            $g->get('/people', [CollectionController::class, 'people']);
            $g->get("/people/$u/media", [MediaController::class, 'personMedia']);

            $g->get('/sync/state', [SyncController::class, 'state']);
            $g->get('/sync/changes', [SyncController::class, 'changes']);
            $g->get('/source-rules', [HealthController::class, 'sourceRules']);

            $g->get('/admin/storage', [AdminStorageController::class, 'storage']);
            $g->get('/clients', [ClientsController::class, 'list']);
            $g->get('/admin/modules', [AdminController::class, 'modules']);
            $g->get('/admin/settings', [AdminController::class, 'settings']);
            $g->get('/admin/update', [AdminController::class, 'update']);
            $g->post('/admin/clients/macos-token', [\Polder\Api\MacosBuildController::class, 'token']);
            $g->get('/admin/ldap', [AdminController::class, 'ldapInfo']);
            $g->post('/admin/ldap/test', [AdminController::class, 'ldapTest']);
            $g->patch('/admin/settings', [AdminController::class, 'updateSettings']);
            $g->get('/admin/users', [AdminController::class, 'users']);
            $g->post('/admin/users', [AdminController::class, 'createUser']);
            $g->patch('/admin/users/{id:[0-9]{1,18}}', [AdminController::class, 'updateUser']);
            $g->post('/admin/users/{id:[0-9]{1,18}}/password', [AdminController::class, 'setPassword']);
            // Rechte, Rollen, Organisationen, Limits, Protokoll
            $g->get('/admin/access', [AccessController::class, 'catalog']);
            $g->get('/admin/roles', [AccessController::class, 'roles']);
            $g->post('/admin/roles', [AccessController::class, 'createRole']);
            $g->patch('/admin/roles/{id:[0-9]{1,18}}', [AccessController::class, 'updateRole']);
            $g->delete('/admin/roles/{id:[0-9]{1,18}}', [AccessController::class, 'deleteRole']);
            $g->get('/admin/orgs', [AccessController::class, 'orgs']);
            $g->post('/admin/orgs', [AccessController::class, 'createOrg']);
            $g->patch('/admin/orgs/{id:[0-9]{1,18}}', [AccessController::class, 'updateOrg']);
            $g->delete('/admin/orgs/{id:[0-9]{1,18}}', [AccessController::class, 'deleteOrg']);
            $g->get('/admin/orgs/{id:[0-9]{1,18}}/members', [AccessController::class, 'members']);
            $g->put('/admin/orgs/{id:[0-9]{1,18}}/members/{userId:[0-9]{1,18}}', [AccessController::class, 'setMember']);
            $g->delete('/admin/orgs/{id:[0-9]{1,18}}/members/{userId:[0-9]{1,18}}', [AccessController::class, 'removeMember']);
            $g->get('/admin/users/{id:[0-9]{1,18}}/access', [AccessController::class, 'userAccess']);
            $g->patch('/admin/users/{id:[0-9]{1,18}}/access', [AccessController::class, 'updateUserAccess']);
            $g->get('/admin/audit', [AccessController::class, 'audit']);
            // Dateien und Freigaben
            FileRoutes::register($g, $u);
            // Workspaces: Verwaltung (öffentliche Links unten)
            WorkspaceRoutes::register($g, $u);
        })->add(AgentScopeMiddleware::class)->add(PermissionGate::class)->add(AuthMiddleware::class);

        // Geräte und Backups (docs/API.md „Geräte und Backups“)
        $app->post('/devices/pair', [PairingController::class, 'start']);
        $app->post('/devices/pair/poll', [PairingController::class, 'poll']);
        // Nur über nginx auth_request (location /restic/), öffentlich gesperrt
        $app->get('/internal/restic-auth', [ResticAuthController::class, 'check']);
        $app->group('', function (RouteCollectorProxyInterface $g) use ($u): void {
            $g->get('/devices', [DeviceController::class, 'list']);
            $g->get('/devices/pair/{code}', [PairingController::class, 'info']);
            $g->post('/devices/pair/approve', [PairingController::class, 'approve']);
            $g->get("/devices/$u", [DeviceController::class, 'get']);
            $g->patch("/devices/$u", [DeviceController::class, 'patch']);
            $g->delete("/devices/$u", [DeviceController::class, 'delete']);
            $g->post("/devices/$u/commands", [DeviceController::class, 'command']);
            $g->post("/devices/$u/confirm-backup", [DeviceController::class, 'confirmBackup']);
            $g->get("/devices/$u/runs", [DeviceController::class, 'runs']);
            $g->post("/devices/$u/browse", [BrowseController::class, 'start']);
            $g->get("/devices/$u/browse/{requestId}", [BrowseController::class, 'result']);
            $g->get("/devices/$u/databases", [DatabaseController::class, 'get']);
            $g->post("/devices/$u/databases/scan", [DatabaseController::class, 'scan']);
            $g->put("/devices/$u/databases/credentials", [DatabaseController::class, 'putCredentials']);
            $g->delete("/devices/$u/databases/credentials", [DatabaseController::class, 'deleteCredentials']);
            $g->get("/devices/$u/database-dumps", [DatabaseController::class, 'dumps']);
            $g->get("/devices/$u/ops", [OpsController::class, 'get']);
            $g->put("/devices/$u/ops/cert-ignores", [OpsController::class, 'putCertIgnores']);
            $g->get("/devices/$u/ops/packages", [OpsController::class, 'packages']);
            $g->get("/devices/$u/snapshots", [BackupController::class, 'snapshots']);
            $g->get("/devices/$u/snapshots/{snapshotId}/ls", [BackupController::class, 'ls']);
            $g->get("/devices/$u/snapshots/{snapshotId}/download", [BackupController::class, 'download']);
            $g->get("/devices/$u/versions", [BackupController::class, 'versions']);
            // 360°-Abspielversionen: Proxy-Jobs für Desktop-Geräte (nur Agent-Token)
            $g->get('/devices/self/proxy-jobs', [ProxyJobController::class, 'list']);
            $g->post("/devices/self/proxy-jobs/$u/heartbeat", [ProxyJobController::class, 'heartbeat']);
            $g->post("/devices/self/proxy-jobs/$u/release", [ProxyJobController::class, 'release']);
            $g->post("/devices/self/proxy-jobs/$u/fail", [ProxyJobController::class, 'fail']);
            $g->post("/devices/self/proxy-jobs/$u/upload", [ProxyJobController::class, 'upload']);
            $g->get('/backup/password', [BackupController::class, 'passwordStatus']);
            $g->put('/backup/password', [BackupController::class, 'setPassword']);
            $g->post('/backup/password/change', [BackupController::class, 'changePassword']);
            $g->post('/backup/unlock', [BackupController::class, 'unlock']);
            // Dashboard: Auslastung von Servern und Storage Boxen
            $g->get('/dashboard', [DashboardController::class, 'overview']);
            $g->get('/dashboard/series', [DashboardController::class, 'series']);
            $g->get('/dashboard/displays', [DashboardController::class, 'displays']);
            $g->post('/dashboard/displays', [DashboardController::class, 'createDisplay']);
            $g->delete("/dashboard/displays/$u", [DashboardController::class, 'revokeDisplay']);
            $g->patch("/dashboard/displays/$u", [DashboardController::class, 'updateDisplay']);
            $g->patch('/dashboard/storage-boxes/{id:[A-Za-z0-9._-]{1,128}}', [DashboardController::class, 'renameBox']);
            $g->put('/dashboard/server-order', [DashboardController::class, 'putServerOrder']);
            $g->delete('/dashboard/server-order', [DashboardController::class, 'resetServerOrder']);
        })->add(AgentScopeMiddleware::class)->add(PermissionGate::class)->add(AuthMiddleware::class);
        // Dashboard-Displays ohne Anmeldung: nur „X-Display-Token“, nur lesend
        $app->group('/display', function (RouteCollectorProxyInterface $g): void {
            $g->get('/dashboard', [DisplayController::class, 'dashboard']);
            $g->get('/series', [DisplayController::class, 'series']);
        })->add(DisplayMiddleware::class);
        // Workspaces ohne Konto: nur „X-Workspace-Token“ bzw. signierte Download-URL (nie Bearer)
        WorkspaceRoutes::registerPublic($app, $u);
        // polder-agent: nur mit Agent-Sitzung (AgentMiddleware läuft nach AuthMiddleware)
        $app->group('/agent', function (RouteCollectorProxyInterface $g) use ($u): void {
            $g->get('/config', [AgentController::class, 'config']);
            $g->post('/repo', [AgentController::class, 'repo']);
            $g->post('/repo/initialized', [AgentController::class, 'repoInitialized']);
            $g->post('/heartbeat', [AgentController::class, 'heartbeat']);
            $g->post("/commands/$u/done", [AgentController::class, 'commandDone']);
            $g->post("/browse/$u", [BrowseController::class, 'answer']);
            $g->post('/runs', [AgentController::class, 'startRun']);
            $g->patch("/runs/$u", [AgentController::class, 'updateRun']);
            $g->put('/databases', [DatabaseController::class, 'report']);
        })->add(AgentMiddleware::class)->add(AuthMiddleware::class);

        // Routen abgeschalteter Module sperren (läuft nach dem Routing, vor Anmeldung und Controllern)
        $app->add(ModuleMiddleware::class);
        $app->addRoutingMiddleware();
        $app->add(new ErrorMiddleware(new ResponseFactory(), $container->get(LoggerInterface::class)));
        return $app;
    }
}
