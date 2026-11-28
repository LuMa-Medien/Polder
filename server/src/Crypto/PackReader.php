<?php

declare(strict_types=1);

namespace Polder\Crypto;

/**
 * Liest Vorschau-Pakete: einzelne Einträge per Offset oder alle über den Index.
 */
final class PackReader
{
    /** @var resource */
    private $fh;
    private ?string $dek = null;
    private string $pid;
    private string $prefix;

    public function __construct(string $path, KeyRing $keys)
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            throw new ReadFailedException("Paket nicht lesbar: $path");
        }
        $this->fh = $fh;
        $h = LmcFormat::readExact($fh, PackFormat::HEADER);
        if (substr($h, 0, 4) !== PackFormat::MAGIC) {
            throw new CryptoException('Kein LMP1-Paket');
        }
        $kek = unpack('n', substr($h, 6, 2))[1];
        $this->pid = substr($h, 8, 16);
        $this->dek = $keys->unwrap(substr($h, 24, KeyRing::WRAPPED_DEK_BYTES), substr($h, 0, 24), $kek);
        $this->prefix = substr($h, 96, 16);
    }

    public function __destruct()
    {
        if ($this->dek !== null) {
            sodium_memzero($this->dek);
        }
        if (is_resource($this->fh)) {
            fclose($this->fh);
        }
    }

    public function packId(): string
    {
        return Uuid::fromBytes($this->pid);
    }

    /**
     * @return array{media_id: string, variant: string, data: string}
     */
    public function entry(int $index, int $offset, int $length): array
    {
        fseek($this->fh, $offset);
        $len = unpack('N', LmcFormat::readExact($this->fh, 4))[1];
        if ($len !== $length) {
            throw new CryptoException('Paketeintrag: Länge passt nicht zum Index');
        }
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            LmcFormat::readExact($this->fh, $len),
            $this->pid . pack('J', $index),
            $this->prefix . pack('J', $index),
            $this->dek,
        );
        if ($plain === false || strlen($plain) < 17) {
            throw new CryptoException("Paketeintrag $index beschädigt");
        }
        $variant = array_search(ord($plain[16]), PackFormat::VARIANTS, true);
        return [
            'media_id' => Uuid::fromBytes(substr($plain, 0, 16)),
            'variant' => $variant === false ? 'thumb' : $variant,
            'data' => substr($plain, 17),
        ];
    }

    /** @return list<array{i: int, m: string, v: string, o: int, l: int}> */
    public function index(): array
    {
        fseek($this->fh, -16, SEEK_END);
        $foot = LmcFormat::readExact($this->fh, 16);
        if (substr($foot, 12, 4) !== PackFormat::END_MAGIC) {
            throw new CryptoException('Paketende fehlt (abgeschnitten?)');
        }
        $off = unpack('J', substr($foot, 0, 8))[1];
        $len = unpack('N', substr($foot, 8, 4))[1];
        fseek($this->fh, $off);
        $json = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            LmcFormat::readExact($this->fh, $len),
            $this->pid . 'index',
            $this->prefix . "\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xFF",
            $this->dek,
        );
        if ($json === false) {
            throw new CryptoException('Paketindex beschädigt');
        }
        return json_decode($json, true, 8, JSON_THROW_ON_ERROR);
    }

    /** Prüft alle Einträge; gibt deren Anzahl zurück. */
    public function verifyAll(): int
    {
        $n = 0;
        foreach ($this->index() as $e) {
            $entry = $this->entry($e['i'], $e['o'], $e['l']);
            if ($entry['media_id'] !== $e['m']) {
                throw new CryptoException('Paketeintrag gehört zu anderem Medium als im Index');
            }
            $n++;
        }
        return $n;
    }
}
