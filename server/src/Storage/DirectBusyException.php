<?php

declare(strict_types=1);

namespace Polder\Storage;

/** Alle Schreib-Plätze für Direkt-Uploads belegt (SPOOL_DIRECT_MAX_WRITERS) – gleich erneut versuchen. */
final class DirectBusyException extends StorageException
{
}
