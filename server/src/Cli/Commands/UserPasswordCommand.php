<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Http\ApiException;
use Polder\Users\UserAdmin;

/** Passwort eines Kontos setzen (beendet dessen Sitzungen). */
final class UserPasswordCommand implements Command
{
    public function __construct(private readonly UserAdmin $users)
    {
    }

    public function name(): string
    {
        return 'user:password';
    }

    public function description(): string
    {
        return Translator::t('cli.user_password.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        $id = (int) ($args[0] ?? 0);
        if ($id <= 0) {
            $out->error(Translator::t('cli.user_password.usage'));
            return 2;
        }
        [$password, $generated] = self::readPassword($opts);
        try {
            $this->users->setPassword($id, $password, null);
        } catch (ApiException $e) {
            $out->error($e->getMessage());
            return 1;
        }
        $out->line(Translator::t('cli.user_password.done', ['id' => $id]));
        if ($generated) {
            $out->line(Translator::t('cli.password_line', ['password' => $password]));
        }
        return 0;
    }

    /**
     * Passwort aus der Standardeingabe (--password-stdin, erste Zeile) oder zufällig erzeugt.
     *
     * @param array<string, string|bool> $opts
     * @return array{0: string, 1: bool} Passwort, erzeugt?
     */
    public static function readPassword(array $opts): array
    {
        if (isset($opts['password-stdin'])) {
            $line = fgets(STDIN);
            return [rtrim($line === false ? '' : $line, "\r\n"), false];
        }
        return [rtrim(strtr(base64_encode(random_bytes(15)), '+/', '-_'), '='), true];
    }
}
