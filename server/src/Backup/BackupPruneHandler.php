<?php

declare(strict_types=1);

namespace Polder\Backup;

use Polder\Db\Database;
use Polder\Jobs\JobHandler;
use Polder\Jobs\RetryLater;
use Polder\Notify\Notifier;
use Psr\Log\LoggerInterface;

/**
 * Job „backup.prune“ (täglich nachts, je Repository gestaffelt): Aufbewahrung aus den Geräte-Einstellungen
 * anwenden und nicht mehr benötigte Daten entfernen. Nur der Server räumt auf (Geräte sind „nur anhängen“).
 *
 *   restic forget --group-by paths --keep-within 14d --keep-within-daily 90d --keep-within-weekly 365d
 *                 --keep-within-monthly 1825d --prune --max-unused 5%
 *
 * Gruppiert wird nach Pfaden: Ein Lauf erzeugt neben dem Datei-Snapshot je Datenbank einen eigenen Snapshot
 * (/luma-db/<instance>/<database>.sql). Ohne Gruppierung würden sie gegeneinander ausgedünnt („ein Stand je
 * Tag“) und Dumps gingen verloren. Nicht nach Host: Umbenennen bzw. Ersetzen des Geräts (anderer Hostname,
 * gleiches Repository) setzt die Gruppen fort, statt verwaiste anzulegen. Eine Gruppe ohne neue Snapshots
 * (gelöschte Datenbank, geänderte Ordnerauswahl) behält ihren letzten Stand samt Aufbewahrung relativ zu ihm –
 * bewusst: lieber zu viel behalten als einen Dump verlieren. Läuft ein Backup (Sperre), später erneut.
 * Snapshots mit unplausibler Zeit (zurückdatiert/aus der Zukunft, suspectSnapshots()) setzen die Aufbewahrung aus.
 */
final class BackupPruneHandler implements JobHandler
{
    public const TIMEOUT = 6 * 3600;
    /** Snapshot darf so viel früher datiert sein als ein vorher angekommener derselben Gruppe (Uhrkorrektur des Geräts) */
    public const OUT_OF_ORDER_TOLERANCE = 3600;
    /** Snapshot darf so viel später datiert sein als seine Ankunft auf dem Server (Uhrabweichung) */
    public const FUTURE_TOLERANCE = 86400;

    public function __construct(
        private readonly Database $db,
        private readonly RepoContext $context,
        private readonly ResticRunner $restic,
        private readonly BackupRepos $repos,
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
        $repo = $ctx['repo'];
        $repoId = (string) $repo['id'];
        $device = $repo['device_id'] === null ? null
            : $this->db->one('SELECT settings, kind FROM devices WHERE id = ?', [$repo['device_id']]);
        $settings = DeviceSettings::fromStored($device['settings'] ?? null, (string) ($device['kind'] ?? 'desktop'));
        $args = self::forgetArgs((array) $settings['retention']);
        try {
            $suspect = self::suspectSnapshots($ctx['path'], $this->restic->json($ctx['path'], $ctx['password'], ['snapshots', '--no-lock'], 900));
            if ($suspect !== []) {
                $this->refused($repoId, $suspect);
                return;
            }
            $this->restic->runExclusive($ctx['path'], $ctx['password'], $args, self::TIMEOUT);
        } catch (ResticException $e) {
            if ($e->isLocked()) {
                // Läuft gerade ein Backup: in einer Stunde erneut (zählt als Versuch, damit eine verwaiste Sperre auffällt)
                throw new RetryLater('Repository gesperrt (Backup läuft?)', 3600, true);
            }
            $this->failed($repoId, $e);
            return;
        }
        $this->db->exec('UPDATE backup_repos SET last_prune_at = now(), last_error = NULL, updated_at = now() WHERE id = ?', [$repoId]);
        $this->log->info('Backup-Aufbewahrung angewendet', ['repo' => $repoId]);
        $this->repos->enqueueRefresh($repoId);
    }

    /**
     * @param array<string, mixed> $retention
     * @return list<string>
     */
    public static function forgetArgs(array $retention): array
    {
        $keep = max(1, (int) ($retention['keepWithinDays'] ?? 14));
        $args = ['forget', '--group-by', 'paths', '--keep-within', $keep . 'd'];
        foreach (['dailyDays' => '--keep-within-daily', 'weeklyDays' => '--keep-within-weekly', 'monthlyDays' => '--keep-within-monthly'] as $k => $flag) {
            $days = (int) ($retention[$k] ?? 0);
            if ($days > 0) {
                $args[] = $flag;
                $args[] = $days . 'd';
            }
        }
        return array_merge($args, ['--prune', '--max-unused', '5%']);
    }

    /**
     * Snapshots, deren angegebene Zeit nicht zum Zeitpunkt passt, an dem sie auf dem Server ankamen (Änderungszeit von
     * snapshots/<id>, vom rest-server gesetzt – der Agent kann sie nicht wählen):
     *   - zurückdatiert: in ihrer Gruppe (Pfade) kam vorher schon ein Snapshot mit späterer Zeit an (mehr als
     *     OUT_OF_ORDER_TOLERANCE), oder
     *   - aus der Zukunft: Zeit mehr als FUTURE_TOLERANCE nach der Ankunft.
     * Die Aufbewahrung behält je Tag/Woche/Monat nur den letzten Snapshot. Ein gestohlenes Agent-Token darf nur anhängen –
     * mit zurückdatierten (leeren) Snapshots je Tag würde es sonst die echten Stände älter als keepWithinDays verdrängen,
     * und prune löschte sie. Die Reihenfolge der Ankunft ist bei echten Läufen eines Geräts immer chronologisch (auch
     * ein tagelanges Erst-Backup ist der erste seiner Gruppe).
     *
     * @return list<string> verdächtige Snapshot-IDs
     */
    public static function suspectSnapshots(string $repoPath, mixed $snapshots): array
    {
        $groups = [];
        foreach (is_array($snapshots) ? $snapshots : [] as $s) {
            $id = is_array($s) ? ($s['id'] ?? null) : null;
            if (!is_string($id) || !preg_match('/^[0-9a-f]{64}$/', $id) || !is_string($s['time'] ?? null)) {
                continue;
            }
            $file = $repoPath . '/snapshots/' . $id;
            clearstatcache(true, $file);
            $arrived = @filemtime($file);
            $time = strtotime($s['time']);
            if ($arrived === false || $time === false) {
                continue;
            }
            $paths = array_values(array_filter((array) ($s['paths'] ?? []), 'is_string'));
            sort($paths);
            $groups[json_encode($paths)][] = ['id' => $id, 'time' => $time, 'arrived' => $arrived];
        }
        $suspect = [];
        foreach ($groups as $list) {
            usort($list, fn (array $a, array $b): int => [$a['arrived'], $a['time']] <=> [$b['arrived'], $b['time']]);
            $latest = null;
            foreach ($list as $s) {
                if ($s['time'] > $s['arrived'] + self::FUTURE_TOLERANCE
                    || ($latest !== null && $s['time'] < $latest - self::OUT_OF_ORDER_TOLERANCE)) {
                    $suspect[] = $s['id'];
                }
                $latest = max($latest ?? $s['time'], $s['time']);
            }
        }
        return $suspect;
    }

    /** @param list<string> $suspect */
    private function refused(string $repoId, array $suspect): void
    {
        $short = implode(', ', array_map(fn (string $id): string => substr($id, 0, 8), array_slice($suspect, 0, 10)));
        $msg = 'Aufbewahrung ausgesetzt: ' . count($suspect) . " Snapshot(s) mit unplausibler Zeit ($short)";
        $this->db->exec('UPDATE backup_repos SET last_error = ?, updated_at = now() WHERE id = ?', [$msg, $repoId]);
        $this->log->error('Backup-Aufräumen ausgesetzt: zurückdatierte oder künftige Snapshots', ['repo' => $repoId, 'snapshots' => $suspect]);
        $this->notifier->send(
            Notifier::CRITICAL,
            'Backup-Aufräumen ausgesetzt',
            "Repository $repoId enthält " . count($suspect) . " Snapshot(s), deren Zeit nicht zu ihrer Ankunft passt ($short) – "
            . 'zurückdatiert (möglicherweise ein missbrauchtes Agent-Token, das echte Stände verdrängen will) oder aus der Zukunft '
            . '(falsche Uhr des Geräts). forget/prune läuft nicht, bis sie geprüft und ggf. von Hand entfernt sind '
            . '(restic forget <id>). Nach einem Kopieren des Repositorys ohne Zeitstempel (rsync ohne -a) entsteht derselbe Hinweis.',
            'backup-prune-suspect:' . $repoId,
            86400,
        );
    }

    private function failed(string $repoId, ResticException $e): void
    {
        $this->db->exec('UPDATE backup_repos SET last_error = ?, updated_at = now() WHERE id = ?', [mb_substr($e->getMessage(), 0, 1000), $repoId]);
        $this->log->error('Backup-Aufräumen fehlgeschlagen', ['repo' => $repoId, 'exit' => $e->exitCode, 'error' => $e->getMessage()]);
        $this->notifier->send(
            Notifier::CRITICAL,
            'Backup-Aufräumen fehlgeschlagen',
            "restic forget/prune für Repository $repoId ist fehlgeschlagen (Exit {$e->exitCode}). Details: journalctl -u polder-worker@backup",
            'backup-prune:' . $repoId,
            86400,
        );
    }
}
