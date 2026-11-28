<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Storage\KeyRotator;

final class KeyRotateCommand implements Command
{
    public function __construct(private readonly KeyRotator $rotator)
    {
    }

    public function name(): string
    {
        return 'key:rotate';
    }

    public function description(): string
    {
        return Translator::t('cli.key_rotate.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        $to = isset($opts['to']) && is_string($opts['to']) && ctype_digit($opts['to']) ? (int) $opts['to'] : 0;
        if ($to < 1 || $to > 65535) {
            $out->error(Translator::t('cli.key_rotate.usage'));
            return 2;
        }
        try {
            if (isset($opts['audit'])) {
                $a = $this->rotator->audit(fn (string $msg) => $out->line($msg));
                $out->line(Translator::t('cli.key_rotate.audit', ['checked' => $a['checked'], 'corrected' => $a['corrected']]));
                if ($a['unreadable'] !== []) {
                    $out->error(Translator::t('cli.key_rotate.unreadable', ['n' => count($a['unreadable']), 'list' => implode(', ', array_slice($a['unreadable'], 0, 20))]));
                }
            }
            $r = $this->rotator->rotate($to, fn (string $msg) => $out->line($msg));
        } catch (\Throwable $e) {
            $out->error(Translator::t('cli.abort', ['reason' => $e->getMessage()]));
            $out->error(Translator::t('cli.key_rotate.safe_restart'));
            return 1;
        }
        $out->line(Translator::t('cli.key_rotate.done', ['rotated' => $r['rotated'], 'spool' => $r['spool'], 'secrets' => $r['secrets'], 'db' => $r['dbCredentials'], 'tokens' => $r['workspaceTokens'], 'heads' => $r['directHeads']]));
        if ($r['failed'] !== []) {
            $out->error(Translator::t('cli.key_rotate.failed', ['n' => count($r['failed']), 'list' => implode(', ', array_slice($r['failed'], 0, 20))]));
        }
        $out->line();
        $out->line(Translator::t('cli.key_rotate.important', ['to' => $to]));
        $out->line("  systemctl restart 'polder-worker@*' && systemctl reload php8.4-fpm");
        $out->line(Translator::t('cli.key_rotate.again', ['to' => $to]));
        $out->line(Translator::t('cli.key_rotate.before_delete', ['to' => $to]));
        $out->line(Translator::t('cli.key_rotate.delete_when'));
        return $r['failed'] === [] ? 0 : 1;
    }
}
