<?php

declare(strict_types=1);

namespace Polder\Notify;

use Polder\Config\Config;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Mailer as SymfonyMailer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Mails an Nutzer (z. B. Einladungen zu Freigaben) über SMTP: SMTP_DSN, MAIL_FROM, SMTP_TIMEOUT
 * (Standard 10 s – ein toter SMTP-Server darf keine Anfrage minutenlang blockieren).
 *
 * Anders als AdminNotifier meldet send() Fehler als MailException: Der Aufrufer entscheidet, ob ein
 * Fehlschlag die Aktion verhindert oder nur vermerkt wird. Im Log stehen Empfänger und Betreff nicht
 * (personenbezogen bzw. Ordnernamen), nur die Domain des Empfängers.
 */
final class Mailer
{
    private ?MailerInterface $transport;

    public function __construct(
        private readonly Config $config,
        private readonly LoggerInterface $log,
        ?MailerInterface $transport = null,
    ) {
        $this->transport = $transport;
    }

    /** Absender und Transport (bzw. SMTP_DSN) vorhanden? */
    public function isConfigured(): bool
    {
        return $this->config->get('MAIL_FROM') !== null && ($this->transport !== null || $this->config->get('SMTP_DSN') !== null);
    }

    /**
     * @throws MailException nicht konfiguriert, ungültige Adresse oder Versand fehlgeschlagen
     */
    public function send(string $to, string $subject, string $text, ?string $html = null): void
    {
        $from = $this->config->get('MAIL_FROM');
        if ($from === null || ($this->transport === null && $this->config->get('SMTP_DSN') === null)) {
            throw new MailException('Mailversand nicht konfiguriert (SMTP_DSN, MAIL_FROM)');
        }
        $domain = substr((string) strrchr($to, '@'), 1);
        try {
            $email = (new Email())
                ->from(new Address($from, 'Polder'))
                ->to(new Address($to))
                ->subject($subject)
                ->text($text);
            if ($html !== null) {
                $email->html($html);
            }
            $this->transport()->send($email);
        } catch (MailException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->log->warning('Mail nicht versendet', ['to_domain' => $domain, 'error' => $e->getMessage()]);
            throw new MailException('Mail konnte nicht versendet werden: ' . $e->getMessage(), 0, $e);
        }
        $this->log->info('Mail versendet', ['to_domain' => $domain]);
    }

    private function transport(): MailerInterface
    {
        if ($this->transport === null) {
            $transport = Transport::fromDsn((string) $this->config->get('SMTP_DSN'));
            if ($transport instanceof SmtpTransport) {
                $stream = $transport->getStream();
                if ($stream instanceof SocketStream) {
                    $stream->setTimeout((float) $this->config->int('SMTP_TIMEOUT', 10));
                }
            }
            $this->transport = new SymfonyMailer($transport);
        }
        return $this->transport;
    }
}
