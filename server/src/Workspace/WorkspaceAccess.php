<?php

declare(strict_types=1);

namespace Polder\Workspace;

use Polder\Db\Database;
use Polder\Http\ApiException;
use Polder\Http\Input;
use Polder\Http\Time;

/**
 * Zugriffsschicht für Workspace-Links (ohne Konto). Einzige Stelle, die entscheidet, ob ein Link gilt und welche
 * Knoten er erreicht:
 * - Link gültig nur, wenn nicht widerrufen/abgelaufen, Workspace vorhanden, Konto aktiv und der Zielordner ein
 *   eigener, nicht gelöschter Ordner des Kontos ist – sonst verhält er sich wie widerrufen (404).
 * - Knoten nur im Teilbaum des Zielordners (rekursiver CTE file_ancestors(), Migration 0008), nie im Papierkorb
 *   (auch kein Vorfahre bis zum Zielordner), nie fremd. Alles andere → 404 ohne Unterschied.
 */
final class WorkspaceAccess
{
    public const SESSION_HOURS = 12;
    public const UNLOCK_MAX_FAILURES = 10;
    public const UNLOCK_WINDOW_SECONDS = 900;

    private const VALID = "SELECT l.id, l.workspace_id, l.label, l.can_upload, l.can_view, l.password_hash, l.password_version,
            l.expires_at, l.max_file_bytes, l.token_hash, w.name AS workspace_name, w.owner_id, w.folder_id,
            coalesce(u.display_name, '') AS owner_name,
            (l.last_used_at IS NULL OR l.last_used_at < now() - interval '1 minute') AS needs_touch
        FROM workspace_links l
        JOIN workspaces w ON w.id = l.workspace_id
        JOIN users u ON u.id = w.owner_id AND u.status = 'active'
        JOIN file_nodes f ON f.id = w.folder_id AND f.owner_id = w.owner_id AND f.kind = 'folder' AND f.trashed_at IS NULL
        WHERE l.revoked_at IS NULL AND (l.expires_at IS NULL OR l.expires_at > now())";

    public function __construct(private readonly Database $db, private readonly WorkspaceTokens $tokens)
    {
    }

    /**
     * Gültiger Link zum Token (nur über den Hash gesucht, Treffer mit hash_equals bestätigt) oder null.
     * $session: Header X-Workspace-Session (entsperrt einen Link mit Passwort).
     */
    public function lookup(string $token, string $session = ''): ?WorkspaceContext
    {
        if (!WorkspaceTokens::isLinkToken($token)) {
            return null;
        }
        $hash = WorkspaceTokens::hash($token);
        $row = $this->db->one(self::VALID . ' AND l.token_hash = ?', [Database::bytes($hash)]);
        if ($row === null || !hash_equals((string) $row['token_hash'], $hash)) {
            return null;
        }
        return $this->context($row, $session);
    }

    /** Gültiger Link zur ID (signierte Download-URLs) oder null; ohne Sitzung (die Signatur trägt den Passwortstand). */
    public function byId(string $linkId): ?WorkspaceContext
    {
        $row = $this->db->one(self::VALID . ' AND l.id = ?::uuid', [$linkId]);
        return $row === null ? null : $this->context($row, '');
    }

    /** @param array<string, mixed> $row */
    private function context(array $row, string $session): WorkspaceContext
    {
        $protected = $row['password_hash'] !== null;
        $unlocked = !$protected;
        if ($protected && WorkspaceTokens::isSessionToken($session)) {
            $unlocked = $this->db->value(
                'SELECT 1 FROM workspace_sessions WHERE token_hash = ? AND link_id = ? AND password_version = ? AND expires_at > now()',
                [Database::bytes(WorkspaceTokens::hash($session)), $row['id'], (int) $row['password_version']],
            ) !== null;
        }
        return new WorkspaceContext(
            (string) $row['id'],
            (string) $row['workspace_id'],
            (string) $row['workspace_name'],
            (int) $row['owner_id'],
            (string) $row['owner_name'],
            (string) $row['folder_id'],
            (string) $row['label'],
            (bool) $row['can_upload'],
            (bool) $row['can_view'],
            $protected,
            (int) $row['password_version'],
            $unlocked,
            Time::iso($row['expires_at']),
            (int) $row['max_file_bytes'],
            $row['needs_touch'] === true,
        );
    }

    /** lastUsedAt höchstens einmal pro Minute schreiben. */
    public function touch(string $linkId): void
    {
        $this->db->exec(
            "UPDATE workspace_links SET last_used_at = now()
              WHERE id = ? AND (last_used_at IS NULL OR last_used_at < now() - interval '1 minute')",
            [$linkId],
        );
    }

    /**
     * Knoten im Teilbaum des Zielordners (auch der Zielordner selbst), nicht im Papierkorb – sonst 404.
     *
     * @return array<string, mixed> Zeile aus file_nodes (+ depth: Abstand zum Zielordner)
     */
    public function node(WorkspaceContext $ctx, string $nodeId): array
    {
        $row = $this->db->one(
            'WITH a AS (SELECT node_id, depth FROM file_ancestors(:id::uuid)),
                  f AS (SELECT depth FROM a WHERE node_id = :folder::uuid)
             SELECT n.*, (SELECT depth FROM f) AS depth FROM file_nodes n
             WHERE n.id = :id::uuid AND n.owner_id = :owner AND n.trashed_at IS NULL AND EXISTS (SELECT 1 FROM f)
               AND NOT EXISTS (SELECT 1 FROM a JOIN file_nodes p ON p.id = a.node_id
                               WHERE a.depth <= (SELECT depth FROM f) AND (p.trashed_at IS NOT NULL OR p.owner_id <> :owner))',
            ['id' => $nodeId, 'folder' => $ctx->folderId, 'owner' => $ctx->ownerId],
        );
        return $row ?? throw ApiException::notFound();
    }

    /**
     * Knoten aus dem Pfad-Argument: „root“ = Zielordner, sonst UUID (ungültig → 404).
     *
     * @return array<string, mixed>
     */
    public function nodeArg(WorkspaceContext $ctx, string $arg): array
    {
        return $this->node($ctx, $arg === 'root' ? $ctx->folderId : Input::uuidArg($arg));
    }

    /**
     * Brotkrumen unterhalb des Zielordners bis einschließlich des Ordners (Zielordner selbst: leer).
     *
     * @param array<string, mixed> $folder Zeile aus node()
     * @return list<array{id: string, name: string}>
     */
    public function path(array $folder): array
    {
        if ((int) $folder['depth'] === 0) {
            return [];
        }
        $rows = $this->db->all(
            'SELECT a.node_id AS id, n.name FROM file_ancestors(?::uuid) a JOIN file_nodes n ON n.id = a.node_id
             WHERE a.depth < ? ORDER BY a.depth DESC',
            [$folder['id'], (int) $folder['depth']],
        );
        return array_map(fn (array $r): array => ['id' => (string) $r['id'], 'name' => (string) $r['name']], $rows);
    }

    // --- Passwort ---------------------------------------------------------------------------------

    /**
     * Entsperren: höchstens UNLOCK_MAX_FAILURES Fehlversuche je Link und IP in UNLOCK_WINDOW_SECONDS (danach 429,
     * auch mit richtigem Passwort). Falsch → 403 forbidden (Fehlversuch in der Aktivität).
     *
     * @return array{session: string, expiresAt: string|null}
     */
    public function unlock(WorkspaceContext $ctx, string $password, string $ip, WorkspaceActivity $activity): array
    {
        if (!$ctx->passwordRequired) {
            throw ApiException::conflict('err.this_link_is_not_password_protected');
        }
        $ipKey = Database::bytes($this->tokens->ipKey($ip));
        $failures = $this->db->one(
            'SELECT count(*) AS n, extract(epoch FROM min(at))::bigint AS first FROM (
                SELECT at FROM workspace_unlock_failures
                WHERE link_id = ? AND ip_key = ? AND at > now() - make_interval(secs => ?)
                ORDER BY at DESC LIMIT ?) x',
            [$ctx->linkId, $ipKey, self::UNLOCK_WINDOW_SECONDS, self::UNLOCK_MAX_FAILURES],
        );
        if ((int) ($failures['n'] ?? 0) >= self::UNLOCK_MAX_FAILURES) {
            $retry = max(1, (int) $failures['first'] + self::UNLOCK_WINDOW_SECONDS - time());
            throw new ApiException(429, 'rate_limited', 'err.too_many_failed_attempts_try_again_later', [], ['Retry-After' => (string) $retry]);
        }
        $hash = $this->db->value(
            'SELECT password_hash FROM workspace_links WHERE id = ? AND password_version = ?',
            [$ctx->linkId, $ctx->passwordVersion],
        );
        if (!is_string($hash) || !password_verify($password, $hash)) {
            $this->db->exec('INSERT INTO workspace_unlock_failures (link_id, ip_key) VALUES (?, ?)', [$ctx->linkId, $ipKey]);
            $activity->record($ctx->workspaceId, $ctx->linkId, 'unlock_failed');
            throw new ApiException(403, 'forbidden', 'err.wrong_password');
        }
        $this->db->exec('DELETE FROM workspace_unlock_failures WHERE link_id = ? AND ip_key = ?', [$ctx->linkId, $ipKey]);
        $session = WorkspaceTokens::newSessionToken();
        $expires = $this->db->value(
            'INSERT INTO workspace_sessions (link_id, token_hash, password_version, expires_at)
             VALUES (?, ?, ?, now() + make_interval(hours => ?)) RETURNING expires_at',
            [$ctx->linkId, Database::bytes(WorkspaceTokens::hash($session)), $ctx->passwordVersion, self::SESSION_HOURS],
        );
        return ['session' => $session, 'expiresAt' => Time::iso($expires)];
    }
}
