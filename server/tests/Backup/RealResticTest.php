<?php

declare(strict_types=1);

namespace Polder\Tests\Backup;

use Polder\Backup\ResticRunner;

/**
 * Integrationstest mit echtem restic (übersprungen, wenn es fehlt). Programm: POLDER_TEST_RESTIC oder „restic“ im PATH,
 * z. B. GOBIN=/tmp/bin go install github.com/restic/restic/cmd/restic@v0.18.0.
 */
final class RealResticTest extends BackupTestCase
{
    private string $restic = '';

    protected function setUp(): void
    {
        $bin = getenv('POLDER_TEST_RESTIC') ?: trim((string) shell_exec('command -v restic 2>/dev/null'));
        if ($bin === '' || !is_executable($bin)) {
            self::markTestSkipped('restic nicht installiert');
        }
        parent::setUp();
        $this->restic = $bin;
        $this->c->set(ResticRunner::class, new ResticRunner($bin, POLDER_TEST_TMP . '/restic-cache'));
    }

    /**
     * restic wie der Agent aufrufen (lokaler Pfad statt rest-server).
     *
     * @param list<string> $args
     */
    private function agentRestic(string $repoPath, string $password, array $args, ?string $cwd = null): string
    {
        $proc = proc_open(array_merge([$this->restic], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, [
            'RESTIC_REPOSITORY' => $repoPath, 'RESTIC_PASSWORD' => $password, 'RESTIC_CACHE_DIR' => POLDER_TEST_TMP . '/restic-cache',
            'HOME' => POLDER_TEST_TMP, 'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
        ]);
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        $exit = proc_close($proc);
        self::assertSame(0, $exit, $err);
        return $out;
    }

    public function testFullCycle(): void
    {
        $uid = $this->createUser();
        $user = $this->login($uid);
        $this->setBackupPassword($user, 'altes-passwort-123');
        $agent = $this->pairAgent($user, 'Linux-PC');
        $repo = $this->json($this->request('POST', '/agent/repo', null, [], $agent['token']));
        $path = self::resticDir() . '/' . $repo['id'];

        $src = POLDER_TEST_TMP . '/quelle';
        @mkdir("$src/etc/nginx", 0777, true);
        file_put_contents("$src/etc/nginx/nginx.conf", "worker_processes 1;\n");
        file_put_contents("$src/etc/hosts", "127.0.0.1 localhost\n");
        $this->agentRestic($path, 'altes-passwort-123', ['init']);
        $this->agentRestic($path, 'altes-passwort-123', ['backup', '--host', 'Linux-PC', '--tag', 'polder', 'etc'], $src);
        self::assertSame(204, $this->request('POST', '/agent/repo/initialized', null, [], $agent['token'])->getStatusCode());

        self::assertContains('backup.refresh', $this->runJobs(['backup.refresh']));
        self::assertSame(1, (int) $this->db->value('SELECT snapshot_count FROM backup_repos'));
        self::assertGreaterThan(0, (int) $this->db->value('SELECT size_bytes FROM backup_repos'));

        $unlock = ['X-Backup-Unlock' => $this->json($this->request('POST', '/backup/unlock', ['password' => 'altes-passwort-123'], [], $user))['unlockToken']];
        $snap = $this->json($this->request('GET', '/devices/' . $agent['device'] . '/snapshots', null, $unlock, $user))['snapshots'][0];
        self::assertSame('Linux-PC', $snap['hostname']);
        self::assertSame(2, $snap['summary']['filesNew']);

        // relativ angegebene Quelle (etc im Arbeitsverzeichnis) liegt im Snapshot unter /etc
        $etc = '/etc';
        $ls = $this->json($this->request('GET', '/devices/' . $agent['device'] . '/snapshots/' . $snap['shortId'] . '/ls?path=' . rawurlencode($etc), null, $unlock, $user));
        self::assertSame(['nginx', 'hosts'], array_column($ls['entries'], 'name'));
        $res = $this->request('GET', '/devices/' . $agent['device'] . '/snapshots/' . $snap['id'] . '/download?path=' . rawurlencode("$etc/nginx/nginx.conf"), null, $unlock, $user);
        self::assertSame("worker_processes 1;\n", (string) $res->getBody());
        $zip = (string) $this->request('GET', '/devices/' . $agent['device'] . '/snapshots/' . $snap['id'] . '/download?path=' . rawurlencode($etc), null, $unlock, $user)->getBody();
        self::assertStringStartsWith("PK\x03\x04", $zip);
        $tmpZip = POLDER_TEST_TMP . '/etc.zip';
        file_put_contents($tmpZip, $zip);
        $za = new \ZipArchive();
        self::assertTrue($za->open($tmpZip) === true);
        self::assertSame("worker_processes 1;\n", $za->getFromName('etc/nginx/nginx.conf'));
        $za->close();

        // Aufräumen und Prüfen
        $q = $this->c->get(\Polder\Jobs\JobQueue::class);
        $q->enqueue('backup', 'backup.prune', ['repoId' => $repo['id']], 'p');
        $q->enqueue('backup', 'backup.check', ['repoId' => $repo['id']], 'c');
        $this->runJobs(['backup.prune', 'backup.check']);
        self::assertSame([], $this->notifier->sent);
        $row = $this->db->one('SELECT last_prune_at, last_check_at, last_error FROM backup_repos');
        self::assertNotNull($row['last_prune_at']);
        self::assertNotNull($row['last_check_at']);
        self::assertNull($row['last_error']);

        // Passwortwechsel: neuer Schlüssel über /dev/fd/3, alter entfernt
        self::assertSame(202, $this->request('POST', '/backup/password/change', ['oldPassword' => 'altes-passwort-123', 'newPassword' => 'neues-passwort-456'], [], $user)->getStatusCode());
        self::assertSame(['backup.password_change'], $this->runJobs(['backup.password_change']));
        $keys = json_decode($this->agentRestic($path, 'neues-passwort-456', ['key', 'list', '--json']), true);
        self::assertCount(1, $keys);
        $proc = proc_open([$this->restic, 'cat', 'config'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, [
            'RESTIC_REPOSITORY' => $path, 'RESTIC_PASSWORD' => 'altes-passwort-123', 'RESTIC_CACHE_DIR' => POLDER_TEST_TMP . '/restic-cache', 'HOME' => POLDER_TEST_TMP,
        ]);
        self::assertIsResource($proc);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        self::assertSame(12, proc_close($proc), 'altes Passwort öffnet nicht mehr');
        self::assertSame('neues-passwort-456', $this->json($this->request('GET', '/agent/config', null, [], $agent['token']))['resticPassword']);
    }

    /**
     * Gestohlenes Agent-Token (nur anhängen): zurückdatierte, leere Snapshots je Tag würden bei forget --keep-within-daily
     * die echten Stände verdrängen. prune erkennt sie an der Ankunftszeit und setzt aus – nichts wird gelöscht.
     */
    /**
     * Abgebrochenes Backup (Neustart, Netzausfall) hinterlässt eine Sperre, die restic selbst nie wegräumt: prune und
     * check entfernen verwaiste Sperren und laufen weiter. Die Sperre eines noch laufenden Backups bleibt unberührt.
     */
    public function testExclusiveJobsRemoveStaleLocksOnly(): void
    {
        $uid = $this->createUser();
        $user = $this->login($uid);
        $pw = 'altes-passwort-123';
        $this->setBackupPassword($user, $pw);
        $agent = $this->pairAgent($user, 'Linux-Server', 'server');
        $repo = $this->json($this->request('POST', '/agent/repo', null, [], $agent['token']));
        $path = self::resticDir() . '/' . $repo['id'];
        $src = POLDER_TEST_TMP . '/quelle-lock';
        @mkdir("$src/etc", 0777, true);
        file_put_contents("$src/etc/stand", 'eins');
        $this->agentRestic($path, $pw, ['init']);
        self::assertSame(204, $this->request('POST', '/agent/repo/initialized', null, [], $agent['token'])->getStatusCode());
        $this->agentRestic($path, $pw, ['backup', 'etc'], $src);

        // laufendes Backup: Sperre bleibt, prune wartet
        [$proc, $stdin] = $this->hangingBackup($path, $pw);
        $live = glob("$path/locks/*") ?: [];
        self::assertCount(1, $live);
        $this->c->get(\Polder\Jobs\JobQueue::class)->enqueue('backup', 'backup.prune', ['repoId' => $repo['id']], 'p1');
        $this->runJobs(['backup.prune']);
        self::assertNull($this->db->value('SELECT last_prune_at FROM backup_repos'));
        self::assertSame($live, glob("$path/locks/*") ?: []);

        // Backup bricht ab (SIGKILL): Sperre verwaist, prune und check räumen sie weg und laufen
        proc_terminate($proc, 9);
        fclose($stdin);
        proc_close($proc);
        self::assertSame($live, glob("$path/locks/*") ?: []);
        $this->db->exec("UPDATE jobs SET run_after = now() WHERE type = 'backup.prune'");
        $this->c->get(\Polder\Jobs\JobQueue::class)->enqueue('backup', 'backup.check', ['repoId' => $repo['id']], 'c1');
        $this->runJobs(['backup.prune', 'backup.check']);
        $row = $this->db->one('SELECT last_prune_at, last_check_at, last_error FROM backup_repos');
        self::assertNotNull($row['last_prune_at']);
        self::assertNotNull($row['last_check_at']);
        self::assertNull($row['last_error']);
        self::assertSame([], glob("$path/locks/*") ?: []);
    }

    /**
     * restic backup --stdin, dessen Eingabe offen bleibt: hält seine Sperre, bis es beendet wird.
     *
     * @return array{0: resource, 1: resource}
     */
    private function hangingBackup(string $repoPath, string $password): array
    {
        $proc = proc_open([$this->restic, 'backup', '--stdin', '--stdin-filename', 'dump.sql'], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, [
            'RESTIC_REPOSITORY' => $repoPath, 'RESTIC_PASSWORD' => $password, 'RESTIC_CACHE_DIR' => POLDER_TEST_TMP . '/restic-cache',
            'HOME' => POLDER_TEST_TMP, 'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
        ]);
        self::assertIsResource($proc);
        fwrite($pipes[0], 'anfang');
        for ($i = 0; $i < 100 && (glob("$repoPath/locks/*") ?: []) === []; $i++) {
            usleep(100_000);
        }
        return [$proc, $pipes[0]];
    }

    public function testPruneRefusesBackdatedSnapshots(): void
    {
        $uid = $this->createUser();
        $user = $this->login($uid);
        $pw = 'altes-passwort-123';
        $this->setBackupPassword($user, $pw);
        $agent = $this->pairAgent($user, 'Linux-Server', 'server');
        $repo = $this->json($this->request('POST', '/agent/repo', null, [], $agent['token']));
        $path = self::resticDir() . '/' . $repo['id'];
        $src = POLDER_TEST_TMP . '/quelle-backdated';
        @mkdir("$src/etc", 0777, true);
        $this->agentRestic($path, $pw, ['init']);
        self::assertSame(204, $this->request('POST', '/agent/repo/initialized', null, [], $agent['token'])->getStatusCode());
        $day = static fn (int $daysAgo, string $hm): string => gmdate('Y-m-d', time() - $daysAgo * 86400) . " $hm:00";
        for ($k = 10; $k >= 1; $k--) {
            file_put_contents("$src/etc/stand", "echt-$k");
            $this->agentRestic($path, $pw, ['backup', '--time', $day($k, '12:00'), 'etc'], $src);
        }
        $s = $this->json($this->request('GET', '/devices/' . $agent['device'], null, [], $user))['settings'];
        $s['retention'] = ['keepWithinDays' => 1, 'dailyDays' => 30, 'weeklyDays' => 0, 'monthlyDays' => 0];
        self::assertSame(200, $this->request('PATCH', '/devices/' . $agent['device'], ['settings' => $s], $this->unlockHeaders($user, $pw), $user)->getStatusCode());
        // echte Läufe in zeitlicher Reihenfolge: nichts verdächtig, prune läuft
        self::assertSame([], \Polder\Backup\BackupPruneHandler::suspectSnapshots($path, json_decode($this->agentRestic($path, $pw, ['snapshots', '--json']), true)));

        // Angreifer hängt je Tag einen späteren, leeren Stand an
        sleep(1);
        file_put_contents("$src/etc/stand", '');
        for ($k = 10; $k >= 1; $k--) {
            $this->agentRestic($path, $pw, ['backup', '--time', $day($k, '23:59'), 'etc'], $src);
        }
        $this->c->get(\Polder\Jobs\JobQueue::class)->enqueue('backup', 'backup.prune', ['repoId' => $repo['id']], 'p');
        $this->runJobs(['backup.prune']);
        self::assertStringStartsWith('Aufbewahrung ausgesetzt: 9 Snapshot(s)', (string) $this->db->value('SELECT last_error FROM backup_repos'));
        self::assertNull($this->db->value('SELECT last_prune_at FROM backup_repos'));
        self::assertSame('Backup-Aufräumen ausgesetzt', $this->notifier->sent[0]['title'] ?? null);
        $snaps = json_decode($this->agentRestic($path, $pw, ['snapshots', '--json']), true);
        self::assertIsArray($snaps);
        self::assertCount(20, $snaps, 'nichts gelöscht');
    }

    /**
     * Aufbewahrung mit Datenbank-Snapshots: prune gruppiert nach Pfaden – je Datenbank und für die Dateien bleibt je Tag
     * ein Stand, die Snapshots desselben Laufs dünnen sich nicht gegenseitig aus. Umbenennen (anderer Host) setzt die
     * Gruppe fort; eine Datenbank ohne neue Dumps behält ihren letzten Stand.
     */
    public function testPruneKeepsDatabaseDumpsPerPath(): void
    {
        $uid = $this->createUser();
        $user = $this->login($uid);
        $this->setBackupPassword($user, 'altes-passwort-123');
        $agent = $this->pairAgent($user, 'Linux-Server', 'server');
        $repo = $this->json($this->request('POST', '/agent/repo', null, [], $agent['token']));
        $path = self::resticDir() . '/' . $repo['id'];
        $pw = 'altes-passwort-123';
        $src = POLDER_TEST_TMP . '/quelle-prune';
        @mkdir("$src/etc", 0777, true);
        $this->agentRestic($path, $pw, ['init']);
        self::assertSame(204, $this->request('POST', '/agent/repo/initialized', null, [], $agent['token'])->getStatusCode());

        $anchor = (int) (floor(time() / 86400) * 86400) - 86400; // gestern 00:00 UTC
        $at = static fn (int $daysAgo, int $hour, int $minute): string => gmdate('Y-m-d H:i:s', $anchor - $daysAgo * 86400 + $hour * 3600 + $minute * 60);
        // Dateinamen ohne Ordner: läuft auch mit restic 0.18.0 (siehe Agent); für die Gruppierung zählt nur der Pfad
        $dump = function (string $db, string $time, string $content) use ($path, $pw): void {
            $this->agentRestic($path, $pw, ['backup', '--host', 'Linux-Server', '--time', $time, '--tag', 'luma-db', '--tag', "db:mysql-default/$db",
                '--stdin-from-command', '--stdin-filename', "luma-db_mysql-default_$db.sql", '--', 'printf', '%s', $content]);
        };
        foreach ([31, 30] as $k) {
            $dump('alt', $at($k, 1, 1), "alt-$k");
        }
        for ($k = 5; $k >= 0; $k--) {
            foreach ([1, 13] as $h) {
                file_put_contents("$src/etc/stand", "$k-$h");
                // die letzten zwei Tage heißt das Gerät anders (umbenannt bzw. ersetzt)
                $host = $k <= 1 ? 'Neuer-Name' : 'Linux-Server';
                $this->agentRestic($path, $pw, ['backup', '--host', $host, '--time', $at($k, $h, 0), '--tag', 'polder', 'etc'], $src);
                $dump('wp', $at($k, $h, 1), "wp-$k-$h");
                $dump('shop', $at($k, $h, 2), "shop-$k-$h");
            }
        }
        $s = $this->json($this->request('GET', '/devices/' . $agent['device'], null, [], $user))['settings'];
        $s['retention'] = ['keepWithinDays' => 1, 'dailyDays' => 3, 'weeklyDays' => 0, 'monthlyDays' => 0];
        self::assertSame(200, $this->request('PATCH', '/devices/' . $agent['device'], ['settings' => $s], $this->unlockHeaders($user, $pw), $user)->getStatusCode());
        $this->c->get(\Polder\Jobs\JobQueue::class)->enqueue('backup', 'backup.prune', ['repoId' => $repo['id']], 'p');
        $this->runJobs(['backup.prune']);
        self::assertNull($this->db->value('SELECT last_error FROM backup_repos'));

        $snaps = json_decode($this->agentRestic($path, $pw, ['snapshots', '--json']), true);
        self::assertIsArray($snaps);
        $days = [];
        foreach ($snaps as $snap) {
            $group = in_array('luma-db', $snap['tags'], true) ? basename($snap['paths'][0]) : 'dateien';
            $days[$group][] = intdiv($anchor - intdiv((int) strtotime(substr($snap['time'], 0, 19) . 'Z'), 86400) * 86400, 86400);
        }
        foreach (['dateien', 'luma-db_mysql-default_wp.sql', 'luma-db_mysql-default_shop.sql'] as $group) {
            $d = array_unique($days[$group] ?? []);
            sort($d);
            // je Gruppe: die letzten drei Tage vorhanden, ältere ausgedünnt
            self::assertSame([0, 1, 2], array_values(array_intersect([0, 1, 2], $d)), "$group: " . json_encode($d));
            self::assertNotContains(5, $d, $group);
            self::assertNotContains(4, $d, $group);
        }
        // verwaiste Gruppe (Datenbank gelöscht): letzter Stand bleibt
        self::assertContains(30, $days['luma-db_mysql-default_alt.sql'] ?? [], json_encode($days));

        // Server: Dumps und Snapshot-Arten
        $this->runJobs(['backup.refresh']);
        $unlock = ['X-Backup-Unlock' => $this->json($this->request('POST', '/backup/unlock', ['password' => $pw], [], $user))['unlockToken']];
        $dumps = $this->json($this->request('GET', '/devices/' . $agent['device'] . '/database-dumps', null, $unlock, $user))['dumps'];
        $names = array_values(array_unique(array_column($dumps, 'database')));
        sort($names);
        self::assertSame(['alt', 'shop', 'wp'], $names);
        $res = $this->request('GET', '/devices/' . $agent['device'] . '/snapshots/' . $dumps[0]['snapshotId'] . '/download?path=' . rawurlencode('/luma-db/mysql-default/' . $dumps[0]['database'] . '.sql'), null, $unlock, $user);
        self::assertSame(200, $res->getStatusCode());
        self::assertStringStartsWith($dumps[0]['database'] . '-0-13', (string) $res->getBody());
        $kinds = array_count_values(array_column($this->json($this->request('GET', '/devices/' . $agent['device'] . '/snapshots', null, $unlock, $user))['snapshots'], 'kind'));
        self::assertSame(count($days['dateien']), $kinds['files']);
        self::assertSame(count($dumps), $kinds['database']);
    }

    /**
     * Versionen einer Datei mit echtem restic find: Platzhalter im Namen, gleicher Name in anderem Ordner (darf nicht
     * treffen), unveränderte Stände zusammengefasst, Lücke (gelöscht) und „fehlt im neuesten Stand“; Download je Version.
     */
    public function testFileVersions(): void
    {
        $uid = $this->createUser();
        $user = $this->login($uid);
        $pw = 'altes-passwort-123';
        $this->setBackupPassword($user, $pw);
        $agent = $this->pairAgent($user, 'Linux-PC');
        $repo = $this->json($this->request('POST', '/agent/repo', null, [], $agent['token']));
        $path = self::resticDir() . '/' . $repo['id'];
        $src = POLDER_TEST_TMP . '/quelle-versionen';
        @mkdir("$src/docs", 0777, true);
        @mkdir("$src/sub/docs", 0777, true);
        $this->agentRestic($path, $pw, ['init']);
        self::assertSame(204, $this->request('POST', '/agent/repo/initialized', null, [], $agent['token'])->getStatusCode());
        $name = 'plan [1]*?.txt';
        $file = "$src/docs/$name";
        $base = time() - 10 * 86400;
        $backup = function (int $i) use ($path, $pw, $src, $base): void {
            $this->agentRestic($path, $pw, ['backup', '--host', 'Linux-PC', '--tag', 'polder', '--time', gmdate('Y-m-d H:i:s', $base + $i * 3600), 'docs', 'sub'], $src);
        };
        file_put_contents("$src/sub/docs/$name", 'anderer Ordner');
        file_put_contents("$src/docs/weg.txt", 'gleich weg');
        file_put_contents($file, 'eins');
        touch($file, $base - 7200);
        $backup(0);
        $backup(1); // unverändert
        file_put_contents($file, 'zwei');
        touch($file, $base + 5400);
        $backup(2);
        unlink($file);
        unlink("$src/docs/weg.txt");
        $backup(3); // gelöscht
        file_put_contents($file, 'drei!');
        touch($file, $base + 4 * 3600 - 60);
        $backup(4);
        $this->runJobs(['backup.refresh']);

        $unlock = ['X-Backup-Unlock' => $this->json($this->request('POST', '/backup/unlock', ['password' => $pw], [], $user))['unlockToken']];
        $res = $this->request('GET', '/devices/' . $agent['device'] . '/versions?path=' . rawurlencode("/docs/$name"), null, $unlock, $user);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $v = $this->json($res);
        self::assertFalse($v['deletedInLatest']);
        self::assertSame([1, 1, 2], array_column($v['versions'], 'snapshotCount'));
        self::assertSame([5, 4, 4], array_column($v['versions'], 'size'));
        self::assertSame([true, false, false], array_column($v['versions'], 'current'));
        self::assertSame(gmdate('Y-m-d\TH:i:s\Z', $base - 7200), $v['versions'][2]['mtime']);
        self::assertSame(gmdate('Y-m-d\TH:i:s\Z', $base), $v['versions'][2]['from']);
        self::assertSame(gmdate('Y-m-d\TH:i:s\Z', $base + 3600), $v['versions'][2]['until']);
        foreach (['drei!', 'zwei', 'eins'] as $i => $content) {
            $dl = $this->request('GET', '/devices/' . $agent['device'] . '/snapshots/' . $v['versions'][$i]['snapshotId'] . '/download?path=' . rawurlencode("/docs/$name"), null, $unlock, $user);
            self::assertSame($content, (string) $dl->getBody());
        }
        $sub = $this->json($this->request('GET', '/devices/' . $agent['device'] . '/versions?path=' . rawurlencode("/sub/docs/$name"), null, $unlock, $user));
        self::assertCount(1, $sub['versions'], 'nur der eigene Pfad');
        self::assertSame(14, $sub['versions'][0]['size']);
        $gone = $this->json($this->request('GET', '/devices/' . $agent['device'] . '/versions?path=' . rawurlencode('/docs/weg.txt'), null, $unlock, $user));
        self::assertTrue($gone['deletedInLatest']);
        self::assertSame(gmdate('Y-m-d\TH:i:s\Z', $base + 3 * 3600), $gone['deletedSince']);
        $this->assertError($this->request('GET', '/devices/' . $agent['device'] . '/versions?path=' . rawurlencode('/docs/plan*'), null, $unlock, $user), 404, 'not_found');
    }

    /**
     * Aufbewahrung je Gerät: Die Einstellung gilt ab dem nächsten Lauf; wird die Dauer verkürzt, bleibt alles, was in der
     * neuen Dauer liegt (alle Stände der letzten Tage, je Tag einer bis zur Tagesgrenze) – nur ältere Stände entfallen.
     */
    public function testShortenedRetentionKeepsWhatIsWithinTheNewDuration(): void
    {
        $uid = $this->createUser();
        $user = $this->login($uid);
        $pw = 'altes-passwort-123';
        $this->setBackupPassword($user, $pw);
        $agent = $this->pairAgent($user, 'Linux-PC');
        $repo = $this->json($this->request('POST', '/agent/repo', null, [], $agent['token']));
        $path = self::resticDir() . '/' . $repo['id'];
        $src = POLDER_TEST_TMP . '/quelle-aufbewahrung';
        @mkdir("$src/etc", 0777, true);
        $this->agentRestic($path, $pw, ['init']);
        self::assertSame(204, $this->request('POST', '/agent/repo/initialized', null, [], $agent['token'])->getStatusCode());
        $anchor = (int) (floor(time() / 86400) * 86400) - 86400; // gestern 00:00 UTC
        for ($k = 40; $k >= 0; $k--) {
            foreach ($k <= 10 ? [6, 12] : [12] as $h) {
                file_put_contents("$src/etc/stand", "$k-$h");
                $this->agentRestic($path, $pw, ['backup', '--time', gmdate('Y-m-d H:i:s', $anchor - $k * 86400 + $h * 3600), 'etc'], $src);
            }
        }
        $count = fn (): int => count((array) json_decode($this->agentRestic($path, $pw, ['snapshots', '--json']), true));
        $prune = function () use ($repo): void {
            $this->c->get(\Polder\Jobs\JobQueue::class)->enqueue('backup', 'backup.prune', ['repoId' => $repo['id']], 'p' . microtime(true));
            $this->runJobs(['backup.prune']);
            self::assertNull($this->db->value('SELECT last_error FROM backup_repos'));
        };
        $setRetention = function (array $r) use ($agent, $user, $pw): void {
            $s = $this->json($this->request('GET', '/devices/' . $agent['device'], null, [], $user))['settings'];
            $s['retention'] = $r;
            // Verkürzen nur mit Freischaltung (Backup-Passwort)
            self::assertSame(200, $this->request('PATCH', '/devices/' . $agent['device'], ['settings' => $s], $this->unlockHeaders($user, $pw), $user)->getStatusCode());
        };
        // lange Aufbewahrung: nichts entfällt
        $setRetention(['keepWithinDays' => 365, 'dailyDays' => 0, 'weeklyDays' => 0, 'monthlyDays' => 0]);
        $prune();
        self::assertSame(52, $count());

        // verkürzt: alle Stände 5 Tage, je Tag einer bis 20 Tage – greift beim nächsten Lauf
        $setRetention(['keepWithinDays' => 5, 'dailyDays' => 20, 'weeklyDays' => 0, 'monthlyDays' => 0]);
        $prune();
        $byDay = [];
        foreach ((array) json_decode($this->agentRestic($path, $pw, ['snapshots', '--json']), true) as $snap) {
            $t = (int) strtotime(substr((string) $snap['time'], 0, 19) . 'Z');
            $byDay[intdiv($anchor - intdiv($t, 86400) * 86400, 86400)][] = (int) gmdate('G', $t);
        }
        for ($k = 0; $k <= 4; $k++) {
            self::assertCount(2, $byDay[$k] ?? [], "Tag $k: alle Stände");
        }
        for ($k = 6; $k <= 19; $k++) {
            self::assertSame([12], $byDay[$k] ?? [], "Tag $k: letzter Stand des Tages");
        }
        for ($k = 21; $k <= 40; $k++) {
            self::assertArrayNotHasKey($k, $byDay, "Tag $k: außerhalb der Dauer");
        }
    }
}
