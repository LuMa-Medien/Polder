<?php

declare(strict_types=1);

namespace Polder\Storage;

/** Storage Box gerade nicht erreichbar – später erneut versuchen, kein Fehler im eigentlichen Sinn. */
final class StorageUnavailableException extends StorageException
{
}
