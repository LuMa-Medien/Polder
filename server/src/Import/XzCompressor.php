<?php

declare(strict_types=1);

namespace Polder\Import;

use Psr\Log\LoggerInterface;
use Polder\I18n\Translator;

/**
 * Komprimiert eine Datei mit dem System-xz (`xz -9 -T2 --memlimit-compress=1500MiB`), gestartet über
 * proc_open ohne Shell. PHP füttert die Eingabe selbst (Fortschritt in Prozent, Anhängen des TAR-Endes)
 * und liest die Ausgabe mit SHA-256 in die Zieldatei. Abbruch über ImportOptions::stopRequested(),
 * Gesamt-Zeitlimit und Stillstands-Zeitlimit (weder Eingabe verbraucht noch Ausgabe geliefert).
 */
final class XzCompressor
{
    public const ARGS = ['-9', '-T2', '--memlimit-compress=1500MiB', '-c'];
    /**
     * Für Inhalte, die schon komprimiert sind (Videos, Fotos, ZIPs): -9 bringt dort nichts, ist aber auf einem kleinen Server mit
     * unter 1 MB/s extrem langsam und läuft wegen des Speicherlimits nur mit einem Thread (-9 -T2 bräuchte 2,5 GB).
     * -0 braucht wenige MB je Thread, nutzt also beide Threads und ist etwa viermal so schnell – bei gleicher Größe.
     */
    public const FAST_ARGS = ['-0', '-T2', '--memlimit-compress=1500MiB', '-c'];
    private const CHUNK = 1_048_576;
    private const LOG_EVERY_SECONDS = 60;

    public function __construct(private readonly LoggerInterface $log, private readonly string $binary = 'xz')
    {
    }

    /** Ist das xz-Programm aufrufbar? */
    public function available(): bool
    {
        try {
            $p = @proc_open([$this->binary, '--version'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        } catch (\Throwable) {
            return false;
        }
        if (!is_resource($p)) {
            return false;
        }
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return proc_close($p) === 0;
    }

    /**
     * $inputBytes Bytes aus $input (plus $suffix, z. B. das TAR-Ende) komprimiert nach $output schreiben.
     *
     * @param callable(int $fed, int $total, int $written): void|null $progress etwa jede Minute
     * @param bool $fast Inhalt ist überwiegend schon komprimiert: FAST_ARGS statt ARGS
     * @return array{sha256: string, bytes: int} SHA-256 (hex) und Größe der Ausgabe
     * @throws ImportInterrupted bei Abbruchwunsch (Ausgabe wird entfernt)
     * @throws \RuntimeException bei Fehlern/Zeitüberschreitung (Ausgabe wird entfernt)
     */
    public function compress(
        string $input,
        int $inputBytes,
        string $suffix,
        string $output,
        ImportOptions $opts,
        ?callable $progress = null,
        bool $fast = false,
    ): array {
        $total = $inputBytes + strlen($suffix);
        $timeout = $opts->xzTimeoutSeconds ?? (3600 + intdiv($total, 262_144)); // ≥ 256 KiB/s
        $in = @fopen($input, 'rb');
        if ($in === false) {
            throw new \RuntimeException(Translator::t('import.io.work_unreadable', ['path' => $input]));
        }
        @unlink($output);
        $out = @fopen($output, 'xb');
        if ($out === false) {
            fclose($in);
            throw new \RuntimeException(Translator::t('import.io.output_create', ['path' => $output]));
        }
        $proc = proc_open([$this->binary, ...($fast ? self::FAST_ARGS : self::ARGS)], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            fclose($in);
            fclose($out);
            @unlink($output);
            throw new \RuntimeException(Translator::t('import.io.xz_start'));
        }
        foreach ($pipes as $p) {
            stream_set_blocking($p, false);
        }
        $sha = hash_init('sha256');
        $fed = 0;
        $written = 0;
        $buf = '';
        $stderr = '';
        $stdinOpen = true;
        $start = $lastActivity = $lastLog = microtime(true);
        $ok = false;
        try {
            while (true) {
                if ($stdinOpen && $buf === '' && $fed < $total) {
                    if ($fed < $inputBytes) {
                        $chunk = fread($in, (int) min(self::CHUNK, $inputBytes - $fed));
                        if ($chunk === false || $chunk === '') {
                            throw new \RuntimeException(Translator::t('import.io.tar_short'));
                        }
                        $buf = $chunk;
                    } else {
                        $buf = substr($suffix, $fed - $inputBytes);
                    }
                }
                if ($stdinOpen && $buf === '' && $fed >= $total) {
                    fclose($pipes[0]);
                    $stdinOpen = false;
                }
                $read = [$pipes[1], $pipes[2]];
                $write = $stdinOpen && $buf !== '' ? [$pipes[0]] : [];
                $except = null;
                $n = @stream_select($read, $write, $except, 1, 0);
                if ($n === false) {
                    throw new \RuntimeException(Translator::t('import.io.xz_select'));
                }
                if ($write !== []) {
                    $w = @fwrite($pipes[0], $buf);
                    if ($w === false) {
                        throw new \RuntimeException('xz nimmt keine Daten mehr an' . self::tail($stderr));
                    }
                    if ($w > 0) {
                        $fed += $w;
                        $buf = (string) substr($buf, $w);
                        $lastActivity = microtime(true);
                    }
                }
                foreach ($read as $r) {
                    $data = fread($r, self::CHUNK);
                    if ($data === false || $data === '') {
                        continue;
                    }
                    if ($r === $pipes[2]) {
                        $stderr = substr($stderr . $data, -8192);
                        continue;
                    }
                    hash_update($sha, $data);
                    EntryCopy::writeAll($out, $data, Translator::t('import.io.write_staging'));
                    $written += strlen($data);
                    $lastActivity = microtime(true);
                }
                if (feof($pipes[1])) {
                    if (!$stdinOpen) {
                        break;
                    }
                    if (!proc_get_status($proc)['running']) {
                        throw new \RuntimeException('xz wurde vorzeitig beendet' . self::tail($stderr));
                    }
                }
                $now = microtime(true);
                if ($opts->stopRequested()) {
                    throw new ImportInterrupted(Translator::t('import.err.aborted_xz'));
                }
                if ($now - $start > $timeout) {
                    throw new \RuntimeException(Translator::t('import.io.xz_timeout', ['s' => $timeout]));
                }
                if ($now - $lastActivity > $opts->xzStallSeconds) {
                    throw new \RuntimeException(Translator::t('import.err.xz_stalled', ['s' => $opts->xzStallSeconds]) . self::tail($stderr));
                }
                if ($progress !== null && $now - $lastLog >= self::LOG_EVERY_SECONDS) {
                    $lastLog = $now;
                    $progress($fed, $total, $written);
                }
            }
            $rest = stream_get_contents($pipes[2]);
            $stderr = substr($stderr . (is_string($rest) ? $rest : ''), -8192);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($proc);
            $proc = null;
            // 2 = Warnung (Ausgabe vollständig), z. B. weniger Threads wegen des Speicherlimits
            if ($code !== 0 && $code !== 2) {
                throw new \RuntimeException("xz endete mit Code $code" . self::tail($stderr));
            }
            if (trim($stderr) !== '') {
                $this->log->info('xz: ' . trim($stderr));
            }
            if (!fflush($out) || !fsync($out)) {
                throw new \RuntimeException('fsync der .tar.xz fehlgeschlagen');
            }
            $ok = true;
        } finally {
            fclose($in);
            fclose($out);
            if (is_resource($proc)) {
                proc_terminate($proc, 15);
                foreach ($pipes as $p) {
                    if (is_resource($p)) {
                        fclose($p);
                    }
                }
                proc_close($proc);
            }
            if (!$ok) {
                @unlink($output);
            }
        }
        return ['sha256' => hash_final($sha), 'bytes' => $written];
    }

    private static function tail(string $stderr): string
    {
        $t = trim($stderr);
        return $t === '' ? '' : ': ' . mb_substr($t, -300);
    }
}
