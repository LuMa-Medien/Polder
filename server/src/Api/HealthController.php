<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\Db\Database;
use Polder\Http\Json;
use Polder\Media\SourceRules;
use Polder\Storage\StoragePool;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;

final class HealthController
{
    public function __construct(
        private readonly Database $db,
        private readonly StoragePool $pool,
        private readonly SourceRules $rules,
        private readonly LoggerInterface $log,
    ) {
    }

    /**
     * Status ohne Details: Datenbank erreichbar, mindestens eine Storage Box kann Neues annehmen und jede Box
     * mit Daten ist eingebunden. Welche Box fehlt, steht nur im Log.
     */
    public function health(Request $request, Response $response): Response
    {
        $ok = true;
        try {
            $ok = (int) $this->db->value('SELECT 1') === 1;
        } catch (\Throwable $e) {
            $this->log->error('Health: Datenbank nicht erreichbar', ['error' => $e->getMessage()]);
            $ok = false;
        }
        if ($ok) {
            $ok = $this->storageOk();
        }
        return Json::write($response, ['status' => $ok ? 'ok' : 'degraded'], $ok ? 200 : 503);
    }

    private function storageOk(): bool
    {
        try {
            $ok = true;
            if (!$this->pool->canAcceptNew()) {
                $this->log->warning('Health: keine Storage Box kann neue Dateien annehmen');
                $ok = false;
            }
            foreach ($this->pool->ids() as $id) {
                if (!$this->pool->isAvailable($id) && $this->pool->hasData($id)) {
                    $this->log->warning('Health: Storage Box mit Daten nicht erreichbar', ['box' => $id]);
                    $ok = false;
                }
            }
            return $ok;
        } catch (\Throwable $e) {
            $this->log->error('Health: Speicherpool nicht prüfbar', ['error' => $e->getMessage()]);
            return false;
        }
    }

    public function sourceRules(Request $request, Response $response): Response
    {
        return Json::write($response, ['version' => $this->rules->version(), 'rules' => $this->rules->rules()]);
    }
}
