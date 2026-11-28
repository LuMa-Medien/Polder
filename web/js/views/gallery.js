// Rasteransichten: Bilder (Zeitleiste), Favoriten, Videos, Archiv, Papierkorb, Alben, Personen, Herkünfte.

import * as actions from '../actions.js';
import { h, icon, iconButton, popupMenu } from '../dom.js';
import { t } from '../i18n.js';
import { Grid, ZOOM_LEVELS } from '../grid.js';

/**
 * @param {object} ctx {store, thumbs, uploader, navigate, openViewer}
 * @param {{filter: object, title: string, back?: string, trash?: boolean, upload?: boolean, empty: object, note?: string}} o
 */
export function galleryView(ctx, o) {
  const { store } = ctx;
  const titleEl = h('h1', { class: 'tb-title' }, typeof o.title === 'function' ? o.title() : o.title);
  const subEl = h('div', { class: 'tb-sub' });
  const zoomOut = iconButton('zoomOut', t('photos.gallery.zoom_out'), () => grid.zoomOut());
  const zoomIn = iconButton('zoomIn', t('photos.gallery.zoom_in'), () => grid.zoomIn());
  const actionsEl = h('div', { class: 'tb-actions' });
  if (o.upload) {
    actionsEl.append(h('button', { type: 'button', class: 'btn btn-tonal', onclick: (e) => uploadMenu(e.currentTarget) }, icon('upload'), h('span', null, t('photos.gallery.upload'))));
  }
  actionsEl.append(zoomOut, zoomIn, iconButton('select', t('photos.gallery.select'), () => updateBars(true)));
  if (o.trash) actionsEl.append(iconButton('more', t('photos.gallery.more'), (e) => popupMenu(e.currentTarget, [{ label: t('photos.gallery.empty_trash'), icon: 'deleteForever', danger: true, onClick: () => actions.emptyTrash(store) }])));

  const toolbar = h('header', { class: 'toolbar' },
    o.back ? iconButton('back', t('photos.gallery.back'), () => ctx.navigate(o.back), 'tb-back') : null,
    h('div', { class: 'tb-titles' }, titleEl, subEl),
    actionsEl);

  const selCount = h('div', { class: 'sel-count' });
  const selActions = h('div', { class: 'sel-actions' });
  const selbar = h('header', { class: 'selbar hidden' },
    iconButton('close', t('photos.gallery.clear_selection'), () => { grid.clearSelection(); updateBars(false); }),
    selCount,
    h('button', { type: 'button', class: 'btn btn-text', onclick: () => grid.selectAll() }, t('photos.gallery.select_all')),
    selActions);

  const grid = new Grid({
    thumbs: ctx.thumbs,
    trash: !!o.trash,
    onOpen: (idx) => ctx.openViewer({ getList: () => store.list(o.filter), index: idx, trash: !!o.trash, onClose: (id) => id && grid.reveal(id) }),
    onSelection: () => updateBars(grid.sel.size > 0),
    onZoom: () => updateZoomButtons(),
  });

  const note = o.note ? h('div', { class: 'view-note' }, icon('info'), h('span', null, o.note)) : null;
  const el = h('section', { class: 'view gallery' }, toolbar, selbar, note, grid.el);

  function uploadMenu(anchor) {
    popupMenu(anchor, [
      { label: t('photos.gallery.pick_files'), icon: 'photos', onClick: () => ctx.uploader.pickFiles() },
      { label: t('photos.gallery.pick_folder'), icon: 'folder', onClick: () => ctx.uploader.pickFolder() },
    ]);
  }

  function updateZoomButtons() {
    zoomIn.disabled = grid.zoom === 0;
    zoomOut.disabled = grid.zoom === ZOOM_LEVELS.length - 1;
    zoomIn.title = t('photos.gallery.zoom_in_now', { level: ZOOM_LEVELS[grid.zoom].label });
    zoomOut.title = t('photos.gallery.zoom_out_now', { level: ZOOM_LEVELS[grid.zoom].label });
  }

  function updateBars(selecting) {
    const n = grid.sel.size;
    const on = selecting || n > 0;
    grid.selectMode = on;
    toolbar.classList.toggle('hidden', on);
    selbar.classList.toggle('hidden', !on);
    grid.el.classList.toggle('selecting', on);
    selCount.textContent = n ? t('photos.gallery.selected', { n }) : t('photos.gallery.select_items');
    while (selActions.firstChild) selActions.firstChild.remove();
    const recs = () => grid.selectedRecs();
    const ids = () => recs().map((r) => r.id);
    const done = () => { grid.clearSelection(); updateBars(false); };
    const btn = (ic, label, fn, cls = '') => h('button', { type: 'button', class: `sel-btn ${cls}`, disabled: n === 0, title: label, onclick: fn }, icon(ic), h('span', null, label));
    if (o.trash) {
      selActions.append(
        btn('restore', t('photos.gallery.restore'), async () => { if (await actions.restore(store, ids())) done(); }),
        btn('deleteForever', t('photos.gallery.delete_forever'), async () => { if (await actions.purge(store, ids())) done(); }, 'danger'),
      );
      return;
    }
    const allFav = n > 0 && recs().every((r) => r.fav);
    const inArchive = o.filter.kind === 'archive';
    selActions.append(
      btn(allFav ? 'heart' : 'heartOutline', allFav ? t('photos.gallery.unfavorite') : t('photos.gallery.favorite'), async () => { await actions.setFavorite(store, ids(), !allFav); updateBars(true); }),
      btn('download', t('photos.gallery.download'), () => actions.downloadMany(recs())),
      btn(inArchive ? 'unarchive' : 'archive', inArchive ? t('photos.gallery.unarchive') : t('photos.gallery.archive'), async () => { await actions.setArchived(store, ids(), !inArchive); done(); }),
      btn('trash', t('photos.gallery.delete'), async () => { if (await actions.moveToTrash(store, ids())) done(); }),
    );
  }

  function refresh() {
    const list = store.list(o.filter);
    grid.setItems(list);
    let videos = 0;
    for (const r of list) if (r.video) videos++;
    const images = list.length - videos;
    const parts = [];
    if (images) parts.push(t('photos.gallery.n_images', { n: images }));
    if (videos) parts.push(t('photos.gallery.n_videos', { n: videos }));
    let sub = parts.join(', ');
    if (store.progress) sub = t('photos.gallery.progress', { n: store.progress.done });
    subEl.textContent = sub;
    if (!list.length) grid.setEmpty(store.loaded ? o.empty : { loading: true, title: t('photos.gallery.loading') });
    if (typeof o.title === 'function') titleEl.textContent = o.title();
  }

  const onChange = () => refresh();
  store.addEventListener('change', onChange);
  store.addEventListener('progress', onChange);
  updateZoomButtons();
  updateBars(false);
  refresh();
  if (typeof o.title === 'function') titleEl.textContent = o.title();
  requestAnimationFrame(() => grid.scroller.focus({ preventScroll: true }));

  return {
    el,
    destroy() {
      store.removeEventListener('change', onChange);
      store.removeEventListener('progress', onChange);
      grid.destroy();
    },
    onKey(e) {
      const mod = e.ctrlKey || e.metaKey;
      if (mod && e.key.toLowerCase() === 'a') {
        grid.selectAll();
        return true;
      }
      if (e.key === 'Escape' && (grid.sel.size || !selbar.classList.contains('hidden'))) {
        grid.clearSelection();
        updateBars(false);
        return true;
      }
      if (e.key === 'Delete' && grid.sel.size) {
        const ids = grid.selectedRecs().map((r) => r.id);
        (o.trash ? actions.purge(store, ids) : actions.moveToTrash(store, ids)).then((ok) => { if (ok) { grid.clearSelection(); updateBars(false); } });
        return true;
      }
      if (!mod && (e.key === '+' || e.key === '=')) {
        grid.zoomIn();
        return true;
      }
      if (!mod && e.key === '-') {
        grid.zoomOut();
        return true;
      }
      return false;
    },
  };
}
