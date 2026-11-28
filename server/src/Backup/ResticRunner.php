<?php

declare(strict_types=1);

namespace Polder\Backup;

use Polder\Jobs\StopSignal;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Führt restic auf dem Server aus (lokaler Pfad des Repositories auf der Storage Box).
 *
 * - proc_open ohne Shell; Repository und Passwort nur über die Umgebung (RESTIC_REPOSITORY,
 *   RESTIC_PASSWORD) – nie in Argumenten oder Logs. Ein neues Passwort (key add) kommt über eine
 *   Pipe (--new-password-file /dev/fd/3), nicht über eine Datei.
 * - RESTIC_CACHE_DIR (Standard /var/cache/polder/restic) mit einem Unterverzeichnis je Systembenutzer: restic legt
 *   seinen Cache mit 0700 an, Worker (polder) und PHP-FPM (polder-api) könnten sich einen gemeinsamen nicht teilen –
 *   der zweite liefe ohne Cache und läse bei jedem Aufruf alle Indexdateien von der Storage Box.
 * - Zeitlimit je Aufruf, Abbruch über StopSignal (SIGTERM, nach 10 s SIGKILL). Zusätzlich läuft restic unter coreutils
 *   „timeout“ (falls vorhanden) mit etwas Spielraum: Stirbt der PHP-Prozess (FPM beendet die Anfrage, Worker abgestürzt),
 *   endet restic trotzdem spätestens kurz nach seinem Zeitlimit.
 * - stream(): Standardausgabe stückweise (restic dump für Downloads); bricht der Leser ab, wird restic beendet.
 *   Mit $lowPriority läuft restic zusätzlich unter „nice“ (Aufbau des Ordnerbaum-Zwischenspeichers).
 */
final class ResticRunner
{
    public const NEW_PASSWORD_FILE = '/dev/fd/3';
    private const MAX_STDOUT = 64 * 1048576;
    private const MAX_STDERR = 65536;
    private const KILL_GRACE = 10;
    /** Spielraum des äußeren Zeitlimits (timeout) gegenüber dem eigenen (checkAbort) */
    private const HARD_LIMIT_SLACK = 15;
    /** nice-Abstufung für Läufe mit niedriger Priorität */
    private const NICE = 10;

    private readonly LoggerInterface $log;
    private ?string $userCacheDir = null;

    public function __construct(
        private readonly string $binary = 'restic',
        private readonly string $cacheDir = '/var/cache/polder/restic',
        ?LoggerInterface $log = null,
        private readonly ?StopSignal $stop = null,
    ) {
        $this->log = $log ?? new NullLogger();
    }

    /**
     * restic ausführen und vollständig abwarten.
     *
     * @param list<string> $args
     * @param list<int> $okExitCodes Rückgabewerte, die nicht als Fehler gelten
     * @return array{exit: int, stdout: string, stderr: string}
     * @throws ResticException
     */
    public function run(string $repo, string $password, array $args, int $timeout = 600, ?string $newPassword = null, array $okExitCodes = [0]): array
    {
        $start = microtime(true);
        [$proc, $pipes] = $this->start($repo, $password, $args, $newPassword, $timeout);
        $out = '';
        $err = '';
        $open = [1 => $pipes[1], 2 => $pipes[2]];
        $deadline = microtime(true) + $timeout;
        try {
            while ($open !== []) {
                $this->checkAbort($deadline, $args);
                $read = array_values($open);
                $w = null;
                $e = null;
                if (@stream_select($read, $w, $e, 0, 200000) === false) {
                    break;
                }
                foreach ($open as $i => $pipe) {
                    $chunk = fread($pipe, 65536);
                    if ($chunk !== false && $chunk !== '') {
                        if ($i === 1) {
                            $out .= $chunk;
                            if (strlen($out) > self::MAX_STDOUT) {
                                throw new ResticException('restic: Ausgabe zu groß', -1);
                            }
                        } elseif (strlen($err) < self::MAX_STDERR) {
                            $err .= $chunk;
                        }
                    }
                    if (feof($pipe)) {
                        fclose($pipe);
                        unset($open[$i]);
                    }
                }
            }
        } catch (\Throwable $e) {
            foreach ($open as $pipe) {
                fclose($pipe);
            }
            self::terminate($proc);
            throw $e;
        }
        $exit = proc_close($proc);
        $this->log->debug('restic ausgeführt', ['command' => $args[0] ?? '', 'exit' => $exit, 'ms' => (int) ((microtime(true) - $start) * 1000)]);
        if (!in_array($exit, $okExitCodes, true)) {
            throw self::failure($args, $exit, $err);
        }
        return ['exit' => $exit, 'stdout' => $out, 'stderr' => $err];
    }

    /**
     * Wie run() mit --json; liefert die dekodierte Ausgabe.
     *
     * @param list<string> $args
     * @throws ResticException
     */
    /**
     * Wie run(), für Befehle mit exklusiver Sperre (forget/prune, check): Ist das Repository gesperrt, einmal
     * „restic unlock“ (entfernt nur verwaiste Sperren: Prozess auf diesem Rechner beendet bzw. seit über 30 min nicht
     * erneuert – ein laufendes Backup erneuert seine Sperre alle 5 min und bleibt unberührt) und erneut versuchen.
     * Verwaiste Sperren entstehen, wenn ein Backup abbricht (Neustart, Netzausfall); restic räumt sie selbst nicht weg
     * und verweigert exklusive Befehle auf Dauer. Ist das Repository danach noch gesperrt, wirft der zweite Versuch.
     *
     * @param list<string> $args
     * @return array{exit: int, stdout: string, stderr: string}
     */
    public function runExclusive(string $repo, string $password, array $args, int $timeout = 600): array
    {
        try {
            return $this->run($repo, $password, $args, $timeout);
        } catch (ResticException $e) {
            if (!$e->isLocked()) {
                throw $e;
            }
        }
        try {
            $r = $this->run($repo, $password, ['unlock'], 300);
            $this->log->info('restic: verwaiste Sperren entfernt', ['args' => $args[0] ?? '', 'output' => mb_substr(trim($r['stdout']), 0, 200)]);
        } catch (ResticException $u) {
            $this->log->warning('restic unlock fehlgeschlagen', ['exit' => $u->exitCode, 'error' => mb_substr($u->getMessage(), 0, 300)]);
        }
        return $this->run($repo, $password, $args, $timeout);
    }

    public function json(string $repo, string $password, array $args, int $timeout = 600): mixed
    {
        $r = $this->run($repo, $password, array_merge($args, ['--json']), $timeout);
        $out = trim($r['stdout']);
        if ($out === '') {
            return null;
        }
        try {
            return json_decode($out, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            // Manche Befehle schreiben eine Zeile je Objekt: dann die letzte vollständige Zeile
            return self::lastJsonLine($out);
        }
    }

    /**
     * Wie run() mit --json, Ausgabe zeilenweise (z. B. restic ls).
     *
     * @param list<string> $args
     * @return list<array<string, mixed>>
     * @throws ResticException
     */
    public function jsonLines(string $repo, string $password, array $args, int $timeout = 600): array
    {
        $r = $this->run($repo, $password, array_merge($args, ['--json']), $timeout);
        $rows = [];
        foreach (explode("\n", $r['stdout']) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] !== '{') {
                continue;
            }
            $row = json_decode($line, true);
            if (is_array($row)) {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    /**
     * Standardausgabe stückweise liefern (restic dump). Wirft am Ende ResticException, wenn restic mit
     * Fehler endet; wird der Generator vorher verworfen (Client hat abgebrochen), wird restic beendet.
     *
     * @param list<string> $args
     * @return \Generator<int, string>
     */
    public function stream(string $repo, string $password, array $args, int $timeout = 3600, bool $lowPriority = false): \Generator
    {
        [$proc, $pipes] = $this->start($repo, $password, $args, null, $timeout, $lowPriority);
        $open = [1 => $pipes[1], 2 => $pipes[2]];
        $err = '';
        $deadline = microtime(true) + $timeout;
        $finished = false;
        try {
            while ($open !== []) {
                $this->checkAbort($deadline, $args);
                $read = array_values($open);
                $w = null;
                $e = null;
                if (@stream_select($read, $w, $e, 0, 200000) === false) {
                    break;
                }
                foreach ($open as $i => $pipe) {
                    $chunk = fread($pipe, 1048576);
                    if ($chunk !== false && $chunk !== '') {
                        if ($i === 1) {
                            yield $chunk;
                        } elseif (strlen($err) < self::MAX_STDERR) {
                            $err .= $chunk;
                        }
                    }
                    if (feof($pipe)) {
                        fclose($pipe);
                        unset($open[$i]);
                    }
                }
            }
            $finished = true;
        } finally {
            foreach ($open as $pipe) {
                @fclose($pipe);
            }
            if (!$finished) {
                self::terminate($proc);
            }
        }
        $exit = proc_close($proc);
        if ($exit !== 0) {
            throw self::failure($args, $exit, $err);
        }
    }

    /**
     * @param list<string> $args
     * @return array{0: resource, 1: array<int, resource>}
     */
    private function start(string $repo, string $password, array $args, ?string $newPassword, int $timeout, bool $lowPriority = false): array
    {
        foreach ($args as $a) {
            if (str_contains($a, "\0")) {
                throw new \InvalidArgumentException('Ungültiges Argument für restic');
            }
        }
        if ($repo === '' || $password === '') {
            throw new \InvalidArgumentException('Repository und Passwort sind Pflicht');
        }
        // stdin als sofort geschlossene Pipe statt /dev/null: PHP-FPM darf /dev/null wegen open_basedir nicht öffnen
        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        if ($newPassword !== null) {
            $spec[3] = ['pipe', 'r'];
        }
        $cacheDir = $this->cacheDir();
        $env = [
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'HOME' => $cacheDir,
            'LC_ALL' => 'C',
            'RESTIC_REPOSITORY' => $repo,
            'RESTIC_PASSWORD' => $password,
            'RESTIC_CACHE_DIR' => $cacheDir,
        ];
        // TMPDIR; GOMAXPROCS begrenzt die Kerne für restic (Unit-Drop-in polder-worker@backup)
        foreach (['TMPDIR', 'GOMAXPROCS'] as $key) {
            $val = getenv($key);
            if (is_string($val) && $val !== '') {
                $env[$key] = $val;
            }
        }
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0700, true);
        }
        $proc = @proc_open($this->command($args, $timeout, $lowPriority), $spec, $pipes, null, $env);
        if (!is_resource($proc)) {
            throw new ResticException('restic nicht startbar', -1);
        }
        fclose($pipes[0]);
        unset($pipes[0]);
        if ($newPassword !== null) {
            // Klein genug für den Pipe-Puffer: schreiben und schließen, restic liest bis EOF
            fwrite($pipes[3], $newPassword);
            fclose($pipes[3]);
            unset($pipes[3]);
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        return [$proc, $pipes];
    }

    /**
     * Befehlszeile: restic unter „timeout“ (Zeitlimit + HARD_LIMIT_SLACK s, danach nach KILL_GRACE s SIGKILL), falls
     * coreutils timeout vorhanden ist; sonst restic direkt. timeout reicht SIGTERM an restic weiter. $lowPriority: restic
     * unter „nice -n NICE“ (relativ zur Priorität des Aufrufers; fehlt nice, ohne).
     *
     * @param list<string> $args
     * @return list<string>
     */
    public function command(array $args, int $timeout, bool $lowPriority = false): array
    {
        $cmd = array_merge([$this->binary], $args);
        $nice = $lowPriority ? self::toolBinary('nice') : null;
        if ($nice !== null) {
            $cmd = array_merge([$nice, '-n', (string) self::NICE], $cmd);
        }
        $wrapper = self::toolBinary('timeout');
        if ($wrapper === null || $timeout <= 0) {
            return $cmd;
        }
        return array_merge([$wrapper, '--kill-after=' . self::KILL_GRACE . 's', ($timeout + self::HARD_LIMIT_SLACK) . 's'], $cmd);
    }

    /** coreutils-Programm (timeout, nice) unter /usr/bin oder /bin; null = fehlt. */
    private static function toolBinary(string $name): ?string
    {
        static $bins = [];
        if (!array_key_exists($name, $bins)) {
            $bins[$name] = null;
            foreach (['/usr/bin/' . $name, '/bin/' . $name] as $p) {
                if (is_file($p) && is_executable($p)) {
                    $bins[$name] = $p;
                    break;
                }
            }
        }
        return $bins[$name];
    }

    /** Cache-Verzeichnis des aktuellen Systembenutzers (<RESTIC_CACHE_DIR>/<Benutzer>). */
    private function cacheDir(): string
    {
        if ($this->userCacheDir === null) {
            $uid = function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
            $pw = function_exists('posix_getpwuid') && $uid !== false ? posix_getpwuid($uid) : false;
            $name = is_array($pw) && $pw['name'] !== '' ? $pw['name'] : 'uid-' . (int) $uid;
            $this->userCacheDir = rtrim($this->cacheDir, '/') . '/' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $name);
        }
        return $this->userCacheDir;
    }

    /** @param list<string> $args */
    private function checkAbort(float $deadline, array $args): void
    {
        if (microtime(true) > $deadline) {
            throw new ResticException('restic: Zeitlimit überschritten (' . ($args[0] ?? '') . ')', -1);
        }
        if ($this->stop?->requested() === true) {
            throw new ResticException('restic: abgebrochen (Worker wird beendet)', 130);
        }
    }

    /** @param resource $proc */
    private static function terminate($proc): void
    {
        $status = proc_get_status($proc);
        if ($status['running']) {
            proc_terminate($proc, 15);
            $until = microtime(true) + self::KILL_GRACE;
            while (proc_get_status($proc)['running'] && microtime(true) < $until) {
                usleep(100000);
            }
            if (proc_get_status($proc)['running']) {
                proc_terminate($proc, 9);
            }
        }
        proc_close($proc);
    }

    /** @param list<string> $args */
    private static function failure(array $args, int $exit, string $stderr): ResticException
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $stderr)), fn (string $l): bool => $l !== ''));
        $tail = mb_substr(implode(' | ', array_slice($lines, -3)), 0, 500);
        return new ResticException('restic ' . ($args[0] ?? '') . " fehlgeschlagen (Exit $exit)" . ($tail !== '' ? ": $tail" : ''), $exit, $stderr);
    }

    private static function lastJsonLine(string $out): mixed
    {
        $lines = array_reverse(explode("\n", $out));
        foreach ($lines as $line) {
            $v = json_decode(trim($line), true);
            if (is_array($v)) {
                return $v;
            }
        }
        throw new ResticException('restic: Ausgabe ist kein JSON', -1);
    }
}
