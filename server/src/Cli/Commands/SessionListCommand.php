<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Db\Database;

final class SessionListCommand implements Command
{
    public function __construct(private readonly Database $db)
    {
    }

    public function name(): string
    {
        return 'session:list';
    }

    public function description(): string
    {
        return Translator::t('cli.session_list.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        $where = [];
        $params = [];
        if (isset($opts['user'])) {
            $where[] = 's.user_id = ?';
            $params[] = (int) $opts['user'];
        }
        if (!isset($opts['all'])) {
            $where[] = 's.revoked_at IS NULL AND s.expires_at > now()';
        }
        $rows = $this->db->all(
            "SELECT s.id, s.user_id, u.email, s.device_name, s.device_model, s.app_version,
                    to_char(s.created_at, 'YYYY-MM-DD HH24:MI') AS created,
                    to_char(s.last_used_at, 'YYYY-MM-DD HH24:MI') AS last_used,
                    to_char(s.expires_at, 'YYYY-MM-DD') AS expires,
                    CASE WHEN s.revoked_at IS NOT NULL THEN 'widerrufen' WHEN s.expires_at <= now() THEN 'abgelaufen' ELSE 'aktiv' END AS state,
                    s.fcm_token IS NOT NULL AS push
             FROM sessions s JOIN users u ON u.id = s.user_id"
            . ($where !== [] ? ' WHERE ' . implode(' AND ', $where) : '') . '
             ORDER BY s.user_id, s.last_used_at DESC',
            $params,
        );
        if ($rows === []) {
            $out->line(Translator::t('cli.session_list.none'));
            return 0;
        }
        $out->table(
            ['cli.col.id', 'cli.col.user', 'cli.col.email', 'cli.col.device', 'cli.col.model', 'cli.col.app', 'cli.col.created', 'cli.col.last', 'cli.col.expires', 'cli.col.status', 'cli.col.push'],
            array_map(fn (array $r): array => [
                (string) $r['id'], (int) $r['user_id'], (string) $r['email'], $r['device_name'], $r['device_model'], $r['app_version'],
                $r['created'], $r['last_used'], $r['expires'], $r['state'], (bool) $r['push'],
            ], $rows),
        );
        return 0;
    }
}
