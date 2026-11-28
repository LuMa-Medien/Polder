<?php

declare(strict_types=1);

namespace Polder\Maintenance;

use Polder\Backup\BackupScheduleHandler;
use Polder\Db\Database;
use Polder\Files\FileLrvBackfill;
use Polder\Files\FilePreviewBackfill;
use Polder\Jobs\JobQueue;
use Polder\Metrics\MetricsRollupHandler;
use Polder\Modules\Modules;
use Psr\Log\LoggerInterface;

/**
 * Plant periodische Jobs ein (bin/polder schedule:tick, systemd-Timer alle 5 Minuten).
 * Letzte Ausführungszeitpunkte stehen in system_state („schedule:<job>“); verpasste Termine
 * (Server war aus) werden beim nächsten Takt nachgeholt. Alle Zeiten UTC.
 *
 * Aufgaben abgeschalteter Module (Modules::JOBS) pausieren.
 *
 * monitor.check läuft direkt im Takt („inline“) statt in der maintenance-Queue: ein langes Scrubbing
 * auf dem einzigen maintenance-Worker darf die Überwachung nicht stundenlang blockieren.
 */
final class Scheduler
{
    /**
     * Jobtyp => [Queue, Takt]. Takt: 'tick' (jedes Mal), 'hourly', 'daily',
     * 'daily@HH:MM' (täglich ab Uhrzeit), 'weekly@D HH:MM' (D = 0 So … 6 Sa).
     */
    public const TASKS = [
        'monitor.check' => ['inline', 'tick'],
        'maintenance.cleanup' => ['maintenance', 'hourly'],
        'previews.cleanup' => ['maintenance', 'hourly'],
        'trash.purge' => ['maintenance', 'daily'],
        'packs.compact' => ['packs', 'daily@02:00'],
        'storage.scrub' => ['maintenance', 'weekly@0 04:00'],
        // Geräte-Backups: plant refresh/prune/check je Repository und überwacht überfällige Geräte (nur DB, schnell)
        'backup.schedule' => ['inline', 'hourly'],
        // Dateien: Papierkorb-Frist, alte Versionen, unreferenzierte Inhalte
        'files.cleanup' => ['maintenance', 'daily@03:30'],
        // Dashboard: 5-Minuten-Eimer zu Stunden/Tagen verdichten, alte Werte löschen (nur DB, schnell)
        'metrics.rollup' => ['inline', 'tick'],
        // Vorschauen für Dateien: Bestand/Importe gedrosselt einplanen (FILE_PREVIEW_BACKFILL_PER_HOUR; nur DB, begrenzt)
        'files.preview_backfill' => ['inline', 'hourly'],
        // 360°: LRV-Zuordnung für Dateien aus der Zeit vor Migration 0022 nachziehen (nur DB, begrenzt, einmalig)
        'files.lrv_backfill' => ['inline', 'hourly'],
        // Dashboard: Ablauf der Domains der Server per RDAP (Netzwerk, begrenzt)
        'domains.check' => ['maintenance', 'daily@05:10'],
        // Neue Polder-Version (UpdateCheck; Netzwerk, eine Anfrage, abschaltbar mit UPDATE_CHECK_ENABLED)
        'update.check' => ['maintenance', 'daily@06:40'],
    ];

    public function __construct(
        private readonly Database $db,
        private readonly JobQueue $jobs,
        private readonly MonitorCheckHandler $monitor,
        private readonly LoggerInterface $log,
        private readonly BackupScheduleHandler $backup,
        private readonly MetricsRollupHandler $metrics,
        private readonly FilePreviewBackfill $filePreviews,
        private readonly FileLrvBackfill $fileLrv,
        private readonly Modules $modules,
    ) {
    }

    /** @return list<string> eingeplante Jobtypen */
    public function tick(?\DateTimeImmutable $now = null): array
    {
        $now = ($now ?? new \DateTimeImmutable('now'))->setTimezone(new \DateTimeZone('UTC'));
        $planned = [];
        foreach (self::TASKS as $type => [$queue, $rule]) {
            // Abgeschaltetes Modul: nichts einplanen und den Zeitpunkt nicht fortschreiben – nach dem Einschalten
            // wird Verpasstes beim nächsten Takt nachgeholt
            if (!$this->modules->jobAllowed($type)) {
                continue;
            }
            $last = $this->lastRun($type);
            $due = self::dueSince($rule, $now);
            if ($due !== null && $last !== null && $last >= $due) {
                continue;
            }
            if ($queue === 'inline') {
                $this->runInline($type);
            } else {
                $this->jobs->enqueue($queue, $type, [], 'schedule:' . $type, 0, 150);
            }
            $this->db->exec(
                'INSERT INTO system_state (key, value, updated_at) VALUES (?, ?::jsonb, now())
                 ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()',
                ['schedule:' . $type, ['last' => $now->format(DATE_ATOM)]],
            );
            $planned[] = $type;
        }
        return $planned;
    }

    private function runInline(string $type): void
    {
        try {
            if ($type === 'monitor.check') {
                $this->monitor->handle([]);
            } elseif ($type === 'backup.schedule') {
                $this->backup->handle([]);
            } elseif ($type === 'metrics.rollup') {
                $this->metrics->handle([]);
            } elseif ($type === 'files.preview_backfill') {
                $this->filePreviews->run();
            } elseif ($type === 'files.lrv_backfill') {
                $this->fileLrv->run();
            }
        } catch (\Throwable $e) {
            // Ein Fehler der Überwachung darf die übrige Planung nicht verhindern
            $this->log->error('Geplante Aufgabe fehlgeschlagen', ['type' => $type, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Zeitpunkt, ab dem der Job (wieder) fällig ist; null = jedes Mal.
     */
    public static function dueSince(string $rule, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        if ($rule === 'tick') {
            return null;
        }
        if ($rule === 'hourly') {
            return $now->setTime((int) $now->format('H'), 0);
        }
        if ($rule === 'daily') {
            return $now->setTime(0, 0);
        }
        if (preg_match('/^daily@(\d{2}):(\d{2})$/', $rule, $m)) {
            $t = $now->setTime((int) $m[1], (int) $m[2]);
            return $t > $now ? $t->modify('-1 day') : $t;
        }
        if (preg_match('/^weekly@([0-6]) (\d{2}):(\d{2})$/', $rule, $m)) {
            $back = ((int) $now->format('w') - (int) $m[1] + 7) % 7;
            $t = $now->modify("-$back days")->setTime((int) $m[2], (int) $m[3]);
            return $t > $now ? $t->modify('-7 days') : $t;
        }
        throw new \InvalidArgumentException("Unbekannter Takt: $rule");
    }

    private function lastRun(string $type): ?\DateTimeImmutable
    {
        $v = $this->db->value("SELECT value->>'last' FROM system_state WHERE key = ?", ['schedule:' . $type]);
        if (!is_string($v)) {
            return null;
        }
        try {
            return new \DateTimeImmutable($v);
        } catch (\Exception) {
            return null;
        }
    }
}
