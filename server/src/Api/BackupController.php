<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\I18n\Translator;
use Polder\Access\Permissions;
use Polder\Auth\AuthContext;
use Polder\Auth\AuthMiddleware;
use Polder\Auth\LoginService;
use Polder\Backup\BackupRepos;
use Polder\Backup\BackupSecrets;
use Polder\Backup\BackupUnlocks;
use Polder\Backup\DbInventory;
use Polder\Backup\DeviceRepository;
use Polder\Backup\FileVersions;
use Polder\Backup\SnapshotBrowser;
use Polder\Backup\SnapshotTreeCache;
use Polder\Db\Database;
use Polder\Http\ApiException;
use Polder\Http\GeneratorStream;
use Polder\Http\Input;
use Polder\Http\Json;
use Polder\Http\Time;
use Polder\Jobs\JobQueue;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Backup-Passwort (festlegen, ändern, Status), Freischaltung „Backups durchsuchen“ und die Wiederherstellung
 * im Web/in der App (Snapshots, Ordner auflisten, Datei/Ordner herunterladen – nur mit X-Backup-Unlock).
 */
final class BackupController
{
    public function __construct(
        private readonly Database $db,
        private readonly BackupSecrets $secrets,
        private readonly BackupUnlocks $unlocks,
        private readonly BackupRepos $repos,
        private readonly DeviceRepository $devices,
        private readonly SnapshotBrowser $browser,
        private readonly JobQueue $jobs,
        private readonly LoginService $login,
        private readonly FileVersions $versions,
        private readonly SnapshotTreeCache $trees,
    ) {
    }

    public function passwordStatus(Request $request, Response $response): Response
    {
        $s = $this->secrets->status(AuthMiddleware::context($request)->userId);
        return Json::write($response, ['set' => $s['set'], 'updatedAt' => Time::iso($s['updated_at']), 'changing' => $s['pending']]);
    }

    public function setPassword(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        DeviceController::denyAgent($this->devices, $ctx->userId, $ctx->sessionId);
        $in = Input::json($request);
        $password = $this->password($in, 'password');
        $in->validate();
        if (!$this->secrets->setInitial($ctx->userId, (string) $password)) {
            throw ApiException::conflict('err.backup_password_is_already_set');
        }
        $this->login->audit($ctx->userId, $ctx->sessionId, 'backup_password_set', [], AuthController::ip($request));
        return Json::noContent($response);
    }

    public function changePassword(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        DeviceController::denyAgent($this->devices, $ctx->userId, $ctx->sessionId);
        $in = Input::json($request);
        $old = $in->string('oldPassword', true, BackupSecrets::MAX_LENGTH + 1);
        $new = $this->password($in, 'newPassword');
        $in->validate();
        $this->checkPassword($ctx, $request, (string) $old, false);
        if (hash_equals((string) $old, (string) $new)) {
            throw ApiException::validation(['newPassword' => 'err.the_new_password_must_differ_from_the_old_one']);
        }
        if (!$this->secrets->beginChange($ctx->userId, (string) $new)) {
            throw ApiException::conflict('err.a_password_change_is_already_in_progress');
        }
        $this->unlocks->revokeAll($ctx->userId);
        // Ordnerbaum-Zwischenspeicher gehört zum alten Passwort: sofort verwerfen
        $this->trees->dropUser($ctx->userId);
        $this->jobs->enqueue(BackupRepos::QUEUE, 'backup.password_change', ['userId' => $ctx->userId], 'backup.password_change:' . $ctx->userId, 0, 50, 50);
        $this->login->audit($ctx->userId, $ctx->sessionId, 'backup_password_change', [], AuthController::ip($request));
        return Json::write($response, ['changing' => true], 202);
    }

    /** Backups durchsuchen freischalten: Passwort prüfen → Token „lbu_…“ (15 min, an die Sitzung gebunden). */
    public function unlock(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        $in = Input::json($request);
        $password = $in->string('password', true, BackupSecrets::MAX_LENGTH + 1);
        $in->validate();
        $this->checkPassword($ctx, $request, (string) $password, true);
        $t = $this->unlocks->create($ctx->userId, $ctx->sessionId);
        $this->login->audit($ctx->userId, $ctx->sessionId, 'backup_unlock', [], AuthController::ip($request));
        return Json::write($response, ['unlockToken' => $t['token'], 'expiresAt' => Time::iso($t['expires_at'])]);
    }

    /**
     * Snapshots (neueste zuerst) mit kind = files|database (Datenbank-Dumps: Tag luma-db); optional ?kind=… filtert.
     *
     * @param array<string, string> $args
     */
    public function snapshots(Request $request, Response $response, array $args): Response
    {
        $kind = Input::queryString($request, 'kind');
        if ($kind !== null && !in_array($kind, ['files', 'database'], true)) {
            throw ApiException::badRequest('err.invalid_kind_parameter_files_database');
        }
        [$ctx, $device] = $this->unlockedDevice($request, $args, Permissions::BACKUP_VIEW);
        $filter = match ($kind) {
            'files' => " AND NOT s.tags @> '[\"luma-db\"]'::jsonb",
            'database' => " AND s.tags @> '[\"luma-db\"]'::jsonb",
            default => '',
        };
        $rows = $device['repo_id'] === null ? [] : $this->db->all(
            'SELECT s.* FROM backup_snapshots s JOIN backup_repos r ON r.id = s.repo_id
             WHERE r.user_id = ? AND s.repo_id = ?' . $filter . ' ORDER BY s.time DESC',
            [$ctx->userId, $device['repo_id']],
        );
        return Json::write($response, ['snapshots' => array_map(self::snapshot(...), $rows)]);
    }

    /**
     * Ordner eines Snapshots; depth=1…3 (Standard 1) liefert Unterordner als children (aus dem Ordnerbaum-Zwischenspeicher).
     *
     * @param array<string, string> $args
     */
    public function ls(Request $request, Response $response, array $args): Response
    {
        [$ctx, , $repo, $snapshotId, $path] = $this->target($request, $args, Permissions::BACKUP_VIEW);
        $raw = Input::queryString($request, 'depth');
        if ($raw !== null && !preg_match('/^[1-' . SnapshotBrowser::MAX_DEPTH . ']$/', $raw)) {
            throw ApiException::badRequest(Translator::m('err.invalid_depth_parameter', ['max' => SnapshotBrowser::MAX_DEPTH]));
        }
        $ls = $this->browser->ls($ctx->userId, $repo, $snapshotId, $path, $raw === null ? 1 : (int) $raw);
        return Json::write($response, ['path' => $path, 'entries' => $ls['entries'], 'cached' => $ls['cached']]);
    }

    /** @param array<string, string> $args */
    public function download(Request $request, Response $response, array $args): Response
    {
        [$ctx, , $repo, $snapshotId, $path] = $this->target($request, $args, Permissions::BACKUP_RESTORE);
        // Datenbank-Dump unter dem dokumentierten Pfad (/luma-db/<instance>/<database>.sql, Name kodiert oder – wie das
        // Web ihn bildet – unkodiert), der im Snapshot anders heißt (Kodierung; restic 0.18.0 kann keine Ordner in
        // --stdin-filename, der Agent weicht dann auf einen Dateinamen aus): den echten Pfad des Snapshots nehmen
        $name = null;
        $row = $this->db->one('SELECT paths, tags FROM backup_snapshots WHERE repo_id = ? AND snapshot_id = ?', [$repo['id'], $snapshotId]);
        if ($row !== null) {
            $tags = json_decode((string) $row['tags'], true);
            $paths = json_decode((string) $row['paths'], true);
            $dump = DbInventory::dumpTarget(is_array($tags) ? array_values($tags) : []);
            if ($dump !== null && is_array($paths) && count($paths) === 1 && is_string($paths[0]) && $paths[0] !== $path) {
                $plain = $dump['globals'] ? $dump['path'] : SnapshotBrowser::normalizePath('/luma-db/' . $dump['instance'] . '/' . $dump['database'] . '.sql');
                if ($path === $dump['path'] || $path === $plain) {
                    $path = (string) SnapshotBrowser::normalizePath($paths[0]);
                    $name = ($dump['globals'] ? DbInventory::GLOBALS : $dump['database']) . '.sql';
                }
            }
        }
        $d = $this->browser->download($ctx->userId, $repo, $snapshotId, $path, $name);
        $response = $response
            ->withStatus(200)
            ->withHeader('Content-Type', $d['mime'])
            ->withHeader('Content-Disposition', "attachment; filename*=UTF-8''" . rawurlencode($d['filename']))
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff');
        if ($d['size'] !== null) {
            $response = $response->withHeader('Content-Length', (string) $d['size']);
        }
        return $response->withBody(new GeneratorStream($d['stream'], $d['size']));
    }

    /**
     * Versionen einer Datei über alle Datei-Snapshots (restic find), neueste zuerst; Download über …/snapshots/{id}/download.
     *
     * @param array<string, string> $args
     */
    public function versions(Request $request, Response $response, array $args): Response
    {
        [$ctx, $device] = $this->unlockedDevice($request, $args, Permissions::BACKUP_RESTORE);
        $raw = $request->getQueryParams()['path'] ?? null;
        $path = is_string($raw) && $raw !== '' ? SnapshotBrowser::normalizePath($raw) : null;
        if ($path === null || $path === '/') {
            throw ApiException::badRequest('err.invalid_path_parameter_absolute_path_of_a_file');
        }
        if ($device['repo_id'] === null) {
            throw ApiException::notFound('err.no_backup_yet');
        }
        $repo = $this->repos->find((string) $device['repo_id']) ?? throw ApiException::notFound();
        return Json::write($response, $this->versions->list($ctx->userId, $repo, $path));
    }

    /**
     * Passwort mit Rate-Limit je Nutzer prüfen (zusätzlich nginx je IP); falsch → 403 backup_password_wrong.
     */
    private function checkPassword(AuthContext $ctx, Request $request, string $candidate, bool $orPending): void
    {
        if (!$this->secrets->status($ctx->userId)['set']) {
            throw ApiException::conflict('err.no_backup_password_set');
        }
        // Zählen, prüfen und Fehlversuch vermerken unter einer Sperre je Nutzer: parallele Anfragen sähen sonst alle
        // denselben Zählerstand und überholten das Limit
        $result = $this->db->transaction(function (Database $db) use ($ctx, $request, $candidate, $orPending): string {
            $db->exec('SELECT pg_advisory_xact_lock(hashtext(?))', ['backup-unlock:' . $ctx->userId]);
            if ($this->unlocks->tooManyFailures($ctx->userId)) {
                return 'limited';
            }
            if (!$this->secrets->verify($ctx->userId, $candidate, $orPending)) {
                $this->login->audit($ctx->userId, $ctx->sessionId, 'backup_unlock_failed', [], AuthController::ip($request));
                return 'wrong';
            }
            return 'ok';
        });
        if ($result === 'limited') {
            throw new ApiException(429, 'rate_limited', 'err.too_many_attempts', [], ['Retry-After' => '60']);
        }
        if ($result === 'wrong') {
            throw new ApiException(403, 'backup_password_wrong', 'err.wrong_backup_password');
        }
    }

    private function password(Input $in, string $key): ?string
    {
        $v = $in->raw($key);
        if ($v === null || $v === '') {
            $in->addError($key, 'err.required');
            return null;
        }
        if (!is_string($v)) {
            $in->addError($key, 'err.text_expected');
            return null;
        }
        $error = BackupSecrets::validate($v);
        if ($error !== null) {
            $in->addError($key, $error);
            return null;
        }
        return $v;
    }

    /**
     * @param array<string, string> $args
     * @return array{0: AuthContext, 1: array<string, mixed>}
     */
    private function unlockedDevice(Request $request, array $args, string $permission): array
    {
        $ctx = AuthMiddleware::context($request);
        AuthMiddleware::access($request)->require($permission);
        $this->unlocks->require($ctx->userId, $ctx->sessionId, $request->getHeaderLine(BackupUnlocks::HEADER));
        $device = $this->devices->findAgent($ctx->userId, Input::uuidArg($args['id'] ?? null)) ?? throw ApiException::notFound();
        return [$ctx, $device];
    }

    /**
     * @param array<string, string> $args
     * @return array{0: AuthContext, 1: array<string, mixed>, 2: array<string, mixed>, 3: string, 4: string}
     */
    private function target(Request $request, array $args, string $permission): array
    {
        [$ctx, $device] = $this->unlockedDevice($request, $args, $permission);
        $snapshotId = strtolower((string) ($args['snapshotId'] ?? ''));
        if (!SnapshotBrowser::validSnapshotId($snapshotId) || $device['repo_id'] === null) {
            throw ApiException::notFound();
        }
        // Pfade im Snapshot dürfen länger sein als übliche Query-Parameter (bis 4096 Zeichen)
        $raw = $request->getQueryParams()['path'] ?? null;
        $path = $raw === null || $raw === '' ? '/' : (is_string($raw) ? SnapshotBrowser::normalizePath($raw) : null);
        if ($path === null) {
            throw ApiException::badRequest('err.invalid_path_parameter');
        }
        $repo = $this->repos->find((string) $device['repo_id']) ?? throw ApiException::notFound();
        // Kurzform aus dem Zwischenspeicher zur vollen ID ergänzen (eindeutig)
        $full = $this->db->all('SELECT snapshot_id FROM backup_snapshots WHERE repo_id = ? AND snapshot_id LIKE ? LIMIT 2', [$repo['id'], $snapshotId . '%']);
        if (count($full) === 1) {
            $snapshotId = (string) $full[0]['snapshot_id'];
        }
        return [$ctx, $device, $repo, $snapshotId, $path];
    }

    /**
     * @param array<string, mixed> $s
     * @return array<string, mixed>
     */
    private static function snapshot(array $s): array
    {
        $json = fn (mixed $v): mixed => is_string($v) ? json_decode($v, true) : $v;
        $summary = $json($s['summary']);
        $paths = $json($s['paths']);
        $tags = $json($s['tags']);
        $id = (string) $s['snapshot_id'];
        return [
            'id' => $id,
            'kind' => is_array($tags) && in_array(DbInventory::TAG, $tags, true) ? 'database' : 'files',
            'shortId' => substr($id, 0, 8),
            'time' => Time::iso($s['time']),
            'hostname' => $s['hostname'],
            'paths' => is_array($paths) ? $paths : [],
            'tags' => is_array($tags) ? $tags : [],
            'summary' => is_array($summary) ? [
                'filesNew' => (int) ($summary['files_new'] ?? 0),
                'filesChanged' => (int) ($summary['files_changed'] ?? 0),
                'dataAdded' => (int) ($summary['data_added'] ?? 0),
                'totalFilesProcessed' => (int) ($summary['total_files_processed'] ?? 0),
                'totalBytesProcessed' => (int) ($summary['total_bytes_processed'] ?? 0),
            ] : null,
        ];
    }
}
