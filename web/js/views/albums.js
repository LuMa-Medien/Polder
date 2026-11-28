// Alben-Übersicht wie in der App: Herkunfts-Alben (Kamera, Screenshots, WhatsApp …),
// Google-Fotos-Alben (Takeout), Personen und die festen Sammlungen.

import { h, icon } from '../dom.js';
import { intlTag, number, t } from '../i18n.js';
import { hiddenInTimeline } from '../media.js';

function overview(store) {
  const cats = new Map();
  const albums = new Map();
  const people = new Map();
  const fixed = { favorites: { count: 0, cover: null }, videos: { count: 0, cover: null }, archive: { count: 0, cover: null }, trash: { count: 0, cover: null } };
  const bump = (map, key, rec, extra) => {
    let e = map.get(key);
    if (!e) {
      e = { count: 0, cover: rec, ...extra };
      map.set(key, e);
    }
    e.count++;
  };
  const fix = (k, rec) => {
    fixed[k].count++;
    fixed[k].cover ??= rec;
  };
  for (const r of store.sorted()) {
    const hidden = hiddenInTimeline(r);
    if (!hidden) bump(cats, r.cat === 'other' ? `other\u001f${r.catLabel}` : r.cat, r, { key: r.cat, label: r.catLabel });
    if (!r.trash && !r.linkHidden) {
      for (const a of r.albums || []) bump(albums, a, r);
      for (const p of r.people || []) bump(people, p, r);
      if (r.fav) fix('favorites', r);
      if (r.arch) fix('archive', r);
    }
    if (!hidden && r.video) fix('videos', r);
    if (r.trash) fix('trash', r);
  }
  return { cats, albums, people, fixed };
}

export function albumsView(ctx) {
  const { store, thumbs } = ctx;
  const imgs = new Map(); // mediaId → img[]
  const body = h('div', { class: 'albums-body' });
  const el = h('section', { class: 'view albums' },
    h('header', { class: 'toolbar' }, h('div', { class: 'tb-titles' }, h('h1', { class: 'tb-title' }, t('nav.albums')), h('div', { class: 'tb-sub' }))),
    h('div', { class: 'albums-scroll' }, body));
  const sub = el.querySelector('.tb-sub');

  function card(title, count, cover, href, round = false, iconName = null) {
    const img = h('img', { alt: '', draggable: 'false' });
    img.addEventListener('load', () => img.classList.add('ok'));
    const coverEl = h('div', { class: `album-cover${round ? ' round' : ''}` }, iconName ? icon(iconName, 'album-ph') : null, img);
    if (cover) {
      const url = thumbs.get(cover.id);
      if (url) img.src = url;
      if (!imgs.has(cover.id)) imgs.set(cover.id, []);
      imgs.get(cover.id).push(img);
    }
    return h('a', { class: 'album-card', href, onclick: (e) => { e.preventDefault(); ctx.navigate(href); } },
      coverEl,
      h('div', { class: 'album-title' }, title),
      h('div', { class: 'album-count' }, number(count)));
  }

  function section(title, cards, cls = '') {
    if (!cards.length) return null;
    return h('div', { class: 'album-section' }, h('h2', { class: 'section-title' }, title), h('div', { class: `album-grid ${cls}` }, cards));
  }

  function render() {
    imgs.clear();
    while (body.firstChild) body.firstChild.remove();
    if (!store.loaded && store.items.size === 0) {
      body.append(h('div', { class: 'grid-empty' }, h('div', { class: 'spinner' }), h('div', { class: 'empty-title' }, t('photos.albums.loading'))));
      return;
    }
    const ov = overview(store);
    const catList = [...ov.cats.values()].sort((a, b) => (a.key === 'camera' ? -1 : b.key === 'camera' ? 1 : b.count - a.count));
    const catCards = catList.map((c) => card(c.label, c.count, c.cover,
      c.key === 'other' ? `/alben/herkunft/other/${encodeURIComponent(c.label)}` : `/alben/herkunft/${encodeURIComponent(c.key)}`));
    const albumCards = [...store.albums.values()]
      .filter((a) => ov.albums.has(a.id))
      .sort((a, b) => a.title.localeCompare(b.title, intlTag()))
      .map((a) => {
        const s = ov.albums.get(a.id);
        return card(a.title, s.count, store.get(a.coverMediaId) && !store.get(a.coverMediaId).trash ? store.get(a.coverMediaId) : s.cover, `/alben/${a.id}`);
      });
    const peopleCards = [...store.people.values()]
      .filter((p) => ov.people.has(p.id))
      .sort((a, b) => a.name.localeCompare(b.name, intlTag()))
      .map((p) => card(p.name, ov.people.get(p.id).count, ov.people.get(p.id).cover, `/personen/${p.id}`, true, 'person'));
    const f = ov.fixed;
    const more = [
      card(t('nav.favorites'), f.favorites.count, f.favorites.cover, '/favoriten', false, 'heart'),
      card(t('nav.videos'), f.videos.count, f.videos.cover, '/videos', false, 'videos'),
      card(t('nav.archive'), f.archive.count, f.archive.cover, '/archiv', false, 'archive'),
      card(t('nav.trash'), f.trash.count, f.trash.cover, '/papierkorb', false, 'trash'),
    ];
    body.append(
      ...[
        section(t('photos.albums.all'), catCards),
        section(t('photos.albums.google'), albumCards),
        section(t('photos.albums.people'), peopleCards, 'people'),
        section(t('photos.albums.more'), more),
      ].filter(Boolean),
    );
    sub.textContent = t('photos.albums.sub', { albums: catCards.length + albumCards.length, people: peopleCards.length ? t('photos.albums.sub_people', { n: peopleCards.length }) : '' });
    const covers = [...imgs.keys()].map((id) => store.get(id)).filter(Boolean);
    thumbs.request(covers);
  }

  const unsub = thumbs.subscribe((id, url) => {
    if (id === null) {
      const covers = [...imgs.keys()].map((i) => store.get(i)).filter(Boolean);
      thumbs.request(covers.filter((r) => !thumbs.has(r.id)));
      return;
    }
    for (const img of imgs.get(id) || []) img.src = url;
  });
  const onChange = () => render();
  store.addEventListener('change', onChange);
  render();
  return {
    el,
    destroy() {
      unsub();
      store.removeEventListener('change', onChange);
    },
  };
}
