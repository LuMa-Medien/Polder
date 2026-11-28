<?php

declare(strict_types=1);

namespace Polder\Import;

/** Derselbe Lauf wird bereits von einem anderen Prozess bearbeitet. */
final class ImportLocked extends \RuntimeException
{
}
