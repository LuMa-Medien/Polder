<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Crypto\Uuid;
use Polder\Db\Database;
use Polder\Metrics\DashboardDisplays;

/**
 * Display-Links des Dashboards (docs/API.md „Dashboard-Anzeige ohne Anmeldung“) ohne Web-Oberfläche verwalten:
 * create --user=<id> --label=… [--desktops] | list [--user=<id>] | revoke <id>. Das Token erscheint nur
 * beim Anlegen (einmalig, wie in der API); die Liste zeigt es nie.
 */
final class DashboardDisplayCommand implements Command
{
    public function __construct(private readonly DashboardDisplays $displays, private readonly Database $db)
    {
    }

    public function name(): string
    {
        return 'dashboard:display';
    }

    public function description(): string
    {
        return Translator::t('cli.dashboard_display.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        return match ($args[0] ?? '') {
            'create' => $this->create($opts, $out),
            'list' => $this->list($opts, $out),
            'revoke' => $this->revoke($args[1] ?? '', $out),
            default => $this->usage($out),
        };
    }

    /** @param array<string, string|bool> $opts */
    private function create(array $opts, Output $out): int
    {
        $userId = is_string($opts['user'] ?? null) && ctype_digit($opts['user']) ? (int) $opts['user'] : 0;
        $label = is_string($opts['label'] ?? null) ? trim($opts['label']) : '';
        if ($userId <= 0 || $label === '' || mb_strlen($label) > 100 || preg_match('/\p{Cc}/u', $label)) {
            return $this->usage($out);
        }
        if ($this->db->value("SELECT 1 FROM users WHERE id = ? AND status = 'active'", [$userId]) === null) {
            $out->error(Translator::t('cli.dashboard_display.no_user', ['id' => $userId]));
            return 1;
        }
        $created = $this->displays->create($userId, $label, ($opts['desktops'] ?? false) !== false);
        if ($created === null) {
            $out->error(Translator::t('cli.dashboard_display.max', ['n' => DashboardDisplays::MAX_ACTIVE]));
            return 1;
        }
        $out->line(Translator::t('cli.dashboard_display.created', ['id' => $created['id']]));
        $out->line($created['url']);
        return 0;
    }

    /** @param array<string, string|bool> $opts */
    private function list(array $opts, Output $out): int
    {
        $where = '';
        $params = [];
        if (isset($opts['user'])) {
            $where = 'WHERE d.user_id = ?';
            $params[] = (int) $opts['user'];
        }
        $rows = $this->db->all(
            "SELECT d.id, d.user_id, u.email, d.label, d.include_desktops,
                    to_char(d.created_at, 'YYYY-MM-DD HH24:MI') AS created,
                    to_char(d.last_used_at, 'YYYY-MM-DD HH24:MI') AS last_used,
                    CASE WHEN d.revoked_at IS NULL THEN 'aktiv' ELSE 'widerrufen' END AS state
             FROM dashboard_displays d JOIN users u ON u.id = d.user_id $where
             ORDER BY d.user_id, d.revoked_at IS NOT NULL, d.created_at DESC",
            $params,
        );
        if ($rows === []) {
            $out->line(Translator::t('cli.dashboard_display.none'));
            return 0;
        }
        $out->table(
            ['cli.col.id', 'cli.col.user', 'cli.col.email', 'cli.col.label', 'cli.col.pcs', 'cli.col.created', 'cli.col.last', 'cli.col.status'],
            array_map(fn (array $r): array => [
                (string) $r['id'], (int) $r['user_id'], (string) $r['email'], (string) $r['label'], (bool) $r['include_desktops'],
                $r['created'], $r['last_used'], $r['state'],
            ], $rows),
        );
        return 0;
    }

    private function revoke(string $id, Output $out): int
    {
        if (!Uuid::isValid($id)) {
            return $this->usage($out);
        }
        if (!$this->displays->revoke(null, strtolower($id))) {
            $out->error(Translator::t('cli.dashboard_display.not_found'));
            return 1;
        }
        $out->line(Translator::t('cli.dashboard_display.revoked'));
        return 0;
    }

    private function usage(Output $out): int
    {
        $out->error(Translator::t('cli.dashboard_display.usage'));
        return 2;
    }
}
