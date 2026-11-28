<?php

declare(strict_types=1);

namespace Polder\Crypto;

/**
 * Hauptschlüssel-Datei fehlt bzw. ist nicht lesbar (z. B. Rechte, Mount). Kein Defekt der
 * verschlüsselten Datei – Aufrufer sollen später erneut versuchen und nichts als „failed“ markieren.
 */
final class KeyUnavailableException extends CryptoException
{
}
