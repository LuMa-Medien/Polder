<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Crypto\Uuid;
use Polder\Db\Database;

final class SessionRevokeCommand implements Command
{
    public function __construct(private readonly Database $db)
    {
    }

    public function name(): string
    {
        return 'session:revoke';
    }

    public function description(): string
    {
        return Translator::t('cli.session_revoke.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        if (isset($opts['user'])) {
            $userId = (int) $opts['user'];
            $n = $this->db->exec(
                'UPDATE sessions SET revoked_at = now(), fcm_token = NULL WHERE user_id = ? AND revoked_at IS NULL',
                [$userId],
            );
            $this->audit($userId, null, ['count' => $n]);
            $out->line(Translator::t('cli.session_revoke.user', ['n' => $n, 'id' => $userId]));
            return 0;
        }
        $id = $args[0] ?? '';
        if (!Uuid::isValid($id)) {
            $out->error(Translator::t('cli.session_revoke.usage'));
            return 2;
        }
        $userId = $this->db->value(
            'UPDATE sessions SET revoked_at = now(), fcm_token = NULL WHERE id = ? AND revoked_at IS NULL RETURNING user_id',
            [$id],
        );
        if ($userId === null) {
            $out->error(Translator::t('cli.session_revoke.none'));
            return 1;
        }
        $this->audit((int) $userId, $id, []);
        $out->line(Translator::t('cli.session_revoke.one'));
        return 0;
    }

    /** @param array<string, mixed> $details */
    private function audit(int $userId, ?string $sessionId, array $details): void
    {
        $this->db->exec(
            "INSERT INTO audit_log (user_id, session_id, event, details) VALUES (?, ?, 'session_revoked_admin', ?::jsonb)",
            [$userId, $sessionId, $details === [] ? new \stdClass() : $details],
        );
    }
}
