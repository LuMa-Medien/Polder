// Import aus google-services.json (Verwaltung → Einstellungen → Push): Die Datei wird nur im Browser gelesen,
// nichts wird hochgeladen. Ergebnis sind Werte für die Felder FCM_*; gespeichert wird erst mit „Speichern“.

/** Paketname der Polder-App (android/app/build.gradle.kts, applicationId). */
export const POLDER_PACKAGE = 'com.lumamedien.polder';

/**
 * Liest den Inhalt einer google-services.json.
 * Ergebnis: { ok: true, values: { FCM_PROJECT_ID, … }, missing: [Schlüssel ohne Wert] }
 *        oder { ok: false, error: 'invalid_json' | 'no_client', packages: [enthaltene Paketnamen] }.
 */
export function parseGoogleServices(text, pkg = POLDER_PACKAGE) {
  let data;
  try {
    data = JSON.parse(String(text ?? '').replace(/^﻿/, ''));
  } catch {
    return { ok: false, error: 'invalid_json', packages: [] };
  }
  if (!data || typeof data !== 'object' || Array.isArray(data)) return { ok: false, error: 'invalid_json', packages: [] };
  const clients = Array.isArray(data.client) ? data.client : [];
  const packages = clients.map((c) => c?.client_info?.android_client_info?.package_name).filter((p) => typeof p === 'string' && p !== '');
  const client = clients.find((c) => c?.client_info?.android_client_info?.package_name === pkg);
  if (!client) return { ok: false, error: 'no_client', packages };
  const str = (v) => (typeof v === 'string' || typeof v === 'number') && String(v).trim() !== '' ? String(v).trim() : null;
  const candidates = {
    FCM_PROJECT_ID: str(data.project_info?.project_id),
    FCM_SENDER_ID: str(data.project_info?.project_number),
    FCM_ANDROID_APP_ID: str(client.client_info?.mobilesdk_app_id),
    FCM_ANDROID_API_KEY: str(Array.isArray(client.api_key) ? client.api_key[0]?.current_key : null),
  };
  const values = {};
  const missing = [];
  for (const [k, v] of Object.entries(candidates)) {
    if (v === null) missing.push(k);
    else values[k] = v;
  }
  return { ok: true, values, missing };
}
