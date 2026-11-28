<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\Access\Access;
use Polder\Access\AccessAdmin;
use Polder\Access\Limits;
use Polder\Access\Permissions;
use Polder\Access\Usage;
use Polder\Auth\AuthMiddleware;
use Polder\Http\ApiException;
use Polder\Http\Input;
use Polder\Http\Json;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Verwaltung von Rollen, Organisationen, Rechten und Limits je Konto sowie das Verwaltungsprotokoll
 * (docs/API.md „Rechte, Rollen und Limits“). Konten ohne das jeweilige Recht bekommen 404.
 *
 * Schutz vor Rechte-Ausweitung: Wer nicht Instanz-Administrator ist, kann nur Rechte vergeben, die er selbst hat, und
 * ändert keine Instanz-Administratoren.
 */
final class AccessController
{
    public function __construct(private readonly AccessAdmin $admin, private readonly Usage $usage)
    {
    }

    /** GET /admin/access → Katalog der Rechte (mit Hierarchie) und Limits, Rollen in Organisationen */
    public function catalog(Request $request, Response $response): Response
    {
        AuthMiddleware::access($request)->requireAny(Permissions::ADMIN_USERS, Permissions::ADMIN_ORGS);
        return Json::write($response, [
            'permissions' => Permissions::describe(),
            'limits' => Limits::describe(),
            'orgRoles' => AccessAdmin::ORG_ROLES,
        ])->withHeader('Cache-Control', 'no-store');
    }

    // --- Rollen -----------------------------------------------------------------------------------------

    public function roles(Request $request, Response $response): Response
    {
        AuthMiddleware::access($request)->requireAny(Permissions::ADMIN_USERS, Permissions::ADMIN_ORGS);
        return Json::write($response, ['roles' => $this->admin->roles()])->withHeader('Cache-Control', 'no-store');
    }

    public function createRole(Request $request, Response $response): Response
    {
        $acc = AuthMiddleware::access($request);
        $acc->require(Permissions::ADMIN_ORGS);
        $in = Input::json($request);
        $name = $in->string('name', true, 100);
        $desc = $in->string('description', false, 500);
        [$perms, $limits] = self::roleContent($in);
        $in->validate();
        self::mayGrant($acc, $perms);
        $role = $this->admin->createRole((string) $name, $desc, $perms, $limits, $acc->userId);
        return Json::write($response, $role, 201);
    }

    /** @param array<string, string> $args */
    public function updateRole(Request $request, Response $response, array $args): Response
    {
        $acc = AuthMiddleware::access($request);
        $acc->require(Permissions::ADMIN_ORGS);
        $in = Input::json($request);
        $name = $in->has('name') ? $in->string('name', true, 100) : null;
        $desc = $in->has('description') ? ($in->string('description', false, 500) ?? '') : null;
        [$perms, $limits] = self::roleContent($in, true);
        $in->validate();
        if ($perms !== null) {
            self::mayGrant($acc, $perms);
        }
        return Json::write($response, $this->admin->updateRole((int) $args['id'], $name, $desc, $perms, $limits, $acc->userId));
    }

    /** @param array<string, string> $args */
    public function deleteRole(Request $request, Response $response, array $args): Response
    {
        $acc = AuthMiddleware::access($request);
        $acc->require(Permissions::ADMIN_ORGS);
        $this->admin->deleteRole((int) $args['id'], $acc->userId);
        return Json::noContent($response);
    }

    /** @return array{0: list<string>|null, 1: array<string, int|null>|null} */
    private static function roleContent(Input $in, bool $partial = false): array
    {
        $perms = null;
        if ($in->has('permissions')) {
            $raw = $in->raw('permissions');
            if (!is_array($raw) || !array_is_list($raw)) {
                $in->addError('permissions', 'err.list_of_permissions_expected');
            } else {
                $unknown = array_filter($raw, static fn (mixed $k): bool => !is_string($k) || !Permissions::exists($k));
                if ($unknown !== []) {
                    $in->addError('permissions', 'err.unknown_permission');
                }
                $perms = Permissions::normalize($raw);
            }
        } elseif (!$partial) {
            $perms = [];
        }
        $limits = null;
        if ($in->has('limits')) {
            $raw = $in->raw('limits');
            if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
                $in->addError('limits', 'err.object_name_number_or_null_expected');
            } else {
                [$limits, $errors] = Limits::validate($raw);
                foreach ($errors as $k => $m) {
                    $in->addError($k, $m);
                }
            }
        } elseif (!$partial) {
            $limits = [];
        }
        return [$perms, $limits];
    }

    /**
     * @param list<string> $perms
     * @throws ApiException 403 permission_denied, wenn jemand Rechte vergibt, die er selbst nicht hat
     */
    private static function mayGrant(Access $acc, array $perms): void
    {
        if ($acc->instanceAdmin) {
            return;
        }
        foreach ($perms as $p) {
            if (!$acc->can($p)) {
                throw new ApiException(403, 'permission_denied', 'err.you_can_only_grant_permissions_you_have_yourself', ['permission' => $p]);
            }
        }
    }

    // --- Organisationen ---------------------------------------------------------------------------------

    public function orgs(Request $request, Response $response): Response
    {
        AuthMiddleware::access($request)->require(Permissions::ADMIN_ORGS);
        return Json::write($response, ['orgs' => $this->admin->orgs()])->withHeader('Cache-Control', 'no-store');
    }

    public function createOrg(Request $request, Response $response): Response
    {
        $acc = AuthMiddleware::access($request);
        $acc->require(Permissions::ADMIN_ORGS);
        $in = Input::json($request);
        $name = $in->string('name', true, 100);
        $in->validate();
        return Json::write($response, $this->admin->createOrg((string) $name, $acc->userId), 201);
    }

    /** @param array<string, string> $args */
    public function updateOrg(Request $request, Response $response, array $args): Response
    {
        $acc = AuthMiddleware::access($request);
        $acc->require(Permissions::ADMIN_ORGS);
        $in = Input::json($request);
        $name = $in->string('name', true, 100);
        $in->validate();
        $this->admin->renameOrg((int) $args['id'], (string) $name, $acc->userId);
        return Json::noContent($response);
    }

    /** @param array<string, string> $args */
    public function deleteOrg(Request $request, Response $response, array $args): Response
    {
        $acc = AuthMiddleware::access($request);
        $acc->require(Permissions::ADMIN_ORGS);
        $this->admin->deleteOrg((int) $args['id'], $acc->userId);
        return Json::noContent($response);
    }

    /** @param array<string, string> $args */
    public function members(Request $request, Response $response, array $args): Response
    {
        AuthMiddleware::access($request)->require(Permissions::ADMIN_ORGS);
        return Json::write($response, ['members' => $this->admin->members((int) $args['id'])])->withHeader('Cache-Control', 'no-store');
    }

    /** PUT /admin/orgs/{id}/members/{userId} { "role": "owner|admin|member|viewer" } @param array<string, string> $args */
    public function setMember(Request $request, Response $response, array $args): Response
    {
        $acc = AuthMiddleware::access($request);
        $acc->require(Permissions::ADMIN_ORGS);
        $in = Input::json($request);
        $role = $in->enum('role', AccessAdmin::ORG_ROLES, true);
        $in->validate();
        $this->admin->setMember((int) $args['id'], (int) $args['userId'], (string) $role, $acc->userId);
        return Json::noContent($response);
    }

    /** @param array<string, string> $args */
    public function removeMember(Request $request, Response $response, array $args): Response
    {
        $acc = AuthMiddleware::access($request);
        $acc->require(Permissions::ADMIN_ORGS);
        $this->admin->removeMember((int) $args['id'], (int) $args['userId'], $acc->userId);
        return Json::noContent($response);
    }

    // --- Rechte und Limits je Konto -----------------------------------------------------------------------

    /** @param array<string, string> $args */
    public function userAccess(Request $request, Response $response, array $args): Response
    {
        AuthMiddleware::access($request)->require(Permissions::ADMIN_USERS);
        return Json::write($response, $this->admin->userAccess((int) $args['id'], $this->usage))->withHeader('Cache-Control', 'no-store');
    }

    /**
     * PATCH /admin/users/{id}/access { roleId?, permissions?: { "<recht>": true|false|null }, limits?: { "<name>": Zahl|null|"inherit" } }
     * permissions: true erlauben, false verbieten, null erben; limits: Zahl, null = unbegrenzt, "inherit" = Wert der Rolle.
     *
     * @param array<string, string> $args
     */
    public function updateUserAccess(Request $request, Response $response, array $args): Response
    {
        $acc = AuthMiddleware::access($request);
        $acc->require(Permissions::ADMIN_USERS);
        $in = Input::json($request);
        $roleId = $in->has('roleId') ? $in->int('roleId', true, 1) : null;
        $perms = null;
        if ($in->has('permissions')) {
            $raw = $in->raw('permissions');
            if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
                $in->addError('permissions', 'err.object_permission_true_false_or_null_expected');
            } else {
                $perms = [];
                foreach ($raw as $k => $v) {
                    if (!is_string($k) || !Permissions::exists($k)) {
                        $in->addError('permissions.' . $k, 'err.unknown_permission');
                    } elseif ($v !== null && !is_bool($v)) {
                        $in->addError('permissions.' . $k, 'err.true_false_or_null_expected');
                    } else {
                        $perms[$k] = $v;
                    }
                }
            }
        }
        $limits = null;
        $inherit = [];
        if ($in->has('limits')) {
            $raw = $in->raw('limits');
            if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
                $in->addError('limits', 'err.object_name_number_null_or_inherit_expected');
            } else {
                foreach ($raw as $k => $v) {
                    if ($v === 'inherit' && is_string($k) && Limits::exists($k)) {
                        $inherit[] = $k;
                        unset($raw[$k]);
                    }
                }
                [$limits, $errors] = Limits::validate($raw);
                foreach ($errors as $k => $m) {
                    $in->addError($k, $m);
                }
            }
        }
        $in->validate();
        $id = (int) $args['id'];
        if (!$acc->instanceAdmin) {
            // Ausweitung verhindern: nur eigene Rechte vergeben, keine Instanz-Administratoren ändern
            $target = $this->admin->userAccess($id, $this->usage);
            if ($this->isInstanceAdmin($id)) {
                throw new ApiException(403, 'permission_denied', 'err.only_instance_administrators_can_change_instance', ['permission' => 'instance_admin']);
            }
            foreach ($perms ?? [] as $k => $v) {
                if ($v === true && !$acc->can($k)) {
                    throw new ApiException(403, 'permission_denied', 'err.you_can_only_grant_permissions_you_have_yourself', ['permission' => $k]);
                }
            }
            if ($roleId !== null) {
                foreach ($this->admin->role($roleId)['permissions'] as $p) {
                    if (!$acc->can($p)) {
                        throw new ApiException(403, 'permission_denied', 'err.you_can_only_grant_permissions_you_have_yourself', ['permission' => $p]);
                    }
                }
            }
            unset($target);
        }
        $this->admin->updateUserAccess($id, $roleId, $perms, $limits, $inherit, $acc->userId);
        return Json::write($response, $this->admin->userAccess($id, $this->usage));
    }

    private function isInstanceAdmin(int $userId): bool
    {
        return $this->admin->isInstanceAdmin($userId);
    }

    // --- Protokoll --------------------------------------------------------------------------------------

    /** GET /admin/audit?limit=50&event=…&before=<id> */
    public function audit(Request $request, Response $response): Response
    {
        AuthMiddleware::access($request)->require(Permissions::ADMIN_AUDIT);
        $limit = Input::queryInt($request, 'limit', 50, 1, 200);
        $before = Input::queryString($request, 'before');
        $event = Input::queryString($request, 'event');
        $entries = $this->admin->auditLog($limit, $event, $before !== null && ctype_digit($before) ? (int) $before : null);
        return Json::write($response, ['entries' => $entries])->withHeader('Cache-Control', 'no-store');
    }
}
