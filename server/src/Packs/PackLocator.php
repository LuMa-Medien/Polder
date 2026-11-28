<?php

declare(strict_types=1);

namespace Polder\Packs;

use Polder\I18n\Translator;
use Polder\Crypto\KeyRing;
use Polder\Crypto\PackReader;
use Polder\Storage\IntegrityAlarm;
use Polder\Storage\StoragePool;
use Polder\Storage\StorageUnavailableException;

/**
 * Öffnet ein Vorschau-Paket: noch im Spool (verschlüsselt, vor dem Speichern) oder auf seiner Box.
 */
final class PackLocator
{
    public function __construct(
        private readonly StoragePool $pool,
        private readonly KeyRing $keys,
        private readonly IntegrityAlarm $alarm,
    ) {
    }

    /**
     * @param array<string, mixed> $blob Zeile aus blobs (braucht id, box_id, storage_key, spool_path)
     * @throws StorageUnavailableException
     */
    public function open(array $blob): PackReader
    {
        $spool = (string) ($blob['spool_path'] ?? '');
        if ($spool !== '' && is_file($spool)) {
            return $this->checked(new PackReader($spool, $this->keys), $blob);
        }
        if ($blob['box_id'] === null) {
            throw new \RuntimeException('Paketdatei liegt auf keiner Storage Box: ' . $blob['id']);
        }
        $box = $this->pool->boxFor($blob);
        $box->assertAvailable();
        $path = $box->pathFor((string) $blob['storage_key']);
        if (!is_file($path)) {
            // Datei kann kurz nach dem Speichern noch nicht sichtbar sein oder die Box hängt
            $box->assertAvailable();
            throw new \RuntimeException('Paketdatei fehlt: ' . $blob['id']);
        }
        return $this->checked(new PackReader($path, $this->keys), $blob);
    }

    /**
     * Paket-ID im Kopf muss dem Blob entsprechen – sonst nie ausliefern.
     *
     * @param array<string, mixed> $blob
     */
    private function checked(PackReader $reader, array $blob): PackReader
    {
        if ($reader->packId() === (string) $blob['id']) {
            return $reader;
        }
        $this->alarm->raise(
            (string) $blob['id'],
            Translator::m('notify.blob_mismatch.title'),
            Translator::m('notify.blob_mismatch_pack_id.body', ['blob' => (string) $blob['id']]),
            ['pack_id' => $reader->packId()],
            'blob-mismatch',
        );
        throw new \RuntimeException('Paket passt nicht zum Datensatz: ' . $blob['id']);
    }
}
