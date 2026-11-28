<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Notify\AdminNotifier;
use Polder\Notify\Notifier;

final class NotifyTestCommand implements Command
{
    public function __construct(private readonly Notifier $notifier)
    {
    }

    public function name(): string
    {
        return 'notify:test';
    }

    public function description(): string
    {
        return Translator::t('cli.notify_test.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        $level = isset($opts['critical']) ? Notifier::CRITICAL : Notifier::INFO;
        $title = 'Testnachricht';
        $body = 'Benachrichtigungen von Polder funktionieren (' . gmdate('Y-m-d H:i') . ' UTC).';
        if ($this->notifier instanceof AdminNotifier) {
            $out->line(NotifySendCommand::describe($this->notifier->deliver($level, $title, $body)));
            return 0;
        }
        $this->notifier->send($level, $title, $body);
        $out->line(Translator::t('cli.sent'));
        return 0;
    }
}
