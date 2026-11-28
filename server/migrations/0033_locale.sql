-- Sprache je Konto (docs/API.md „Sprache“): en oder de. NULL = Standard der Instanz (Einstellung DEFAULT_LOCALE, sonst en).
ALTER TABLE users ADD COLUMN locale text CHECK (locale IN ('en', 'de'));
