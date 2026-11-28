<?php

declare(strict_types=1);

namespace Polder\Tests\Backup;

use Polder\Backup\ResticRunner;

/**
 * Ordnerbaum-Zwischenspeicher mit echtem restic (übersprungen, wenn es fehlt): Ausgabe von „ls --recursive --json“
 * ergibt dieselben Listen wie das direkte ls.
 */
final class RealResticTreeCacheTest extends BackupTestCase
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

    /** @param list<string> $args */
    private function agentRestic(string $repoPath, array $args, string $cwd): void
    {
        $proc = proc_open(array_merge([$this->restic], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, [
            'RESTIC_REPOSITORY' => $repoPath, 'RESTIC_PASSWORD' => 'geheim-geheim-123', 'RESTIC_CACHE_DIR' => POLDER_TEST_TMP . '/restic-cache',
            'HOME' => POLDER_TEST_TMP, 'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
        ]);
        self::assertIsResource($proc);
        stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        self::assertSame(0, proc_close($proc), $err);
    }

    public function testCachedListingMatchesDirect(): void
    {
        $user = $this->login($this->createUser());
        $this->setBackupPassword($user);
        $agent = $this->pairAgent($user, 'Linux-PC');
        $repo = $this->json($this->request('POST', '/agent/repo', null, [], $agent['token']));
        $path = self::resticDir() . '/' . $repo['id'];
        $src = POLDER_TEST_TMP . '/quelle';
        @mkdir("$src/home/anna/Fotos 2026/Urlaub", 0777, true);
        @mkdir("$src/home/anna/leer", 0777, true);
        file_put_contents("$src/home/anna/notiz.txt", 'Hallo');
        file_put_contents("$src/home/anna/Fotos 2026/Urlaub/strand.jpg", 'jpg');
        file_put_contents("$src/home/anna/Ärger.md", '# ä');
        symlink('notiz.txt', "$src/home/anna/verweis");
        touch("$src/home/anna/notiz.txt", 1790000000);
        $this->agentRestic($path, ['init'], $src);
        $this->agentRestic($path, ['backup', '--host', 'Linux-PC', 'home'], $src);
        self::assertSame(204, $this->request('POST', '/agent/repo/initialized', null, [], $agent['token'])->getStatusCode());
        $this->runJobs(['backup.refresh']);
        $unlock = $this->unlockHeaders($user);
        $snap = $this->json($this->request('GET', '/devices/' . $agent['device'] . '/snapshots', null, $unlock, $user))['snapshots'][0];
        $ls = function (string $p, int $depth = 1) use ($user, $agent, $snap, $unlock): array {
            $res = $this->request('GET', '/devices/' . $agent['device'] . '/snapshots/' . $snap['shortId'] . '/ls?depth=' . $depth . '&path=' . rawurlencode($p), null, $unlock, $user);
            self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
            return $this->json($res);
        };
        $paths = ['/', '/home', '/home/anna', '/home/anna/Fotos 2026', '/home/anna/Fotos 2026/Urlaub', '/home/anna/leer'];
        $direct = [];
        foreach ($paths as $p) {
            $d = $ls($p);
            self::assertFalse($d['cached']);
            $direct[$p] = $d['entries'];
        }
        self::assertContains('backup.tree_cache', $this->runJobs(['backup.tree_cache']));
        foreach ($paths as $p) {
            $c = $ls($p);
            self::assertTrue($c['cached'], $p);
            self::assertSame($direct[$p], $c['entries'], $p);
        }
        self::assertSame(['Fotos 2026', 'leer', 'notiz.txt', 'verweis', 'Ärger.md'], array_column($direct['/home/anna'], 'name'));
        self::assertSame('2026-09-21T14:13:20Z', $direct['/home/anna'][2]['mtime']);
        $deep = $ls('/home', 3)['entries'][0];
        self::assertSame('anna', $deep['name']);
        self::assertSame(['Urlaub'], array_column($deep['children'][0]['children'], 'name'));
    }
}
