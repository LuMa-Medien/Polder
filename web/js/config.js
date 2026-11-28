// Polder – Web-Oberfläche: feste Einstellungen.

// Instanzspezifisches (Google-Client-ID, Server-Adresse, Downloads) steht nicht hier: Die Oberfläche holt es
// zur Laufzeit vom eigenen Server (GET /auth/config, GET /clients) bzw. nimmt die eigene Adresse (location.origin).

/** API auf derselben Domain (docs/API.md). */
export const API_BASE = '/api/v1';

/** Wird als appVersion an POST /auth/google geschickt und unter „Geräte“ angezeigt. */
export const WEB_VERSION = 'web-0.1.0';

/** Seitengröße beim ersten Laden aller Medien (Server: höchstens 1000). */
export const MEDIA_PAGE_SIZE = 1000;

/** Abstand für die Abfrage des Änderungs-Feeds. */
export const SYNC_INTERVAL_MS = 60_000;

/** Pakete (LMB1) nur bis zu dieser Gesamtgröße je Monat laden, sonst einzelne Vorschauen. */
export const PACK_MAX_BYTES = 48 * 1024 * 1024;

/** Speicherbudget für Vorschaubilder im Arbeitsspeicher. */
export const THUMB_CACHE_BYTES = 256 * 1024 * 1024;

/** Originale bis zu dieser Größe werden in der Einzelansicht direkt angezeigt (sonst große Vorschau). */
export const ORIGINAL_DISPLAY_MAX_BYTES = 60 * 1024 * 1024;

/** Upload-Stücke (Server empfiehlt 8 MiB, höchstens 16 MiB). */
export const UPLOAD_CHUNK_BYTES = 8 * 1024 * 1024;

/** Installationsbefehl für Linux-Server und -Rechner: Agent vom eigenen Server (docs/KONZEPT-DATEIEN-BACKUP.md 6). */
export function agentLinuxCommand(origin = globalThis.location?.origin || 'https://polder.example.org') {
  return `curl -fsSL ${String(origin).replace(/\/+$/, '')}/agent/install.sh | sudo bash`;
}
