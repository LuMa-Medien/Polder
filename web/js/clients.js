// Vom eigenen Server gebaute Clients (GET /clients, polder-build-clients): Auswahl je Plattform und sichere
// Download-Adressen (nur Pfade unter /downloads/ auf diesem Server). Reine Logik, getestet in tests/clients.test.mjs.

const SHA256 = /^[0-9a-f]{64}$/;
const FILE = /^[A-Za-z0-9._-]{1,128}$/;
// Auf einem Mac gebaute macOS-App: liefert die API aus (GET /api/v1/clients/macos/Polder.pkg)
const API_URL = /^\/api\/v1\/clients\/macos\/[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/;

/**
 * Downloads für eine Plattform (windows, macos, linux, android), neueste zuerst; ungültige Einträge fallen weg.
 * @param {any} manifest Antwort von GET /clients
 * @param {string} platform
 */
export function downloadsFor(manifest, platform) {
  const files = Array.isArray(manifest?.files) ? manifest.files : [];
  return files
    .filter((f) => f && f.platform === platform && typeof f.file === 'string' && FILE.test(f.file) && SHA256.test(String(f.sha256 || '')))
    .map((f) => ({ ...f, url: typeof f.url === 'string' && API_URL.test(f.url) ? f.url : `/downloads/${encodeURIComponent(f.file)}` }))
    .sort((a, b) => String(b.builtAt || '').localeCompare(String(a.builtAt || '')));
}

/**
 * Downloads einer Plattform für „Gerät hinzufügen“: das Hauptpaket (Installer, Paket bzw. App; neuestes) und die
 * reinen Agent-Programme je Prozessor (amd64 vor arm64). Ohne Hauptpaket ist main null.
 */
export function platformDownloads(manifest, platform) {
  const list = downloadsFor(manifest, platform);
  const main = list.find((f) => f.kind !== 'agent') || null;
  const order = { amd64: 0, arm64: 1 };
  const agents = list.filter((f) => f.kind === 'agent')
    .filter((f, i, all) => all.findIndex((g) => g.arch === f.arch) === i)
    .sort((a, b) => (order[a.arch] ?? 9) - (order[b.arch] ?? 9) || String(a.arch).localeCompare(String(b.arch)));
  return { main, agents };
}

/** Hinweise zu Drittkomponenten (THIRD_PARTY_NOTICES.txt unter /downloads/) oder null (noch nicht gebaut). */
export function noticesOf(manifest) {
  const n = manifest?.notices;
  if (!n || typeof n.file !== 'string' || !FILE.test(n.file) || n.file.startsWith('.') || !SHA256.test(String(n.sha256 || ''))) return null;
  return { file: n.file, sha256: n.sha256, url: `/downloads/${encodeURIComponent(n.file)}` };
}

/** Kurzform der Prüfsumme für die Anzeige (volle Summe zum Kopieren). */
export function shortSha(sha) {
  return typeof sha === 'string' && sha.length >= 16 ? `${sha.slice(0, 8)}…${sha.slice(-8)}` : '';
}
