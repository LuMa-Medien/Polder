<?php

declare(strict_types=1);

namespace Polder\Import;

/** Nicht behebbarer Fehler eines Laufs (z. B. Quellverzeichnis fehlt); Lauf steht auf 'failed'. */
final class ImportFailed extends \RuntimeException
{
}
