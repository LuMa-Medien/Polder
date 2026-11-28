<?php

declare(strict_types=1);

namespace Polder\Media;

/** Sync-Cursor passt nicht (mehr) zum Änderungsprotokoll → App macht eine Erstsynchronisierung. */
final class CursorInvalidException extends \RuntimeException
{
}
