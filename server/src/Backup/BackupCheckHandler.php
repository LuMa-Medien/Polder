<?php

declare(strict_types=1);

namespace Polder\Backup;

use Polder\I18n\Translator;
use Polder\Db\Database;
use Polder\Jobs\JobHandler;
use Polder\Jobs\RetryLater;
use Polder\Notify\Notifier;
use Psr\Log\LoggerInterface;

/**
 * Job „backup.check“ (wöchentlich je Repository): restic check --read-data-subset=2% – prüft die Struktur
 * und liest zufällig 2 % der Daten. Ein Fehler ist eine kritische Meldung (Mail + Push an Admins).
 */
final class BackupCheckHandler implements JobHandler
{
    public const TIMEOUT = 6 * 3600;

    public function __construct(
        private readonly Database $db,
        private readonly RepoContext $context,
        private readonly ResticRunner $restic,
        private readonly Notifier $notifier,
        private readonly LoggerInterface $log,
    ) {
    }

    public function handle(array $payload): void
    {
        $ctx = $this->context->load($payload);
        if ($ctx === null) {
            return;
        }
        $repoId = (string) $ctx['repo']['id'];
        try {
            $this->restic->runExclusive($ctx['path'], $ctx['password'], ['check', '--read-data-subset=2%'], self::TIMEOUT);
        } catch (ResticException $e) {
            if ($e->isLocked()) {
                throw new RetryLater('Repository exklusiv gesperrt (prune läuft?)', 3600, true);
            }
            $this->db->exec('UPDATE backup_repos SET last_error = ?, updated_at = now() WHERE id = ?', [mb_substr($e->getMessage(), 0, 1000), $repoId]);
            $this->log->error('Backup-Prüfung fehlgeschlagen', ['repo' => $repoId, 'exit' => $e->exitCode, 'error' => $e->getMessage()]);
            $this->notifier->send(
                Notifier::CRITICAL,
                Translator::m('notify.backup_check_failed.title'),
                Translator::m('notify.backup_check_failed.body', ['repo' => $repoId, 'exit' => $e->exitCode]),
                'backup-check:' . $repoId,
                86400,
            );
            return;
        }
        $this->db->exec('UPDATE backup_repos SET last_check_at = now(), last_error = NULL, updated_at = now() WHERE id = ?', [$repoId]);
        $this->log->info('Backup-Repository geprüft', ['repo' => $repoId]);
    }
}
