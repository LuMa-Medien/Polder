<?php

declare(strict_types=1);

namespace Polder\Storage;

use Polder\Backup\BackupSecrets;
use Polder\Backup\DbCredentials;
use Polder\Crypto\CryptoException;
use Polder\Crypto\KeyRing;
use Polder\Crypto\LmcFormat;
use Polder\Crypto\LmcReader;
use Polder\Crypto\PackFormat;
use Polder\Crypto\PackReader;
use Polder\Db\Database;
use Polder\Workspace\WorkspaceTokens;
use Psr\Log\LoggerInterface;

/**
 * Schlüsselrotation: verschlüsselt die Datenschlüssel aller Blobs mit einer neuen
 * Hauptschlüssel-Version (nur der Dateikopf wird getauscht, nicht die Daten) – ebenso die
 * Datenschlüssel der Backup-Passwörter (user_backup_secrets), der Datenbank-Zugangsdaten (device_db_credentials) und
 * der Workspace-Link-Tokens (workspace_links) und die Köpfe laufender bzw. noch nicht geprüfter Direkt-Uploads, die nur
 * in der Datenbank stehen (direct_uploads.head, blobs.lmc_head).
 * Fortsetzbar: vor jedem Umschreiben wird der alte Kopf in system_state gesichert; nach
 * einem Abbruch mitten im Schreiben wird er beim nächsten Lauf wiederhergestellt.
 * Jede Datei wird auf ihrer eigenen Box umgeschrieben; alle Boxen mit Daten müssen erreichbar sein.
 */
final class KeyRotator
{
    private const PENDING_KEY = 'key-rotate:pending';

    public function __construct(
        private readonly Database $db,
        private readonly StoragePool $pool,
        private readonly KeyRing $keys,
        private readonly LoggerInterface $log,
        private readonly BackupSecrets $backupSecrets,
        private readonly DbCredentials $dbCredentials,
        private readonly WorkspaceTokens $workspaceTokens,
        private readonly \Polder\Setup\InstanceSettings $instanceSettings,
    ) {
    }

    /**
     * @param callable(string): void|null $progress
     * @return array{rotated: int, spool: int, failed: list<string>, secrets: int, dbCredentials: int, workspaceTokens: int, directHeads: int}
     */
    public function rotate(int $to, ?callable $progress = null): array
    {
        if (!$this->keys->hasVersion($to)) {
            throw new CryptoException("Hauptschlüssel Version $to existiert nicht (bin/polder key:generate --version=$to)");
        }
        $this->keys->kek($to); // lesbar und gültig?
        $this->assertBoxesAvailable();
        $this->recoverInterrupted();
        // Backup-Passwörter liegen nur in der DB (schnell, unabhängig von der Box)
        $secrets = $this->backupSecrets->rotate($to);
        $dbCredentials = $this->dbCredentials->rotate($to);
        $workspaceTokens = $this->workspaceTokens->rotate($this->db, $to);
        // Geheime Einstellungen der Verwaltung (SMTP-Zugang, FCM-Dienstkonto …)
        $this->instanceSettings->rotate($to);
        $directHeads = $this->rotateDirectHeads($to);

        $rotated = 0;
        $spool = 0;
        $failed = [];
        $last = '00000000-0000-0000-0000-000000000000';
        while (true) {
            $batch = $this->db->all(
                // nicht „stored“: diese schreibt der Storage-Worker ggf. gerade neu (mit seiner KEK-Version);
                // sie werden nach der Prüfung „verified“ und beim nächsten Lauf erfasst
                "SELECT id, kind, box_id, storage_key, spool_path, state, kek_version FROM blobs
                 WHERE state IN ('verified', 'failed') AND box_id IS NOT NULL AND kek_version IS DISTINCT FROM ? AND id > ?
                 ORDER BY id LIMIT 200",
                [$to, $last],
            );
            if ($batch === []) {
                break;
            }
            foreach ($batch as $b) {
                $last = (string) $b['id'];
                $box = $this->pool->boxFor($b);
                $path = $box->pathFor((string) $b['storage_key']);
                try {
                    $box->assertAvailable();
                    if (!is_file($path)) {
                        throw new StorageException('Datei fehlt auf der Storage Box');
                    }
                    // Dateien (kind „file“) sind LMC1 wie Originale
                    $this->rewrapFile($b['id'], $path, $b['kind'] === 'pack' ? 'pack' : 'original', $to);
                    if ($b['kind'] === 'pack' && is_string($b['spool_path']) && is_file($b['spool_path'])) {
                        $this->rewrapFile($b['id'], $b['spool_path'], 'pack', $to);
                    }
                    // Nicht blind $to eintragen: die Version steht im Dateikopf (Bytes 6..8)
                    clearstatcache(true, $path);
                    $actual = $b['kind'] !== 'pack' ? LmcFormat::kekVersion($path) : PackFormat::kekVersion($path);
                    $this->db->exec('UPDATE blobs SET kek_version = ? WHERE id = ?', [$actual, $b['id']]);
                    if ($actual !== $to) {
                        throw new CryptoException("Dateikopf hat nach dem Umschreiben Version $actual statt $to");
                    }
                    $rotated++;
                    if ($progress !== null && $rotated % 500 === 0) {
                        $progress("$rotated Dateien umgeschlüsselt …");
                    }
                } catch (StorageUnavailableException $e) {
                    throw $e;
                } catch (\Throwable $e) {
                    $failed[] = (string) $b['id'];
                    $this->log->error('Schlüsselrotation fehlgeschlagen', ['blob' => $b['id'], 'error' => $e->getMessage()]);
                }
            }
        }
        // Pakete, die noch verschlüsselt im Spool auf die Speicherung warten
        foreach ($this->db->all("SELECT id, spool_path FROM blobs WHERE kind = 'pack' AND state = 'spooled' AND spool_path IS NOT NULL") as $b) {
            if (is_file((string) $b['spool_path']) && PackFormat::kekVersion((string) $b['spool_path']) !== $to) {
                $this->rewrapFile((string) $b['id'], (string) $b['spool_path'], 'pack', $to);
                $spool++;
            }
        }
        return ['rotated' => $rotated, 'spool' => $spool, 'failed' => $failed, 'secrets' => $secrets, 'dbCredentials' => $dbCredentials, 'workspaceTokens' => $workspaceTokens, 'directHeads' => $directHeads];
    }

    /**
     * Direktmodus: Köpfe, die (noch) nur in der Datenbank stehen, auf den neuen Hauptschlüssel umschlüsseln – laufende
     * Übertragungen (direct_uploads.head) und übernommene Blobs, deren Kopfdatei noch nicht geprüft ist (blobs.lmc_head).
     * Je Zeile mit Bedingung auf den alten Kopf: ein paralleler Abschluss überschreibt nichts.
     */
    private function rotateDirectHeads(int $to): int
    {
        $n = 0;
        foreach ([['direct_uploads', 'blob_id', 'head'], ['blobs', 'id', 'lmc_head']] as [$table, $idCol, $col]) {
            foreach ($this->db->all("SELECT $idCol AS id, $col AS head FROM $table WHERE $col IS NOT NULL") as $r) {
                $old = (string) $r['head'];
                if (strlen($old) !== LmcFormat::PRE_HEADER || (int) unpack('n', substr($old, 6, 2))[1] === $to) {
                    continue;
                }
                $new = LmcFormat::rewrapPre($old, $this->keys, $to);
                $n += $this->db->exec(
                    "UPDATE $table SET $col = ? WHERE $idCol = ? AND $col = ?",
                    [\Polder\Db\Database::bytes($new), $r['id'], \Polder\Db\Database::bytes($old)],
                );
            }
        }
        return $n;
    }

    /**
     * Abgleich DB ↔ Dateikopf: liest die KEK-Version (Bytes 6..8) jeder gesicherten Datei und korrigiert
     * blobs.kek_version, wo sie abweicht. Vor dem Löschen eines alten Hauptschlüssels ausführen
     * (key:rotate --to=N --audit) – danach erfasst die Rotation auch solche Dateien.
     *
     * @param callable(string): void|null $progress
     * @return array{checked: int, corrected: int, unreadable: list<string>}
     */
    public function audit(?callable $progress = null): array
    {
        $this->assertBoxesAvailable();
        $checked = 0;
        $corrected = 0;
        $unreadable = [];
        $last = '00000000-0000-0000-0000-000000000000';
        while (true) {
            $batch = $this->db->all(
                "SELECT id, kind, box_id, storage_key, kek_version FROM blobs
                 WHERE state IN ('stored', 'verified', 'failed') AND box_id IS NOT NULL AND id > ? ORDER BY id LIMIT 500",
                [$last],
            );
            if ($batch === []) {
                break;
            }
            foreach ($batch as $b) {
                $last = (string) $b['id'];
                $box = $this->pool->boxFor($b);
                $path = $box->pathFor((string) $b['storage_key']);
                try {
                    $actual = $b['kind'] !== 'pack' ? LmcFormat::kekVersion($path) : PackFormat::kekVersion($path);
                } catch (\Throwable) {
                    $box->assertAvailable();
                    $unreadable[] = $last;
                    continue;
                }
                $checked++;
                if ($b['kek_version'] === null || (int) $b['kek_version'] !== $actual) {
                    $corrected += $this->db->exec('UPDATE blobs SET kek_version = ? WHERE id = ?', [$actual, $last]);
                }
                if ($progress !== null && $checked % 1000 === 0) {
                    $progress("$checked Dateiköpfe geprüft …");
                }
            }
        }
        return ['checked' => $checked, 'corrected' => $corrected, 'unreadable' => $unreadable];
    }

    /**
     * Alle Boxen, auf denen Blobs liegen, müssen erreichbar sein – sonst bliebe ein Teil der Dateien beim
     * alten Hauptschlüssel, ohne dass der Lauf das bemerkt.
     *
     * @throws StorageUnavailableException
     */
    private function assertBoxesAvailable(): void
    {
        foreach ($this->pool->ids() as $id) {
            if (!$this->pool->isAvailable($id) && $this->pool->hasData($id)) {
                throw new StorageUnavailableException('Storage Box ' . $this->pool->name($id) . ' nicht erreichbar');
            }
        }
    }

    private function rewrapFile(string $blobId, string $path, string $kind, int $to): void
    {
        $headerLen = $kind === 'original' ? 108 : 96;
        $fh = fopen($path, 'rb');
        if ($fh === false) {
            throw new StorageException('Datei nicht lesbar');
        }
        try {
            $head = LmcFormat::readExact($fh, $headerLen);
        } finally {
            fclose($fh);
        }
        $this->db->exec(
            'INSERT INTO system_state (key, value, updated_at) VALUES (?, ?::jsonb, now())
             ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()',
            [self::PENDING_KEY, ['blob_id' => $blobId, 'path' => $path, 'kind' => $kind, 'header' => base64_encode($head)]],
        );
        if ($kind === 'original') {
            LmcFormat::rewrap($path, $this->keys, $to);
            $check = new LmcReader($path, $this->keys);
            if ($check->kekVersion() !== $to) {
                throw new CryptoException('Kopf nach dem Umschreiben unerwartet');
            }
        } else {
            PackFormat::rewrap($path, $this->keys, $to);
            if ((new PackReader($path, $this->keys))->packId() !== $blobId) {
                throw new CryptoException('Paket-ID nach dem Umschreiben unerwartet');
            }
        }
        $this->db->exec('DELETE FROM system_state WHERE key = ?', [self::PENDING_KEY]);
    }

    /** Abbruch mitten im Umschreiben: Datei prüfen und bei Bedarf alten Kopf zurückschreiben. */
    private function recoverInterrupted(): void
    {
        $raw = $this->db->value('SELECT value FROM system_state WHERE key = ?', [self::PENDING_KEY]);
        if ($raw === null) {
            return;
        }
        $p = json_decode((string) $raw, true);
        if (is_array($p) && is_file((string) $p['path'])) {
            $path = (string) $p['path'];
            try {
                $readable = $p['kind'] === 'original'
                    ? (new LmcReader($path, $this->keys))->kekVersion() > 0
                    : (new PackReader($path, $this->keys))->packId() !== '';
                if (!$readable) {
                    throw new CryptoException('Kopf unlesbar');
                }
            } catch (\Throwable) {
                $head = base64_decode((string) $p['header'], true);
                $fh = $head === false ? false : fopen($path, 'r+b');
                if ($fh !== false) {
                    LmcFormat::write($fh, $head);
                    fflush($fh);
                    fsync($fh);
                    fclose($fh);
                    $this->log->warning('Unterbrochene Schlüsselrotation: alter Dateikopf wiederhergestellt', ['blob' => $p['blob_id']]);
                }
            }
        }
        $this->db->exec('DELETE FROM system_state WHERE key = ?', [self::PENDING_KEY]);
    }
}
