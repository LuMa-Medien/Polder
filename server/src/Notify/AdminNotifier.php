<?php

declare(strict_types=1);

namespace Polder\Notify;

use GuzzleHttp\ClientInterface;
use Polder\Config\Config;
use Polder\Db\Database;
use Polder\I18n\Translator;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Email;

/**
 * Benachrichtigungen an Admins: immer ins Log; FCM-Push (HTTP v1) an alle Geräte aktiver
 * Admin-Konten; kritische Meldungen zusätzlich per Mail. Entprellung über system_state
 * („notify:<schlüssel>“). Fehlende Konfiguration oder Fehler beim Versand werden nur geloggt –
 * eine Benachrichtigung stört nie den eigentlichen Ablauf.
 *
 * Schutz vor Alarmfluten und Blockaden: höchstens NOTIFY_MAX_PER_HOUR Versände je Stunde (darüber nur
 * Log), kurze Zeitlimits für FCM (5 s Verbindung/10 s) und SMTP (SMTP_TIMEOUT, Standard 10 s). Geht
 * eine Meldung über keinen konfigurierten Kanal hinaus, wird die Entprellung wieder freigegeben.
 */
final class AdminNotifier implements Notifier, UserNotifier
{
    public const FCM_ENDPOINT = 'https://fcm.googleapis.com/v1/projects/%s/messages:send';
    public const DEFAULT_MAX_PER_HOUR = 30;
    private const RATE_KEY = 'notify:rate';

    private ?ServiceAccountTokenProvider $tokens = null;

    public function __construct(
        private readonly Config $config,
        private readonly Database $db,
        private readonly LoggerInterface $log,
        private readonly ClientInterface $http,
        private readonly CacheItemPoolInterface $cache,
        private ?MailerInterface $mailer = null,
    ) {
    }

    public function send(string $level, string $title, string $body, ?string $dedupeKey = null, int $dedupeSeconds = 3600): void
    {
        try {
            $this->deliver($level, $title, $body, $dedupeKey, $dedupeSeconds);
        } catch (\Throwable $e) {
            $this->safeLog('error', 'Benachrichtigung fehlgeschlagen', ['error' => $e->getMessage()]);
        }
    }

    public function sendReported(string $level, string $title, string $body, ?string $dedupeKey = null, int $dedupeSeconds = 3600): bool
    {
        try {
            $r = $this->deliver($level, $title, $body, $dedupeKey, $dedupeSeconds);
        } catch (\Throwable $e) {
            $this->safeLog('error', 'Benachrichtigung fehlgeschlagen', ['error' => $e->getMessage()]);
            return false;
        }
        if ($r['rate_limited']) {
            return false;
        }
        if ($r['suppressed']) {
            return true; // entprellt: schon zugestellt
        }
        return $r['push_sent'] > 0 || $r['mail_sent'] || (!$r['push_configured'] && !$r['mail_configured']);
    }

    /**
     * Wie send(), liefert aber einen Bericht (für notify:test / notify:send).
     *
     * @return array{suppressed: bool, rate_limited: bool, push_sent: int, push_failed: int, push_configured: bool, mail_sent: bool, mail_configured: bool}
     */
    public function deliver(string $level, string $title, string $body, ?string $dedupeKey = null, int $dedupeSeconds = 3600): array
    {
        $level = in_array($level, [self::INFO, self::WARNING, self::CRITICAL], true) ? $level : self::INFO;
        $report = ['suppressed' => false, 'rate_limited' => false, 'push_sent' => 0, 'push_failed' => 0, 'push_configured' => false, 'mail_sent' => false, 'mail_configured' => false];
        // title/body dürfen Übersetzungsmarker sein (Translator::m): Log englisch, Push je Empfänger, Mail in der Standardsprache
        $this->safeLog($level === self::CRITICAL ? 'critical' : ($level === self::WARNING ? 'warning' : 'info'), 'Benachrichtigung: ' . Translator::render($title, 'en'), [
            'level' => $level, 'body' => Translator::render($body, 'en'), 'dedupe' => $dedupeKey,
        ]);

        if ($dedupeKey !== null && !$this->claimDedupe($dedupeKey, $dedupeSeconds, $level, $title)) {
            $this->safeLog('debug', 'Benachrichtigung entprellt', ['dedupe' => $dedupeKey]);
            $report['suppressed'] = true;
            return $report;
        }
        if (!$this->withinRateLimit()) {
            $this->safeLog('warning', 'Benachrichtigung wegen Mengenbegrenzung nur protokolliert', ['title' => Translator::render($title, 'en'), 'dedupe' => $dedupeKey]);
            $report['suppressed'] = true;
            $report['rate_limited'] = true;
            if ($dedupeKey !== null) {
                $this->releaseDedupe($dedupeKey);
            }
            return $report;
        }

        try {
            [$report['push_configured'], $report['push_sent'], $report['push_failed']] = $this->push($level, $title, $body);
        } catch (\Throwable $e) {
            $report['push_configured'] = true;
            $this->safeLog('error', 'Push fehlgeschlagen', ['error' => $e->getMessage()]);
        }
        if ($level === self::CRITICAL) {
            try {
                [$report['mail_configured'], $report['mail_sent']] = $this->mail($title, $body);
            } catch (\Throwable $e) {
                $report['mail_configured'] = true;
                $this->safeLog('error', 'Alarm-Mail fehlgeschlagen', ['error' => $e->getMessage()]);
            }
        }
        $configured = $report['push_configured'] || $report['mail_configured'];
        $delivered = $report['push_sent'] > 0 || $report['mail_sent'];
        if ($dedupeKey !== null && $configured && !$delivered) {
            // Nichts ist angekommen: Entprellung zurücknehmen, damit der nächste Versuch wieder sendet
            $this->releaseDedupe($dedupeKey);
        }
        return $report;
    }

    private function releaseDedupe(string $key): void
    {
        try {
            $this->db->exec("UPDATE system_state SET updated_at = '-infinity' WHERE key = ?", ['notify:' . $key]);
        } catch (\Throwable $e) {
            $this->safeLog('warning', 'Entprellung nicht freigegeben (DB)', ['error' => $e->getMessage()]);
        }
    }

    /** Höchstens NOTIFY_MAX_PER_HOUR Versände je Stunde (gemeinsam für alle Prozesse). */
    private function withinRateLimit(): bool
    {
        $max = $this->config->int('NOTIFY_MAX_PER_HOUR', self::DEFAULT_MAX_PER_HOUR);
        if ($max <= 0) {
            return true;
        }
        try {
            $n = $this->db->value(
                "INSERT INTO system_state (key, value, updated_at) VALUES (?, jsonb_build_object('hour', to_char(now(), 'YYYYMMDDHH24'), 'count', 1), now())
                 ON CONFLICT (key) DO UPDATE SET updated_at = now(), value = CASE
                     WHEN system_state.value->>'hour' = to_char(now(), 'YYYYMMDDHH24')
                     THEN jsonb_set(system_state.value, '{count}', to_jsonb((system_state.value->>'count')::int + 1))
                     ELSE jsonb_build_object('hour', to_char(now(), 'YYYYMMDDHH24'), 'count', 1) END
                 RETURNING (value->>'count')::int",
                [self::RATE_KEY],
            );
            return (int) $n <= $max;
        } catch (\Throwable $e) {
            $this->safeLog('warning', 'Mengenbegrenzung nicht prüfbar (DB)', ['error' => $e->getMessage()]);
            return true;
        }
    }

    /**
     * Atomar: nur wer den Schlüssel neu setzt bzw. nach Ablauf des Fensters erneuert, sendet.
     * Ist die DB nicht erreichbar, wird lieber doppelt als gar nicht gesendet.
     */
    private function claimDedupe(string $key, int $seconds, string $level, string $title): bool
    {
        try {
            $claimed = $this->db->value(
                "INSERT INTO system_state (key, value, updated_at) VALUES (?, ?::jsonb, now())
                 ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()
                 WHERE system_state.updated_at < now() - make_interval(secs => ?)
                 RETURNING 1",
                ['notify:' . $key, ['level' => $level, 'title' => $title, 'count' => 1], max(0, $seconds)],
            );
            return $claimed !== null;
        } catch (\Throwable $e) {
            $this->safeLog('warning', 'Entprellung nicht möglich (DB)', ['error' => $e->getMessage()]);
            return true;
        }
    }

    /**
     * Push an alle Geräte eines aktiven Kontos (UserNotifier): Data „type“ + $data, Android-Kanal „alerts“.
     * Ohne Mengenbegrenzung der Admin-Meldungen (der Aufrufer sammelt); Fehler werden nur geloggt.
     */
    public function notifyUser(int $userId, string $type, string $title, string $body, array $data = []): int
    {
        try {
            $targets = $this->db->all(
                "SELECT s.id, s.fcm_token, u.locale FROM sessions s JOIN users u ON u.id = s.user_id
                 WHERE u.id = ? AND u.status = 'active' AND s.revoked_at IS NULL AND s.expires_at > now()
                   AND s.fcm_token IS NOT NULL",
                [$userId],
            );
            $this->safeLog('info', 'Push an Nutzer: ' . Translator::render($title, 'en'), ['user' => $userId, 'type' => $type, 'targets' => count($targets)]);
            return $this->sendPush($targets, $title, $body, ['type' => $type] + $data, 'normal')[1];
        } catch (\Throwable $e) {
            $this->safeLog('error', 'Push an Nutzer fehlgeschlagen', ['user' => $userId, 'error' => $e->getMessage()]);
            return 0;
        }
    }

    /** @return array{0: bool, 1: int, 2: int} [konfiguriert, gesendet, fehlgeschlagen] */
    private function push(string $level, string $title, string $body): array
    {
        $targets = $this->db->all(
            "SELECT s.id, s.fcm_token, u.locale FROM sessions s JOIN users u ON u.id = s.user_id
             WHERE u.is_admin AND u.status = 'active' AND s.revoked_at IS NULL AND s.expires_at > now()
               AND s.fcm_token IS NOT NULL",
        );
        return $this->sendPush($targets, $title, $body, ['type' => 'alert', 'level' => $level], $level === self::CRITICAL ? 'high' : 'normal');
    }

    /**
     * @param list<array<string, mixed>> $targets Sitzungen (id, fcm_token, locale); Titel und Text in der Sprache des Kontos
     * @param array<string, string> $data
     * @return array{0: bool, 1: int, 2: int} [konfiguriert, gesendet, fehlgeschlagen]
     */
    private function sendPush(array $targets, string $title, string $body, array $data, string $priority): array
    {
        $project = $this->config->get('FCM_PROJECT_ID');
        // Dienstkonto: in der Verwaltung hinterlegt (verschlüsselt in der DB) oder als Datei (FCM_SERVICE_ACCOUNT_FILE)
        $json = $this->config->get('FCM_SERVICE_ACCOUNT_JSON');
        $file = $this->config->get('FCM_SERVICE_ACCOUNT_FILE');
        if ($project === null || ($json === null && ($file === null || !is_readable($file)))) {
            $this->safeLog('debug', 'FCM nicht konfiguriert – nur Log');
            return [false, 0, 0];
        }
        if ($targets === []) {
            return [true, 0, 0];
        }
        $this->tokens ??= new ServiceAccountTokenProvider($this->http, $this->cache, (string) $file, $json);
        $accessToken = $this->tokens->token();
        $sent = 0;
        $failed = 0;
        foreach ($targets as $t) {
            $locale = Translator::normalize(is_string($t['locale'] ?? null) ? $t['locale'] : null) ?? Translator::defaultLocale();
            $message = [
                'message' => [
                    'token' => (string) $t['fcm_token'],
                    'notification' => ['title' => Translator::render($title, $locale), 'body' => Translator::render($body, $locale)],
                    'data' => $data,
                    'android' => [
                        'priority' => $priority,
                        'notification' => ['channel_id' => 'alerts'],
                    ],
                ],
            ];
            try {
                $res = $this->http->request('POST', sprintf(self::FCM_ENDPOINT, rawurlencode($project)), [
                    'headers' => ['Authorization' => 'Bearer ' . $accessToken, 'Content-Type' => 'application/json'],
                    'body' => json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'http_errors' => false,
                    'timeout' => 10,
                    'connect_timeout' => 5,
                ]);
            } catch (\Throwable $e) {
                $failed++;
                $this->safeLog('warning', 'FCM-Versand fehlgeschlagen', ['session' => $t['id'], 'error' => $e->getMessage()]);
                continue;
            }
            $status = $res->getStatusCode();
            if ($status === 200) {
                $sent++;
                continue;
            }
            $failed++;
            $resBody = (string) $res->getBody();
            if ($status === 404 || str_contains($resBody, 'UNREGISTERED')) {
                // Gerät abgemeldet/App gelöscht: Token nicht mehr verwenden
                $this->db->exec('UPDATE sessions SET fcm_token = NULL WHERE id = ?', [$t['id']]);
                $this->safeLog('info', 'FCM-Token ungültig, entfernt', ['session' => $t['id']]);
            } else {
                $this->safeLog('warning', 'FCM antwortet mit Fehler', ['session' => $t['id'], 'status' => $status]);
            }
        }
        return [true, $sent, $failed];
    }

    /** @return array{0: bool, 1: bool} [konfiguriert, gesendet] */
    private function mail(string $title, string $body): array
    {
        $dsn = $this->config->get('SMTP_DSN');
        $from = $this->config->get('MAIL_FROM');
        $to = $this->config->get('ALERT_MAIL_TO');
        if ($from === null || $to === null || ($this->mailer === null && $dsn === null)) {
            $this->safeLog('debug', 'Mail nicht konfiguriert – nur Log');
            return [false, false];
        }
        if ($this->mailer === null) {
            $transport = Transport::fromDsn((string) $dsn);
            if ($transport instanceof SmtpTransport) {
                $stream = $transport->getStream();
                if ($stream instanceof SocketStream) {
                    // Standard wäre default_socket_timeout (60 s) – ein toter SMTP-Server darf Jobs nicht blockieren
                    $stream->setTimeout((float) $this->config->int('SMTP_TIMEOUT', 10));
                }
            }
            $this->mailer = new Mailer($transport);
        }
        $host = gethostname() ?: 'server';
        // Kein Konto als Empfänger: Mail in der Standardsprache der Instanz (DEFAULT_LOCALE)
        $loc = Translator::defaultLocale();
        $email = (new Email())
            ->from($from)
            ->to(...array_map('trim', explode(',', $to)))
            ->subject(Translator::t('mail.alert.subject', ['title' => Translator::render($title, $loc)], $loc))
            ->text(Translator::render($body, $loc) . "\n\n" . Translator::t('mail.alert.footer', ['host' => $host, 'time' => gmdate('Y-m-d H:i:s')], $loc) . "\n");
        $this->mailer->send($email);
        return [true, true];
    }

    /** @param array<string, mixed> $context */
    private function safeLog(string $level, string $message, array $context = []): void
    {
        try {
            $this->log->log($level, $message, $context);
        } catch (\Throwable) {
            // Logging darf nie stören
        }
    }
}
