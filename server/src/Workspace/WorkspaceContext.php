<?php

declare(strict_types=1);

namespace Polder\Workspace;

/**
 * Gültiger Workspace-Link der aktuellen Anfrage (Request-Attribut „workspace“, ohne Konto). Entsteht nur über
 * WorkspaceAccess::lookup(): Link aktiv und nicht abgelaufen, Workspace vorhanden, Konto aktiv, Zielordner
 * vorhanden, eigener Ordner des Kontos und nicht im Papierkorb.
 */
final class WorkspaceContext
{
    public const ATTRIBUTE = 'workspace';

    public function __construct(
        public readonly string $linkId,
        public readonly string $workspaceId,
        public readonly string $workspaceName,
        public readonly int $ownerId,
        public readonly string $ownerName,
        /** Zielordner (Wurzel des sichtbaren Teilbaums) */
        public readonly string $folderId,
        public readonly string $label,
        public readonly bool $canUpload,
        public readonly bool $canView,
        public readonly bool $passwordRequired,
        public readonly int $passwordVersion,
        /** ohne Passwortschutz immer true, sonst nur mit gültiger Sitzung */
        public readonly bool $unlocked,
        public readonly ?string $expiresAt,
        public readonly int $maxFileBytes,
        public readonly bool $needsTouch,
    ) {
    }
}
