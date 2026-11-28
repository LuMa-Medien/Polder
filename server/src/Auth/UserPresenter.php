<?php

declare(strict_types=1);

namespace Polder\Auth;

/** User-Objekt der API. */
final class UserPresenter
{
    /**
     * @param array<string, mixed> $u
     * @return array<string, mixed>
     */
    public static function present(array $u): array
    {
        return [
            'id' => (int) $u['id'],
            'email' => (string) $u['email'],
            'displayName' => $u['display_name'] ?? null,
            'avatarUrl' => $u['avatar_url'] ?? null,
            'isAdmin' => (bool) ($u['is_admin'] ?? false),
            'status' => (string) $u['status'],
            'authSource' => (string) ($u['auth_source'] ?? 'local'),
            // eigene Sprache (en|de) oder null = Standard der Instanz
            'locale' => isset($u['locale']) && is_string($u['locale']) ? $u['locale'] : null,
        ];
    }
}
