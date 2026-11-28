<?php

declare(strict_types=1);

namespace Polder\Media;

/**
 * Job-eigenes Arbeitsverzeichnis für Medienwerkzeuge (unter spool/tmp): Die Eingabe wird per Hardlink
 * (sonst Kopie) als „src.<endung>“ hineingelegt; nur dieses Verzeichnis wird in die Sandbox eingebunden,
 * die Eingabe zusätzlich schreibgeschützt (ExternalTool::run(..., readOnly: [$src])).
 */
final class ToolWorkdir
{
    /**
     * @template T
     * @param callable(string, string): T $fn erhält (Arbeitsverzeichnis, Pfad der Eingabe darin)
     * @return T
     */
    public static function with(string $parentDir, string $input, string $ext, callable $fn): mixed
    {
        $dir = rtrim($parentDir, '/') . '/tool-' . bin2hex(random_bytes(8));
        if (!@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new \RuntimeException('Arbeitsverzeichnis für Medienwerkzeuge nicht anlegbar');
        }
        try {
            $src = $dir . '/src' . (preg_match('/^[a-z0-9]{1,8}$/', strtolower($ext)) ? '.' . strtolower($ext) : '');
            if (!@link($input, $src) && !@copy($input, $src)) {
                throw new \RuntimeException('Eingabe für Medienwerkzeug nicht bereitstellbar');
            }
            return $fn($dir, $src);
        } finally {
            self::removeDir($dir);
        }
    }

    public static function removeDir(string $dir): void
    {
        foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
            $base = basename($f);
            if ($base === '.' || $base === '..') {
                continue;
            }
            is_dir($f) && !is_link($f) ? self::removeDir($f) : @unlink($f);
        }
        @rmdir($dir);
    }
}
