<?php

declare(strict_types=1);

namespace Polder\Backup;

/** Datei des Ordnerbaum-Zwischenspeichers beschädigt oder passt nicht zur Bindung (wird verworfen). */
final class TreeCorrupt extends \RuntimeException
{
}
