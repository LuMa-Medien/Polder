<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Http\ApiException;
use Polder\Users\UserAdmin;

/** Lokales Konto mit Passwort anlegen (z. B. erstes Administrator-Konto ohne Web-Assistent). */
final class UserCreateCommand implements Command
{
    public function __construct(private readonly UserAdmin $users)
    {
    }

    public function name(): string
    {
        return 'user:create';
    }

    public function description(): string
    {
        return Translator::t('cli.user_create.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        $email = is_string($opts['email'] ?? null) ? $opts['email'] : '';
        if ($email === '') {
            $out->error(Translator::t('cli.user_create.usage'));
            return 2;
        }
        [$password, $generated] = UserPasswordCommand::readPassword($opts);
        try {
            $id = $this->users->create(
                $email,
                is_string($opts['name'] ?? null) ? $opts['name'] : null,
                $password,
                isset($opts['pending']) ? 'pending' : 'active',
                isset($opts['admin']),
                null,
            );
        } catch (ApiException $e) {
            $out->error($e->getMessage() . (isset($e->extra['fields']) ? ': ' . json_encode($e->extra['fields'], JSON_UNESCAPED_UNICODE) : ''));
            return 1;
        }
        $out->line(Translator::t('cli.user_create.created', ['id' => $id, 'email' => $email, 'admin' => isset($opts['admin']) ? ', ' . Translator::t('cli.administrator') : '']));
        if ($generated) {
            $out->line(Translator::t('cli.password_line', ['password' => $password]));
        }
        return 0;
    }
}
