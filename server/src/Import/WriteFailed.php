<?php

declare(strict_types=1);

namespace Polder\Import;

/** Schreibfehler am Ziel (Spool, Arbeitsfläche) – kein Defekt des gelesenen Eintrags. */
final class WriteFailed extends \RuntimeException
{
}
