<?php

declare(strict_types=1);

namespace Polder\Http;

use Psr\Http\Message\StreamInterface;

/**
 * Nur lesbarer PSR-7-Stream über einen Generator (Originale, Pakete). Daten werden erst beim
 * Lesen erzeugt; es liegt höchstens ein Stück (z. B. 1 MiB) gleichzeitig im Speicher.
 */
final class GeneratorStream implements StreamInterface
{
    private ?\Generator $generator = null;
    private string $buffer = '';
    private int $position = 0;
    private bool $started = false;
    private bool $done = false;

    /** @param \Closure(): \Generator<int, string> $factory */
    public function __construct(private ?\Closure $factory, private readonly ?int $size = null)
    {
    }

    public function __toString(): string
    {
        try {
            return $this->getContents();
        } catch (\Throwable) {
            return '';
        }
    }

    public function close(): void
    {
        $this->generator = null;
        $this->factory = null;
        $this->buffer = '';
        $this->done = true;
    }

    public function detach()
    {
        $this->close();
        return null;
    }

    public function getSize(): ?int
    {
        return $this->size;
    }

    public function tell(): int
    {
        return $this->position;
    }

    public function eof(): bool
    {
        if ($this->buffer !== '') {
            return false;
        }
        $this->fill();
        return $this->buffer === '' && $this->done;
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        // Zurückspulen vor dem ersten Lesen ist harmlos (Emitter rufen rewind() auf)
        if ($offset === 0 && $whence === SEEK_SET && !$this->started) {
            return;
        }
        throw new \RuntimeException('Stream ist nicht spulbar');
    }

    public function rewind(): void
    {
        $this->seek(0);
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new \RuntimeException('Stream ist nur lesbar');
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function read(int $length): string
    {
        if ($length <= 0) {
            return '';
        }
        if ($this->buffer === '') {
            $this->fill();
        }
        $out = substr($this->buffer, 0, $length);
        $this->buffer = (string) substr($this->buffer, strlen($out));
        $this->position += strlen($out);
        return $out;
    }

    public function getContents(): string
    {
        $out = '';
        while (!$this->eof()) {
            $out .= $this->read(1048576);
        }
        return $out;
    }

    public function getMetadata(?string $key = null)
    {
        return $key === null ? [] : null;
    }

    /** Nächstes nicht-leeres Stück aus dem Generator holen. */
    private function fill(): void
    {
        if ($this->done) {
            return;
        }
        if (!$this->started) {
            $this->started = true;
            if ($this->factory === null) {
                $this->done = true;
                return;
            }
            $this->generator = ($this->factory)();
        } elseif ($this->generator !== null) {
            $this->generator->next();
        }
        while ($this->generator !== null && $this->generator->valid()) {
            $chunk = (string) $this->generator->current();
            if ($chunk !== '') {
                $this->buffer .= $chunk;
                return;
            }
            $this->generator->next();
        }
        $this->done = true;
        $this->generator = null;
    }
}
