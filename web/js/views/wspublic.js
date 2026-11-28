// Öffentliche Workspace-Seite #/w/lws_… (docs/API.md „Workspaces“): ohne Anmeldung, ohne Navigation der
// normalen Oberfläche, hell/dunkel nach System. Je nach Link: Ablagebereich zum Hochladen (Dateien und
// ganze Ordner, Fortschritt je Datei, fortsetzbar, optional „Dein Name“) und/oder Dateiliste mit
// Ordnernavigation, Vorschau, Download und „Alles als ZIP“. Dateien mit Pflicht zur Urhebernennung
// (children[].attribution) sind in Liste/Raster gekennzeichnet, „Nur mit Urhebernennung“ filtert die geladenen
// Einträge, die Einzelansicht zeigt die Leiste mit „Credit kopieren“ (fileviewer.js).
//
// Vorschauen (docs/API.md „Vorschauen für Dateien“): Vorschaubilder nur für Einträge mit preview.thumb und nur,
// wenn sie sichtbar werden (GET …/nodes/{id}/thumb mit Header-Token, gedrosselt wegen des Rate-Limits von
// 120 Anfragen/min je IP). Die Einzelansicht (fileviewer.js) zeigt Bilder und 360°-Fotos über …/large, Videos
// und 360°-Videos über die signierte Adresse mit ?inline=1 (360°-Abspielversionen mit playbackId, „Original (volle
// Qualität)“ per Range über die signierte Adresse); PDF öffnet weiterhin in einem neuen Tab.
//
// Das Token steht nur im Speicher und im Fragment der Adresse (für das Neuladen) und geht ausschließlich im
// Header „X-Workspace-Token“ an den Server (wsclient.js). Downloads laufen über die signierte Adresse aus
// POST …/download, die nur angenommen wird, wenn sie auf den eigenen Download-Pfad zeigt. Datei- und
// Ordnernamen kommen von Fremden: sie werden nur als Text eingesetzt (dom.js h(), nie innerHTML).

import { copyText, openModal, replaceChildren } from '../dialogs.js';
import { h, icon, iconButton, popupMenu, toast } from '../dom.js';
import { labels, quote, t } from '../i18n.js';
import { dateTime, parseIso } from '../dates.js';
import { FileList } from '../filelist.js';
import { isViewable } from '../filepreview.js';
import { FileViewer } from '../fileviewer.js';
import { formatBytes } from '../fmt.js';
import { nextSort } from '../names.js';
import { installDropZone } from '../upload.js';
import { collectDropTree } from '../uploadcore.js';
import { NodeThumbs } from '../nodethumbs.js';
import { ThumbAttacher } from '../thumbui.js';
import { inlineUrl, previewKind } from '../workspaces.js';
import { WorkspaceClient } from '../wsclient.js';
import { WorkspaceUploader } from '../wsupload.js';
import { passwordInput } from './backuppw.js';
import { consentForm, creditBlock } from './wsconsentui.js';
import { anyCreditRequired, creditFilterSummary, creditText, filterCreditRequired, nodeCredit } from '../wsconsent.js';

const NAME_KEY = 'polder.ws.uploader';
const MODE_KEY = 'polder.ws.view';
const SORT_LABELS = labels('files.sort', ['name', 'modified', 'size']);

function readPref(key, fallback) {
  try {
    return (key === NAME_KEY ? sessionStorage : localStorage).getItem(key) ?? fallback;
  } catch {
    return fallback;
  }
}

function writePref(key, value) {
  try {
    (key === NAME_KEY ? sessionStorage : localStorage).setItem(key, value);
  } catch {
    /* nur eine Bequemlichkeit */
  }
}

/** Datei über die (geprüfte) signierte Adresse speichern; der Name kommt aus Content-Disposition. */
function startDownload(url) {
  const a = h('a', { href: url, download: '', rel: 'noopener', class: 'hidden' });
  document.body.appendChild(a);
  a.click();
  a.remove();
}

/**
 * @param {string} token Workspace-Token aus dem Fragment
 * @returns {{el: HTMLElement, destroy: () => void}}
 */
export function workspacePublicView(token) {
  let info = null;
  let destroyed = false;
  let uploader = null;
  let removeDrop = null;
  let browser = null;
  let lockedMessage = '';

  const client = new WorkspaceClient(token, { onLocked: () => locked() });
  const main = h('main', { class: 'ws-main' });
  const el = h('div', { class: 'ws-root' },
    h('header', { class: 'ws-top' }, h('img', { src: '/favicon.svg', alt: '', class: 'ws-logo' }), h('span', null, 'Polder')),
    main,
    h('footer', { class: 'ws-foot' }, t('files.pub.footer')));

  // --- Zustände ----------------------------------------------------------------------------
  function showLoading() {
    replaceChildren(main, h('div', { class: 'ws-center' }, h('div', { class: 'spinner' })));
  }

  function showMessage({ title, text, iconName = 'warning', retry = false }) {
    document.title = 'Polder';
    replaceChildren(main, h('div', { class: 'login-card ws-card' }, icon(iconName, 'login-state-icon'), h('h1', null, title), h('p', { class: 'login-sub' }, text),
      retry ? h('div', { class: 'card-actions' }, h('button', { type: 'button', class: 'btn', onclick: load }, t('files.v.retry'))) : null));
  }

  function showError(e) {
    if (e?.status === 404) {
      showMessage({ title: t('files.pub.invalid_title'), text: t('files.pub.invalid_text') });
    } else if (e?.status === 429) {
      showMessage({ title: t('files.pub.wait_title'), text: t('files.pub.wait_text'), iconName: 'hourglass', retry: true });
    } else {
      showMessage({ title: t('files.pub.offline_title'), text: e?.message || t('files.pub.offline_text'), retry: true });
    }
  }

  function showPassword() {
    document.title = t('files.wsv.page_title', { name: info?.name || t('files.pub.workspace') });
    const pw = passwordInput(t('files.pub.password'), { autocomplete: 'current-password' });
    const submit = h('button', { type: 'submit', class: 'btn ws-wide' }, t('files.pub.open'));
    const form = h('form', { class: 'ws-pw-form', novalidate: true, onsubmit: async (e) => {
      e.preventDefault();
      const value = pw.input.value;
      if (!value) return pw.field.setError(t('files.pub.enter_pw'));
      pw.field.setError('');
      submit.disabled = true;
      try {
        await client.unlock(value);
        if (destroyed) return;
        lockedMessage = '';
        await load({ afterUnlock: true });
      } catch (err) {
        if (destroyed) return;
        submit.disabled = false;
        if (err?.status === 403) pw.field.setError(t('files.pub.pw_wrong'));
        else if (err?.status === 429) {
          const min = err.retryAfter ? Math.max(1, Math.ceil(err.retryAfter / 60)) : 15;
          pw.field.setError(t('files.pub.pw_rate', { min }));
        } else if (err?.status === 404) showError(err);
        else pw.field.setError(err?.message || t('files.pub.pw_failed'));
        pw.input.select();
      }
    } }, pw.field, submit);
    replaceChildren(main, h('div', { class: 'login-card ws-card' }, icon('key', 'login-state-icon'),
      h('h1', null, info?.name || t('files.pub.workspace')),
      h('p', { class: 'login-sub' }, lockedMessage || t('files.pub.pw_protected')), form));
    pw.input.focus();
  }

  /** 401 während der Nutzung (Sitzung abgelaufen, Passwort geändert): erneut nach dem Passwort fragen. */
  function locked() {
    if (destroyed || !info || (info.passwordRequired && !info.unlocked)) return;
    info = { ...info, passwordRequired: true, unlocked: false };
    lockedMessage = t('files.pub.session_expired');
    browser?.destroy();
    browser = null;
    showPassword();
  }

  // --- Seite --------------------------------------------------------------------------------
  function showReady(afterUnlock) {
    document.title = t('files.wsv.page_title', { name: info.name });
    const owner = info.ownerName || t('files.pub.owner_fallback');
    const expires = parseIso(info.expiresAt);
    const hero = h('section', { class: 'ws-hero' },
      h('h1', { class: 'ws-title' }, info.name),
      h('p', { class: 'ws-sub' }, [info.ownerName ? t('files.pub.shared_by', { name: info.ownerName }) : null, expires !== null ? t('files.pub.valid_until', { date: dateTime(expires) }) : null].filter(Boolean).join(' · ')));
    const parts = [hero];
    if (info.canUpload) parts.push(uploadSection(owner));
    if (info.canView) {
      browser?.destroy();
      browser = browseSection();
      parts.push(browser.el);
    }
    if (!info.canUpload && !info.canView) parts.push(h('div', { class: 'card' }, h('p', { class: 'card-note flush' }, t('files.pub.nothing'))));
    replaceChildren(main, ...parts);
    if (afterUnlock && uploader) {
      // Uploads, die an der abgelaufenen Sitzung gescheitert sind, laufen mit der neuen weiter
      for (const it of uploader.items) if (it.state === 'error' && it.locked) { it.locked = false; uploader.retry(it); }
    }
  }

  // Das Upload-Fenster (mit Warteschlange) bleibt über eine erneute Passworteingabe hinweg bestehen;
  // die Felder der jeweils angezeigten Seite stehen in `ui`.
  const ui = { form: null, doneBox: null, showDone: null, nameError: () => null, consent: () => null };

  function ensureUploader() {
    if (uploader) {
      uploader.maxBytes = info.maxFileBytes ?? null;
      return;
    }
    uploader = new WorkspaceUploader(client, {
      maxBytes: info.maxFileBytes ?? null,
      uploaderName: () => ui.consent()?.uploaderName || '',
      onFinished: (s) => ui.showDone?.(s),
      onChange: () => { if (uploader.active()) ui.doneBox?.classList.add('hidden'); },
      onLocked: () => locked(),
      onConsentRejected: () => consentRejected(),
    });
    // Auch Dateien aus den Auswahlfeldern des Uploaders laufen über add: dann das Fenster zeigen
    const baseAdd = uploader.add.bind(uploader);
    // Angaben (Name, Urhebernennung, Nutzungsrecht) gelten für alle Dateien dieser Auswahl
    uploader.add = (entries) => {
      if (!entries.length) return;
      const blocked = ui.nameError();
      if (blocked) {
        toast(blocked, { error: true });
        return;
      }
      const consent = ui.consent();
      uploader.el.classList.remove('hidden');
      baseAdd(consent ? entries.map((e) => ({ ...e, consent })) : entries);
    };
    removeDrop = installDropZone({
      drop: async (dt) => {
        if (!info?.canUpload || (info.passwordRequired && !info.unlocked)) return;
        const tree = await collectDropTree(dt);
        if (!tree.files.length && tree.emptyDirs.length) toast(t('files.pub.no_empty_dirs'), { error: true });
        uploader.add(tree.files);
      },
      hint: () => ({ title: t('files.pub.drop_title', { name: info?.name || t('files.pub.workspace') }), sub: t('files.pub.drop_sub') }),
    });
  }

  /** 422 wegen geändertem Nutzungsrechtstext: Info neu laden und erneut bestätigen lassen. */
  let consentReload = null;
  function consentRejected() {
    if (consentReload) return;
    consentReload = client.info().then((res) => {
      if (destroyed || !res) return;
      info = res;
      ui.form?.update(info, { message: t('files.pub.consent_changed') });
    }).catch(() => {}).finally(() => { consentReload = null; });
  }

  /** Nach erneuter Bestätigung: abgelehnte Dateien mit den neuen Angaben erneut hochladen. */
  function retryRejected(payload) {
    for (const it of uploader?.items || []) {
      if (it.state === 'error' && it.consentRejected) {
        it.consentRejected = false;
        it.consent = payload;
        uploader.retry(it);
      }
    }
  }

  function uploadSection(owner) {
    ensureUploader();
    uploader.el.classList.toggle('hidden', !uploader.items.length);
    const form = consentForm(info, { name: readPref(NAME_KEY, ''), owner, onName: (v) => writePref(NAME_KEY, v), onChange: () => updateLock() });
    const canFolder = 'webkitdirectory' in document.createElement('input');
    const pickFiles = () => {
      if (nameError()) return;
      uploader.pickFiles();
    };
    const pickFolder = () => {
      if (nameError()) return;
      uploader.pickFolder();
    };
    const nameError = () => (form.check() ? null : form.state().blocked || t('files.pub.check_fields'));
    const drop = h('div', { class: 'ws-drop', role: 'button', tabindex: '0', 'aria-label': t('files.pub.pick_aria'),
      onclick: pickFiles, onkeydown: (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); pickFiles(); } } },
    icon('upload', 'ws-drop-icon'),
    h('div', { class: 'ws-drop-title' }, t('files.pub.drop_here')),
    h('div', { class: 'ws-drop-sub' }, canFolder ? t('files.pub.or_pick_folders') : t('files.pub.or_tap')));
    const buttons = h('div', { class: 'ws-pick' },
      h('button', { type: 'button', class: 'btn', onclick: pickFiles }, icon('file'), h('span', null, t('files.pub.pick_files'))),
      canFolder ? h('button', { type: 'button', class: 'btn btn-tonal', onclick: pickFolder }, icon('folder'), h('span', null, t('files.pub.pick_folder'))) : null);
    const max = info.maxFileBytes ? t('files.pub.max_per_file', { size: formatBytes(info.maxFileBytes) }) : '';
    // Ohne Bestätigung des Nutzungsrechts (bzw. mit ungültigen Angaben) ist der Ablagebereich gesperrt
    const lockHint = h('p', { class: 'ws-lock-hint hidden', role: 'status', 'aria-live': 'polite' });
    function updateLock() {
      const s = form.state();
      const lockedNow = !s.ready;
      drop.classList.toggle('disabled', lockedNow);
      drop.setAttribute('aria-disabled', lockedNow ? 'true' : 'false');
      for (const b of buttons.querySelectorAll('button')) b.disabled = lockedNow;
      lockHint.textContent = lockedNow ? s.blocked || '' : '';
      lockHint.classList.toggle('hidden', !lockedNow);
      if (!lockedNow) retryRejected(s.payload);
    }
    const doneBox = h('div', { class: 'ws-done hidden', role: 'status', 'aria-live': 'polite' });
    function showDone(s) {
      if (!s.done && !s.failed) return;
      const lines = [];
      if (s.done) lines.push(h('strong', null, t('files.pub.done_files', { n: s.done })));
      if (s.failed) lines.push(h('span', { class: 'danger' }, t('files.pub.failed_files', { n: s.failed })));
      const renamed = s.renamed.length
        ? h('div', { class: 'ws-renamed' }, t('files.pub.renamed'),
          ...s.renamed.slice(0, 10).map((r, i) => [i ? ', ' : '', quote(r.to)]), s.renamed.length > 10 ? t('files.pub.and_more', { n: s.renamed.length - 10 }) : '')
        : null;
      replaceChildren(doneBox, icon(s.failed ? 'warning' : 'cloudDone', 'ws-done-icon'), h('div', null, ...lines, renamed));
      doneBox.classList.remove('hidden');
    }
    Object.assign(ui, { form, doneBox, showDone, nameError, consent: () => form.state().payload });
    updateLock();
    return h('section', { class: 'card ws-upload', 'aria-label': t('files.pub.upload_aria') },
      info.canView ? h('h2', { class: 'card-title' }, t('files.pub.upload_title')) : null,
      h('p', { class: 'ws-hint' }, info.canView
        ? t('files.pub.upload_hint_view')
        : t('files.pub.upload_hint_only', { owner })),
      form.el, lockHint, drop, buttons,
      h('p', { class: 'field-hint' }, t('files.pub.resume_hint', { max })),
      doneBox, uploader.el);
  }

  // --- Ansehen ---------------------------------------------------------------------------------
  function browseSection() {
    let folderId = 'root';
    let crumbs = [];
    let items = [];
    let nextCursor = null;
    let seq = 0;
    let loaded = false;
    let loadError = null;
    let mode = readPref(MODE_KEY, 'list') === 'grid' ? 'grid' : 'list';
    let creditOnly = false; // Filter „Nur mit Urhebernennung“ (über die geladenen Einträge)
    let loadingAll = false;
    const sort = { sort: 'name', order: 'asc' };
    const names = new Map([['root', info.name]]); // Ordner-ID → Name (für die Brotkrumen)
    // Vorschaubilder: gedrosselt (filepreview.js THUMB_LIMITS.workspace), nur sichtbare, über Ordnerwechsel zwischengespeichert
    const thumbs = new NodeThumbs({ area: 'workspace', maxBytes: 32 * 1024 * 1024, fetchThumb: (n, signal) => client.thumb(n.id, signal) });
    const thumbUi = new ThumbAttacher(thumbs, { root: el, margin: '200px' });
    let viewer = null;

    const crumbsEl = h('nav', { class: 'crumbs ws-crumbs', 'aria-label': t('files.v.path') });
    const actions = h('div', { class: 'ws-browse-actions' });
    const content = h('div', { class: 'ws-content' });
    const more = h('button', { type: 'button', class: 'btn btn-tonal files-more hidden', onclick: () => load(false) }, t('files.v.load_more'));
    const countEl = h('div', { class: 'ws-count' });
    const filterEl = h('div', { class: 'fl-filters hidden', role: 'group', 'aria-label': t('files.v.filter') });
    const list = new FileList({
      columns: ['modified', 'size'],
      selectable: false,
      sortable: true,
      onOpen: (n) => open(n),
      onMenu: (nodes, pos) => menu(nodes[0], pos.x || pos.y ? { getBoundingClientRect: () => ({ left: pos.x, right: pos.x, top: pos.y, bottom: pos.y, width: 0, height: 0 }) } : pos.el),
      onSort: (key) => {
        Object.assign(sort, nextSort(sort, key));
        list.setSort(sort.sort, sort.order);
        load(true);
      },
      thumb: (n, iconEl) => thumbUi.attach(n, iconEl),
    });
    list.setMode(mode);
    list.setSort(sort.sort, sort.order);
    const section = h('section', { class: 'ws-browse', 'aria-label': t('files.pub.content_aria') },
      h('div', { class: 'ws-browse-head' }, crumbsEl, actions), filterEl, countEl, content, more);

    function resetThumbs() {
      viewer?.close();
      thumbUi.reset();
    }

    function go(id, name, { push = true } = {}) {
      if (name) names.set(id, name);
      folderId = id;
      if (push) {
        try {
          history.pushState({ wsFolder: id }, '', location.href);
        } catch {
          /* Verlauf ist nur eine Bequemlichkeit */
        }
      }
      load(true);
    }

    const onPop = (e) => {
      const id = e.state?.wsFolder || 'root';
      if (id !== folderId) go(id, null, { push: false });
    };
    window.addEventListener('popstate', onPop);

    async function open(n) {
      if (n.kind === 'folder') return go(n.id, n.name);
      if (isViewable(n)) return view(n);
      if (previewKind(n) === 'pdf') return openPdf(n);
      return download(n);
    }

    async function download(n) {
      try {
        const url = await client.downloadUrl(n ? n.id : 'root');
        startDownload(url);
        toast(!n ? t('files.pub.zip_starting') : n.kind === 'folder' ? t('files.pub.zip_folder', { name: n.name }) : t('files.pub.dl_starting'));
      } catch (e) {
        if (e?.status !== 401) toast(e?.status === 404 ? t('files.pub.gone') : e?.message || t('files.v.download_failed'), { error: true });
      }
    }

    /** Quelle der Einzelansicht: große Vorschau mit Header-Token, sonst die signierte Adresse (?inline=1). */
    const source = {
      thumbUrl: (n) => thumbs.get(n),
      async image(n, variant, signal) {
        if (variant === 'large') {
          const blob = await client.large(n.id, signal);
          return blob ? new Blob([blob], { type: 'image/webp' }) : null;
        }
        return inlineUrl(await client.downloadUrl(n.id));
      },
      /** playback: 360°-Abspielversion (signierte Adresse mit playbackId) oder null = die Datei selbst */
      async video(n, signal, onProgress, playback = null) {
        const fresh = async () => inlineUrl(await client.downloadUrl(n.id, playback?.playbackId || null));
        // Die signierte Adresse gilt 10 min: läuft sie beim Spulen ab, holt die Ansicht eine neue (renew)
        return { src: await fresh(), renew: fresh };
      },
      /** Range-Zugriff auf das Original über die signierte Adresse (vor Ablauf bzw. nach 403/404 eine neue). */
      range: (n) => client.rangeSource(n.id, n.size ?? 0),
      download: (n) => download(n),
    };

    /** Angezeigte Einträge (mit Filter nur Dateien mit Pflicht zur Urhebernennung). */
    const shown = () => (creditOnly ? filterCreditRequired(items) : items);

    function setCreditOnly(on) {
      creditOnly = on;
      resetThumbs();
      list.setItems(shown());
      render();
    }

    /** Alle weiteren Seiten nachladen, damit der Filter den ganzen Ordner erfasst. */
    async function loadAll() {
      if (loadingAll) return;
      loadingAll = true;
      renderFilter();
      try {
        while (nextCursor && !destroyed) {
          const before = nextCursor;
          await load(false);
          if (loadError || nextCursor === before) break;
        }
      } finally {
        loadingAll = false;
        if (!destroyed) renderFilter();
      }
    }

    function renderFilter() {
      const show = loaded && (creditOnly || anyCreditRequired(items));
      filterEl.classList.toggle('hidden', !show);
      if (!show) return replaceChildren(filterEl);
      replaceChildren(filterEl,
        h('button', { type: 'button', class: `fl-filter${creditOnly ? ' active' : ''}`, 'aria-pressed': creditOnly ? 'true' : 'false', onclick: () => setCreditOnly(!creditOnly) },
          creditOnly ? icon('check', 'fl-mini') : h('span', { class: 'fl-credit-sign', 'aria-hidden': 'true' }, '©'),
          h('span', null, t('files.v.credit_only'))),
        creditOnly && nextCursor ? h('span', { class: 'fl-filter-note' }, t('files.v.filter_note')) : null,
        creditOnly && nextCursor ? h('button', { type: 'button', class: 'btn btn-text btn-small', disabled: loadingAll, onclick: loadAll }, loadingAll ? t('files.v.loading') : t('files.v.load_all')) : null);
    }

    /** Einzelansicht; geblättert wird zwischen den anzeigbaren Dateien des geöffneten Ordners. */
    function view(n) {
      viewer?.close();
      const nodes = shown().filter((x) => x.kind === 'file' && isViewable(x));
      const v = new FileViewer({
        nodes,
        source,
        prefetch: 1, // nur die nächste große Vorschau vorab (Rate-Limit)
        onClose: (last) => {
          if (viewer === v) viewer = null;
          if (last && !destroyed) list.focusRow(last.id);
        },
      });
      viewer = v;
      v.open(Math.max(0, nodes.findIndex((x) => x.id === n.id)));
    }

    /** PDF im neuen Tab (Browser-Ansicht): den Tab sofort öffnen (Popup-Blocker), die Adresse folgt. */
    async function openPdf(n) {
      const tab = window.open('', '_blank');
      if (tab) tab.opener = null;
      try {
        const src = inlineUrl(await client.downloadUrl(n.id));
        if (tab) tab.location.href = src;
        else window.open(src, '_blank', 'noopener');
      } catch (e) {
        tab?.close();
        if (e?.status !== 401) toast(e?.message || t('files.pub.preview_failed'), { error: true });
      }
    }

    function menu(n, anchor) {
      const entries = [];
      if (n.kind === 'folder') entries.push({ label: t('files.v.open'), icon: 'folder', onClick: () => open(n) });
      else if (isViewable(n)) entries.push({ label: t('files.v.view_item'), icon: 'visibility', onClick: () => view(n) });
      else if (previewKind(n) === 'pdf') entries.push({ label: t('files.v.open_new_tab'), icon: 'openNew', onClick: () => openPdf(n) });
      entries.push({ label: n.kind === 'folder' ? t('files.v.download_zip') : t('files.v.download'), icon: n.kind === 'folder' ? 'zip' : 'download', onClick: () => download(n) });
      if (creditBlock(n.attribution)) entries.push({ label: t('files.pub.credit_menu'), icon: 'person', onClick: () => creditDialog(n) });
      popupMenu(anchor, entries);
    }

    function creditDialog(n) {
      const copy = creditText(nodeCredit(n));
      const m = openModal({ title: n.name, label: t('files.pub.credit_title', { name: n.name }), content: creditBlock(n.attribution),
        actions: [
          copy ? h('button', { type: 'button', class: 'dlg-btn', onclick: async () => {
            const ok = await copyText(copy);
            toast(ok ? t('files.fv.credit_copied') : t('files.fv.copy_failed'), { error: !ok });
          } }, t('files.fv.copy_credit')) : null,
          h('button', { type: 'button', class: 'dlg-btn', onclick: () => m.close() }, t('files.dlg.close')),
        ].filter(Boolean) });
    }

    function sortMenu(anchor) {
      const entries = [];
      for (const key of ['name', 'modified', 'size']) {
        for (const order of ['asc', 'desc']) {
          const active = sort.sort === key && sort.order === order;
          entries.push({ label: `${SORT_LABELS[key]} ${order === 'asc' ? '↑' : '↓'}${active ? '  ✓' : ''}`, icon: order === 'asc' ? 'arrowUp' : 'arrowDown', onClick: () => {
            sort.sort = key;
            sort.order = order;
            list.setSort(key, order);
            load(true);
          } });
        }
      }
      popupMenu(anchor, entries);
    }

    function renderActions() {
      replaceChildren(actions,
        h('button', { type: 'button', class: 'btn btn-tonal btn-small', disabled: !items.length, onclick: () => download(null) }, icon('zip'), h('span', null, t('files.pub.zip_all'))),
        iconButton('sort', t('files.v.sort'), (e) => sortMenu(e.currentTarget)),
        iconButton(mode === 'list' ? 'viewGrid' : 'viewList', mode === 'list' ? t('files.v.grid_view') : t('files.v.list_view'), () => {
          mode = mode === 'list' ? 'grid' : 'list';
          writePref(MODE_KEY, mode);
          list.setMode(mode);
          renderActions();
        }));
    }

    function renderCrumbs() {
      replaceChildren(crumbsEl);
      const parts = [{ id: 'root', name: info.name }, ...crumbs];
      parts.forEach((p, i) => {
        const last = i === parts.length - 1;
        if (last) crumbsEl.append(h('span', { class: 'crumb current', 'aria-current': 'page' }, p.name));
        else crumbsEl.append(h('button', { type: 'button', class: 'crumb', onclick: () => go(p.id, p.name) }, p.name), icon('chevronRight', 'crumb-sep'));
      });
    }

    function render() {
      renderCrumbs();
      renderActions();
      renderFilter();
      if (!loaded) {
        replaceChildren(content, h('div', { class: 'ws-center' }, h('div', { class: 'spinner' })));
        countEl.textContent = '';
        more.classList.add('hidden');
        return;
      }
      if (loadError && !items.length) {
        const gone = loadError.status === 404;
        replaceChildren(content, h('div', { class: 'grid-empty static' }, icon('warning', 'empty-icon'),
          h('div', { class: 'empty-title' }, gone ? t('files.v.folder_not_found') : t('files.v.load_error')),
          h('div', { class: 'empty-text' }, gone ? t('files.pub.folder_gone') : loadError.message || ''),
          h('button', { type: 'button', class: 'btn', onclick: () => (gone && folderId !== 'root' ? go('root') : load(true)) }, gone && folderId !== 'root' ? t('files.pub.to_start') : t('files.v.retry'))));
        countEl.textContent = '';
        more.classList.add('hidden');
        return;
      }
      const visible = shown();
      if (!visible.length && creditOnly) {
        replaceChildren(content, h('div', { class: 'grid-empty static' }, icon('info', 'empty-icon'),
          h('div', { class: 'empty-title' }, t('files.v.no_credit_files')),
          h('div', { class: 'empty-text' }, nextCursor ? t('files.v.no_credit_more') : t('files.v.no_credit_here')),
          h('button', { type: 'button', class: 'btn btn-tonal', onclick: () => setCreditOnly(false) }, t('files.v.clear_filter'))));
      } else if (!visible.length) {
        replaceChildren(content, h('div', { class: 'grid-empty static' }, icon('folder', 'empty-icon'), h('div', { class: 'empty-title' }, t('files.pub.empty'))));
      } else {
        replaceChildren(content, list.el);
      }
      const folders = visible.filter((n) => n.kind === 'folder').length;
      const files = visible.length - folders;
      countEl.textContent = creditOnly
        ? creditFilterSummary(files, !!nextCursor)
        : [folders ? t('files.v.folders', { n: folders }) : null, files ? t('files.v.files', { n: files }) : null].filter(Boolean).join(', ') + (nextCursor ? t('files.v.more_follow') : '');
      more.classList.toggle('hidden', !nextCursor);
    }

    async function load(reset = true) {
      const my = ++seq;
      if (reset) {
        loaded = false;
        resetThumbs();
        render();
      }
      try {
        const res = await client.children(folderId, { cursor: reset ? undefined : nextCursor, sort: sort.sort, order: sort.order });
        if (my !== seq || destroyed) return;
        const got = Array.isArray(res?.items) ? res.items : [];
        if (reset) {
          // path beginnt unterhalb des Zielordners; fehlt der geöffnete Ordner am Ende, wird er ergänzt
          crumbs = (Array.isArray(res?.path) ? res.path : []).filter((p) => p && p.id && p.id !== 'root').map((p) => ({ id: p.id, name: String(p.name ?? '') }));
          if (folderId !== 'root' && crumbs[crumbs.length - 1]?.id !== folderId) crumbs.push({ id: folderId, name: names.get(folderId) || t('files.pub.folder_fallback') });
          for (const c of crumbs) names.set(c.id, c.name);
          items = got;
          list.setItems(shown());
        } else {
          items = items.concat(got);
          list.appendItems(creditOnly ? filterCreditRequired(got) : got);
        }
        nextCursor = res?.nextCursor || null;
        loadError = null;
      } catch (e) {
        if (my !== seq || destroyed) return;
        if (e?.status === 401) return; // Passwortabfrage läuft (locked)
        loadError = e;
      }
      loaded = true;
      render();
    }

    render();
    load(true);
    return {
      el: section,
      destroy() {
        resetThumbs();
        thumbs.clear();
        window.removeEventListener('popstate', onPop);
      },
    };
  }

  // --- Laden ------------------------------------------------------------------------------------
  async function load({ afterUnlock = false } = {}) {
    if (!afterUnlock) showLoading();
    try {
      const res = await client.info();
      if (destroyed) return;
      info = res || {};
      if (info.passwordRequired && !info.unlocked) {
        client.clearSession();
        showPassword();
      } else showReady(afterUnlock);
    } catch (e) {
      if (destroyed) return;
      if (e?.status === 401 && info) return; // locked() zeigt die Passwortabfrage
      showError(e);
    }
  }

  load();

  return {
    el,
    destroy() {
      destroyed = true;
      browser?.destroy();
      removeDrop?.();
      for (const it of uploader?.items || []) it.ctrl.abort();
    },
  };
}
