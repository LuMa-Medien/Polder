<?php

declare(strict_types=1);

namespace Polder\Backup;

use Polder\Access\Limits;
use Polder\Access\Permissions;
use Polder\Access\Policy;
use Polder\Access\Usage;
use Polder\Auth\SessionService;
use Polder\Crypto\Uuid;
use Polder\Db\Database;

/**
 * Entscheidung für nginx auth_request vor dem rest-server (/restic/<repoId>/…):
 * Basic-Auth Benutzer = Geräte-ID, Passwort = Agent-Token.
 *
 * - erlaubt nur bei gültiger Sitzung, aktivem Nutzer und nicht widerrufenem Gerät (eine indizierte Abfrage),
 * - lesend (GET/HEAD) das eigene Repository; die anderer Geräte des Nutzers nur von PC zu PC (Wiederherstellen vom
 *   alten PC). Server lesen keine fremden Repositories, und die Repositories von Servern liest nur der Server selbst:
 *   ein gestohlenes Agent-Token betrifft so nicht die Backups (Datenbank-Dumps) der anderen Server – alle Geräte
 *   haben dasselbe Backup-Passwort,
 * - schreibend (POST) nur ins Repository des eigenen Geräts, DELETE dort nur auf locks/…; Daten (data/index/snapshots)
 *   erst, wenn die Backup-Einstellungen bestätigt sind oder ein Lauf angemeldet ist (erste Sicherung erst nach
 *   Bestätigung),
 * - die URI muss genau dem REST-Protokoll von restic entsprechen (keine „..“, keine Kodierungen): so kann die
 *   von nginx normalisierte URI nicht auf ein anderes Repository zeigen als die hier geprüfte.
 */
final class ResticAuth
{
    public const ALLOW = 0;
    public const UNAUTHORIZED = 401;
    public const FORBIDDEN = 403;

    private const TYPES = 'data|keys|locks|snapshots|index';

    public function __construct(
        private readonly Database $db,
        private readonly SessionService $sessions,
        private readonly Policy $policy,
        private readonly Usage $usage,
    ) {
    }

    /**
     * @return array{0: int, 1: ?int} [Ergebnis (ALLOW/401/403), Port des rest-servers bei ALLOW]
     */
    public function check(string $authorization, string $originalUri, string $method): array
    {
        $creds = self::basic($authorization);
        if ($creds === null) {
            return [self::UNAUTHORIZED, null];
        }
        [$deviceId, $token] = $creds;
        $target = self::parseUri($originalUri);
        $method = strtoupper($method);

        $row = $this->db->one(
            "SELECT s.id AS session_id, u.id, u.is_admin, " . Policy::USER_COLUMNS . ", (s.last_used_at < now() - interval '1 minute') AS needs_touch,
                    r.id AS repo_id, r.box_id, r.device_id AS repo_device_id, d.kind AS device_kind, rd.kind AS repo_device_kind,
                    (d.backup_confirmed_at IS NOT NULL
                     OR EXISTS (SELECT 1 FROM backup_runs br WHERE br.device_id = d.id AND br.status = 'running')) AS may_upload
             FROM sessions s
             JOIN users u ON u.id = s.user_id AND u.status = 'active'
             " . Policy::ROLE_JOIN . "
             JOIN devices d ON d.session_id = s.id AND d.id = ? AND d.revoked_at IS NULL
             LEFT JOIN backup_repos r ON r.id = ?::uuid AND r.user_id = s.user_id AND r.state = 'active'
             LEFT JOIN devices rd ON rd.id = r.device_id
             WHERE s.token_hash = ? AND s.revoked_at IS NULL AND s.expires_at > now()",
            [$deviceId, $target['repo'] ?? '00000000-0000-0000-0000-000000000000', Database::bytes(SessionService::hash($token))],
        );
        if ($row === null) {
            return [self::UNAUTHORIZED, null];
        }
        if ($row['needs_touch'] === true) {
            // restic stellt sehr viele Anfragen: höchstens einmal pro Minute schreiben
            $this->sessions->touch((string) $row['session_id']);
        }
        if ($target === null || $row['repo_id'] === null) {
            return [self::FORBIDDEN, null];
        }
        // Ohne das Recht backup.view sichert und liest das Konto nichts (die Agents folgen dem Recht des Kontos)
        $access = $this->policy->forRow($row);
        if (!$access->can(Permissions::BACKUP_VIEW)) {
            return [self::FORBIDDEN, null];
        }
        $own = (string) $row['repo_device_id'] === $deviceId;
        // Daten hochladen (data/index/snapshots) erst nach der Bestätigung der Einstellungen oder in einem angemeldeten
        // Lauf (manuell) – auch ein älterer Agent lädt so vorher nichts hoch; Anlegen (config, keys) und Sperren gehen
        $upload = $row['may_upload'] === true || !preg_match('#^(data|index|snapshots)/#', $target['path']);
        $readable = $own || ($row['device_kind'] === 'desktop' && $row['repo_device_kind'] === 'desktop');
        $allowed = match ($method) {
            'GET', 'HEAD' => $readable && $target['query'] === '',
            'POST' => $own && $upload && ($target['query'] === '' ? $target['path'] !== '' && !str_ends_with($target['path'], '/') : $target['path'] === '' && $target['query'] === 'create=true'),
            'DELETE' => $own && $target['query'] === '' && (bool) preg_match('#^locks/[0-9a-f]{64}$#', $target['path']),
            default => false,
        };
        if (!$allowed) {
            return [self::FORBIDDEN, null];
        }
        // Speicher-Limit Backups: über dem Limit keine neuen Daten (Lesen, Sperren und Abmelden bleiben möglich)
        if ($method === 'POST' && preg_match('#^(data|index|snapshots)/#', $target['path']) === 1
            && $access->limit(Limits::STORAGE_BACKUP) !== null) {
            $used = $this->usage->of($access->userId, Limits::STORAGE_BACKUP) ?? 0;
            if ($used >= $access->limit(Limits::STORAGE_BACKUP)) {
                return [self::FORBIDDEN, null];
            }
        }
        return [self::ALLOW, 8100 + (int) $row['box_id']];
    }

    /** @return array{0: string, 1: string}|null [Geräte-ID, Token] */
    private static function basic(string $header): ?array
    {
        if (!preg_match('/^Basic\s+([A-Za-z0-9+\/=]+)$/i', trim($header), $m)) {
            return null;
        }
        $raw = base64_decode($m[1], true);
        if ($raw === false || !str_contains($raw, ':')) {
            return null;
        }
        [$user, $pass] = explode(':', $raw, 2);
        if (!Uuid::isValid($user) || !SessionService::isWellFormed($pass)) {
            return null;
        }
        return [strtolower($user), $pass];
    }

    /**
     * Zerlegt „/restic/<repoId>/<pfad>[?create=true]“. Erlaubte Pfade: leer (Repository-Wurzel), „config“,
     * „<typ>/“ (Liste) und „<typ>/<64 hex>“.
     *
     * @return array{repo: string, path: string, query: string}|null
     */
    public static function parseUri(string $uri): ?array
    {
        if (!preg_match('#^/restic/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/([^?]*)(?:\?(.*))?$#', $uri, $m)) {
            return null;
        }
        $path = $m[2];
        $query = $m[3] ?? '';
        if ($path !== '' && $path !== 'config' && !preg_match('#^(' . self::TYPES . ')/([0-9a-f]{64})?$#', $path)) {
            return null;
        }
        if ($query !== '' && $query !== 'create=true') {
            return null;
        }
        return ['repo' => $m[1], 'path' => $path, 'query' => $query];
    }
}
