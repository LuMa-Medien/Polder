<?php

declare(strict_types=1);

namespace Polder\Media;

/**
 * Startet externe Programme (exiftool, vips, ffmpeg …) ohne Shell, mit Zeitlimit.
 *
 * Mit MEDIA_TOOL_SANDBOX=bwrap laufen sie in bubblewrap: kein Netz, keine Sicht auf
 * /etc/polder (Schlüssel) und die Datenbank. Eingebunden werden nur die Verzeichnisse der absolut
 * übergebenen Pfade – Aufrufer legen die Eingabe deshalb per Hardlink/Kopie in ein job-eigenes
 * Arbeitsverzeichnis unter spool/tmp (ToolWorkdir) und reichen sie als $readOnly herein: sie wird
 * zusätzlich schreibgeschützt eingebunden (ein Hardlink teilt den Inhalt mit dem Original im Spool).
 * Andere Spool-Dateien (Originale anderer Nutzer) sind so nicht sichtbar.
 *
 * Kann bwrap selbst nicht starten (Meldung „bwrap: …“), ist das ein Infrastrukturfehler
 * (SandboxUnavailableException), kein Defekt der Datei.
 *
 * Ressourcen (Server mit 2 vCPU/4 GB): Bibliotheken einfädig (VIPS_CONCURRENCY=1 u. a.), und schwere
 * Werkzeuge (vips, ffmpeg, dcraw) laufen systemweit nacheinander (flock auf $lockFile).
 */
final class ExternalTool
{
    /** Werkzeuge, die viel CPU/RAM brauchen: nie parallel (Worker, Import) */
    public const HEAVY = ['vipsthumbnail', 'vips', 'ffmpeg', 'dcraw_emu'];

    private static string $sandbox = 'none';
    private static ?string $lockFile = null;
    /** CPU-Priorität (nice) der gestarteten Werkzeuge; 0 = wie der Aufrufer */
    private static int $nice = 0;

    public static function configure(string $sandbox, ?string $lockFile = null): void
    {
        if (!in_array($sandbox, ['none', 'bwrap'], true)) {
            throw new \InvalidArgumentException("Unbekannter Sandbox-Modus: $sandbox");
        }
        self::$sandbox = $sandbox;
        self::$lockFile = $lockFile;
    }

    /**
     * Werkzeuge, die $fn startet, mit niedrigerer CPU-Priorität laufen lassen (nice 1…19), z. B. Vorschauen für
     * Dateien im Hintergrund. Gilt nur während $fn.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public static function niced(int $level, callable $fn): mixed
    {
        $old = self::$nice;
        self::$nice = max(0, min(19, $level));
        try {
            return $fn();
        } finally {
            self::$nice = $old;
        }
    }

    /**
     * Umgebung der Werkzeuge: einfädig.
     *
     * @return array<string, string>
     */
    public static function environment(): array
    {
        return [
            'LC_ALL' => 'C',
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'VIPS_CONCURRENCY' => '1',
            'OMP_NUM_THREADS' => '1',
            'MAGICK_THREAD_LIMIT' => '1',
        ];
    }

    /**
     * Baut den bwrap-Aufruf. Eingebunden werden (schreibbar) nur die Verzeichnisse, in denen
     * absolut angegebene Ein-/Ausgabedateien liegen; das System nur lesend.
     *
     * @param list<string> $command
     * @param list<string> $readOnly Eingabedateien, die nur lesbar eingebunden werden
     * @return list<string>
     */
    public static function sandboxed(array $command, array $readOnly = []): array
    {
        $binds = [];
        foreach (array_slice($command, 1) as $arg) {
            // vips-Ausgabe „datei.webp[Q=75,strip]“ → Pfad ohne Optionen
            $path = (string) preg_replace('/\[[^\]]*\]$/', '', $arg);
            if ($path === '' || $path[0] !== '/' || str_contains($path, "\0")) {
                continue;
            }
            // Symlinks werden bewusst NICHT verfolgt: deren Ziel-Verzeichnis (z. B. spool/objects) bleibt unsichtbar
            foreach ([is_dir($path) ? $path : dirname($path)] as $dir) {
                $real = realpath($dir);
                if ($real !== false && $real !== '/' && !in_array($real, ['/etc', '/usr', '/proc', '/dev'], true)) {
                    $binds[$real] = true;
                }
            }
        }
        $cmd = [
            'bwrap',
            '--unshare-all', '--die-with-parent', '--new-session', '--cap-drop', 'ALL',
            '--ro-bind', '/usr', '/usr',
            '--symlink', 'usr/bin', '/bin', '--symlink', 'usr/sbin', '/sbin',
            '--symlink', 'usr/lib', '/lib', '--symlink', 'usr/lib64', '/lib64',
            '--ro-bind-try', '/etc/ld.so.cache', '/etc/ld.so.cache',
            '--ro-bind-try', '/etc/alternatives', '/etc/alternatives',
            '--ro-bind-try', '/etc/localtime', '/etc/localtime',
            '--ro-bind-try', '/etc/fonts', '/etc/fonts',
            '--proc', '/proc', '--dev', '/dev', '--tmpfs', '/tmp',
        ];
        foreach (array_keys($binds) as $dir) {
            $cmd[] = '--bind';
            $cmd[] = $dir;
            $cmd[] = $dir;
        }
        // danach: Eingaben schreibgeschützt darüber (spätere Einbindung gewinnt)
        foreach ($readOnly as $file) {
            $real = realpath($file);
            if ($real !== false && is_file($real)) {
                $cmd[] = '--ro-bind';
                $cmd[] = $real;
                $cmd[] = $real;
            }
        }
        $cmd[] = '--';
        return array_merge($cmd, $command);
    }

    /**
     * @param list<string> $command Programm + Argumente
     * @param string|null $stdoutFile Standardausgabe direkt in diese Datei (Binärdaten)
     * @param list<string> $readOnly Eingabedateien (nur lesbar in der Sandbox)
     * @return array{exit: int, stdout: string, stderr: string}
     * @throws SandboxUnavailableException bwrap konnte das Programm nicht starten
     */
    public static function run(array $command, int $timeoutSeconds = 120, ?string $stdoutFile = null, array $readOnly = []): array
    {
        $lock = null;
        if (self::$lockFile !== null && in_array(basename($command[0]), self::HEAVY, true)) {
            $lock = @fopen(self::$lockFile, 'c');
            if ($lock !== false) {
                flock($lock, LOCK_EX);
            } else {
                $lock = null;
            }
        }
        if (self::$nice > 0) {
            $command = array_merge(['nice', '-n', (string) self::$nice], $command);
        }
        try {
            $r = self::exec($command, $timeoutSeconds, $stdoutFile, $readOnly);
        } finally {
            if ($lock !== null) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
        if (self::$sandbox === 'bwrap' && $r['exit'] !== 0 && str_starts_with(ltrim($r['stderr']), 'bwrap:')) {
            throw new SandboxUnavailableException('Sandbox nicht startbar: ' . mb_substr(trim($r['stderr']), 0, 300));
        }
        return $r;
    }

    /**
     * @param list<string> $command
     * @param list<string> $readOnly
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private static function exec(array $command, int $timeoutSeconds, ?string $stdoutFile, array $readOnly): array
    {
        if (self::$sandbox === 'bwrap') {
            $command = self::sandboxed($command, $readOnly);
        }
        $spec = [
            // stdin als sofort geschlossene Pipe statt /dev/null (unter PHP-FPM verbietet open_basedir /dev/null)
            0 => ['pipe', 'r'],
            1 => $stdoutFile !== null ? ['file', $stdoutFile, 'w'] : ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = @proc_open($command, $spec, $pipes, null, self::environment());
        if (!is_resource($proc)) {
            throw new \RuntimeException('Programm nicht startbar: ' . $command[0]);
        }
        fclose($pipes[0]);
        unset($pipes[0]);
        $out = '';
        $err = '';
        $open = [];
        foreach ([1, 2] as $i) {
            if (isset($pipes[$i])) {
                stream_set_blocking($pipes[$i], false);
                $open[$i] = $pipes[$i];
            }
        }
        $deadline = microtime(true) + $timeoutSeconds;
        $timedOut = false;
        while ($open !== []) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                $timedOut = true;
                break;
            }
            $read = array_values($open);
            $w = null;
            $e = null;
            $n = @stream_select($read, $w, $e, (int) min(1, $remaining), 200000);
            if ($n === false) {
                break;
            }
            foreach ($open as $i => $pipe) {
                $chunk = fread($pipe, 65536);
                if ($chunk !== false && $chunk !== '') {
                    if ($i === 1) {
                        $out .= $chunk;
                    } elseif (strlen($err) < 65536) {
                        $err .= $chunk;
                    }
                }
                if (feof($pipe)) {
                    fclose($pipe);
                    unset($open[$i]);
                }
            }
        }
        foreach ($open as $pipe) {
            fclose($pipe);
        }
        if ($timedOut) {
            proc_terminate($proc, 9);
            proc_close($proc);
            throw new \RuntimeException("Zeitlimit überschritten: {$command[0]}");
        }
        $exit = proc_close($proc);
        return ['exit' => $exit, 'stdout' => $out, 'stderr' => $err];
    }
}
