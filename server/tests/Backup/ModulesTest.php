<?php

declare(strict_types=1);

namespace Polder\Tests\Backup;

use Polder\Cli\Commands\ModulesCommand;
use Polder\Cli\Output;
use Polder\Jobs\JobQueue;
use Polder\Maintenance\Scheduler;
use Polder\Modules\Modules;
use Polder\Setup\InstanceSettings;

/**
 * Wählbare Module: Auswahl und Standard, Sperre der API-Routen (404 module_disabled), Agent-Konfiguration,
 * Scheduler und Worker-Jobs, Startseite mit Fallback, Einrichtung, Kommandozeile.
 */
final class ModulesTest extends BackupTestCase
{
    private int $admin;
    private string $adminToken;
    private int $user;
    private string $userToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->createUser('active', 'admin@example.org', true);
        $this->adminToken = $this->login($this->admin);
        $this->user = $this->createUser('active', 'user@example.org');
        $this->userToken = $this->login($this->user);
    }

    /** @param list<string> $modules */
    private function setModules(array $modules): void
    {
        $res = $this->request('PATCH', '/admin/settings', ['settings' => ['MODULES' => $modules]], [], $this->adminToken);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
    }

    /** @param array<string, mixed> $settings */
    private function patchSettings(array $settings): void
    {
        $res = $this->request('PATCH', '/admin/settings', ['settings' => $settings], [], $this->adminToken);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
    }

    /** Wahl der Startseite per Recht startpage.choose (Überschreibung des Kontos) erlauben bzw. verbieten. */
    private function startChoice(bool $allowed): void
    {
        $res = $this->request('PATCH', '/admin/users/' . $this->user . '/access', ['permissions' => ['startpage.choose' => $allowed ? null : false]], [], $this->adminToken);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
    }

    private function assertDisabled(string $method, string $path, string $module, ?string $token = null, mixed $body = null): void
    {
        $res = $this->request($method, $path, $body, [], $token ?? $this->userToken);
        $this->assertError($res, 404, 'module_disabled');
        self::assertSame($module, $this->json($res)['error']['module'] ?? null, $path);
    }

    private function assertReachable(string $method, string $path, ?string $token = null, mixed $body = null): void
    {
        $res = $this->request($method, $path, $body, [], $token ?? $this->userToken);
        self::assertNotSame('module_disabled', $this->json($res)['error']['code'] ?? null, "$method $path: " . $res->getBody());
    }

    public function testAllModulesAreActiveByDefault(): void
    {
        $cfg = $this->json($this->request('GET', '/auth/config'));
        self::assertSame(['backup', 'dashboard', 'photos', 'drive'], $cfg['modules']);
        $me = $this->json($this->request('GET', '/me', null, [], $this->userToken));
        self::assertSame(['backup', 'dashboard', 'photos', 'drive'], $me['modules']);
        self::assertSame(['devices', 'backups', 'dashboard', 'photos', 'drive'], $me['areas']);
        self::assertSame('devices', $me['startPage']);
        self::assertTrue($me['userMayChooseStartPage']);
        $adm = $this->json($this->request('GET', '/admin/modules', null, [], $this->adminToken));
        self::assertCount(4, $adm['modules']);
        self::assertSame(['backup', 'dashboard', 'photos', 'drive'], array_column($adm['modules'], 'id'));
        $this->assertError($this->request('GET', '/admin/modules', null, [], $this->userToken), 404, 'not_found');
    }

    public function testSettingValidationAndOrder(): void
    {
        foreach ([[], '', 'unbekannt', ['photos', 'xyz'], 'devices'] as $bad) {
            $res = $this->request('PATCH', '/admin/settings', ['settings' => ['MODULES' => $bad]], [], $this->adminToken);
            $this->assertError($res, 422, 'validation_failed');
            self::assertArrayHasKey('MODULES', $this->json($res)['error']['fields']);
        }
        $this->setModules(['drive', 'Photos', 'photos']);
        $cfg = $this->json($this->request('GET', '/auth/config'));
        self::assertSame(['photos', 'drive'], $cfg['modules']);
        $this->patchSettings(['MODULES' => 'backup, drive']);
        self::assertSame(['backup', 'drive'], $this->json($this->request('GET', '/auth/config'))['modules']);
        // null entfernt die Auswahl: wieder alle
        $this->patchSettings(['MODULES' => null]);
        self::assertCount(4, $this->json($this->request('GET', '/auth/config'))['modules']);
    }

    public function testPhotosDisabledBlocksPhotoRoutesOnly(): void
    {
        $this->setModules(['backup', 'dashboard', 'drive']);
        $uuid = '11111111-1111-4111-8111-111111111111';
        foreach ([['GET', '/media'], ['POST', '/media/check'], ['GET', "/media/$uuid"], ['GET', "/media/$uuid/original"], ['POST', '/uploads'],
            ['GET', '/albums'], ['GET', '/people'], ['GET', '/sync/state'], ['GET', '/sync/changes'], ['GET', '/source-rules'],
            ['POST', '/trash/empty'], ['GET', '/packs']] as [$m, $p]) {
            $this->assertDisabled($m, $p, 'photos', null, $m === 'GET' ? null : []);
        }
        // Drive, Konto, Verwaltung und Geräte laufen weiter
        $this->assertReachable('GET', '/files/folders/root/children');
        self::assertSame(200, $this->request('GET', '/files/folders/root/children', null, [], $this->userToken)->getStatusCode());
        self::assertSame(200, $this->request('GET', '/me', null, [], $this->userToken)->getStatusCode());
        self::assertSame(200, $this->request('GET', '/devices', null, [], $this->userToken)->getStatusCode());
        self::assertSame(200, $this->request('GET', '/admin/settings', null, [], $this->adminToken)->getStatusCode());
        // wieder einschalten: die Routen sind zurück
        $this->setModules(['backup', 'dashboard', 'photos', 'drive']);
        self::assertSame(200, $this->request('GET', '/albums', null, [], $this->userToken)->getStatusCode());
    }

    public function testDriveDisabledBlocksFilesSharesAndWorkspaces(): void
    {
        $this->setModules(['photos']);
        $uuid = '11111111-1111-4111-8111-111111111111';
        foreach ([['GET', '/files/folders/root/children'], ['GET', "/files/nodes/$uuid"], ['GET', '/files/usage'], ['GET', '/files/changes'], ['POST', '/files/uploads'],
            ['GET', '/invitations'], ['GET', '/workspaces'], ['POST', '/workspaces'], ['GET', "/workspaces/$uuid"], ['PATCH', "/workspace-links/$uuid"],
            ['GET', '/public/workspace'], ['POST', '/public/workspace/unlock']] as [$m, $p]) {
            $this->assertDisabled($m, $p, 'drive', null, $m === 'GET' ? null : []);
        }
        self::assertSame(200, $this->request('GET', '/albums', null, [], $this->userToken)->getStatusCode());
    }

    public function testDevicesBaseNeedsBackupOrDashboard(): void
    {
        $agent = $this->pairAgent($this->userToken);
        $id = $agent['device'];
        // nur Dashboard: Geräte laufen, Backups gesperrt
        $this->setModules(['dashboard', 'photos', 'drive']);
        self::assertSame(200, $this->request('GET', '/devices', null, [], $this->userToken)->getStatusCode());
        self::assertSame(200, $this->request('GET', "/devices/$id", null, [], $this->userToken)->getStatusCode());
        foreach ([['GET', "/devices/$id/snapshots"], ['GET', "/devices/$id/versions"], ['POST', "/devices/$id/browse"], ['GET', "/devices/$id/databases"],
            ['GET', "/devices/$id/database-dumps"], ['GET', "/devices/$id/runs"], ['POST', "/devices/$id/confirm-backup"], ['GET', '/backup/password'],
            ['POST', '/backup/unlock'], ['POST', '/agent/repo'], ['POST', '/agent/runs'], ['PUT', '/agent/databases']] as [$m, $p]) {
            $this->assertDisabled($m, $p, 'backup', str_starts_with($p, '/agent') ? $agent['token'] : null, $m === 'GET' ? null : []);
        }
        self::assertSame(200, $this->request('GET', "/devices/$id/ops", null, [], $this->userToken)->getStatusCode());
        // nur Backups: Dashboard gesperrt
        $this->setModules(['backup']);
        foreach ([['GET', '/dashboard'], ['GET', '/dashboard/series'], ['GET', '/dashboard/displays'], ['GET', "/devices/$id/ops"], ['GET', '/display/dashboard']] as [$m, $p]) {
            $this->assertDisabled($m, $p, 'dashboard');
        }
        self::assertSame(200, $this->request('GET', '/devices', null, [], $this->userToken)->getStatusCode());
        // weder Backups noch Dashboard: auch die Geräte-Basis und der Agent sind gesperrt
        $this->setModules(['photos']);
        $this->assertDisabled('GET', '/devices', 'devices');
        $this->assertDisabled('POST', '/devices/pair', 'devices', null, []);
        $this->assertDisabled('GET', '/agent/config', 'devices', $agent['token']);
        $this->assertDisabled('POST', '/agent/heartbeat', 'devices', $agent['token'], []);
    }

    public function testProxyJobsNeedPhotosOrDrive(): void
    {
        $agent = $this->pairAgent($this->userToken);
        $this->setModules(['backup', 'dashboard']);
        $this->assertDisabled('GET', '/devices/self/proxy-jobs', 'photos', $agent['token']);
        $this->setModules(['backup', 'drive']);
        $this->assertReachable('GET', '/devices/self/proxy-jobs', $agent['token']);
    }

    public function testResticAuthDeniesWithoutBackupModule(): void
    {
        $this->setModules(['photos']);
        $res = $this->request('GET', '/internal/restic-auth', null, ['X-Original-URI' => '/restic/x/', 'X-Original-Method' => 'GET']);
        self::assertSame(403, $res->getStatusCode());
        self::assertSame('', (string) $res->getBody());
    }

    public function testAgentConfigAndHeartbeatCarryModules(): void
    {
        $agent = $this->pairAgent($this->userToken, 'Server-1', 'server');
        $cfg = $this->json($this->request('GET', '/agent/config', null, [], $agent['token']));
        self::assertSame(['backup', 'dashboard', 'photos', 'drive'], $cfg['modules']);
        $this->setModules(['dashboard', 'drive']);
        $cfg = $this->json($this->request('GET', '/agent/config', null, [], $agent['token']));
        self::assertSame(['dashboard', 'drive'], $cfg['modules']);
        $hb = $this->json($this->request('POST', '/agent/heartbeat', $this->heartbeatBody(), [], $agent['token']));
        self::assertSame(['dashboard', 'drive'], $hb['modules']);
        // Agent-Tokens dürfen keine Module ändern
        $this->assertError($this->request('PATCH', '/admin/settings', ['settings' => ['MODULES' => ['backup']]], [], $agent['token']), 403, 'forbidden');
    }

    /** @return array<string, mixed> */
    private function heartbeatBody(): array
    {
        return ['status' => ['state' => 'idle', 'progress' => null, 'message' => null], 'agentVersion' => '1.1.0', 'osVersion' => 'Debian 13',
            'metrics' => [
                'sampledAt' => gmdate('Y-m-d\TH:i:s\Z'), 'intervalSeconds' => 20,
                'cpu' => ['percent' => 10.0, 'max' => 20.0, 'cores' => 2], 'load' => [0.4, 0.3, 0.2],
                'memory' => ['totalBytes' => 4_000_000_000, 'usedBytes' => 2_000_000_000, 'maxUsedBytes' => 3_000_000_000, 'swapTotalBytes' => 0, 'swapUsedBytes' => 0],
                'filesystems' => [],
            ]];
    }

    public function testHeartbeatStoresMetricsOnlyWithDashboardModule(): void
    {
        $agent = $this->pairAgent($this->userToken, 'Server-1', 'server');
        $this->setModules(['backup', 'photos']);
        self::assertSame(200, $this->request('POST', '/agent/heartbeat', $this->heartbeatBody(), [], $agent['token'])->getStatusCode());
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM device_metrics_latest'), 'Dashboard aus: keine Messwerte');
        $this->setModules(['backup', 'dashboard']);
        self::assertSame(200, $this->request('POST', '/agent/heartbeat', $this->heartbeatBody(), [], $agent['token'])->getStatusCode());
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM device_metrics_latest'));
    }

    public function testDisablingKeepsData(): void
    {
        $agent = $this->pairAgent($this->userToken);
        $this->db->exec("INSERT INTO file_nodes (owner_id, name, kind) VALUES (?, 'Ordner', 'folder')", [$this->user]);
        $before = [(int) $this->db->value('SELECT count(*) FROM devices'), (int) $this->db->value('SELECT count(*) FROM file_nodes')];
        $this->setModules(['photos']);
        self::assertSame($before, [(int) $this->db->value('SELECT count(*) FROM devices'), (int) $this->db->value('SELECT count(*) FROM file_nodes')]);
        $this->setModules(['backup', 'dashboard', 'photos', 'drive']);
        $list = $this->json($this->request('GET', '/devices', null, [], $this->userToken));
        self::assertContains($agent['device'], array_column($list['devices'], 'id'));
        $children = $this->json($this->request('GET', '/files/folders/root/children', null, [], $this->userToken));
        self::assertStringContainsString('Ordner', json_encode($children, JSON_THROW_ON_ERROR));
        self::assertNotSame('', $agent['device']);
    }

    // --- Scheduler und Worker ---------------------------------------------------------------------------

    public function testSchedulerSkipsTasksOfDisabledModulesAndCatchesUpLater(): void
    {
        $now = new \DateTimeImmutable('2026-10-01T04:10:00Z');
        $this->setModules(['drive']);
        $planned = $this->c->get(Scheduler::class)->tick($now);
        // immer: Überwachung, Wartung, Speicher; Drive: Dateien
        self::assertContains('monitor.check', $planned);
        self::assertContains('maintenance.cleanup', $planned);
        self::assertContains('files.cleanup', $planned);
        foreach (['backup.schedule', 'metrics.rollup', 'domains.check', 'packs.compact', 'previews.cleanup', 'trash.purge'] as $off) {
            self::assertNotContains($off, $planned, $off);
            self::assertNull($this->db->value("SELECT 1 FROM system_state WHERE key = ?", ['schedule:' . $off]), "$off darf nicht als gelaufen gelten");
        }
        $this->setModules(['backup', 'dashboard', 'photos', 'drive']);
        $planned = $this->c->get(Scheduler::class)->tick($now->modify('+5 minutes'));
        foreach (['backup.schedule', 'metrics.rollup', 'domains.check', 'packs.compact', 'previews.cleanup', 'trash.purge'] as $on) {
            self::assertContains($on, $planned, "$on holt das Verpasste nach");
        }
        self::assertNotContains('files.cleanup', $planned, 'schon gelaufen');
    }

    public function testEveryScheduledTaskThatBelongsToAModuleIsMapped(): void
    {
        $expected = [
            'backup.schedule' => ['backup'], 'metrics.rollup' => ['dashboard'], 'domains.check' => ['dashboard'],
            'packs.compact' => ['photos'], 'previews.cleanup' => ['photos'], 'trash.purge' => ['photos'],
            'files.cleanup' => ['drive'], 'files.preview_backfill' => ['drive'], 'files.lrv_backfill' => ['drive'],
        ];
        foreach ($expected as $type => $mods) {
            self::assertSame($mods, Modules::JOBS[$type] ?? null, $type);
            self::assertArrayHasKey($type, Scheduler::TASKS);
        }
        foreach (['monitor.check', 'maintenance.cleanup', 'storage.scrub'] as $core) {
            self::assertArrayNotHasKey($core, Modules::JOBS, "$core läuft immer");
        }
        // jeder gemappte Jobtyp hat einen Handler bzw. ist ein geplanter Inline-Task
        $handlers = require dirname(__DIR__, 2) . '/config/jobs.php';
        foreach (array_keys(Modules::JOBS) as $type) {
            self::assertTrue(isset($handlers[$type]) || isset(Scheduler::TASKS[$type]), "Unbekannter Jobtyp $type");
        }
    }

    public function testWorkerLeavesJobsOfDisabledModulesQueued(): void
    {
        $q = $this->c->get(JobQueue::class);
        $backupJob = (int) $q->enqueue('backup', 'backup.check', ['repoId' => 'x'], 'k1');
        $driveJob = (int) $q->enqueue('maintenance', 'files.cleanup', [], 'k2');
        $storeJob = (int) $q->enqueue('storage', 'storage.store', ['blob_id' => 'x'], 'k3');
        $this->setModules(['photos']);
        $blocked = $this->c->get(Modules::class)->blockedJobTypes();
        self::assertContains('backup.check', $blocked);
        self::assertContains('files.cleanup', $blocked);
        self::assertNotContains('storage.store', $blocked);
        self::assertNull($q->reserve('backup', 'w1', $blocked), 'Backup-Queue nimmt nichts an');
        self::assertNull($q->reserve('maintenance', 'w1', $blocked));
        self::assertSame($storeJob, $q->reserve('storage', 'w1', $blocked)['id'] ?? null, 'Speicher-Jobs laufen immer');
        self::assertSame(0, (int) $this->db->value('SELECT attempts FROM jobs WHERE id = ?', [$backupJob]), 'kein Versuch verbraucht');
        self::assertSame('queued', $this->db->value('SELECT state FROM jobs WHERE id = ?', [$driveJob]));
        // wieder einschalten: die Jobs laufen
        $this->setModules(['backup', 'dashboard', 'photos', 'drive']);
        self::assertSame([], $this->c->get(Modules::class)->blockedJobTypes());
        self::assertSame($backupJob, $q->reserve('backup', 'w1', [])['id'] ?? null);
    }

    public function testWorkerRunnerUsesModuleSetting(): void
    {
        $q = $this->c->get(JobQueue::class);
        $stop = new \Polder\Jobs\StopSignal();
        $ran = new \ArrayObject();
        $handler = new class ($stop, $ran) implements \Polder\Jobs\JobHandler {
            /** @param \ArrayObject<int, string> $ran */
            public function __construct(private readonly \Polder\Jobs\StopSignal $stop, private readonly \ArrayObject $ran)
            {
            }

            public function handle(array $payload): void
            {
                $this->ran[] = (string) ($payload['n'] ?? '');
                $this->stop->request();
            }
        };
        $this->c->set(get_class($handler), $handler);
        $q->enqueue('backup', 'backup.check', ['n' => 'backup'], 'w-a');
        $q->enqueue('backup', 'storage.store', ['n' => 'store'], 'w-b', 0, 200);
        $this->setModules(['photos']);
        $runner = new \Polder\Jobs\WorkerRunner($this->db, $q, $this->c, new \Psr\Log\NullLogger(), $this->notifier,
            ['backup.check' => get_class($handler), 'storage.store' => get_class($handler)], $stop);
        $runner->run('backup', 5, \Polder\Jobs\WorkerRunner::MAX_MEMORY_MB, 0);
        self::assertSame(['store'], $ran->getArrayCopy(), 'nur der Job ohne Modul läuft');
        self::assertSame('queued', $this->db->value("SELECT state FROM jobs WHERE unique_key = 'w-a'"));
    }

    // --- Startseite -------------------------------------------------------------------------------------

    public function testStartPageDefaultsUserChoiceAndFallback(): void
    {
        $me = fn (string $t): array => $this->json($this->request('GET', '/me', null, [], $t));
        self::assertSame('devices', $me($this->userToken)['startPage']);

        // Administrator legt die Standard-Startseite fest
        $this->patchSettings(['START_PAGE' => 'photos']);
        self::assertSame('photos', $me($this->userToken)['startPage']);
        self::assertNull($me($this->userToken)['ownStartPage']);

        // Nutzer wählt selbst
        $res = $this->request('PATCH', '/me', ['startPage' => 'drive'], [], $this->userToken);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame('drive', $this->json($res)['startPage']);
        self::assertSame('drive', $me($this->userToken)['ownStartPage']);
        self::assertSame('photos', $me($this->adminToken)['startPage'], 'andere Konten behalten den Standard');

        // Ungültig: unbekannter Bereich, Typ
        $this->assertError($this->request('PATCH', '/me', ['startPage' => 'nirgends'], [], $this->userToken), 422, 'validation_failed');
        $this->assertError($this->request('PATCH', '/me', ['startPage' => 5], [], $this->userToken), 422, 'validation_failed');

        // Drive aus: Fallback auf den Standard des Administrators; die Wahl bleibt gespeichert
        $this->setModules(['backup', 'dashboard', 'photos']);
        $m = $me($this->userToken);
        self::assertSame('photos', $m['startPage']);
        self::assertSame('drive', $m['ownStartPage']);
        self::assertNotContains('drive', $m['areas']);
        // Standard der Instanz ebenfalls abgeschaltet: erster aktiver Bereich
        $this->setModules(['backup', 'drive']);
        self::assertSame('drive', $me($this->userToken)['startPage'], 'eigene Wahl gilt wieder');
        $this->request('PATCH', '/me', ['startPage' => null], [], $this->userToken);
        self::assertSame('devices', $me($this->userToken)['startPage']);
        $this->setModules(['drive']);
        self::assertSame('drive', $me($this->userToken)['startPage'], 'erster aktiver Bereich');
        self::assertSame(['drive'], $me($this->userToken)['areas']);
    }

    public function testStartPageChoiceCanBeLockedAndAreaMustBeActive(): void
    {
        $this->patchSettings(['START_PAGE' => 'dashboard']);
        $this->startChoice(false);
        $res = $this->request('PATCH', '/me', ['startPage' => 'photos'], [], $this->userToken);
        $this->assertError($res, 403, 'start_page_locked');
        $me = $this->json($this->request('GET', '/me', null, [], $this->userToken));
        self::assertSame('dashboard', $me['startPage']);
        self::assertFalse($me['userMayChooseStartPage']);
        // Zurücksetzen auf den Standard bleibt erlaubt
        self::assertSame(200, $this->request('PATCH', '/me', ['startPage' => null], [], $this->userToken)->getStatusCode());
        // eine zuvor getroffene Wahl gilt bei gesperrter Wahl nicht
        $this->startChoice(true);
        $this->request('PATCH', '/me', ['startPage' => 'photos'], [], $this->userToken);
        $this->startChoice(false);
        self::assertSame('dashboard', $this->json($this->request('GET', '/me', null, [], $this->userToken))['startPage']);
        // inaktiver Bereich
        $this->startChoice(true);
        $this->setModules(['backup', 'dashboard', 'drive']);
        $this->assertError($this->request('PATCH', '/me', ['startPage' => 'photos'], [], $this->userToken), 422, 'validation_failed');
        // ungültiger Wert in den Einstellungen
        $res = $this->request('PATCH', '/admin/settings', ['settings' => ['START_PAGE' => 'x']], [], $this->adminToken);
        $this->assertError($res, 422, 'validation_failed');
    }

    public function testAreasFollowModules(): void
    {
        $m = $this->c->get(Modules::class);
        $this->setModules(['dashboard']);
        self::assertSame(['devices', 'dashboard'], $m->activeAreas());
        $this->setModules(['backup']);
        self::assertSame(['devices', 'backups'], $m->activeAreas());
        $this->setModules(['photos', 'drive']);
        self::assertSame(['photos', 'drive'], $m->activeAreas());
    }

    // --- Einrichtung und Kommandozeile --------------------------------------------------------------------

    public function testSetupOverviewSuggestsModulesWithDataAndStoresChoice(): void
    {
        $setup = $this->c->get(\Polder\Setup\SetupService::class);
        // Übernahme: Administrator vorhanden, Daten nur in Drive und Geräte-Backups
        $this->db->exec("INSERT INTO file_nodes (owner_id, name, kind) VALUES (?, 'Ordner', 'folder')", [$this->user]);
        $key = $setup->newKey();
        $v = $this->request('POST', '/setup/verify', ['setupKey' => $key]);
        self::assertSame(200, $v->getStatusCode(), (string) $v->getBody());
        $mods = $this->json($v)['modules'];
        self::assertSame(['drive'], $mods['suggested']);
        self::assertCount(4, $mods['catalog']);
        $drive = array_values(array_filter($mods['catalog'], fn (array $m): bool => $m['id'] === 'drive'))[0];
        self::assertTrue($drive['hasData']);

        $bad = $this->request('POST', '/setup', ['setupKey' => $key, 'adminId' => $this->admin, 'password' => 'x', 'modules' => ['nix']]);
        $this->assertError($bad, 422, 'validation_failed');
        $empty = $this->request('POST', '/setup', ['setupKey' => $key, 'adminId' => $this->admin, 'password' => 'x', 'modules' => []]);
        $this->assertError($empty, 422, 'validation_failed');

        $this->db->exec("UPDATE users SET password_hash = ? WHERE id = ?", [\Polder\Auth\Passwords::hash('sehr-geheimes-passwort'), $this->admin]);
        $ok = $this->request('POST', '/setup', ['setupKey' => $key, 'adminId' => $this->admin, 'password' => 'sehr-geheimes-passwort', 'modules' => ['drive', 'photos']]);
        self::assertSame(201, $ok->getStatusCode(), (string) $ok->getBody());
        self::assertSame(['photos', 'drive'], $this->json($this->request('GET', '/auth/config'))['modules']);
    }

    public function testSuggestedKeepsEarlierChoice(): void
    {
        $m = $this->c->get(Modules::class);
        self::assertSame(['backup', 'dashboard', 'photos', 'drive'], $m->suggested(), 'ohne Daten: alle');
        $this->db->exec("INSERT INTO file_nodes (owner_id, name, kind) VALUES (?, 'Ordner', 'folder')", [$this->user]);
        self::assertSame(['drive'], $m->suggested());
        $this->setModules(['photos', 'drive']);
        self::assertSame(['photos', 'drive'], $m->suggested(), 'bisher aktiv hat Vorrang');
    }

    public function testCommandSetsAndShowsModules(): void
    {
        $cmd = new ModulesCommand($this->c->get(Modules::class), $this->c->get(InstanceSettings::class));
        $out = fn (): Output => new Output(fopen('php://memory', 'w+'), fopen('php://memory', 'w+'));
        self::assertSame(2, $cmd->run(['gibtsnicht'], [], $out()));
        self::assertSame(2, $cmd->run(['photos,xyz'], [], $out()));
        self::assertSame(0, $cmd->run(['drive,backup'], ['quiet' => true], $out()));
        self::assertSame(['backup', 'drive'], $this->c->get(Modules::class)->enabled());
        self::assertSame(0, $cmd->run([], ['suggest' => true], $out()));
        self::assertSame(0, $cmd->run([], [], $out()));
    }
}
