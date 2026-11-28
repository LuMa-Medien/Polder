<?php

declare(strict_types=1);

namespace Polder\Import;

/** Lauf wurde angehalten (Signal oder Test). Zustand ist konsistent, Fortsetzen mit --resume. */
final class ImportInterrupted extends \RuntimeException
{
}
