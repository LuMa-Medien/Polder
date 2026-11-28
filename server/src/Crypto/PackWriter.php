<?php

declare(strict_types=1);

namespace Polder\Crypto;

/**
 * Schreibt ein verschlüsseltes Vorschau-Paket. Ablauf: new → add() je Vorschau → finish().
 */
final class PackWriter
{
    /** @var resource */
    private $fh;
    private ?string $dek = null;
    private string $pid;
    private string $prefix;
    private int $offset;
    private int $index = 0;
    /** @var list<array{i: int, m: string, v: string, o: int, l: int}> */
    private array $entries = [];
    private bool $finished = false;

    public function __construct(private readonly string $path, string $packId, KeyRing $keys)
    {
        $fh = fopen($path, 'xb');
        if ($fh === false) {
            throw new CryptoException("Paketdatei kann nicht angelegt werden: $path");
        }
        $this->fh = $fh;
        $this->pid = Uuid::toBytes($packId);
        $this->dek = sodium_crypto_aead_xchacha20poly1305_ietf_keygen();
        $this->prefix = random_bytes(16);
        $kek = $keys->currentVersion();
        $head = PackFormat::MAGIC . pack('CCn', 1, 0, $kek) . $this->pid;
        $header = $head . $keys->wrap($this->dek, $head, $kek) . $this->prefix;
        LmcFormat::write($fh, $header);
        $this->offset = strlen($header);
    }

    /**
     * @return array{index: int, offset: int, length: int} Fundstelle für die DB (offset = Beginn des Längenfelds, length = Länge des Chiffrats)
     */
    public function add(string $mediaId, string $variant, string $data): array
    {
        if (!isset(PackFormat::VARIANTS[$variant])) {
            throw new \InvalidArgumentException("Unbekannte Variante $variant");
        }
        $i = $this->index++;
        $plain = Uuid::toBytes($mediaId) . chr(PackFormat::VARIANTS[$variant]) . $data;
        $ct = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, $this->pid . pack('J', $i), $this->prefix . pack('J', $i), $this->dek);
        LmcFormat::write($this->fh, pack('N', strlen($ct)) . $ct);
        $entry = ['i' => $i, 'm' => $mediaId, 'v' => $variant, 'o' => $this->offset, 'l' => strlen($ct)];
        $this->entries[] = $entry;
        $this->offset += 4 + strlen($ct);
        return ['index' => $i, 'offset' => $entry['o'], 'length' => $entry['l']];
    }

    public function count(): int
    {
        return $this->index;
    }

    /** @return int Dateigröße */
    public function finish(): int
    {
        $json = json_encode($this->entries, JSON_THROW_ON_ERROR);
        $ct = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($json, $this->pid . 'index', $this->prefix . "\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xFF", $this->dek);
        LmcFormat::write($this->fh, $ct . pack('J', $this->offset) . pack('N', strlen($ct)) . PackFormat::END_MAGIC);
        $size = $this->offset + strlen($ct) + 16;
        fflush($this->fh);
        fsync($this->fh);
        fclose($this->fh);
        sodium_memzero($this->dek);
        $this->finished = true;
        return $size;
    }

    public function __destruct()
    {
        if (!$this->finished && is_resource($this->fh)) {
            fclose($this->fh);
            @unlink($this->path);
        }
    }
}
