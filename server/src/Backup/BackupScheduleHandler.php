<?php

declare(strict_types=1);

namespace Polder\Backup;

use Polder\I18n\Translator;
use Polder\Db\Database;
use Polder\Jobs\JobHandler;
use Polder\Jobs\JobQueue;
use Polder\Notify\Notifier;
use Psr\Log\LoggerInterface;

/**
 * Stündliche Planung der Geräte-Backups (läuft direkt im Scheduler-Takt, schnell, nur DB):
 * - backup.refresh für jedes aktive Repository,
 * - backup.prune täglich nachts, je Repository gestaffelt (Stunde 01–04 UTC aus der Repo-ID, dazu
 *   eine Verzögerung innerhalb der Stunde); verpasste Termine werden nach 48 h nachgeholt,
 * - backup.check wöchentlich (im selben nächtlichen Zeitfenster),
 * - backup.delete_repo, sobald die Löschfrist abgelaufen ist (Sicherheitsnetz zum verzögerten Job),
 * - backup.password_change für offene Passwortwechsel, deren Job gescheitert ist,
 * - Überwachung: Gerät länger als 2 × intervalHours ohne erfolgreiches Backup → Mail an den Nutzer
 *   (höchstens 1× am Tag je Gerät), bei Servern zusätzlich Push an die Admins,
 * - Aufräumen: abgelaufene Kopplungen, Freischaltungen und alte erledigte Befehle.
 */
final class BackupScheduleHandler implements JobHandler
{
    public function __construct(
        private readonly Database $db,
        private readonly JobQueue $jobs,
        private readonly BackupRepos $repos,
        private readonly BackupNotifier $mail,
        private readonly Notifier $notifier,
        private readonly LoggerInterface $log,
    ) {
    }

    public function handle(array $payload): void
    {
        $now = isset($payload['now']) && is_int($payload['now']) ? $payload['now'] : time();
        $this->planRepoJobs($now);
        $this->resumePasswordChanges();
        $this->checkOverdue($now);
        $this->cleanup();
    }

    /** Nächtliche Stunde (UTC) eines Repositories für prune/check: 01–04. */
    public static function slotHour(string $repoId): int
    {
        return 1 + crc32($repoId) % 4;
    }

    private function planRepoJobs(int $now): void
    {
        $hour = (int) gmdate('G', $now);
        $repos = $this->db->all(
            "SELECT id, extract(epoch FROM last_prune_at)::bigint AS pruned, extract(epoch FROM last_check_at)::bigint AS checked,
                    extract(epoch FROM initialized_at)::bigint AS initialized
             FROM backup_repos WHERE state = 'active' AND initialized_at IS NOT NULL",
        );
        foreach ($repos as $r) {
            $id = (string) $r['id'];
            $this->repos->enqueueRefresh($id);
            $inSlot = $hour === self::slotHour($id);
            $delay = crc32('delay' . $id) % 3000;
            $pruned = $r['pruned'] === null ? null : (int) $r['pruned'];
            if (($pruned === null || $now - $pruned > 20 * 3600) && ($inSlot || $now - ($pruned ?? (int) $r['initialized']) > 48 * 3600)) {
                $this->jobs->enqueue(BackupRepos::QUEUE, 'backup.prune', ['repoId' => $id], 'backup.prune:' . $id, $delay, 140, 12);
            }
            $checked = $r['checked'] === null ? null : (int) $r['checked'];
            if ($inSlot && $now - ($checked ?? (int) $r['initialized']) > 7 * 86400 - 3600) {
                $this->jobs->enqueue(BackupRepos::QUEUE, 'backup.check', ['repoId' => $id], 'backup.check:' . $id, $delay + 600, 160, 12);
            }
        }
        foreach ($this->db->all("SELECT id FROM backup_repos WHERE state = 'deleting' AND delete_after <= now()") as $r) {
            $this->jobs->enqueue(BackupRepos::QUEUE, 'backup.delete_repo', ['repoId' => (string) $r['id']], 'backup.delete_repo:' . $r['id'], 0, 150, 10);
        }
    }

    /**
     * Hängende Passwortwechsel wieder aufnehmen: Ist der Job endgültig gescheitert (z. B. ein Repository war
     * tagelang nicht lesbar), bliebe der Wechsel sonst für immer offen – ein neuer ließe sich nicht starten.
     * Ein noch wartender bzw. laufender Job wird nicht verdoppelt (gleicher Schlüssel).
     */
    private function resumePasswordChanges(): void
    {
        foreach ($this->db->all('SELECT user_id FROM user_backup_secrets WHERE pending_sealed IS NOT NULL') as $r) {
            $userId = (int) $r['user_id'];
            $this->jobs->enqueue(BackupRepos::QUEUE, 'backup.password_change', ['userId' => $userId], 'backup.password_change:' . $userId, 0, 50, 50);
        }
    }

    /** Überfällige Geräte melden (nicht während der Einrichtung: unbestätigte Server sichern noch nicht). */
    private function checkOverdue(int $now): void
    {
        $rows = $this->db->all(
            "SELECT d.*, u.email, u.display_name, u.locale,
                    extract(epoch FROM greatest(ls.last_success_at, r.last_snapshot_at))::bigint AS last_success,
                    extract(epoch FROM coalesce(d.backup_confirmed_at, d.created_at))::bigint AS created,
                    (d.overdue_notified_at IS NULL OR d.overdue_notified_at < now() - interval '1 day') AS may_notify
             FROM devices d
             JOIN users u ON u.id = d.user_id AND u.status = 'active'
             LEFT JOIN backup_repos r ON r.device_id = d.id AND r.state = 'active'
             LEFT JOIN LATERAL (SELECT max(finished_at) AS last_success_at FROM backup_runs
                                WHERE device_id = d.id AND status IN ('success', 'warning')) ls ON true
             WHERE d.revoked_at IS NULL AND d.backup_confirmed_at IS NOT NULL",
        );
        foreach ($rows as $d) {
            $settings = DeviceSettings::fromStored($d['settings'], (string) $d['kind']);
            $last = $d['last_success'] === null ? null : (int) $d['last_success'];
            if (!DevicePresenter::overdue($settings, $last ?? (int) $d['created'], false, $now) || $d['may_notify'] !== true) {
                continue;
            }
            $interval = (int) $settings['intervalHours'];
            $lastSuccess = $last === null ? null : new \DateTimeImmutable('@' . $last);
            try {
                $this->mail->backupOverdue($d, $d, $lastSuccess, $interval);
            } catch (\Throwable $e) {
                $this->log->error('Hinweis „Backup überfällig“ fehlgeschlagen', ['device' => $d['id'], 'error' => $e->getMessage()]);
            }
            if ($d['kind'] === 'server') {
                $this->notifier->send(
                    Notifier::WARNING,
                    Translator::m('notify.server_backup_overdue.title'),
                    Translator::m('notify.server_backup_overdue.body', ['name' => (string) $d['name'], 'hours' => 2 * $interval]),
                    'backup-overdue:' . $d['id'],
                    86400,
                );
            }
            $this->db->exec('UPDATE devices SET overdue_notified_at = now() WHERE id = ?', [$d['id']]);
        }
    }

    private function cleanup(): void
    {
        $this->db->exec("DELETE FROM device_pairings WHERE expires_at < now() - interval '1 day'");
        $this->db->exec('DELETE FROM backup_unlocks WHERE expires_at < now()');
        $this->db->exec("DELETE FROM device_commands WHERE done_at < now() - interval '30 days'");
    }
}
