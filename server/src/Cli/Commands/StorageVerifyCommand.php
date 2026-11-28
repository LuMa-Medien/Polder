<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Crypto\Uuid;
use Polder\Jobs\RetryLater;
use Polder\Storage\StoragePool;
use Polder\Storage\StorageScrubHandler;

final class StorageVerifyCommand implements Command
{
    use SelectsBox;

    public function __construct(private readonly StorageScrubHandler $scrub, private readonly StoragePool $pool)
    {
    }

    public function name(): string
    {
        return 'storage:verify';
    }

    public function description(): string
    {
        return Translator::t('cli.storage_verify.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        $blobIds = null;
        if (isset($opts['blob'])) {
            $id = (string) $opts['blob'];
            if (!Uuid::isValid($id)) {
                $out->error(Translator::t('cli.storage_verify.bad_id'));
                return 2;
            }
            $blobIds = [strtolower($id)];
        }
        $boxIds = null;
        if (isset($opts['box'])) {
            $boxIds = $this->selectedBoxes($this->pool, $opts, $out);
            if ($boxIds === null) {
                return 2;
            }
        }
        $all = isset($opts['all']);
        $maxFiles = isset($opts['max-files']) ? max(1, (int) $opts['max-files']) : ($all || $blobIds !== null ? PHP_INT_MAX : StorageScrubHandler::DEFAULT_FILES);
        $maxBytes = isset($opts['max-gb']) ? (int) ((float) $opts['max-gb'] * 1e9) : ($all || $blobIds !== null ? PHP_INT_MAX : StorageScrubHandler::DEFAULT_BYTES);
        try {
            $r = $this->scrub->run($maxBytes, $maxFiles, $blobIds, $all, $boxIds);
        } catch (RetryLater $e) {
            $out->error(Translator::t('cli.abort', ['reason' => $e->getMessage()]));
            return 1;
        }
        $out->line(Translator::t('cli.storage_verify.result', ['checked' => $r['checked'], 'gb' => sprintf('%.2f', $r['bytes'] / 1e9), 'failed' => $r['failed']]));
        foreach ($r['failures'] as $id) {
            $out->line(Translator::t('cli.storage_verify.error', ['id' => $id]));
        }
        foreach ($r['rechecks'] as $id) {
            $out->line(Translator::t('cli.storage_verify.read_error', ['id' => $id]));
        }
        foreach ($r['skipped_boxes'] as $id) {
            $out->error(Translator::t('cli.storage_verify.unreachable', ['name' => $this->pool->name($id)]));
        }
        if ($blobIds !== null && $r['checked'] === 0) {
            $out->error(Translator::t('cli.storage_verify.not_found'));
            return 1;
        }
        return $r['failed'] === 0 && $r['rechecks'] === [] && $r['skipped_boxes'] === [] ? 0 : 1;
    }
}
