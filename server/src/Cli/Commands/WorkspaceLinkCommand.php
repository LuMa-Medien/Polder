<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Crypto\Uuid;
use Polder\Workspace\WorkspaceService;

/**
 * Workspace-Links ohne Web-Oberfläche widerrufen (z. B. bei Missbrauch): workspace:link revoke <link-id>.
 * Wirkt sofort wie in der API (Sitzungen beendet, offene Uploads verworfen). IDs zeigt workspace:list.
 */
final class WorkspaceLinkCommand implements Command
{
    public function __construct(private readonly WorkspaceService $workspaces)
    {
    }

    public function name(): string
    {
        return 'workspace:link';
    }

    public function description(): string
    {
        return Translator::t('cli.workspace_link.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        $id = $args[1] ?? '';
        if (($args[0] ?? '') !== 'revoke' || !Uuid::isValid($id)) {
            $out->error(Translator::t('cli.workspace_link.usage'));
            return 2;
        }
        if (!$this->workspaces->revoke(strtolower($id))) {
            $out->error(Translator::t('cli.workspace_link.none'));
            return 1;
        }
        $out->line(Translator::t('cli.workspace_link.revoked'));
        return 0;
    }
}
