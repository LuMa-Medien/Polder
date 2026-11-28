<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\I18n\Translator;
use Polder\Access\Limits;
use Polder\Access\Permissions;
use Polder\Auth\AuthMiddleware;
use Polder\Backup\AgentMiddleware;
use Polder\Backup\BackupRepos;
use Polder\Backup\BackupSecrets;
use Polder\Backup\DbCredentials;
use Polder\Backup\DbInventory;
use Polder\Backup\DeviceBrowse;
use Polder\Backup\DevicePresenter;
use Polder\Backup\DeviceRepository;
use Polder\Backup\DeviceSettings;
use Polder\Db\Database;
use Polder\Http\ApiException;
use Polder\Http\Input;
use Polder\Http\Json;
use Polder\Http\Time;
use Polder\Metrics\Connectivity;
use Polder\Metrics\ConnectivityInput;
use Polder\Metrics\MetricsInput;
use Polder\Metrics\MetricsStore;
use Polder\Metrics\OpsDetails;
use Polder\Metrics\OpsDetailsInput;
use Polder\Metrics\OpsInput;
use Polder\Metrics\OpsPartsInput;
use Polder\Modules\Modules;
use Polder\Notify\Notifier;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;

/**
 * Endpunkte für polder-agent (/agent/*, nur mit Agent-Sitzung, siehe AgentMiddleware).
 */
final class AgentController
{
    private const MAX_SUMMARY_BYTES = 65536;

    public const NOT_CONFIRMED = 'err.first_backup_not_confirmed';

    public function __construct(
        private readonly Database $db,
        private readonly DeviceRepository $devices,
        private readonly BackupRepos $repos,
        private readonly BackupSecrets $secrets,
        private readonly DeviceBrowse $browse,
        private readonly DbCredentials $dbCredentials,
        private readonly DbInventory $dbInventory,
        private readonly MetricsStore $metrics,
        private readonly LoggerInterface $log,
        private readonly OpsDetails $opsDetails,
        private readonly Connectivity $connectivity,
        private readonly Notifier $notifier,
        private readonly Modules $modules,
    ) {
    }

    /**
     * Module, die der Agent für das Konto ausführt: aktive Module der Instanz, soweit das Konto das jeweilige Recht hat
     * (backup.view, dashboard.view, photos.use, drive.use). So hält sich der Agent ohne eigene Rechtelogik daran.
     *
     * @return list<string>
     */
    private function agentModules(\Polder\Access\Access $acc): array
    {
        $need = [Modules::BACKUP => Permissions::BACKUP_VIEW, Modules::DASHBOARD => Permissions::DASHBOARD_VIEW,
            Modules::PHOTOS => Permissions::PHOTOS_USE, Modules::DRIVE => Permissions::DRIVE_USE];
        return array_values(array_filter($this->modules->enabled(), static fn (string $m): bool => isset($need[$m]) && $acc->can($need[$m])));
    }

    public function config(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        $device = AgentMiddleware::device($request);
        $repo = $this->repos->forDevice((string) $device['id']);
        $secret = $this->secrets->forAgent($ctx->userId, $repo);
        $presented = DevicePresenter::agent($device);
        // Ältere Agents kennen nur databaseDumps (bool): zusätzlich liefern (= databases.enabled)
        $settings = $presented['settings'];
        $settings['databaseDumps'] = ($settings['databases']['enabled'] ?? false) === true;
        // Erste Sicherung erst nach Bestätigung: solange die Einstellungen nicht bestätigt sind, gilt für den Agent
        // „pausiert“ – so starten auch ältere Agents (ohne backupConfirmed) keine geplanten Backups
        $confirmed = $device['backup_confirmed_at'] !== null;
        if (!$confirmed) {
            $settings['paused'] = true;
        }
        // Rechte und Limits des Kontos (docs/API.md „Agent“): erlaubte Funktionen und Höchstgeschwindigkeit des Uploads.
        // Der Server setzt das ebenfalls durch (Backup-Zugriff, Datei-Sync, Speicher-Limit); der Agent soll gar nicht erst
        // versuchen, was ihm nicht erlaubt ist.
        $acc = AuthMiddleware::access($request);
        $allowed = [
            'backup' => $acc->can(Permissions::BACKUP_VIEW),
            'metrics' => $acc->can(Permissions::DASHBOARD_METRICS),
            'ops' => $acc->opsParts() !== [],
            'opsParts' => $acc->opsParts(),
            'sync' => $acc->can(Permissions::DRIVE_USE),
            'proxyJobs' => $acc->can(Permissions::PHOTOS_USE) || $acc->can(Permissions::DRIVE_USE),
        ];
        $maxUpload = $acc->limit(Limits::UPLOAD_KBPS);
        if ($maxUpload !== null) {
            // 0 = unbegrenzt: das Limit des Kontos setzt dann die Grenze, sonst gilt der kleinere Wert
            $own = (int) ($settings['uploadLimitKBps'] ?? 0);
            $settings['uploadLimitKBps'] = $own === 0 ? $maxUpload : min($own, $maxUpload);
        }
        return Json::write($response, [
            'device' => $presented,
            'settings' => $settings,
            'backupConfirmed' => $confirmed,
            'allowed' => $allowed,
            'limits' => ['uploadKbps' => $maxUpload, 'retentionDays' => $acc->limit(Limits::RETENTION_DAYS)],
            'settingsVersion' => $presented['settingsVersion'],
            // aktive Module der Instanz: backup aus = keine Sicherungen planen, dashboard aus = keine Messwerte/Betriebsdaten
            // senden, drive aus = kein Datei-Sync, photos+drive aus = keine 360°-Aufträge (fehlt bei älteren Servern = alle)
            'modules' => $this->agentModules($acc),
            'secretVersion' => $secret['version'],
            'repo' => $repo === null ? null : $this->repos->present($repo, (string) $device['id']),
            'resticPassword' => $secret['password'],
            'defaults' => ['excludes' => DeviceSettings::builtinExcludes()],
            // Datenbanken: manuell hinterlegte Zugangsdaten und letzte Dumps mit Inhalt (contentEveryDays)
            'dbCredentials' => $this->dbCredentials->forAgent((string) $device['id']),
            'lastContentDump' => $this->dbInventory->lastContentDump((string) $device['id']),
        ]);
    }

    /** Repository des Geräts anlegen (falls nötig) – auf der Box mit dem meisten Platz. */
    public function repo(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        $device = AgentMiddleware::device($request);
        $repo = $this->repos->ensureForDevice($ctx->userId, (string) $device['id']);
        return Json::write($response, $this->repos->present($repo, (string) $device['id']));
    }

    public function repoInitialized(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        $device = AgentMiddleware::device($request);
        $repo = $this->repos->forDevice((string) $device['id']) ?? throw ApiException::notFound();
        $status = $this->secrets->status($ctx->userId);
        if ($status['pending'] && $repo['initialized_at'] === null) {
            // Während eines Passwortwechsels bekommt ein Agent für ein noch leeres Repository schon das neue
            // Passwort (BackupSecrets::agentVersion) und legt es damit an. Ohne Vermerk fiele er nach dem init bis
            // zum Ende des Wechsels aufs alte zurück (wrong password). Der Wechseljob prüft das ohnehin nach.
            $this->db->exec(
                'UPDATE backup_repos SET password_version = ? WHERE id = ? AND initialized_at IS NULL',
                [$status['version'] + 1, $repo['id']],
            );
        }
        $this->repos->markInitialized((string) $repo['id']);
        return Json::noContent($response);
    }

    public function heartbeat(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        $device = AgentMiddleware::device($request);
        $in = Input::json($request);
        $status = self::status($in);
        $agentVersion = $in->string('agentVersion', false, 50);
        $osVersion = $in->string('osVersion', false, 200);
        // lokal festgelegte Geräteart (optional): übernommen wird nur „server“ (siehe DeviceRepository::downgradeToServer)
        $kind = $in->enum('deviceKind', ['desktop', 'server']);
        $in->validate();
        $deviceId = (string) $device['id'];
        if ($kind === 'server' && $device['kind'] === 'desktop' && $this->devices->downgradeToServer($deviceId)) {
            $this->log->info('Geräteart vom Agent auf „server“ umgestellt', ['device' => $deviceId]);
        }
        $metrics = MetricsInput::normalize($in->raw('metrics'));
        $conn = ConnectivityInput::normalize($in->raw('connectivity'), time());
        // ältere Agents ohne „connectivity“: Startzeit des Rechners aus der gemeldeten Laufzeit
        if (($conn['bootTime'] ?? null) === null && is_int($metrics['uptimeSeconds'] ?? null)) {
            $conn = ($conn ?? ['agentStartedAt' => null, 'failures' => null]) + ['bootTime' => null];
            $conn['bootTime'] = Time::fromUnix(time() - $metrics['uptimeSeconds']);
        }
        $hb = $this->devices->heartbeat($deviceId, $status, $agentVersion, $osVersion, $conn);
        $settingsVersion = $hb['settingsVersion'] ?? 0;
        if ($hb !== null) {
            try {
                // Verfügbarkeit: Lücke seit dem vorigen Heartbeat → Ausfall (nur Server)
                $this->connectivity->onHeartbeat($deviceId, $hb);
            } catch (\Throwable $e) {
                $this->log->warning('Ausfall des Geräts nicht gespeichert', ['device' => $deviceId, 'error' => $e->getMessage()]);
            }
        }
        // Dashboard abgeschaltet: Messwerte und Betriebsdaten werden nicht gespeichert (und lösen keine Alarme aus)
        $modules = $this->agentModules(AuthMiddleware::access($request));
        if (in_array(Modules::DASHBOARD, $modules, true)) {
            $this->recordMetrics($deviceId, (string) $device['name'], $ctx->userId, $metrics, $in->raw('ops'));
        }
        $repo = $this->repos->forDevice($deviceId);
        $browseRequests = $this->browse->takeForAgent($deviceId);
        return Json::write($response, [
            'settingsVersion' => $settingsVersion,
            'secretVersion' => BackupSecrets::agentVersion($this->secrets->status($ctx->userId), $repo),
            'commands' => $this->devices->takeCommands($deviceId),
            'serverTime' => gmdate('Y-m-d\TH:i:s\Z'),
            'modules' => $modules,
            // Ordnerauswahl: offene Anfragen; solange im Web geblättert wird, im Sekundentakt nachfragen
            'nextHeartbeatSeconds' => $browseRequests !== [] || $this->browse->active($deviceId)
                ? DeviceBrowse::HEARTBEAT_ACTIVE : DeviceBrowse::HEARTBEAT_IDLE,
            'browseRequests' => $browseRequests,
        ]);
    }

    /**
     * Messwerte fürs Dashboard (optional, nachsichtig geprüft): unplausible Werte fallen weg, ein Fehler beim
     * Speichern darf den Heartbeat nicht scheitern lassen.
     */
    /** @param array<string, mixed>|null $metrics normalisiert (MetricsInput) */
    private function recordMetrics(string $deviceId, string $deviceName, int $userId, ?array $metrics, mixed $rawOps): void
    {
        // Betriebsdaten (Dienste, TLS, Updates, Neustart): nur bei Änderung bzw. alle paar Minuten gemeldet
        $ops = OpsInput::normalize($rawOps);
        try {
            // Detail-Listen (ops.details: Zertifikate, Updates, Units, 5xx, Fehlerprotokolle), nur bei Änderung bzw.
            // alle 30 min gemeldet; fehlen sie, bleibt der letzte Stand. Ebenso software (installierte Software) und
            // runtime (Dienste, Timer, Ports, Container) mit eigenem Takt
            $details = $ops === null || !is_array($rawOps) ? null : OpsDetailsInput::normalize($rawOps['details'] ?? null);
            $software = $ops === null || !is_array($rawOps) ? null : OpsPartsInput::software($rawOps['software'] ?? null);
            $runtime = $ops === null || !is_array($rawOps) ? null : OpsPartsInput::runtime($rawOps['runtime'] ?? null);
            if ($metrics !== null) {
                $this->metrics->recordHeartbeat($deviceId, $userId, $metrics);
            }
            if ($ops !== null) {
                $this->metrics->recordOps($deviceId, $ops);
                $this->storageAlarm($deviceId, $deviceName, $ops['storage'] ?? null);
            }
            if ($details !== null) {
                $this->opsDetails->record($deviceId, $details);
            }
            if ($software !== null) {
                $this->opsDetails->recordPart($deviceId, 'software', $software);
            }
            if ($runtime !== null) {
                $this->opsDetails->recordPart($deviceId, 'runtime', $runtime);
            }
        } catch (\Throwable $e) {
            $this->log->warning('Messwerte des Geräts nicht gespeichert', ['device' => $deviceId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Alarm über den bestehenden Weg (Notifier, entprellt je Gerät und Array/Platte): degradiertes RAID bzw. SMART-Fehler.
     * Im Text nur Server, Array bzw. Datenträger – keine weiteren Betriebsdetails.
     *
     * @param array{raidDegraded: list<string>, smartFailing: list<string>}|null $storage
     */
    private function storageAlarm(string $deviceId, string $name, ?array $storage): void
    {
        foreach ($storage['raidDegraded'] ?? [] as $md) {
            $this->notifier->send(Notifier::CRITICAL, Translator::m('notify.raid_degraded.title', ['md' => $md]), Translator::m('notify.raid_degraded.body', ['name' => $name, 'md' => $md]), "raid-degraded:$deviceId:$md", 6 * 3600);
        }
        foreach ($storage['smartFailing'] ?? [] as $dev) {
            $this->notifier->send(Notifier::WARNING, Translator::m('notify.smart_failing.title', ['dev' => $dev]), Translator::m('notify.smart_failing.body', ['name' => $name, 'dev' => $dev]), "smart-failing:$deviceId:$dev", 24 * 3600);
        }
    }

    /** @param array<string, string> $args */
    public function commandDone(Request $request, Response $response, array $args): Response
    {
        $device = AgentMiddleware::device($request);
        if (!$this->devices->completeCommand((string) $device['id'], Input::uuidArg($args['id'] ?? null))) {
            throw ApiException::notFound();
        }
        return Json::noContent($response);
    }

    /**
     * Lauf anmelden. Solange die Backup-Einstellungen nicht bestätigt sind (neuer Server), nur manuelle Läufe
     * (trigger=manual, polder-agent backup am Gerät); sonst – auch bei älteren Agents ohne trigger – 409
     * backup_not_confirmed. „Jetzt sichern“ im Web bestätigt vorher (DeviceController::command).
     */
    public function startRun(Request $request, Response $response): Response
    {
        $device = AgentMiddleware::device($request);
        $in = Input::json($request);
        $in->enum('kind', ['backup']);
        $trigger = $in->enum('trigger', ['manual', 'schedule']);
        $in->validate();
        $deviceId = (string) $device['id'];
        if ($device['backup_confirmed_at'] === null && $trigger !== 'manual') {
            throw new ApiException(409, 'backup_not_confirmed', self::NOT_CONFIRMED);
        }
        $id = $this->db->transaction(function (Database $db) use ($deviceId): string {
            // Ein Gerät hat höchstens einen laufenden Lauf: ältere (Agent abgestürzt/neu gestartet) beenden
            $db->exec(
                "UPDATE backup_runs SET status = 'error', finished_at = now(), error = 'Lauf abgebrochen (neuer Lauf gestartet)'
                 WHERE device_id = ? AND status = 'running'",
                [$deviceId],
            );
            return (string) $db->value(
                "INSERT INTO backup_runs (device_id, repo_id) VALUES (?, (SELECT id FROM backup_repos WHERE device_id = ? AND state = 'active'))
                 RETURNING id",
                [$deviceId, $deviceId],
            );
        });
        return Json::write($response, ['id' => $id], 201);
    }

    /** @param array<string, string> $args */
    public function updateRun(Request $request, Response $response, array $args): Response
    {
        $device = AgentMiddleware::device($request);
        $runId = Input::uuidArg($args['id'] ?? null);
        $in = Input::json($request);
        $status = $in->enum('status', ['running', 'success', 'warning', 'error', 'cancelled'], true);
        $snapshotId = $in->string('snapshotId', false, 64, '/^[0-9a-f]{64}$/');
        $error = $in->string('error', false, 4000);
        $summary = null;
        if ($in->has('summary') && $in->raw('summary') !== null) {
            $summary = $in->raw('summary');
            if (!is_array($summary) || ($summary !== [] && array_is_list($summary))) {
                $in->addError('summary', 'err.object_expected');
            } elseif (strlen(json_encode($summary, JSON_THROW_ON_ERROR)) > self::MAX_SUMMARY_BYTES) {
                $in->addError('summary', 'err.too_large');
            }
        }
        $in->validate();
        $run = $this->db->one('SELECT * FROM backup_runs WHERE id = ? AND device_id = ?', [$runId, $device['id']]) ?? throw ApiException::notFound();
        if ($run['status'] !== 'running') {
            if ($run['status'] === $status) {
                return Json::noContent($response); // Wiederholung derselben Meldung
            }
            throw ApiException::conflict('err.run_has_already_finished');
        }
        $final = $status !== 'running';
        $this->db->exec(
            'UPDATE backup_runs SET status = ?, snapshot_id = coalesce(?, snapshot_id), summary = coalesce(?::jsonb, summary),
                    error = coalesce(?, error), finished_at = CASE WHEN ? THEN now() ELSE finished_at END
             WHERE id = ?',
            [$status, $snapshotId, is_array($summary) ? ($summary === [] ? new \stdClass() : $summary) : null, $error, $final, $runId],
        );
        if ($status === 'success' || $status === 'warning') {
            $this->db->exec('UPDATE devices SET overdue_notified_at = NULL WHERE id = ?', [$device['id']]);
            if (is_array($summary)) {
                // Tabellen mit Inhalt aus summary.databases (contentEveryDays wertet der Agent aus)
                $this->dbInventory->recordContentDumps((string) $device['id'], $summary, (string) $run['started_at']);
            }
        }
        if ($final && $run['repo_id'] !== null) {
            $this->repos->enqueueRefresh((string) $run['repo_id']);
        }
        return Json::noContent($response);
    }

    /**
     * Gemeldeten Zustand prüfen: state (Pflicht), progress (Zahlen, optional), message.
     *
     * @return array<string, mixed>
     */
    private static function status(Input $in): array
    {
        $s = $in->object('status', true);
        $state = $s->enum('state', ['idle', 'backing_up', 'syncing', 'restoring', 'error'], true);
        $message = $s->string('message', false, 500);
        $progress = null;
        if ($s->raw('progress') !== null) {
            $p = $s->object('progress');
            $progress = [
                'percent' => $p->float('percent', 0, 100),
                'filesDone' => $p->int('filesDone', false, 0),
                'totalFiles' => $p->int('totalFiles', false, 0),
                'bytesDone' => $p->int('bytesDone', false, 0),
                'totalBytes' => $p->int('totalBytes', false, 0),
                'currentFile' => $p->string('currentFile', false, 1000),
                'etaSeconds' => $p->int('etaSeconds', false, 0),
            ];
            $s->merge('progress', $p);
        }
        $in->merge('status', $s);
        return ['state' => $state ?? 'idle', 'progress' => $progress, 'message' => $message, 'reportedAt' => Time::fromUnix(time())];
    }
}
