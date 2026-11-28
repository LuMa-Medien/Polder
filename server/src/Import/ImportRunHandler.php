<?php

declare(strict_types=1);

namespace Polder\Import;

use Polder\Jobs\JobHandler;
use Polder\Jobs\RetryLater;
use Polder\Jobs\StopSignal;
use Polder\Media\SandboxUnavailableException;
use Polder\Notify\Notifier;
use Psr\Log\LoggerInterface;
use Polder\I18n\Translator;

/**
 * Job „import.run“ (Queue import): führt einen Takeout-Importlauf aus bzw. setzt ihn fort.
 * Payload: run_id, optional retry_errors (bool), max_pending_gb (int).
 */
final class ImportRunHandler implements JobHandler
{
    public function __construct(
        private readonly ImportRunner $runner,
        private readonly Notifier $notifier,
        private readonly LoggerInterface $log,
        private readonly StopSignal $stop,
    ) {
    }

    public function handle(array $payload): void
    {
        $runId = (string) ($payload['run_id'] ?? '');
        if ($runId === '') {
            throw new \InvalidArgumentException(Translator::t('import.err.run_id_missing'));
        }
        $maxGb = isset($payload['max_pending_gb']) && is_numeric($payload['max_pending_gb'])
            ? (int) ((float) $payload['max_pending_gb'] * 1073741824) : null;
        try {
            $this->runner->run($runId, new ImportOptions(
                retryErrors: (bool) ($payload['retry_errors'] ?? false),
                maxPendingBytes: $maxGb,
                progress: fn (string $line) => $this->log->debug($line),
                // SIGTERM des Workers (Neustart, Deploy): zwischen zwei Dateien sauber anhalten
                shouldStop: fn (): bool => $this->stop->requested(),
            ));
        } catch (ImportLocked $e) {
            throw new RetryLater($e->getMessage(), 120);
        } catch (ImportInterrupted $e) {
            // angehalten: später an derselben Stelle fortsetzen (zählt nicht als Versuch)
            throw new RetryLater(Translator::t('import.err.paused', ['msg' => $e->getMessage()]), 30);
        } catch (SandboxUnavailableException $e) {
            $this->log->critical('Takeout-Import: Sandbox für Medienwerkzeuge startet nicht', ['run' => $runId, 'error' => $e->getMessage()]);
            $this->notifier->send(
                Notifier::CRITICAL,
                Translator::m('import.sandbox.title'),
                Translator::m('import.sandbox.body'),
                'sandbox-unavailable',
                3600,
            );
            throw new RetryLater(Translator::t('import.err.sandbox_retry'), 600);
        } catch (ImportFailed $e) {
            // nicht behebbar/unvollständig: Lauf steht auf 'failed'; Job nicht wiederholen. Details nur im Log und im Bericht.
            $this->log->error('Takeout-Import fehlgeschlagen', ['run' => $runId, 'error' => $e->getMessage()]);
            $this->notifier->send(
                Notifier::WARNING,
                Translator::m('import.notify.failed_title'),
                Translator::m('import.notify.failed_body', ['id' => $runId]),
                'takeout-failed:' . $runId,
            );
        } catch (\InvalidArgumentException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // Der Worker meldet Ausnahmetexte per Push/Mail: Details (Dateinamen, SQL) nur ins Log
            $this->log->error('Takeout-Import: unerwarteter Fehler', ['run' => $runId, 'exception' => $e]);
            throw new \RuntimeException(Translator::t('import.err.internal', ['id' => $runId]));
        }
    }
}
