<?php

declare(strict_types=1);

namespace Polder\Tests\Unit;

use Polder\Media\ExternalTool;
use PHPUnit\Framework\TestCase;

final class ExternalToolSandboxTest extends TestCase
{
    protected function tearDown(): void
    {
        ExternalTool::configure('none');
    }

    public function testOnlyArgumentDirectoriesAreBound(): void
    {
        $dir = sys_get_temp_dir() . '/polder-sbx-' . bin2hex(random_bytes(3));
        mkdir($dir);
        $cmd = ExternalTool::sandboxed(['vipsthumbnail', "$dir/in.jpg", '-o', "$dir/out.webp[Q=75,strip]"]);
        self::assertSame('bwrap', $cmd[0]);
        self::assertContains('--unshare-all', $cmd);
        $binds = [];
        foreach ($cmd as $i => $a) {
            if ($a === '--bind') {
                $binds[] = $cmd[$i + 1];
            }
        }
        self::assertSame([realpath($dir)], $binds);
        self::assertNotContains('/etc/polder', $cmd);
        self::assertSame(['vipsthumbnail', "$dir/in.jpg", '-o', "$dir/out.webp[Q=75,strip]"], array_slice($cmd, array_search('--', $cmd, true) + 1));
        rmdir($dir);
    }

    public function testRunsInsideSandboxWhenAvailable(): void
    {
        if (!is_executable('/usr/bin/bwrap') || !is_executable('/usr/bin/exiftool')) {
            self::markTestSkipped('bwrap/exiftool nicht installiert');
        }
        $dir = sys_get_temp_dir() . '/polder-sbx-' . bin2hex(random_bytes(3));
        mkdir($dir);
        file_put_contents("$dir/a.txt", 'hallo');
        ExternalTool::configure('bwrap');
        $r = ExternalTool::run(['/usr/bin/cat', "$dir/a.txt"]);
        if ($r['exit'] !== 0 && str_contains($r['stderr'], 'namespace')) {
            self::markTestSkipped('Keine User-Namespaces in dieser Umgebung');
        }
        self::assertSame('hallo', $r['stdout']);
        // /etc ist nur mit wenigen Systemdateien sichtbar (keine Schlüssel, kein passwd)
        $r2 = ExternalTool::run(['/usr/bin/ls', '/etc']);
        self::assertStringNotContainsString('passwd', $r2['stdout']);
        self::assertStringNotContainsString('polder', $r2['stdout']);
        unlink("$dir/a.txt");
        rmdir($dir);
    }
}
