<?php

declare(strict_types=1);

namespace Polder\Backup;

use Polder\I18n\Translator;
use Polder\Config\Config;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Mail an den Nutzer über SMTP (SMTP_DSN, MAIL_FROM, SMTP_TIMEOUT – wie AdminNotifier).
 * Ohne Konfiguration nur Log.
 */
final class MailBackupNotifier implements BackupNotifier
{
    public function __construct(
        private readonly Config $config,
        private readonly LoggerInterface $log,
        private ?MailerInterface $mailer = null,
    ) {
    }

    public function backupOverdue(array $user, array $device, ?\DateTimeImmutable $lastSuccess, int $intervalHours): bool
    {
        $name = (string) $device['name'];
        $loc = Translator::normalize(is_string($user['locale'] ?? null) ? $user['locale'] : null) ?? Translator::defaultLocale();
        $tz = new \DateTimeZone($this->config->get('DEFAULT_TIMEZONE', 'Europe/Berlin') ?? 'Europe/Berlin');
        $since = $lastSuccess === null
            ? Translator::t('mail.backup_overdue.never', [], $loc)
            : Translator::t('mail.backup_overdue.last', ['when' => Translator::dateTime($lastSuccess->setTimezone($tz), $loc)], $loc);
        $url = $this->config->publicUrl();
        $dn = is_string($user['display_name'] ?? null) ? $user['display_name'] : '';
        $text = Translator::t($dn !== '' ? 'mail.greeting_named' : 'mail.greeting', ['name' => $dn], $loc) . "\n\n"
            . Translator::t('mail.backup_overdue.body', ['name' => $name, 'hours' => 2 * $intervalHours, 'since' => $since, 'url' => $url], $loc)
            . "\n\n" . Translator::t('mail.signature', [], $loc) . "\n";
        return $this->send((string) ($user['email'] ?? ''), Translator::t('mail.backup_overdue.subject', ['name' => $name], $loc), $text);
    }

    private function send(string $to, string $subject, string $text): bool
    {
        $dsn = $this->config->get('SMTP_DSN');
        $from = $this->config->get('MAIL_FROM');
        if ($from === null || ($this->mailer === null && $dsn === null) || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            $this->log->info('Backup-Mail nicht verschickt (Mail nicht konfiguriert oder Adresse ungültig)', ['subject' => $subject]);
            return false;
        }
        try {
            if ($this->mailer === null) {
                $transport = Transport::fromDsn((string) $dsn);
                if ($transport instanceof SmtpTransport) {
                    $stream = $transport->getStream();
                    if ($stream instanceof SocketStream) {
                        $stream->setTimeout((float) $this->config->int('SMTP_TIMEOUT', 10));
                    }
                }
                $this->mailer = new Mailer($transport);
            }
            $this->mailer->send((new Email())->from($from)->to(new Address($to))->subject('[Polder] ' . $subject)->text($text));
            return true;
        } catch (\Throwable $e) {
            $this->log->error('Backup-Mail fehlgeschlagen', ['error' => $e->getMessage()]);
            return false;
        }
    }
}
