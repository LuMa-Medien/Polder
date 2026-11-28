<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Users\UserAdmin;

final class UserListCommand implements Command
{
    public function __construct(private readonly UserAdmin $users)
    {
    }

    public function name(): string
    {
        return 'user:list';
    }

    public function description(): string
    {
        return Translator::t('cli.user_list.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        $status = is_string($opts['status'] ?? null) ? $opts['status'] : null;
        if ($status !== null && !in_array($status, UserAdmin::STATUSES, true)) {
            $out->error(Translator::t('cli.user_list.status_arg'));
            return 2;
        }
        $rows = $this->users->list($status);
        if ($rows === []) {
            $out->line(Translator::t('cli.user_list.none'));
            return 0;
        }
        $out->table(
            ['cli.col.id', 'cli.col.email', 'cli.col.name', 'cli.col.status', 'cli.col.admin', 'cli.col.login', 'cli.col.last_login'],
            array_map(fn (array $r): array => [
                (int) $r['id'], (string) $r['email'], $r['display_name'], (string) $r['status'], (bool) $r['is_admin'],
                implode('+', array_keys(array_filter(['google' => (bool) $r['has_google'], 'password' => (bool) $r['has_password']]))),
                $r['last_login_at'] === null ? null : substr((string) $r['last_login_at'], 0, 16),
            ], $rows),
        );
        return 0;
    }
}
