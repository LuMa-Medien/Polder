// Downloads aus „Dateien“ und aus Backup-Snapshots.
// Mit Service Worker streamt der Browser direkt in den Download-Manager (Dateiname aus
// Content-Disposition, Token nie in der URL, ZIP gestreamt ohne Zwischenspeicher im Browser).
// Ohne Service Worker: ganze Antwort per fetch als Blob, dann Speichern (Rückfallweg).

import { apiFetch } from './api.js';
import { h, toast } from './dom.js';
import { t } from './i18n.js';
import { filenameFromDisposition, imageMimeForName, isOpenableImage } from './names.js';
import { apiDownloadUrl, swActive } from './swbridge.js';
import { ensureUnlocked, unlockHeaders, UnlockCancelled } from './unlock.js';

function saveBlob(blob, filename) {
  const url = URL.createObjectURL(blob);
  const a = h('a', { href: url, download: filename, rel: 'noopener', style: { display: 'none' } });
  document.body.appendChild(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(url), 60_000);
}

function viaServiceWorker(url) {
  // Navigationen (hier in einem unsichtbaren iframe) fängt der Service Worker ab, <a download> nicht.
  const frame = h('iframe', { class: 'hidden', 'aria-hidden': 'true', src: url });
  document.body.appendChild(frame);
  setTimeout(() => frame.remove(), 120_000);
}

/**
 * Eine API-Antwort herunterladen.
 * @param {string} apiPath Pfad ohne „/api/v1“, z. B. „/files/nodes/<id>/content“ (mit Query)
 * @param {{method?: 'GET'|'POST', json?: any, filename?: string, needsUnlock?: boolean}} o
 */
export async function downloadApi(apiPath, { method = 'GET', json, filename = 'download', needsUnlock = false } = {}) {
  if (needsUnlock && !(await ensureUnlocked())) throw new UnlockCancelled();
  if (swActive()) {
    viaServiceWorker(apiDownloadUrl(`/api/v1${apiPath}`, { method, json, needsUnlock }));
    return;
  }
  const res = await apiFetch(apiPath, { method, json, headers: needsUnlock ? unlockHeaders() : {}, cache: 'default' });
  const blob = await res.blob();
  saveBlob(blob, filenameFromDisposition(res.headers.get('Content-Disposition'), filename));
}

/** Eine Datei (aktuelle oder ältere Version) bzw. einen Ordner als ZIP. */
export function downloadNode(node, versionId = null) {
  if (node.kind === 'folder') return downloadApi(`/files/nodes/${node.id}/zip`, { filename: `${node.name}.zip` });
  const q = versionId ? `?version=${encodeURIComponent(versionId)}` : '';
  return downloadApi(`/files/nodes/${node.id}/content${q}`, { filename: node.name });
}

/** Mehrere Knoten desselben Elternordners als ein ZIP (POST /files/zip). */
export function downloadZip(nodes, filename = 'Polder.zip') {
  return downloadApi('/files/zip', { method: 'POST', json: { ids: nodes.map((n) => n.id) }, filename });
}

/** Datei bzw. Ordner (als ZIP) aus einem Snapshot; verlangt das Entsperr-Token des Backup-Passworts. */
export function downloadSnapshotPath(deviceId, snapshotId, entry) {
  const isDir = entry.type === 'dir';
  const base = (entry.name || 'Backup').replace(/^\/$/, 'Backup');
  return downloadApi(`/devices/${deviceId}/snapshots/${snapshotId}/download?path=${encodeURIComponent(entry.path)}`, {
    filename: isDir ? `${base}.zip` : base,
    needsUnlock: true,
  });
}

/** Mehrere Dateien einzeln nacheinander (Suche über verschiedene Ordner). */
export async function downloadEach(nodes) {
  const note = toast(t('files.dl.started', { n: nodes.length }));
  for (const n of nodes) {
    try {
      await downloadNode(n);
    } catch (e) {
      toast(e?.message || t('files.dl.failed'), { error: true });
    }
    await new Promise((r) => setTimeout(r, swActive() ? 700 : 100));
  }
  note?.remove();
}

/** Bild in einem neuen Tab öffnen (Blob-URL, Token bleibt im Header). Andere Typen: nicht unterstützt. */
export async function openInTab(node) {
  if (!isOpenableImage(node)) return downloadNode(node);
  // Tab sofort öffnen (Popup-Blocker), Inhalt folgt nach dem Laden
  const tab = window.open('', '_blank');
  if (tab) tab.opener = null; // der neue Tab braucht keinen Zugriff auf die Oberfläche
  try {
    const res = await apiFetch(`/files/nodes/${node.id}/content`, { cache: 'default' });
    const blob = await res.blob();
    // Typ immer selbst festlegen (nie aus Antwort oder Dateiangabe): sonst ließe sich HTML im eigenen Ursprung öffnen
    const typed = new Blob([blob], { type: imageMimeForName(node.name) });
    const url = URL.createObjectURL(typed);
    if (tab) tab.location.href = url;
    else window.open(url, '_blank', 'noopener');
    setTimeout(() => URL.revokeObjectURL(url), 5 * 60_000);
  } catch (e) {
    tab?.close();
    throw e;
  }
}
