<?php

declare(strict_types=1);

namespace Polder\Media;

/**
 * Die Sandbox (bubblewrap) für Medienwerkzeuge startet nicht – Infrastrukturfehler, kein Defekt der
 * Datei: nichts als „erledigt“ markieren, später erneut, Administrator alarmieren.
 */
final class SandboxUnavailableException extends \RuntimeException
{
}
