<?php

declare(strict_types=1);

namespace Polder\Crypto;

/**
 * Datei ließ sich nicht öffnen oder endete unerwartet (E/A-Fehler, Mount hängt, abgeschnitten).
 * Anders als ein fehlgeschlagener Authentifizierungs-Tag kann das vorübergehend sein.
 */
final class ReadFailedException extends CryptoException
{
}
