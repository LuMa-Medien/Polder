<?php

declare(strict_types=1);

namespace Polder\Tests\Backup;

use Polder\App\Kernel;
use Polder\Config\Config;
use Polder\Http\AppFactory;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;

/**
 * Rate-Limit beim Backup-Passwort auch bei gleichzeitigen Anfragen (eigene Prozesse mit eigener DB-Verbindung,
 * wie PHP-FPM-Worker): höchstens 5 Fehlversuche je Minute.
 */
final class UnlockRaceTest extends BackupTestCase
{
    public function testParallelWrongPasswordsStayLimited(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            self::markTestSkipped('pcntl/posix fehlt');
        }
        $uid = $this->createUser();
        $token = $this->login($uid);
        $this->setBackupPassword($token);
        $dir = POLDER_TEST_TMP . '/race-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $n = 16;
        $start = microtime(true) + 1.5;
        $pids = [];
        for ($i = 0; $i < $n; $i++) {
            $pid = pcntl_fork();
            self::assertNotSame(-1, $pid);
            if ($pid === 0) {
                $status = 0;
                try {
                    $c = Kernel::container(Config::fromArray(POLDER_TEST_ENV));
                    $c->set(LoggerInterface::class, new NullLogger());
                    $app = AppFactory::create($c);
                    $body = json_encode(['password' => "falsch-$i-xxxxxxxx"], JSON_THROW_ON_ERROR);
                    $req = (new ServerRequestFactory())->createServerRequest('POST', AppFactory::BASE_PATH . '/backup/unlock', ['REMOTE_ADDR' => '127.0.0.1'])
                        ->withHeader('Content-Type', 'application/json')
                        ->withHeader('Authorization', 'Bearer ' . $token)
                        ->withBody((new StreamFactory())->createStream($body));
                    while (microtime(true) < $start) {
                        usleep(500);
                    }
                    $status = $app->handle($req)->getStatusCode();
                } catch (\Throwable) {
                    $status = -1;
                }
                file_put_contents("$dir/$i", (string) $status);
                // ohne Shutdown-Funktionen (die löschen das Testverzeichnis)
                posix_kill(posix_getpid(), SIGKILL);
            }
            $pids[] = $pid;
        }
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $st);
        }
        $codes = [];
        for ($i = 0; $i < $n; $i++) {
            $codes[] = (int) @file_get_contents("$dir/$i");
        }
        $counts = array_count_values($codes);
        $info = json_encode($counts) ?: '';
        // (einzelne Prozesse können an der Zahl der DB-Verbindungen scheitern; die übrigen zählen)
        self::assertGreaterThanOrEqual(8, ($counts[403] ?? 0) + ($counts[429] ?? 0), $info);
        self::assertLessThanOrEqual(5, $counts[403] ?? 0, 'höchstens 5 Passwortprüfungen: ' . $info);
        self::assertSame($counts[403] ?? 0, (int) $this->db->value("SELECT count(*) FROM audit_log WHERE event = 'backup_unlock_failed'"));
    }
}
