<?php

declare(strict_types=1);

namespace Polder\Tests\Support;

/**
 * Test-Stream-Wrapper „hook://<echter Pfad>“: verhält sich wie die echte Datei, führt aber beim
 * ersten Öffnen einen Callback aus. Damit lassen sich Ereignisse „mitten in“ einem Arbeitsschritt
 * simulieren (z. B. Medium wird gelöscht, während storage.store die Spool-Datei liest).
 */
final class HookedFileStream
{
    public const SCHEME = 'hook';

    /** @var (\Closure(): void)|null */
    public static ?\Closure $onOpen = null;

    /** @var resource|null */
    public $context;

    /** @var resource|null */
    private $fh;

    public static function register(): void
    {
        if (!in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }
    }

    public static function unregister(): void
    {
        if (in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_unregister(self::SCHEME);
        }
        self::$onOpen = null;
    }

    public static function url(string $realPath): string
    {
        return self::SCHEME . '://' . $realPath;
    }

    private static function real(string $url): string
    {
        return substr($url, strlen(self::SCHEME) + 3);
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        if (self::$onOpen !== null) {
            $hook = self::$onOpen;
            self::$onOpen = null;
            $hook();
        }
        $fh = @fopen(self::real($path), $mode);
        if ($fh === false) {
            return false;
        }
        $this->fh = $fh;
        return true;
    }

    public function stream_read(int $count): string|false
    {
        return $this->fh === null ? false : fread($this->fh, $count);
    }

    public function stream_write(string $data): int|false
    {
        return $this->fh === null ? false : fwrite($this->fh, $data);
    }

    public function stream_eof(): bool
    {
        return $this->fh === null || feof($this->fh);
    }

    public function stream_seek(int $offset, int $whence = SEEK_SET): bool
    {
        return $this->fh !== null && fseek($this->fh, $offset, $whence) === 0;
    }

    public function stream_tell(): int|false
    {
        return $this->fh === null ? false : ftell($this->fh);
    }

    /** @return array<int|string, int>|false */
    public function stream_stat(): array|false
    {
        return $this->fh === null ? false : fstat($this->fh);
    }

    public function stream_close(): void
    {
        if ($this->fh !== null) {
            fclose($this->fh);
            $this->fh = null;
        }
    }

    /** @return array<int|string, int>|false */
    public function url_stat(string $path, int $flags): array|false
    {
        return @stat(self::real($path));
    }

    public function unlink(string $path): bool
    {
        return @unlink(self::real($path));
    }
}
