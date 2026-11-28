<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Db\Database;

/**
 * Workspaces und ihre Links anzeigen (docs/API.md „Workspaces“): workspace:list [--user=<id>]. Tokens und Links
 * erscheinen nie (die stehen nur in der Web-Oberfläche des Eigentümers).
 */
final class WorkspaceListCommand implements Command
{
    public function __construct(private readonly Database $db)
    {
    }

    public function name(): string
    {
        return 'workspace:list';
    }

    public function description(): string
    {
        return Translator::t('cli.workspace_list.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        $where = '';
        $params = [];
        if (isset($opts['user'])) {
            if (!is_string($opts['user']) || !ctype_digit($opts['user'])) {
                $out->error(Translator::t('cli.workspace_list.usage'));
                return 2;
            }
            $where = 'WHERE w.owner_id = ?';
            $params[] = (int) $opts['user'];
        }
        $rows = $this->db->all(
            "SELECT w.id AS workspace, w.owner_id, u.email, w.name, l.id AS link, l.label,
                    CASE WHEN l.can_upload AND l.can_view THEN 'hochladen+ansehen' WHEN l.can_upload THEN 'hochladen' ELSE 'ansehen' END AS rights,
                    l.password_hash IS NOT NULL AS password,
                    to_char(l.expires_at, 'YYYY-MM-DD HH24:MI') AS expires,
                    to_char(l.last_used_at, 'YYYY-MM-DD HH24:MI') AS last_used,
                    l.upload_count,
                    CASE WHEN l.id IS NULL THEN '' WHEN l.revoked_at IS NOT NULL THEN 'widerrufen'
                         WHEN l.expires_at IS NOT NULL AND l.expires_at <= now() THEN 'abgelaufen' ELSE 'aktiv' END AS state
             FROM workspaces w JOIN users u ON u.id = w.owner_id
             LEFT JOIN workspace_links l ON l.workspace_id = w.id
             $where
             ORDER BY w.owner_id, w.created_at DESC, l.revoked_at IS NOT NULL, l.created_at DESC",
            $params,
        );
        if ($rows === []) {
            $out->line(Translator::t('cli.workspace_list.none'));
            return 0;
        }
        $out->table(
            ['cli.col.workspace', 'cli.col.user', 'cli.col.email', 'cli.col.name', 'cli.col.link', 'cli.col.label', 'cli.col.rights', 'cli.col.password', 'cli.col.expiry', 'cli.col.last', 'cli.col.uploads', 'cli.col.status'],
            array_map(fn (array $r): array => [
                (string) $r['workspace'], (int) $r['owner_id'], (string) $r['email'], (string) $r['name'],
                (string) ($r['link'] ?? ''), (string) ($r['label'] ?? ''), $r['link'] === null ? '' : (string) $r['rights'],
                $r['link'] === null ? '' : (bool) $r['password'], $r['expires'], $r['last_used'],
                $r['link'] === null ? '' : (int) $r['upload_count'], (string) $r['state'],
            ], $rows),
        );
        return 0;
    }
}
