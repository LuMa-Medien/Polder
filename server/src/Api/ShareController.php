<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\Access\Limits;
use Polder\Access\Usage;
use Polder\Auth\AuthMiddleware;
use Polder\Files\FilePresenter;
use Polder\Files\FileRepository;
use Polder\Files\ShareService;
use Polder\Http\Input;
use Polder\Http\Json;
use Polder\Http\Time;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** Freigaben und Einladungen (docs/API.md „Freigaben“). */
final class ShareController
{
    public function __construct(
        private readonly ShareService $shares,
        private readonly Usage $usage,
        private readonly FileRepository $repo,
        private readonly FilePresenter $presenter,
    ) {
    }

    /** @param array<string, string> $args */
    public function members(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $rows = $this->shares->members($ctx->userId, Input::uuidArg($args['id'] ?? null));
        return Json::write($response, ['members' => array_map(self::member(...), $rows)]);
    }

    /** @param array<string, string> $args */
    public function invite(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $id = Input::uuidArg($args['id'] ?? null);
        $in = Input::json($request);
        $email = $in->string('email', true, 254);
        $role = $in->enum('role', ShareService::ROLES, true);
        $message = $in->string('message', false, 2000);
        $in->validate();
        $this->usage->check(AuthMiddleware::access($request), Limits::SHARES);
        $result = $this->shares->invite($ctx->userId, $id, (string) $email, (string) $role, $message);
        return Json::write($response, self::member($result['member']) + ['mailSent' => $result['mail_sent']], 201);
    }

    /** @param array<string, string> $args */
    public function patch(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $id = Input::uuidArg($args['id'] ?? null);
        $in = Input::json($request);
        $role = $in->enum('role', ShareService::ROLES, true);
        $in->validate();
        return Json::write($response, self::member($this->shares->changeRole($ctx->userId, $id, (string) $role)));
    }

    /** @param array<string, string> $args */
    public function delete(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $this->shares->remove($ctx->userId, Input::uuidArg($args['id'] ?? null));
        return Json::noContent($response);
    }

    public function shared(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        $roots = $this->shares->sharedWithMe($ctx->userId);
        $rows = [];
        foreach ($this->repo->findMany($ctx->userId, array_column($roots, 'node_id')) as $r) {
            $rows[(string) $r['id']] = $r;
        }
        $items = [];
        foreach ($roots as $s) {
            $row = $rows[$s['node_id']] ?? null;
            if ($row === null) {
                continue;
            }
            $items[] = $this->presenter->present($row) + [
                'sharedBy' => ['id' => $s['owner_id'], 'displayName' => $s['owner_name'], 'email' => $s['owner_email']],
                // eigene Mitgliedschaft: Verlassen über DELETE /files/shares/{membership.id}
                'membership' => ['id' => $s['member_id'], 'role' => $s['role']],
            ];
        }
        return Json::write($response, ['items' => $items]);
    }

    public function invitations(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        $list = array_map(static fn (array $r): array => [
            'id' => (string) $r['id'],
            'folderName' => (string) $r['folder_name'],
            'role' => (string) $r['role'],
            'invitedBy' => ['displayName' => $r['inviter_name'], 'email' => $r['inviter_email']],
            'invitedAt' => Time::iso($r['invited_at']),
            'expiresAt' => Time::iso($r['token_expires_at']),
        ], $this->shares->invitations($ctx->userId));
        return Json::write($response, ['invitations' => $list]);
    }

    /** @param array<string, string> $args */
    public function accept(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $nodeId = $this->shares->accept($ctx->userId, Input::uuidArg($args['id'] ?? null));
        return Json::write($response, $this->presenter->present($this->repo->get($ctx->userId, $nodeId)));
    }

    /** @param array<string, string> $args */
    public function decline(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $this->shares->decline($ctx->userId, Input::uuidArg($args['id'] ?? null));
        return Json::noContent($response);
    }

    public function acceptToken(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        $in = Input::json($request);
        $token = $in->string('token', true, 200, '/^[A-Za-z0-9_-]+$/');
        $in->validate();
        $nodeId = $this->shares->acceptToken($ctx->userId, (string) $token);
        return Json::write($response, $this->presenter->present($this->repo->get($ctx->userId, $nodeId)));
    }

    /**
     * @param array<string, mixed> $m Zeile aus share_members (+ user_name)
     * @return array<string, mixed>
     */
    private static function member(array $m): array
    {
        return [
            'id' => (string) $m['id'],
            'email' => (string) $m['email'],
            'user' => $m['user_id'] === null ? null : ['id' => (int) $m['user_id'], 'displayName' => $m['user_name'] ?? null],
            'role' => (string) $m['role'],
            'state' => (string) $m['state'],
            'invitedAt' => Time::iso($m['invited_at']),
            'acceptedAt' => Time::iso($m['accepted_at']),
        ];
    }
}
