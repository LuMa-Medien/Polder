// Gerät hinzufügen / koppeln: Code von einem Gerät mit polder-agent eingeben (oder per Link
// #/geraet-koppeln?code=… vorausgefüllt), Gerätedaten prüfen, bestätigen. Dazu Anleitungen für
// Windows, macOS und Linux.

import { t } from '../i18n.js';
import { api, ApiError } from '../api.js';
import { agentLinuxCommand } from '../config.js';
import { copyText, field, replaceChildren } from '../dialogs.js';
import { h, icon, toast } from '../dom.js';
import { formatPairCode, isCompletePairCode } from '../paircode.js';
import { noticesOf, platformDownloads, shortSha } from '../clients.js';
import { deviceRoute } from '../routes.js';
import { UnlockCancelled, withUnlockIfNeeded } from '../unlock.js';
import { dateTime, parseIso } from '../dates.js';
import { KIND_LABELS, PLATFORM_LABELS, deviceIcon, formatBytes } from '../fmt.js';

export function pairView(ctx, { code: initialCode = '' }) {
  const fromLink = isCompletePairCode(initialCode);
  const input = h('input', { type: 'text', class: 'field-input code-input', value: formatPairCode(initialCode), placeholder: 'XXXX-XXXX', maxlength: 9, autocomplete: 'off', autocapitalize: 'characters', spellcheck: 'false', inputmode: 'text', 'aria-label': t('pair.code'), 'aria-describedby': 'pair-hint' });
  const codeField = field(t('pair.code'), input, t('pair.code_hint'));
  const next = h('button', { type: 'submit', class: 'btn' }, t('setup.next'));
  const form = h('form', { class: 'pair-form', onsubmit: (e) => { e.preventDefault(); lookup(); } }, codeField, h('div', { class: 'card-actions' }, next));
  const result = h('div', { class: 'pair-result' });
  const entry = h('div', { class: 'card' }, h('h2', { class: 'card-title' }, t('pair.enter_code')), form, result);
  let destroyed = false;
  let seq = 0;

  input.addEventListener('input', () => {
    const pos = input.selectionStart;
    const before = input.value;
    input.value = formatPairCode(before);
    if (pos === before.length) input.setSelectionRange(input.value.length, input.value.length);
    codeField.setError('');
    if (isCompletePairCode(input.value)) lookup();
    else replaceChildren(result);
  });

  async function lookup() {
    const code = formatPairCode(input.value);
    if (!isCompletePairCode(code)) return codeField.setError('Bitte den Code in der Form XXXX-XXXX eingeben.');
    codeField.setError('');
    const my = ++seq;
    next.disabled = true;
    replaceChildren(result, h('div', { class: 'spinner' }));
    try {
      const info = await api(`/devices/pair/${encodeURIComponent(code)}`);
      if (my !== seq || destroyed) return;
      await showDevice(code, info);
    } catch (e) {
      if (my !== seq || destroyed) return;
      replaceChildren(result);
      codeField.setError(e instanceof ApiError && e.status === 404 ? t('pair.code_unknown') : (e?.message || t('pair.code_check_failed')));
    } finally {
      if (my === seq) next.disabled = false;
    }
  }

  async function showDevice(code, info) {
    let agents = [];
    try {
      agents = ((await api('/devices')).devices || []).filter((d) => d.type === 'agent');
    } catch {
      /* ohne Liste gibt es nur kein „ersetzt“ */
    }
    if (destroyed) return;
    const replaces = h('select', { class: 'field-input field-select', 'aria-label': t('pair.replaces_label') },
      h('option', { value: '' }, t('pair.new_device')),
      ...agents.map((d) => h('option', { value: d.id }, `${d.name} (${PLATFORM_LABELS[d.platform] || d.platform}${d.revokedAt ? `, ${t('pair.removed_backups_kept')}` : ''})`)));
    const replField = field(t('pair.replaces_question'), replaces, t('pair.replaces_hint'));
    const approve = h('button', { type: 'button', class: 'btn', onclick: async () => {
      approve.disabled = true;
      try {
        // Mit festgelegtem Backup-Passwort verlangt der Server die Freischaltung (das Gerät bekommt das Passwort)
        const device = await withUnlockIfNeeded((headers) => api('/devices/pair/approve', { method: 'POST', headers, retries: 0, json: { code, ...(replaces.value ? { replacesDeviceId: replaces.value } : {}) } }),
          { reason: t('pair.unlock_reason') });
        toast(t('pair.paired', { name: device.name }));
        ctx.navigate(deviceRoute(device.id), { replace: true }); // der (verbrauchte) Code soll nicht im Verlauf bleiben
      } catch (e) {
        approve.disabled = false;
        if (e instanceof UnlockCancelled) return;
        toast(e?.message || t('pair.failed'), { error: true });
        if (e instanceof ApiError && e.status === 404) lookup();
      }
    } }, icon('check'), h('span', null, t('pair.pair_device')));
    replaceChildren(result,
      h('div', { class: 'pair-device' }, icon(deviceIcon(info), 'device-icon big'),
        h('div', { class: 'device-text' },
          h('div', { class: 'device-name' }, info.name || t('pair.unnamed')),
          h('div', { class: 'device-sub' }, [PLATFORM_LABELS[info.platform] || info.platform, KIND_LABELS[info.kind] || info.kind, info.hostname].filter(Boolean).join(' · ')),
          info.expiresAt ? h('div', { class: 'device-sub' }, t('pair.valid_until', { when: dateTime(parseIso(info.expiresAt)) })) : null)),
      agents.length ? replField : null,
      h('p', { class: 'card-note' }, t('pair.check_device')),
      // Name und Rechnername sagt das Gerät selbst – ein Link von fremder Seite kann einen beliebigen Code mitbringen
      fromLink ? h('p', { class: 'card-note field-error', role: 'alert' }, t('pair.from_link_warning')) : null,
      h('div', { class: 'card-actions' }, approve, h('button', { type: 'button', class: 'btn btn-tonal', onclick: () => { replaceChildren(result); input.value = ''; input.focus(); } }, t('common.cancel'))));
    // Kam der Code über einen Link (z. B. von einer fremden Seite), bekommt „Gerät koppeln“ nicht den Fokus:
    // Ein versehentlicher Tastendruck (Enter, Leertaste) soll kein fremdes Gerät mit dem Konto verbinden.
    if (!fromLink) approve.focus();
  }

  // --- Anleitungen --------------------------------------------------------------------
  // Installer baut dieser Server selbst (polder-build-clients); GET /clients listet sie mit SHA-256
  const downloadSlots = {};
  const downloadCard = (title, key, iconName, text, extra = null) => {
    const slot = h('div', { class: 'dl-slot' }, h('p', { class: 'card-note flush' }, t('display.loading')));
    downloadSlots[key] = slot;
    return h('div', { class: 'card guide' },
      h('div', { class: 'guide-head' }, icon(iconName, 'guide-icon'), h('h3', { class: 'card-title' }, title)),
      h('div', { class: 'guide-text' }, h('p', { class: 'card-note flush' }, text), extra), slot);
  };
  const macosTrouble = h('details', { class: 'guide-more' }, h('summary', null, t('pair.macos_trouble')),
    h('p', { class: 'card-note flush' }, t('pair.macos_trouble_text')),
    h('code', { class: 'cmd' }, 'sudo installer -pkg ~/Downloads/Polder.pkg -target /'));
  const linuxCommand = agentLinuxCommand();
  const cmd = h('code', { class: 'cmd' }, linuxCommand);
  const copyBtn = h('button', { type: 'button', class: 'btn btn-tonal btn-small', onclick: async () => {
    toast((await copyText(linuxCommand)) ? t('pair.cmd_copied') : t('pair.copy_failed_select'), { error: false });
  } }, icon('copy'), h('span', null, t('pair.copy')));
  const guide = h('div', { class: 'guide-grid' },
    downloadCard('Windows', 'windows', 'computer', t('pair.guide_windows')),
    downloadCard('macOS', 'macos', 'computer', t('pair.guide_macos'), macosTrouble),
    downloadCard('Android', 'android', 'phone', t('pair.guide_android')),
    h('div', { class: 'card guide' },
      h('div', { class: 'guide-head' }, icon('server', 'guide-icon'), h('h3', { class: 'card-title' }, 'Linux / Server')),
      h('div', { class: 'guide-text' }, h('p', { class: 'card-note flush' }, t('pair.guide_linux'))),
      h('div', { class: 'dl-slot' }, cmd, h('div', { class: 'dl-actions' }, copyBtn))));

  // Hinweise zu Drittkomponenten der Downloads (entsteht beim Bauen der Clients, polder-build-clients)
  const noticesSlot = h('p', { class: 'card-note' });
  const el = h('section', { class: 'view settings' },
    h('header', { class: 'toolbar' }, h('div', { class: 'tb-titles' }, h('h1', { class: 'tb-title' }, t('devices.add')), h('div', { class: 'tb-sub' }, t('pair.subtitle')))),
    h('div', { class: 'settings-scroll' }, h('div', { class: 'settings-body' },
      // Kommt jemand über einen Kopplungslink mit Code, steht die Bestätigung oben
      ...(isCompletePairCode(initialCode)
        ? [h('h2', { class: 'section-title' }, t('pair.pair_device')), entry, h('h2', { class: 'section-title' }, t('pair.not_installed')), guide]
        : [h('h2', { class: 'section-title' }, t('pair.step_install')), guide, h('h2', { class: 'section-title' }, t('pair.step_pair')), entry]),
      noticesSlot)));

  if (isCompletePairCode(initialCode)) lookup();
  else requestAnimationFrame(() => input.focus());
  loadDownloads();
  return { el, destroy() { destroyed = true; } };

  async function loadDownloads() {
    let manifest = null;
    try {
      manifest = await api('/clients');
    } catch {
      manifest = null;
    }
    if (destroyed) return;
    const notices = noticesOf(manifest);
    replaceChildren(noticesSlot, notices
      ? [t('pair.notices_text'), ' ', h('a', { href: notices.url, download: notices.file }, t('pair.notices_link'))]
      : []);
    for (const [key, slot] of Object.entries(downloadSlots)) {
      const { main, agents } = platformDownloads(manifest, key);
      replaceChildren(slot,
        main ? downloadMain(main) : h('p', { class: 'dl-missing' }, key === 'macos' ? t('pair.macos_build') : t('pair.not_built')),
        agents.length ? h('div', { class: 'dl-agents' }, h('span', null, t('pair.agent_only')),
          ...agents.map((f) => h('a', { class: 'dl-chip', href: f.url, download: f.file, title: `${f.file} · SHA-256 ${f.sha256}` }, archLabel(key, f.arch)))) : null);
    }
  }

  function archLabel(platform, arch) {
    if (platform === 'macos') return arch === 'arm64' ? 'Apple Silicon' : arch === 'amd64' ? 'Intel' : arch;
    return arch === 'amd64' ? 'x64' : arch === 'arm64' ? 'ARM64' : arch;
  }

  function downloadMain(f) {
    const copy = h('button', { type: 'button', class: 'icon-btn dl-copy', title: t('pair.copy_sha'), 'aria-label': t('pair.copy_sha'),
      onclick: async () => toast((await copyText(f.sha256)) ? t('pair.sha_copied') : t('pair.copy_failed')) }, icon('copy'));
    const meta = [f.file, Number.isFinite(f.size) ? formatBytes(f.size) : null, f.version ? t('pair.version', { version: f.version }) : null].filter(Boolean).join(' · ');
    return h('div', { class: 'dl-main' },
      h('a', { class: 'btn', href: f.url, download: f.file }, icon('download'), h('span', null, t('pair.download'))),
      h('div', { class: 'dl-meta', title: meta }, meta),
      h('div', { class: 'dl-sha' }, h('span', null, 'SHA-256'), h('code', { title: f.sha256 }, shortSha(f.sha256)), copy));
  }
}
