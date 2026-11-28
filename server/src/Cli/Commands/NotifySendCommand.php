<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Db\Database;
use Polder\Notify\AdminNotifier;
use Polder\Notify\Notifier;

/** Benachrichtigung senden (Watchdog, systemd OnFailure=polder-alert@…). */
final class NotifySendCommand implements Command
{
    public function __construct(private readonly Notifier $notifier, private readonly Database $db)
    {
    }

    public function name(): string
    {
        return 'notify:send';
    }

    public function description(): string
    {
        return Translator::t('cli.notify_send.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        $level = is_string($opts['level'] ?? null) ? $opts['level'] : Notifier::INFO;
        $title = is_string($opts['title'] ?? null) ? trim($opts['title']) : '';
        $body = is_string($opts['body'] ?? null) ? trim($opts['body']) : '';
        if (array_key_exists('dedupe-clear', $opts)) {
            $clear = is_string($opts['dedupe-clear']) ? trim($opts['dedupe-clear']) : '';
            if ($clear === '') {
                $out->error(Translator::t('cli.notify_send.usage_clear'));
                return 2;
            }
            $n = $this->db->exec('DELETE FROM system_state WHERE key = ?', ['notify:' . $clear]);
            $out->line($n > 0 ? Translator::t('cli.notify_send.cleared', ['key' => $clear]) : Translator::t('cli.notify_send.not_cleared', ['key' => $clear]));
            if ($title === '') {
                return 0; // nur freigeben, nichts senden
            }
        }
        if (!in_array($level, [Notifier::INFO, Notifier::WARNING, Notifier::CRITICAL], true) || $title === '') {
            $out->error(Translator::t('cli.notify_send.usage'));
            return 2;
        }
        $dedupe = is_string($opts['dedupe'] ?? null) && $opts['dedupe'] !== '' ? $opts['dedupe'] : null;
        $seconds = is_string($opts['dedupe-seconds'] ?? null) ? max(0, (int) $opts['dedupe-seconds']) : 3600;
        if ($this->notifier instanceof AdminNotifier) {
            try {
                $r = $this->notifier->deliver($level, $title, $body, $dedupe, $seconds);
            } catch (\Throwable $e) {
                $out->error(Translator::t('cli.notify_send.failed', ['reason' => $e->getMessage()]));
                return 1;
            }
            $out->line(self::describe($r));
            return 0;
        }
        $this->notifier->send($level, $title, $body, $dedupe, $seconds);
        $out->line(Translator::t('cli.sent'));
        return 0;
    }

    /** @param array{suppressed: bool, rate_limited?: bool, push_sent: int, push_failed: int, push_configured: bool, mail_sent: bool, mail_configured: bool} $r */
    public static function describe(array $r): string
    {
        if (!empty($r['rate_limited'])) {
            return Translator::t('cli.notify_send.rate_limited');
        }
        if ($r['suppressed']) {
            return Translator::t('cli.notify_send.suppressed');
        }
        return Translator::t('cli.notify_send.result', [
            'push' => $r['push_configured'] ? Translator::t('cli.notify_send.push_counts', ['sent' => $r['push_sent'], 'failed' => $r['push_failed']]) : Translator::t('cli.notify_send.not_configured'),
            'mail' => $r['mail_configured'] ? Translator::t($r['mail_sent'] ? 'cli.notify_send.mail_sent' : 'cli.notify_send.mail_failed') : Translator::t('cli.notify_send.mail_not_configured'),
        ]);
    }
}
