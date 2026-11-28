<?php

declare(strict_types=1);

namespace Polder\Media;

/** Datei ist kein (lesbares) MP4/MOV oder die gezielte Teil-Entschlüsselung passt nicht ins Budget. */
final class Mp4Exception extends \RuntimeException
{
}
