<?php

declare(strict_types=1);

namespace Polder\Storage;

/**
 * Datei war bei erreichbarer Box nicht lesbar bzw. (noch) nicht sichtbar – möglicherweise nur
 * vorübergehend. Scrubbing prüft solche Blobs einmal später erneut, bevor sie „failed“ werden.
 */
final class TransientReadException extends StorageException
{
}
