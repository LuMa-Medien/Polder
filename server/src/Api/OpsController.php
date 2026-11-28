<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\I18n\Translator;
use Polder\Access\DashboardFilter;
use Polder\Access\DeviceAccess;
use Polder\Access\Permissions;
use Polder\Auth\AuthMiddleware;
use Polder\Backup\DeviceRepository;
use Polder\Http\ApiException;
use Polder\Http\Input;
use Polder\Http\Json;
use Polder\Metrics\Connectivity;
use Polder\Metrics\OpsDetails;
use Polder\Metrics\OpsDetailsInput;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Betriebsdetails eines Servers (docs/API.md „Dashboard: Betriebsdetails eines Servers (Drill-down)“): nur für den
 * Eigentümer mit App-/Browser-Sitzung (Agent-Token → 403), fremde/unbekannte Geräte → 404. Nur Anzeige und eine
 * Dashboard-Einstellung („nicht mehr überwachen“) – am Server selbst wird nichts ausgeführt.
 */
final class OpsController
{
    public function __construct(
        private readonly DeviceRepository $devices,
        private readonly OpsDetails $details,
        private readonly Connectivity $connectivity,
        private readonly DeviceAccess $access,
    ) {
    }

    /**
     * GET /devices/{id}/ops → { reportedAt, tls, updates, failedUnits, http5xx, http, errorLog, dbLoad, processes, truncated,
     * certIgnores, software, runtime, availability }
     *
     * @param array<string, string> $args
     */
    public function get(Request $request, Response $response, array $args): Response
    {
        $id = $this->ownDevice($request, $args, Permissions::DASHBOARD_OPS);
        $d = $this->details->load($id) + ['availability' => $this->connectivity->summary($id)];
        return Json::write($response, DashboardFilter::opsDetails($d, AuthMiddleware::access($request)));
    }

    /**
     * GET /devices/{id}/ops/packages → { reportedAt, packages: [{ name, version }], total, truncated } (vollständige Paketliste)
     *
     * @param array<string, string> $args
     */
    public function packages(Request $request, Response $response, array $args): Response
    {
        $id = $this->ownDevice($request, $args, 'dashboard.ops.software');
        return Json::write($response, $this->details->packages($id));
    }

    /**
     * PUT /devices/{id}/ops/cert-ignores { "fingerprints": ["sha256-hex", …] } → 204 (ersetzt die Liste)
     *
     * @param array<string, string> $args
     */
    public function putCertIgnores(Request $request, Response $response, array $args): Response
    {
        $id = $this->ownDevice($request, $args, 'dashboard.ops.tls', true);
        $in = Input::json($request);
        $raw = $in->raw('fingerprints');
        $fingerprints = [];
        if (!is_array($raw) || !array_is_list($raw)) {
            $in->addError('fingerprints', 'err.list_of_fingerprints_expected');
        } elseif (count($raw) > OpsDetails::MAX_IGNORES) {
            $in->addError('fingerprints', Translator::m('err.max_certificates', ['max' => OpsDetails::MAX_IGNORES]));
        } else {
            foreach ($raw as $fp) {
                $fp = OpsDetailsInput::fingerprint($fp);
                if ($fp === null) {
                    $in->addError('fingerprints', 'err.sha_256_fingerprint_as_hex_64_characters_expecte');
                    break;
                }
                $fingerprints[$fp] = true;
            }
        }
        $in->validate();
        $this->details->setIgnores($id, array_keys($fingerprints));
        return Json::noContent($response);
    }

    /** @param array<string, string> $args */
    private function ownDevice(Request $request, array $args, string $permission, bool $manage = false): string
    {
        $ctx = AuthMiddleware::context($request);
        $id = Input::uuidArg($args['id'] ?? null);
        DeviceController::denyAgent($this->devices, $ctx->userId, $ctx->sessionId);
        $acc = AuthMiddleware::access($request);
        $acc->require(Permissions::DASHBOARD_VIEW);
        $acc->require($permission);
        $this->access->find($acc, $id, $manage) ?? throw ApiException::notFound();
        return $id;
    }
}
