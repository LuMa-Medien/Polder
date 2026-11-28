<?php

declare(strict_types=1);

namespace Polder\Import;

/** Die Datei passt auch bei leerem Spool nicht hinein (Mindestfreiplatz würde unterschritten) – nur diese Datei scheitert. */
final class SpoolTooSmall extends \RuntimeException
{
}
