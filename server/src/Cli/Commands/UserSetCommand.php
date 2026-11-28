<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Http\ApiException;
use Polder\Users\UserAdmin;

/** Konto freischalten, sperren, zum Administrator machen (statt UPDATE per SQL). */
final class UserSetCommand implements Command
{
    public function __construct(private readonly UserAdmin $users)
    {
    }

    public function name(): string
    {
        return 'user:set';
    }

    public function description(): string
    {
        return Translator::t('cli.user_set.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        $id = (int) ($args[0] ?? 0);
        if ($id <= 0) {
            $out->error(Translator::t('cli.user_set.usage'));
            return 2;
        }
        $admin = null;
        if (isset($opts['admin'])) {
            $admin = $opts['admin'] === true || in_array((string) $opts['admin'], ['1', 'true', 'ja', 'yes'], true);
        }
        try {
            $u = $this->users->update(
                $id,
                is_string($opts['status'] ?? null) ? $opts['status'] : null,
                $admin,
                is_string($opts['name'] ?? null) ? $opts['name'] : null,
                null,
            );
        } catch (ApiException $e) {
            $out->error($e->getMessage());
            return 1;
        }
        $out->line(Translator::t('cli.user_set.done', ['id' => $id, 'email' => (string) $u['email'], 'status' => (string) $u['status'], 'admin' => $u['is_admin'] ? ', ' . Translator::t('cli.administrator') : '']));
        return 0;
    }
}
