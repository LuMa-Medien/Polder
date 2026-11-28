// Aktionen auf Medien (einzeln und gesammelt) – aktualisieren danach den lokalen Index.

import { api, apiFetch } from './api.js';
import { confirmDialog, toast } from './dom.js';
import { t } from './i18n.js';
import { downloadUrl, swActive } from './swbridge.js';

const BATCH_MAX = 500;

/**
 * POST /media/batch in Paketen zu 500.
 * @param {import('./store.js').Store} store
 */
export async function batch(store, ids, action) {
  const media = [];
  const deleted = [];
  for (let i = 0; i < ids.length; i += BATCH_MAX) {
    const res = await api('/media/batch', { method: 'POST', json: { ids: ids.slice(i, i + BATCH_MAX), action } });
    media.push(...res.media);
    deleted.push(...res.deleted);
  }
  if (media.length) store.upsertMedia(media);
  if (deleted.length) store.removeMedia(deleted);
  return { media, deleted };
}

function errorToast(e) {
  toast(e?.message || t('photos.actions.failed'), { error: true });
}

export async function setFavorite(store, ids, on) {
  try {
    await batch(store, ids, on ? 'favorite' : 'unfavorite');
  } catch (e) {
    errorToast(e);
  }
}

export async function setArchived(store, ids, on) {
  try {
    await batch(store, ids, on ? 'archive' : 'unarchive');
    toast(t(on ? 'photos.actions.archived' : 'photos.actions.unarchived', { n: ids.length }), {
      action: t('photos.actions.undo'),
      onAction: () => batch(store, ids, on ? 'unarchive' : 'archive').catch(errorToast),
    });
  } catch (e) {
    errorToast(e);
  }
}

export async function moveToTrash(store, ids) {
  try {
    await batch(store, ids, 'trash');
    toast(t('photos.actions.trashed', { n: ids.length }), {
      action: t('photos.actions.undo'),
      onAction: () => batch(store, ids, 'restore').catch(errorToast),
    });
    return true;
  } catch (e) {
    errorToast(e);
    return false;
  }
}

export async function restore(store, ids) {
  try {
    await batch(store, ids, 'restore');
    toast(t('photos.actions.restored', { n: ids.length }));
    return true;
  } catch (e) {
    errorToast(e);
    return false;
  }
}

export async function purge(store, ids) {
  const ok = await confirmDialog({
    title: ids.length === 1 ? t('photos.actions.purge_title_one') : t('photos.actions.purge_title', { n: ids.length }),
    text: t('photos.actions.purge_text'),
    confirm: t('photos.actions.delete'),
    danger: true,
  });
  if (!ok) return false;
  try {
    const { deleted } = await batch(store, ids, 'purge');
    toast(t('photos.actions.purged', { n: deleted.length }));
    return true;
  } catch (e) {
    errorToast(e);
    return false;
  }
}

export async function emptyTrash(store) {
  const ids = store.list({ kind: 'trash' }).map((r) => r.id);
  if (!ids.length) return;
  const ok = await confirmDialog({
    title: t('photos.actions.empty_title'),
    text: t('photos.actions.empty_text', { n: ids.length }),
    confirm: t('photos.actions.empty_confirm'),
    danger: true,
  });
  if (!ok) return;
  try {
    await api('/trash/empty', { method: 'POST' });
    // Der Server löscht große Papierkörbe im Hintergrund; die Löschungen kommen über den Änderungs-Feed.
    store.removeMedia(ids);
    toast(t('photos.actions.emptying'));
  } catch (e) {
    errorToast(e);
  }
}

export async function saveDescription(store, id, description) {
  const m = await api(`/media/${id}`, { method: 'PATCH', json: { description: description === '' ? null : description } });
  store.upsertMedia([m]);
  return m;
}

/**
 * 360°-Darstellung ändern (PATCH /media/{id}): projection 'equirectangular' | 'dual_fisheye' | null
 * und/oder projectionParams (z. B. { rollDeg: 180 } für ein auf dem Kopf stehendes Bild).
 */
export async function setProjection(store, id, patch) {
  const m = await api(`/media/${id}`, { method: 'PATCH', json: patch });
  store.upsertMedia([m]);
  return m;
}

function clickDownload(href, filename = '') {
  const a = document.createElement('a');
  a.href = href;
  a.download = filename;
  a.rel = 'noopener';
  a.style.display = 'none';
  document.body.appendChild(a);
  a.click();
  a.remove();
}

/**
 * Original herunterladen. Mit Service Worker streamt der Browser direkt in den Download-Manager
 * (Dateiname aus Content-Disposition); sonst ganze Datei als Blob.
 */
export async function downloadOriginal(rec) {
  if (swActive()) {
    // Navigationen (hier in einem unsichtbaren iframe) fängt der Service Worker ab, <a download> nicht.
    // Die Antwort ist „attachment“ → der Browser streamt sie direkt in seinen Download-Manager.
    const frame = document.createElement('iframe');
    frame.className = 'hidden';
    frame.setAttribute('aria-hidden', 'true');
    frame.src = downloadUrl(rec.id);
    document.body.appendChild(frame);
    setTimeout(() => frame.remove(), 120_000);
    return;
  }
  const res = await apiFetch(`/media/${rec.id}/original`, { cache: 'default' });
  const blob = await res.blob();
  const url = URL.createObjectURL(blob);
  clickDownload(url, rec.name || `${rec.id}${rec.ext ? '.' + rec.ext : ''}`);
  setTimeout(() => URL.revokeObjectURL(url), 60_000);
}

/** Mehrere Originale nacheinander (der Browser fragt beim ersten Mal, ob mehrere Downloads erlaubt sind). */
export async function downloadMany(recs) {
  if (recs.length > 10) {
    const ok = await confirmDialog({
      title: t('photos.actions.dl_title', { n: recs.length }),
      text: t('photos.actions.dl_text'),
      confirm: t('photos.actions.dl_confirm'),
    });
    if (!ok) return;
  }
  const note = toast(t('photos.actions.dl_started', { n: recs.length }));
  for (let i = 0; i < recs.length; i++) {
    try {
      await downloadOriginal(recs[i]);
    } catch (e) {
      errorToast(e);
    }
    await new Promise((r) => setTimeout(r, swActive() ? 700 : 100));
  }
  note?.remove();
}
