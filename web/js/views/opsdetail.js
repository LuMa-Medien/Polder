// Detailansicht der Betriebsdaten eines Servers (Dialog über dem Dashboard): Zertifikate, Updates, Dienste (fehlgeschlagene
// Units, was läuft), Software, HTTP-Fehler, Datenbank-Last, Prozesse, Verfügbarkeit (GET /devices/{id}/ops, Paketliste
// …/ops/packages). Nur Anzeige und Befehle zum Kopieren – die Cloud führt nichts auf dem
// Server aus; einzige Änderung ist die Dashboard-Einstellung „nicht mehr überwachen“ (PUT …/ops/cert-ignores).
// Alle Werte stammen vom Agent: nur Textknoten (dom.js h), Befehle nur aus geprüften Namen (opsdetail.js).

import { api } from '../api.js';
import { visibleOpsTabs } from '../perms.js';
import { dateTime, parseIso } from '../dates.js';
import { copyText, openModal, replaceChildren } from '../dialogs.js';
import { h, icon, toast } from '../dom.js';
import { number, t } from '../i18n.js';
import { formatBytes, relativeTime } from '../fmt.js';
import {
  HTTP_GROUPS, OPS_TABS, ageText, applyIgnore, changeKind, containerPorts, blockKindLabel, diskState, domainText, engineLabel, eolText, formatDiskSize, formatOffset, fsRow, groupApps,
  groupChanges, groupContainers, kernelKindLabel, raidState, splitBlocks, availabilityLevel, bindLabel, busyHours, causeLabel, certDaysLeft, certLevel, certRemovalPlan,
  certSource, certUses, containerState, cpuShare, extensionsByDatabase, failureKinds, failureKindLabel, filterList, filterLog, filterUpdates,
  flavorLabel, formatAvailability, formatCpu, formatDuration, formatInt, formatPct, formatSecs, groupName, hourRange, httpSummary,
  instanceCounters, instanceLabel, isFingerprint, kindLabel, logSources, moduleSourceLabel, newestFirst, notablePlugins, phpExtensionSummary,
  shortTime, sinceText, sortByLoad, sortCerts, sortContainers, sortHosts, sortPeaks, sortPorts, sortRunning, sortStatements, sortTop,
  sortUpdates, statementsHint, mergeFailedUnits, unitCommands, unitLabel, updateCommands, useLabel,
} from '../opsdetail.js';

const when = (v) => {
  const ms = parseIso(v);
  return ms === null ? '–' : dateTime(ms);
};

/** Befehlsblock mit „Kopieren“. */
function commandBlock(lines, label = t('dashboard.ov.cmds')) {
  if (!lines.length) return null;
  const text = lines.join('\n');
  return h('div', { class: 'opsd-cmd' },
    h('pre', { class: 'opsd-pre', 'aria-label': label }, h('code', null, text)),
    h('button', {
      type: 'button', class: 'btn btn-tonal btn-small', onclick: async () => toast(await copyText(text) ? t('dashboard.ov.cmds_copied') : t('dashboard.ov.copy_na'), { error: false }),
    }, icon('copy'), h('span', null, t('dashboard.copy'))));
}

function note(text, cls = '') {
  return h('p', { class: `card-note flush ${cls}`.trim() }, text);
}

function table(headers, rows, cls = '') {
  const ths = headers.map((x) => h('th', { scope: 'col' }, x));
  const body = h('tbody', null, rows);
  // Spaltennamen je Zelle (für die gestapelte Darstellung auf dem Smartphone)
  for (const tr of body.children) {
    let col = 0;
    for (const cell of tr.children) {
      if (cell.tagName === 'TD' && ths[col]) cell.dataset.label = ths[col].textContent;
      col += Number(cell.getAttribute('colspan')) || 1;
    }
  }
  const stack = headers.length > 3 ? ' opsd-stack' : '';
  return h('div', { class: 'opsd-scroll' }, h('table', { class: `opsd-table${stack} ${cls}`.trim() },
    h('thead', null, h('tr', null, ths)), body));
}

function daysText(d) {
  if (d === null) return '–';
  if (d < 0) return t('dashboard.od.domain_expired', { n: -d });
  return t('dashboard.uptime.d', { d });
}

/**
 * Detailansicht öffnen.
 * @param {{server: object, tab?: string, onChanged?: () => void}} o
 */
export function openOpsDetail({ server, tab = 'tls', onChanged = null, user = null }) {
  // Reiter nur, wenn das Konto den Teil sehen darf (ohne /me-Rechte: alle)
  const tabs = user ? visibleOpsTabs(user, OPS_TABS) : OPS_TABS;
  const deviceId = server?.device?.id;
  const name = server?.device?.name || 'Server';
  let current = tabs.some((x) => x.key === tab) ? tab : (tabs[0]?.key ?? 'tls');
  let data = null;
  let error = null;
  let busy = false;
  const selected = new Set(); // Fingerprints bzw. Index-Schlüssel ausgewählter Zertifikate
  let updFilter = { securityOnly: false, query: '' };
  let logSource = '';
  // Dienste: Bereich und Suche; Software: Suche in der Paketliste (lädt erst bei Bedarf)
  let rtPart = 'services';
  let rtQuery = '';
  let pkgQuery = '';
  let packages = null; // null = nicht geladen, 'loading', Fehler-Objekt oder Antwort
  let chFilter = { type: '', query: '' }; // Änderungen: Art und Suche

  const tabsEl = h('div', { class: 'seg opsd-tabs', role: 'tablist', 'aria-label': t('dashboard.ov.section') });
  const metaEl = h('div', { class: 'opsd-meta' });
  const bodyEl = h('div', { class: 'opsd-body', role: 'tabpanel' });
  const content = h('div', { class: 'opsd' }, tabsEl, metaEl, bodyEl);
  const m = openModal({
    title: t('dashboard.ov.title', { name }), content, wide: true,
    actions: [h('button', { type: 'button', class: 'dlg-btn dlg-btn-wide', onclick: () => m.close() }, t('common.close'))],
  });
  m.el.classList.add('opsd-dlg');

  function renderTabs() {
    replaceChildren(tabsEl, tabs.map((tb) => h('button', {
      type: 'button', role: 'tab', class: `seg-btn${tb.key === current ? ' on' : ''}`, 'aria-selected': String(tb.key === current),
      onclick: () => { if (tb.key === current) return; current = tb.key; render(); },
    }, tb.label)));
    // auf dem Telefon wischen die Reiter waagerecht: den gewählten sichtbar halten
    const on = tabsEl.querySelector('.seg-btn.on');
    if (on && tabsEl.scrollWidth > tabsEl.clientWidth) tabsEl.scrollLeft = Math.max(0, on.offsetLeft - (tabsEl.clientWidth - on.offsetWidth) / 2);
  }

  /** Neu zeichnen; das fokussierte Bedienelement (data-focus) behält Fokus und Cursor. */
  function render() {
    const active = document.activeElement;
    const focusKey = active instanceof HTMLElement && bodyEl.contains(active) ? active.dataset.focus : null;
    const pos = focusKey && 'selectionStart' in active ? active.selectionStart : null;
    draw();
    if (!focusKey) return;
    const next = bodyEl.querySelector(`[data-focus="${CSS.escape(focusKey)}"]`);
    if (!(next instanceof HTMLElement)) return;
    next.focus();
    if (pos !== null && typeof next.setSelectionRange === 'function') {
      try { next.setSelectionRange(pos, pos); } catch { /* nicht jedes Feld kennt eine Auswahl */ }
    }
  }

  function draw() {
    renderTabs();
    if (error && !data) {
      replaceChildren(metaEl);
      replaceChildren(bodyEl, note(error.message || t('dashboard.ov.load_failed')),
        h('button', { type: 'button', class: 'btn btn-small', onclick: load }, t('common.retry')));
      return;
    }
    if (!data) {
      replaceChildren(bodyEl, h('div', { class: 'spinner' }));
      return;
    }
    replaceChildren(metaEl,
      note(data.reportedAt ? t('dashboard.ov.meta', { when: relativeTime(data.reportedAt) })
        : t('dashboard.ov.meta_none')),
      data.truncated ? note(t('dashboard.ov.truncated'), 'opsd-warn') : null);
    const view = { tls: tlsView, updates: updatesView, units: unitsView, software: softwareView, system: systemView, changes: changesView, http: httpView,
      db: dbView, procs: procsView, avail: availView }[current];
    replaceChildren(bodyEl, view());
  }

  // --- Zertifikate ---

  const certKey = (c, i) => (isFingerprint(c.fingerprint) ? c.fingerprint : `#${i}`);

  /** Zertifikate und – darüber, wenn gemeldet – der Ablauf der Domain-Registrierungen (RDAP). */
  function tlsView() {
    const doms = Array.isArray(data.domains) ? data.domains : [];
    if (!doms.length) return certsView();
    return h('div', null, h('section', { class: 'opsd-sec opsd-first' }, h('h3', null, t('dashboard.ov.dom_regs')),
      table([t('dashboard.ov.domain'), t('dashboard.ov.expiry'), t('dashboard.ov.state')], doms.map((d) => h('tr', null, h('td', { class: 'opsd-wrap' }, d.domain),
        h('td', null, d.expiresAt ? when(d.expiresAt) : '–'),
        h('td', { class: `lvl-${{ expired: 'bad', soon: 'warn', ok: 'ok' }[d.level] || 'none'}` }, domainText(d))))),
      note(t('dashboard.ov.rdap'))),
      h('section', { class: 'opsd-sec' }, h('h3', null, t('dashboard.od.tab.tls')), certsView()));
  }

  function certsView() {
    const certs = sortCerts(data.tls);
    if (!certs.length) return note(t('dashboard.ov.no_certs'));
    const ignores = new Set(data.certIgnores || []);
    const now = Date.now();
    const keys = certs.map(certKey);
    for (const k of [...selected]) if (!keys.includes(k)) selected.delete(k);
    const chosen = certs.filter((c, i) => selected.has(keys[i]));
    const all = h('input', { type: 'checkbox', 'aria-label': t('dashboard.ov.select_all'), dataset: { focus: 'cert-all' }, checked: chosen.length === certs.length,
      onchange: (e) => { for (const k of keys) e.target.checked ? selected.add(k) : selected.delete(k); render(); } });
    const rows = certs.map((c, i) => {
      const lvl = certLevel(c, now);
      const ignored = isFingerprint(c.fingerprint) && ignores.has(c.fingerprint);
      const uses = certUses(c);
      const names = Array.isArray(c.names) ? c.names : [];
      return h('tr', { class: ignored ? 'opsd-ignored' : '' },
        h('td', null, h('input', { type: 'checkbox', 'aria-label': t('dashboard.ov.select_one', { name: names[0] || t('dashboard.od.cert_fallback') }), checked: selected.has(keys[i]), dataset: { focus: `cert:${keys[i]}` },
          onchange: (e) => { e.target.checked ? selected.add(keys[i]) : selected.delete(keys[i]); render(); } })),
        h('td', { class: `lvl-${ignored ? 'none' : lvl}` }, h('strong', null, daysText(certDaysLeft(c, now))), h('br'), h('small', null, when(c.notAfter)),
          ignored ? h('span', { class: 'opsd-tag' }, t('dashboard.ov.not_monitored')) : null),
        h('td', { class: 'opsd-wrap' }, names.slice(0, 6).join(', ') || '–', names.length > 6 ? ` … (+${names.length - 6})` : null),
        h('td', null, c.issuer || '–', c.selfSigned ? h('small', null, t('dashboard.ov.self_signed')) : null),
        h('td', { class: 'opsd-wrap' }, certSource(c) === 'certbot' ? `certbot: ${c.certbotName}` : t('dashboard.ov.file'),
          (c.files || []).map((f) => h('small', { class: 'opsd-path' }, f))),
        h('td', { class: 'opsd-wrap' }, uses.length
          ? h('ul', { class: 'opsd-uses' }, uses.map((u) => h('li', { class: u.active !== false ? 'on' : 'off', title: u.config || '' },
            useLabel(u), u.active !== false ? t('dashboard.ov.active_suffix') : t('dashboard.ov.inactive_suffix'))))
          : (c.usedBy || []).join(', ') || '–'));
    });
    const fps = chosen.map((c) => c.fingerprint).filter(isFingerprint);
    const act = (action) => h('button', {
      type: 'button', class: 'btn btn-tonal btn-small', disabled: busy || !fps.length, dataset: { focus: `act:${action}` },
      onclick: () => saveIgnores(applyIgnore(data.certIgnores, fps, action), action, fps.length),
    }, action === 'ignore' ? t('dashboard.ov.stop_monitoring') : t('dashboard.ov.keep'));
    const plan = certRemovalPlan(chosen);
    return h('div', null,
      table([all, t('dashboard.ov.expiry'), t('dashboard.ov.th_names'), t('dashboard.ov.th_issuer'), t('dashboard.ov.th_source'), t('dashboard.ov.th_used_by')], rows, 'opsd-certs'),
      h('div', { class: 'opsd-actions' }, h('span', null, t('dashboard.ov.n_selected', { n: chosen.length })), act('keep'), act('ignore')),
      note(t('dashboard.ov.ignore_note')),
      chosen.length ? h('section', { class: 'opsd-sec' },
        h('h3', null, t('dashboard.ov.manual_removal')),
        plan.blocked.map((b) => h('p', { class: 'opsd-block', role: 'alert' }, icon('warning'),
          h('span', null, h('strong', null, `${b.cert.names?.[0] || t('dashboard.od.cert_fallback')}: `), t('dashboard.ov.still_used', { sites: b.sites.join(', ') })))),
        plan.skipped.map((s) => note(`${s.cert.names?.[0] || t('dashboard.od.cert_fallback')}: ${s.reason}`, 'opsd-warn')),
        plan.lines.length ? note(t('dashboard.ov.check_first')) : null,
        commandBlock(plan.lines, t('dashboard.ov.removal_cmds'))) : null);
  }

  async function saveIgnores(next, action, n) {
    busy = true;
    render();
    try {
      await api(`/devices/${encodeURIComponent(deviceId)}/ops/cert-ignores`, { method: 'PUT', json: { fingerprints: next } });
      data.certIgnores = next;
      toast(t(action === 'ignore' ? 'dashboard.ov.now_ignored' : 'dashboard.ov.now_watched', { n }));
      onChanged?.();
    } catch (e) {
      toast(e?.message || t('dashboard.dd.save_failed'), { error: true });
    } finally {
      busy = false;
      render();
    }
  }

  // --- Updates ---

  function updatesView() {
    const list = sortUpdates(data.updates);
    if (!list.length) return note(t('dashboard.ov.no_updates'));
    const shown = filterUpdates(list, updFilter);
    const sec = list.filter((u) => u.security === true).length;
    const search = h('input', { type: 'search', class: 'field-input opsd-search', placeholder: t('dashboard.ov.search_pkg'), value: updFilter.query, 'aria-label': t('dashboard.ov.search_pkg'), dataset: { focus: 'upd-search' },
      oninput: (e) => { updFilter = { ...updFilter, query: e.target.value }; render(); } });
    const secOnly = h('label', { class: 'dv-switch' }, h('input', { type: 'checkbox', checked: updFilter.securityOnly, dataset: { focus: 'upd-sec' },
      onchange: (e) => { updFilter = { ...updFilter, securityOnly: e.target.checked }; render(); } }), h('span', null, t('dashboard.ov.sec_only', { n: sec })));
    const cmds = updateCommands(shown);
    return h('div', null,
      h('div', { class: 'opsd-actions' }, search, secOnly, h('span', null, t('dashboard.ov.x_of_y', { a: shown.length, b: list.length }))),
      table([t('dashboard.ov.th_package'), t('dashboard.ov.th_installed'), t('dashboard.ov.th_available'), t('dashboard.ov.th_type'), t('dashboard.ov.th_source')], shown.map((u) => h('tr', null,
        h('td', { class: 'opsd-wrap' }, u.package),
        h('td', null, u.installed || '–'),
        h('td', null, u.candidate || '–'),
        h('td', { class: u.security ? 'lvl-warn' : '' }, u.security ? t('dashboard.ov.security') : '–'),
        h('td', null, u.origin || '–')))),
      h('section', { class: 'opsd-sec' }, h('h3', null, t('dashboard.ov.upgrade_all')), commandBlock(updateCommands(list, { all: true }).lines)),
      cmds.lines.length && shown.length < list.length
        ? h('section', { class: 'opsd-sec' }, h('h3', null, t('dashboard.ov.only_shown')), commandBlock(cmds.lines)) : null,
      cmds.skipped.length ? note(t('dashboard.ov.no_cmd', { n: cmds.skipped.length }), 'opsd-warn') : null);
  }

  // --- Units ---

  function failedUnitsView(units) {
    return h('div', { class: 'opsd-units' }, h('h3', { class: 'opsd-h lvl-bad' }, t('dashboard.ov.failed_units', { n: units.length })), units.map((u) => {
      const lines = unitCommands(u);
      return h('section', { class: 'opsd-sec opsd-unit' },
        h('h3', null, u.unit, u.description ? h('small', null, ` – ${u.description}`) : null),
        u.pending ? null : h('dl', { class: 'opsd-kv' },
          h('div', null, h('dt', null, t('dashboard.ov.th_result')), h('dd', { class: 'lvl-bad' }, u.result || 'failed', Number.isInteger(u.execMainStatus) ? t('dashboard.ov.exit_status', { n: u.execMainStatus }) : '')),
          h('div', null, h('dt', null, t('dashboard.ov.since')), h('dd', null, when(u.since))),
          h('div', null, h('dt', null, t('dashboard.ov.package')), h('dd', null, (u.packages || []).join(', ') || t('dashboard.od.cstate.unknown'))),
          u.unitFile ? h('div', null, h('dt', null, t('dashboard.ov.unit_file')), h('dd', { class: 'opsd-path' }, u.unitFile)) : null),
        u.pending ? note(t('dashboard.ov.unit_pending')) : null,
        Array.isArray(u.log) && u.log.length
          ? h('div', { class: 'opsd-unitlog' }, h('h4', null, t('dashboard.ov.unit_log')), h('pre', { class: 'opsd-pre' }, h('code', null, u.log.join('\n'))))
          : null,
        lines.length ? commandBlock(lines, t('dashboard.ov.cmds_for', { unit: u.unit })) : note(t('dashboard.ov.odd_unit'), 'opsd-warn'));
    }));
  }

  /** Was läuft: Dienste, Timer, Ports, Container (umschaltbar, mit Suche); fehlgeschlagene Units darüber. */
  function unitsView() {
    // Namen aus der Kachel ergänzen: fehlerhafte Units stehen sofort in der Liste, auch bevor die Details da sind
    const units = mergeFailedUnits(data.failedUnits, server?.ops?.services?.failedNames);
    const rt = data.runtime && typeof data.runtime === 'object' ? data.runtime : null;
    const parts = [units.length ? failedUnitsView(units) : note(t('dashboard.ov.no_failed'))];
    if (!rt) {
      parts.push(note(t('dashboard.ov.no_runtime')));
      return h('div', null, parts);
    }
    const now = Date.now();
    const lists = {
      services: { label: t('dashboard.ov.p_services'), items: Array.isArray(rt.services) ? rt.services : [], fields: ['unit', 'description', 'sub', 'enabled'] },
      timers: { label: t('dashboard.ov.p_timers'), items: Array.isArray(rt.timers) ? rt.timers : [], fields: ['unit', 'description', 'activates'] },
      ports: { label: t('dashboard.ov.p_ports'), items: sortPorts(rt.ports), fields: ['proto', 'address', 'port', 'process', 'user', 'group'] },
      containers: { label: t('dashboard.ov.p_containers'), items: sortContainers(rt.containers), fields: ['name', 'image', 'state', 'health', 'engine', 'composeProject', 'composeService'] },
    };
    const cur = lists[rtPart] || lists.services;
    const shown = filterList(cur.items, cur.fields, rtQuery);
    const seg = h('div', { class: 'seg opsd-subtabs', role: 'tablist', 'aria-label': t('dashboard.ov.whats_running') }, Object.entries(lists).map(([k, l]) => h('button', {
      type: 'button', role: 'tab', class: `seg-btn${k === rtPart ? ' on' : ''}`, 'aria-selected': String(k === rtPart), dataset: { focus: `rt:${k}` },
      onclick: () => { if (k === rtPart) return; rtPart = k; render(); },
    }, t('dashboard.ov.label_n', { label: l.label, n: l.items.length }))));
    const search = h('input', { type: 'search', class: 'field-input opsd-search', placeholder: t('dashboard.ov.search_rt'), value: rtQuery, 'aria-label': t('dashboard.ov.search'),
      dataset: { focus: 'rt-search' }, oninput: (e) => { rtQuery = e.target.value; render(); } });
    let body;
    if (!shown.length) body = note(cur.items.length ? t('dashboard.ov.no_hits') : t(`dashboard.ov.none_${rtPart in lists ? rtPart : 'services'}`));
    else if (rtPart === 'timers') {
      body = table([t('dashboard.ov.th_timer'), t('dashboard.ov.th_starts'), t('dashboard.ov.th_next'), t('dashboard.ov.th_last')], shown.map((tm) => h('tr', { class: tm.active ? '' : 'opsd-ignored' },
        h('td', { class: 'opsd-wrap' }, h('strong', null, unitLabel(tm.unit)), tm.description ? h('small', { class: 'opsd-sub' }, tm.description) : null,
          tm.active ? null : h('span', { class: 'opsd-tag' }, t('dashboard.ov.inactive'))),
        h('td', { class: 'opsd-wrap' }, tm.activates || '–'),
        h('td', null, tm.next ? shortTime(tm.next, now) : '–', tm.next ? h('small', { class: 'opsd-sub' }, t('dashboard.ov.in_dur', { dur: formatDuration((Date.parse(tm.next) - now) / 1000) })) : null),
        h('td', null, tm.last ? shortTime(tm.last, now) : '–', tm.last ? h('small', { class: 'opsd-sub' }, t('dashboard.ov.ago_dur', { age: ageText(tm.last, now) })) : null))), 'opsd-rt');
    } else if (rtPart === 'ports') {
      body = table([t('dashboard.ov.th_port'), t('dashboard.ov.th_address'), t('dashboard.ov.th_program'), t('dashboard.ov.th_svc_cont')], shown.map((p) => h('tr', null,
        h('td', { class: 'opsd-num' }, h('strong', null, String(p.port)), h('small', { class: 'opsd-sub' }, String(p.proto || '').toUpperCase())),
        h('td', { class: 'opsd-wrap' }, bindLabel(p.address)),
        h('td', { class: 'opsd-wrap' }, p.process || '–', h('small', { class: 'opsd-sub' }, [Number.isFinite(p.pid) ? `PID ${p.pid}` : null, p.user].filter(Boolean).join(' · '))),
        h('td', { class: 'opsd-wrap' }, p.group ? `${groupName(p.kind, p.group)}` : '–', p.group ? h('small', { class: 'opsd-sub' }, kindLabel(p.kind)) : null))), 'opsd-rt');
    } else if (rtPart === 'containers') {
      // nach Engine und Compose-Projekt gruppiert (Kopfzeile je Gruppe)
      body = table([t('dashboard.ov.th_container'), t('dashboard.ov.th_image'), t('dashboard.ov.state'), t('dashboard.ov.th_running_since'), t('dashboard.ov.th_ports'), t('dashboard.ov.th_restarts')], groupContainers(shown).flatMap((g) => [
        h('tr', { class: 'opsd-group' }, h('th', { colspan: '6', scope: 'colgroup' }, g.label, h('small', { class: 'opsd-h-sub' }, ` · ${t('dashboard.ov.n_of_total_running', { n: g.running, total: g.items.length })}`))),
        ...g.items.map((c) => {
          const st = containerState(c);
          return h('tr', null,
            h('td', { class: 'opsd-wrap' }, h('strong', null, c.name || '–'), c.composeService ? h('small', { class: 'opsd-sub' }, t('dashboard.ov.service_name', { name: c.composeService })) : null,
              c.engine && c.engine !== 'docker' ? h('small', { class: 'opsd-sub' }, engineLabel(c.engine)) : null),
            h('td', { class: 'opsd-wrap opsd-path' }, c.image || '–'),
            h('td', { class: `lvl-${st.level}` }, st.text, c.health && c.health !== 'unhealthy' ? h('small', { class: 'opsd-sub' }, c.health) : null),
            h('td', null, c.state === 'running' && c.startedAt ? ageText(c.startedAt, now) : c.finishedAt ? t('dashboard.ov.exited_when', { when: shortTime(c.finishedAt, now) }) : '–'),
            h('td', { class: 'opsd-wrap' }, containerPorts(c.ports) || '–'),
            h('td', { class: `opsd-num${(c.restartCount || 0) > 0 ? ' lvl-warn' : ''}` }, c.engine && c.engine !== 'docker' ? '–' : String(c.restartCount ?? 0)));
        })]), 'opsd-rt');
    } else {
      body = table([t('dashboard.ov.th_service'), t('dashboard.ov.th_running_since'), t('dashboard.ov.th_ram'), t('dashboard.ov.th_restarts')], shown.map((s) => h('tr', null,
        h('td', { class: 'opsd-wrap' }, h('strong', null, unitLabel(s.unit)), s.description ? h('small', { class: 'opsd-sub' }, s.description) : null,
          s.enabled && s.enabled !== 'enabled' ? h('span', { class: 'opsd-tag' }, s.enabled) : null),
        h('td', null, s.since ? ageText(s.since, now) : '–', s.since ? h('small', { class: 'opsd-sub' }, shortTime(s.since, now)) : null),
        h('td', { class: 'opsd-num' }, Number.isFinite(s.memoryBytes) ? formatBytes(s.memoryBytes) : '–'),
        h('td', { class: `opsd-num${(s.restarts || 0) > 0 ? ' lvl-warn' : ''}` }, Number.isFinite(s.restarts) ? String(s.restarts) : '–'))), 'opsd-rt');
    }
    parts.push(h('section', { class: 'opsd-sec' },
      h('h3', null, t('dashboard.ov.whats_running'), rt.reportedAt ? h('small', { class: 'opsd-h-sub' }, t('dashboard.ov.as_of_sub', { when: relativeTime(rt.reportedAt) })) : null),
      seg, h('div', { class: 'opsd-actions' }, search, h('span', null, t('dashboard.ov.x_of_y', { a: shown.length, b: cur.items.length }))),
      body,
      rtPart === 'ports' ? note(t('dashboard.ov.ports_note')) : null,
      rt.truncated ? note(t('dashboard.ov.list_truncated'), 'opsd-warn') : null));
    return h('div', null, parts);
  }

  // --- Software ---

  function chips(list, cls = '') {
    return h('ul', { class: `opsd-chips ${cls}`.trim() }, list.map((x) => (typeof x === 'string' ? h('li', null, x) : h('li', { title: x.title || null }, x.text))));
  }

  function softwareView() {
    const s = data.software && typeof data.software === 'object' ? data.software : null;
    if (!s) return note(t('dashboard.ov.no_software'));
    const parts = [];
    const os = s.os || {};
    parts.push(h('dl', { class: 'opsd-kv' },
      h('div', null, h('dt', null, t('dashboard.ov.os')), h('dd', null, os.name || [os.id, os.versionId].filter(Boolean).join(' ') || '–')),
      h('div', null, h('dt', null, t('dashboard.ov.kernel')), h('dd', null, s.kernel || '–')),
      s.plesk ? h('div', null, h('dt', null, 'Plesk'), h('dd', null, s.plesk)) : null,
      h('div', null, h('dt', null, t('dashboard.ops.reboot')), h('dd', { class: s.rebootRequired ? 'lvl-warn' : '' }, s.rebootRequired ? t('dashboard.ov.yes') : t('dashboard.ov.no'),
        s.rebootRequired && Array.isArray(s.rebootPackages) && s.rebootPackages.length ? t('dashboard.ov.because_of', { names: s.rebootPackages.join(', ') }) : '')),
      s.containers ? h('div', null, h('dt', null, t('dashboard.ov.th_container')), h('dd', null, [s.containers.docker && `Docker ${s.containers.docker}`,
        s.containers.containerd && `containerd ${s.containers.containerd}`, s.containers.podman && `Podman ${s.containers.podman}`].filter(Boolean).join(' · ') || '–')) : null,
      Array.isArray(s.runtimes) && s.runtimes.length ? h('div', null, h('dt', null, t('dashboard.od.cat.runtime')),
        h('dd', null, s.runtimes.map((r) => `${r.name} ${r.version || ''}`.trim()).join(' · '))) : null));
    // Ende der Unterstützung (statische Tabelle der Cloud): abgelaufene und bald endende zuerst
    const eol = Array.isArray(data.eol) ? data.eol : [];
    if (eol.length) {
      parts.push(h('section', { class: 'opsd-sec' }, h('h3', null, t('dashboard.ov.eol_h')),
        table([t('dashboard.ov.th_software'), t('dashboard.ov.th_found_in'), t('dashboard.ov.th_status')], eol.map((e) => h('tr', null, h('td', null, h('strong', null, e.label)), h('td', { class: 'opsd-wrap opsd-path' }, e.source || '–'),
          h('td', { class: `lvl-${{ expired: 'bad', soon: 'warn', ok: 'ok' }[e.level] || 'none'}` }, eolText(e))))),
        note(t('dashboard.ov.eol_note'))));
    }
    const web = Array.isArray(s.webServers) ? s.webServers : [];
    if (web.length) {
      parts.push(h('section', { class: 'opsd-sec' }, h('h3', null, t('dashboard.ov.webservers')), web.map((w) => h('div', { class: 'opsd-swblock' },
        h('h4', null, w.name, w.version ? ` ${w.version}` : '', h('span', { class: `opsd-tag${w.running ? ' opsd-on' : ''}` }, w.running ? t('dashboard.ov.running') : t('dashboard.ov.not_running'))),
        Array.isArray(w.modules) && w.modules.length
          ? chips(w.modules.map((m) => ({ text: m.name, title: moduleSourceLabel(m.source) })))
          : note(t('dashboard.ov.no_modules'))))));
    }
    const php = Array.isArray(s.php) ? s.php : [];
    parts.push(h('section', { class: 'opsd-sec' }, h('h3', null, t('dashboard.ov.php_h', { n: php.length })),
      php.length ? php.map((p) => {
        const ext = phpExtensionSummary(p);
        return h('div', { class: 'opsd-swblock' },
          h('h4', null, `PHP ${p.version}`, h('small', { class: 'opsd-h-sub' }, ` · ${flavorLabel(p.flavor)}${p.packageVersion ? ` · ${p.packageVersion}` : ''}`)),
          h('small', { class: 'opsd-sub' }, `${(p.sapis || []).map((x) => x.name).join(', ')}${p.path ? ` · ${p.path}` : ''}`),
          ext.common.length ? chips(ext.common) : note(t('dashboard.ov.no_ext')),
          ext.only.map((o) => h('p', { class: 'opsd-only' }, h('span', null, t('dashboard.ov.only_sapi', { sapi: o.sapi })), o.extensions.join(', '))));
      }) : note(t('dashboard.ov.no_php')),
      php.length ? note(t('dashboard.ov.php_note')) : null));
    const dbs = Array.isArray(s.databases) ? s.databases : [];
    if (dbs.length) {
      parts.push(h('section', { class: 'opsd-sec' }, h('h3', null, t('dashboard.ov.databases')), dbs.map((d) => {
        const plugins = notablePlugins(d.plugins);
        const exts = extensionsByDatabase(d.extensions);
        return h('div', { class: 'opsd-swblock' },
          h('h4', null, instanceLabel(d), d.version ? h('small', { class: 'opsd-h-sub' }, ` · ${d.version}`) : null),
          d.error ? note(t('dashboard.ov.not_fully', { error: d.error }), 'opsd-warn') : null,
          d.engine === 'postgresql'
            ? (exts.length ? exts.map((e) => h('p', { class: 'opsd-only' }, h('span', null, `${e.database}: `), e.items.map((x) => `${x.name} ${x.version}`.trim()).join(', ')))
              : note(t('dashboard.ov.no_pg_ext')))
            : (plugins.length ? chips(plugins.map((p) => ({ text: p.name, title: [p.type, p.version].filter(Boolean).join(' · ') })))
              : note(t('dashboard.ov.only_builtin'))));
      })));
    }
    // weitere Software nach Kategorien; viele Erweiterungen (pip, Node) erst auf Klick ausgeklappt
    const groups = groupApps(s.apps);
    if (groups.length) {
      parts.push(h('section', { class: 'opsd-sec' }, h('h3', null, t('dashboard.ov.more_sw')), groups.map((g) => h('div', { class: 'opsd-swblock' },
        h('h4', null, g.label),
        h('ul', { class: 'opsd-apps' }, g.items.map((a) => {
          const exts = Array.isArray(a.extensions) ? a.extensions : [];
          const more = (a.extensionsTotal || exts.length) > exts.length ? t('dashboard.ov.reported_of', { n: exts.length, total: a.extensionsTotal }) : '';
          return h('li', null,
            h('span', { class: 'opsd-app' }, h('strong', null, a.name), a.version ? ` ${a.version}` : '', a.source && a.source !== a.name.toLowerCase() ? h('small', { class: 'opsd-h-sub' }, ` · ${a.source}`) : null),
            exts.length > 24
              ? h('details', { class: 'opsd-exts' }, h('summary', null, `${a.extensionsLabel || t('dashboard.ov.extensions')}: ${exts.length}${more}`), chips(exts))
              : exts.length ? h('div', { class: 'opsd-exts' }, h('small', { class: 'opsd-sub' }, `${a.extensionsLabel || t('dashboard.ov.extensions')}${more}`), chips(exts)) : null);
        }))))));
    }
    const key = Array.isArray(s.keyPackages) ? s.keyPackages : [];
    if (key.length) {
      parts.push(h('section', { class: 'opsd-sec' }, h('h3', null, t('dashboard.ov.key_pkgs')),
        table([t('dashboard.ov.th_package'), t('dashboard.ov.th_version')], key.map((p) => h('tr', null, h('td', { class: 'opsd-wrap' }, p.name), h('td', { class: 'opsd-wrap' }, p.version || '–'))))));
    }
    parts.push(packagesSection(s));
    return h('div', null, note(t('dashboard.ov.collected', { when: s.collectedAt ? relativeTime(s.collectedAt) : t('dashboard.od.cstate.unknown') })), parts);
  }

  function packagesSection(s) {
    const total = s.packagesTotal || 0;
    const head = h('h3', null, t('dashboard.ov.all_pkgs', { n: formatInt(total) }));
    if (packages === null) {
      return h('section', { class: 'opsd-sec' }, head, total
        ? h('button', { type: 'button', class: 'btn btn-tonal btn-small', dataset: { focus: 'pkg-load' }, onclick: loadPackages }, t('dashboard.ov.load_pkgs'))
        : note(t('dashboard.ov.no_pkglist')));
    }
    if (packages === 'loading') return h('section', { class: 'opsd-sec' }, head, h('div', { class: 'spinner' }));
    if (packages instanceof Error) {
      return h('section', { class: 'opsd-sec' }, head, note(packages.message || t('dashboard.ov.pkglist_failed'), 'opsd-warn'),
        h('button', { type: 'button', class: 'btn btn-small', onclick: loadPackages }, t('common.retry')));
    }
    const list = Array.isArray(packages.packages) ? packages.packages : [];
    const shown = filterList(list, ['name', 'version'], pkgQuery);
    const limit = 500;
    const search = h('input', { type: 'search', class: 'field-input opsd-search', placeholder: t('dashboard.ov.search_pkg'), value: pkgQuery, 'aria-label': t('dashboard.ov.search_pkg'),
      dataset: { focus: 'pkg-search' }, oninput: (e) => { pkgQuery = e.target.value; render(); } });
    return h('section', { class: 'opsd-sec' }, head,
      h('div', { class: 'opsd-actions' }, search, h('span', null, t('dashboard.ov.x_of_y', { a: formatInt(shown.length), b: formatInt(list.length) }))),
      shown.length ? table([t('dashboard.ov.th_package'), t('dashboard.ov.th_version')], shown.slice(0, limit).map((p) => h('tr', null, h('td', { class: 'opsd-wrap' }, p.name), h('td', { class: 'opsd-wrap' }, p.version || '–'))))
        : note(t('dashboard.ov.no_hits')),
      shown.length > limit ? note(t('dashboard.ov.first_n', { n: limit })) : null,
      packages.truncated ? note(t('dashboard.ov.reported_pkgs', { n: formatInt(list.length), total: formatInt(packages.total) }), 'opsd-warn') : null);
  }

  async function loadPackages() {
    packages = 'loading';
    render();
    try {
      packages = await api(`/devices/${encodeURIComponent(deviceId)}/ops/packages`);
    } catch (e) {
      packages = e instanceof Error ? e : new Error(t('dashboard.ov.pkglist_failed'));
    }
    render();
  }

  // --- HTTP-Fehler ---

  /** Übersicht der HTTP-Statistik: Kennzahlen, Statusgruppen, Verlauf je Stunde, Hosts, häufigste/letzte 4xx. */
  function httpStatsView(st) {
    const sum = httpSummary(st.counts);
    const parts = [];
    const stat = (label, value, sub, level = 'none') => h('div', { class: `opsd-stat lvl-${level}` },
      h('span', { class: 'opsd-stat-l' }, label), h('strong', null, value), sub ? h('small', null, sub) : null);
    parts.push(h('div', { class: 'opsd-stats' },
      stat(t('dashboard.ov.requests_win', { h: st.windowHours || 24 }), formatInt(sum.total), st.source ? t('dashboard.ov.from_logs', { src: st.source }) : null),
      stat(t('dashboard.ov.errors4'), formatPct(sum.pct4xx), t('dashboard.ov.n_answers', { n: formatInt(sum.err4xx) }), sum.pct4xx > 5 ? 'warn' : 'none'),
      stat(t('dashboard.ov.errors5'), formatPct(sum.pct5xx), t('dashboard.ov.n_answers', { n: formatInt(sum.err5xx) }), sum.err5xx > 0 ? (sum.pct5xx >= 1 ? 'bad' : 'warn') : 'ok'),
      stat(t('dashboard.ov.aborts'), formatInt(sum.timeouts), '499 + 504', sum.timeouts > 0 ? 'warn' : 'none')));
    const max = Math.max(1, ...HTTP_GROUPS.map((g) => st.counts?.[g.key] || 0));
    parts.push(h('section', { class: 'opsd-sec' }, h('h3', null, t('dashboard.ov.by_status')),
      h('ul', { class: 'opsd-bars' }, HTTP_GROUPS.map((g) => {
        const n = st.counts?.[g.key] || 0;
        const fill = h('i');
        fill.style.width = `${(n / max) * 100}%`;
        return h('li', { class: `lvl-${n ? g.level : 'none'}` }, h('span', { class: 'opsd-bars-l' }, g.label),
          h('span', { class: 'opsd-bars-b', 'aria-hidden': 'true' }, fill),
          h('span', { class: 'opsd-bars-v' }, formatInt(n), h('small', null, sum.total ? ` ${formatPct((n / sum.total) * 100)}` : '')));
      }))));
    const hours = Array.isArray(st.hourly) ? st.hourly.filter((x) => x && Number.isFinite(Date.parse(x.hour))) : [];
    if (hours.length) {
      const hmax = Math.max(1, ...hours.map((x) => x.total || 0));
      parts.push(h('section', { class: 'opsd-sec' }, h('h3', null, t('dashboard.ov.hourly')),
        h('div', { class: 'opsd-hist', role: 'img', 'aria-label': t('dashboard.ov.hist_aria', { n: formatInt(hmax) }) }, hours.map((x) => {
          const col = h('span', { class: 'opsd-hist-c', title: t('dashboard.ov.hist_title', { range: hourRange(x.hour), total: formatInt(x.total), e4: formatInt(x.err4xx), e5: formatInt(x.err5xx) }) });
          const ok = h('i', { class: 'ok' });
          const e4 = h('i', { class: 'e4' });
          const e5 = h('i', { class: 'e5' });
          const tot = x.total || 0;
          ok.style.height = `${((tot - (x.err4xx || 0) - (x.err5xx || 0)) / hmax) * 100}%`;
          e4.style.height = `${((x.err4xx || 0) / hmax) * 100}%`;
          e5.style.height = `${((x.err5xx || 0) / hmax) * 100}%`;
          col.append(e5, e4, ok);
          return col;
        })),
        h('p', { class: 'opsd-legend' }, h('span', { class: 'ok' }, t('dashboard.ov.successful')), h('span', { class: 'e4' }, '4xx'), h('span', { class: 'e5' }, '5xx'),
          h('span', null, t('dashboard.ov.since_hour', { h: hourRange(hours[0].hour).split('–')[0] })))));
    }
    const hosts = sortHosts(st.hosts);
    if (hosts.length) {
      parts.push(h('section', { class: 'opsd-sec' }, h('h3', null, t('dashboard.ov.by_host')),
        table([t('dashboard.ov.th_host'), t('dashboard.ov.th_requests'), '4xx', '5xx', t('dashboard.ov.of_which')], hosts.map((x) => h('tr', null,
          h('td', { class: 'opsd-wrap' }, x.host || t('dashboard.ov.no_host')),
          h('td', { class: 'opsd-num' }, formatInt(x.total)),
          h('td', { class: 'opsd-num' }, formatInt(x.sum.err4xx), h('small', { class: 'opsd-sub' }, formatPct(x.sum.pct4xx))),
          h('td', { class: `opsd-num${x.sum.err5xx ? ' lvl-bad' : ''}` }, formatInt(x.sum.err5xx), h('small', { class: 'opsd-sub' }, formatPct(x.sum.pct5xx))),
          h('td', { class: 'opsd-num' }, ['404', '401_403', '429', '499', '502', '504'].map((k) => formatInt(x.counts?.[k] || 0)).join(' / ')))), 'opsd-load opsd-hosts')));
    }
    const tail = [];
    const top = sortTop(st.top);
    tail.push(h('section', { class: 'opsd-sec' }, h('h3', null, t('dashboard.ov.top4')),
      top.length ? table([t('dashboard.ov.th_host'), t('dashboard.ov.th_method'), t('dashboard.ov.th_path'), t('dashboard.ov.th_status2'), t('dashboard.ov.th_count'), t('dashboard.ov.th_last_seen')], top.map((q) => h('tr', null,
        h('td', null, q.host || '–'), h('td', null, q.method || '–'), h('td', { class: 'opsd-wrap opsd-path' }, q.path),
        h('td', { class: q.status === 404 ? '' : 'lvl-warn' }, String(q.status)), h('td', null, formatInt(q.count)), h('td', null, when(q.lastAt))))) : note(t('dashboard.ov.no_4xx'))));
    const recent = newestFirst(st.recent);
    if (recent.length) {
      tail.push(h('section', { class: 'opsd-sec' }, h('h3', null, t('dashboard.ov.recent4')),
        table([t('dashboard.ov.th_time'), t('dashboard.ov.th_host'), t('dashboard.ov.th_method'), t('dashboard.ov.th_path'), t('dashboard.ov.th_status2')], recent.map((r) => h('tr', null,
          h('td', null, when(r.at)), h('td', null, r.host || '–'), h('td', null, r.method || '–'), h('td', { class: 'opsd-wrap opsd-path' }, r.path),
          h('td', { class: 'lvl-warn' }, String(r.status)))))));
    }
    return { head: parts, tail };
  }

  function httpView() {
    const x = data.http5xx;
    const log = Array.isArray(data.errorLog) ? data.errorLog : [];
    const parts = [];
    const st = data.http && typeof data.http === 'object' ? data.http : null;
    const stats = st ? httpStatsView(st) : { head: [], tail: [] };
    // Kennzahlen zuerst; die häufigsten/letzten 4xx folgen nach den 5xx
    parts.push(...stats.head);
    if (!x) parts.push(note(t('dashboard.ov.no_access_eval')));
    else {
      const top = sortTop(x.top);
      parts.push(h('section', { class: 'opsd-sec' }, h('h3', null, t('dashboard.ov.top5', { win: x.windowHours ? t('dashboard.ov.last_h', { h: x.windowHours }) : '', src: x.source ? ` · ${x.source}` : '' })),
        top.length ? table([t('dashboard.ov.th_host'), t('dashboard.ov.th_method'), t('dashboard.ov.th_path'), t('dashboard.ov.th_status2'), t('dashboard.ov.th_count'), t('dashboard.ov.th_last_seen')], top.map((q) => h('tr', null,
          h('td', null, q.host || '–'), h('td', null, q.method || '–'), h('td', { class: 'opsd-wrap opsd-path' }, q.path),
          h('td', { class: 'lvl-bad' }, String(q.status)), h('td', null, String(q.count)), h('td', null, when(q.lastAt))))) : note(t('dashboard.ov.no_5xx'))));
      const recent = newestFirst(x.recent);
      parts.push(h('section', { class: 'opsd-sec' }, h('h3', null, t('dashboard.ov.recent5')),
        recent.length ? table([t('dashboard.ov.th_time'), t('dashboard.ov.th_host'), t('dashboard.ov.th_method'), t('dashboard.ov.th_path'), t('dashboard.ov.th_status2'), t('dashboard.ov.th_upstream')], recent.map((r) => h('tr', null,
          h('td', null, when(r.at)), h('td', null, r.host || '–'), h('td', null, r.method || '–'), h('td', { class: 'opsd-wrap opsd-path' }, r.path),
          h('td', { class: 'lvl-bad' }, String(r.status)),
          h('td', null, Number.isFinite(r.upstreamSeconds) ? `${number(r.upstreamSeconds)} s` : '–')))) : note(t('dashboard.ov.none_f'))));
    }
    parts.push(...stats.tail);
    const sources = logSources(log);
    if (logSource && !sources.includes(logSource)) logSource = '';
    const shown = filterLog(log, logSource);
    const select = h('select', { class: 'field-input opsd-select', 'aria-label': t('dashboard.ov.th_source'), dataset: { focus: 'log-source' }, onchange: (e) => { logSource = e.target.value; render(); } },
      h('option', { value: '' }, t('dashboard.ov.all_sources', { n: log.length })),
      sources.map((s) => h('option', { value: s, selected: s === logSource }, s)));
    parts.push(h('section', { class: 'opsd-sec' }, h('h3', null, t('dashboard.ov.error_logs')),
      log.length ? h('div', null, h('div', { class: 'opsd-actions' }, select),
        table([t('dashboard.ov.th_time'), t('dashboard.ov.th_source'), t('dashboard.ov.th_level'), t('dashboard.ov.th_message')], shown.map((e) => h('tr', null,
          h('td', null, when(e.at)), h('td', null, e.source || '–'), h('td', null, e.level || '–'), h('td', { class: 'opsd-wrap opsd-msg' }, e.message)))))
        : note(t('dashboard.ov.no_entries'))));
    return h('div', null, parts);
  }

  // --- Datenbank-Last ---

  function sqlItem(text, metaBits, now = false) {
    return h('li', { class: 'opsd-q' },
      h('code', { class: 'opsd-sql' }, text),
      h('div', { class: 'opsd-qmeta' }, now ? h('span', { class: 'opsd-tag opsd-now' }, t('dashboard.ov.running_now')) : null,
        metaBits.filter(Boolean).map((b) => h('span', null, b))));
  }

  function dbInstanceView(l) {
    const counters = instanceCounters(server, l.instance);
    const hint = statementsHint(l);
    const parts = [h('h3', null, instanceLabel(l), counters ? h('small', null, ` – ${counters}`) : null)];
    if (hint) parts.push(h('p', { class: `opsd-hint${hint.level === 'warn' ? ' warn' : ''}` }, icon('info'), h('span', null, hint.text)));
    const r = l.running;
    if (r) {
      const list = sortRunning(r.top);
      const head = t('dashboard.ov.long_queries', { win: r.windowHours ? t('dashboard.ov.last_h', { h: r.windowHours }) : '' });
      const how = t('dashboard.ov.how', { secs: r.intervalSeconds || 30, thr: r.thresholdSeconds ?? 1,
        samples: Number.isFinite(r.samples) ? t('dashboard.ov.samples', { n: formatInt(r.samples) }) : '', last: r.sampledAt ? t('dashboard.ov.last_ago', { when: relativeTime(r.sampledAt) }) : '' });
      parts.push(h('section', { class: 'opsd-sec' }, h('h4', null, head), note(how),
        list.length ? h('ol', { class: 'opsd-qs' }, list.map((e) => sqlItem(e.text, [
          [e.db, e.user].filter(Boolean).join(' · ') || null,
          `${formatInt(e.count)}×`,
          t('dashboard.ov.total', { v: formatSecs(e.totalSeconds) }),
          t('dashboard.ov.longest', { v: formatSecs(e.maxSeconds) }),
          e.state ? t('dashboard.ov.state_is', { v: e.state }) : null,
          e.lastAt ? t('dashboard.ov.last_ago', { when: relativeTime(e.lastAt) }).replace(/^ · /, '') : null,
        ], e.runningNow === true)))
          : note(t('dashboard.ov.no_long'))));
    }
    const st = l.statements;
    if (st && st.status === 'ok') {
      const list = sortStatements(st.top);
      const src = st.source === 'pg_stat_statements' ? 'pg_stat_statements' : 'performance_schema';
      parts.push(h('section', { class: 'opsd-sec' },
        h('h4', null, t('dashboard.ov.costly', { since: st.since ? t('dashboard.ov.since_when', { when: when(st.since) }) : '' })),
        note(t('dashboard.ov.src_note', { src, read: st.checkedAt ? t('dashboard.ov.read_ago', { when: relativeTime(st.checkedAt) }) : '' })),
        list.length ? h('ol', { class: 'opsd-qs' }, list.map((e) => sqlItem(e.text, [
          [e.db, e.user].filter(Boolean).join(' · ') || null,
          t('dashboard.ov.calls', { n: formatInt(e.calls) }),
          t('dashboard.ov.total', { v: formatSecs(e.totalSeconds) }),
          `Ø ${formatSecs(e.meanSeconds)}`,
          Number.isFinite(e.maxSeconds) ? t('dashboard.ov.longest', { v: formatSecs(e.maxSeconds) }) : null,
          Number.isFinite(e.rows) ? t(src === 'performance_schema' ? 'dashboard.ov.rows_examined' : 'dashboard.ov.rows', { n: formatInt(e.rows) }) : null,
        ]))) : note(t('dashboard.ov.no_entries_yet'))));
    }
    if (!r && !(st && st.status === 'ok') && !hint) parts.push(note(t('dashboard.ov.no_values_yet')));
    return h('section', { class: 'opsd-sec opsd-inst' }, parts);
  }

  function dbView() {
    const loads = Array.isArray(data.dbLoad) ? data.dbLoad.filter((l) => l && typeof l.instance === 'string') : [];
    if (!loads.length) {
      return note(server?.ops?.databases ? t('dashboard.ov.no_dbload')
        : t('dashboard.ov.no_db'));
    }
    return h('div', null,
      note(t('dashboard.ov.db_note')),
      loads.map(dbInstanceView));
  }

  // --- Prozesse / Verursacher ---

  function cpuCell(v, cores) {
    const share = cpuShare(v, cores);
    const fill = h('i');
    fill.style.width = `${share ?? 0}%`;
    return h('td', { class: 'opsd-num', title: share === null ? null : t('dashboard.ov.pct_of_cpu', { v: formatCpu(share) }) },
      formatCpu(v), share === null ? null : h('span', { class: `opsd-bar${share >= 50 ? ' hi' : ''}`, 'aria-hidden': 'true' }, fill));
  }

  function groupCell(kind, name, extra) {
    return h('td', { class: 'opsd-wrap' }, h('strong', null, groupName(kind, name)),
      h('small', { class: 'opsd-sub' }, [kindLabel(kind), ...extra].filter(Boolean).join(' · ')));
  }

  function procsView() {
    const p = data.processes;
    if (!p || typeof p !== 'object') return note(t('dashboard.ov.no_proc'));
    const cores = Number.isFinite(p.cores) ? p.cores : server?.current?.cores;
    const parts = [note(t('dashboard.ov.proc_note', { when: relativeTime(p.sampledAt), secs: p.intervalSeconds || 60, cores: cores ? t('dashboard.ov.proc_cores', { n: cores }) : '' }))];
    const groups = sortByLoad(p.groups);
    parts.push(h('section', { class: 'opsd-sec' }, h('h3', null, t('dashboard.ov.now_by_cause')),
      groups.length ? table([t('dashboard.ov.th_cause_kind'), 'CPU', 'RAM'], groups.map((g) => h('tr', null,
        groupCell(g.kind, g.name, [g.user && !(g.kind === 'user' && g.user === g.name) ? t('dashboard.ov.user_x', { name: g.user }) : null, Number.isFinite(g.processes) ? t('dashboard.ov.n_procs', { n: g.processes }) : null,
          Array.isArray(g.comms) && g.comms.length && g.comms[0] !== g.name ? g.comms.join(', ') : null]),
        cpuCell(g.cpuPercent, cores),
        h('td', { class: 'opsd-num' }, formatBytes(g.rssBytes ?? 0)))), 'opsd-load') : note(t('dashboard.ov.none_f'))));
    const top = sortByLoad(p.top);
    parts.push(h('section', { class: 'opsd-sec' }, h('h3', null, t('dashboard.ov.single_procs')),
      top.length ? table([t('dashboard.ov.th_program'), 'CPU', 'RAM'], top.map((e) => h('tr', null,
        h('td', { class: 'opsd-wrap' }, h('strong', null, e.comm || '–'),
          h('small', { class: 'opsd-sub' }, [Number.isFinite(e.pid) ? `PID ${e.pid}` : null, e.user, e.group ? `${kindLabel(e.kind)} ${groupName(e.kind, e.group)}` : null].filter(Boolean).join(' · '))),
        cpuCell(e.cpuPercent, cores),
        h('td', { class: 'opsd-num' }, formatBytes(e.rssBytes ?? 0)))), 'opsd-load') : note(t('dashboard.ov.none_f'))));
    const peaks = sortPeaks(p.peaks);
    parts.push(h('section', { class: 'opsd-sec' }, h('h3', null, t('dashboard.ov.peaks_h', { h: p.windowHours || 24 })),
      note(t('dashboard.ov.peaks_note')),
      peaks.length ? table([t('dashboard.ov.th_cause'), t('dashboard.ov.th_max_cpu'), t('dashboard.ov.th_max_ram')], peaks.map((x) => h('tr', null,
        groupCell(x.kind, x.name, [t('dashboard.ov.avg_cpu', { v: formatCpu(x.avgCpuPercent) })]),
        h('td', { class: 'opsd-num', title: x.maxCpuAt ? when(x.maxCpuAt) : null }, formatCpu(x.maxCpuPercent), x.maxCpuAt ? h('small', { class: 'opsd-sub' }, shortTime(x.maxCpuAt)) : null),
        h('td', { class: 'opsd-num', title: x.maxRssAt ? when(x.maxRssAt) : null }, formatBytes(x.maxRssBytes ?? 0), x.maxRssAt ? h('small', { class: 'opsd-sub' }, shortTime(x.maxRssAt)) : null))), 'opsd-load') : note(t('dashboard.ov.none_yet'))));
    const hours = busyHours(p.hourly);
    parts.push(h('section', { class: 'opsd-sec' }, h('h3', null, t('dashboard.ov.top_per_hour')),
      hours.length ? h('ul', { class: 'opsd-hours' }, hours.map((x) => h('li', null,
        h('span', { class: 'opsd-hour' }, hourRange(x.hour)),
        h('span', null, x.top.map((g) => `${groupName(g.kind, g.name)} ${formatCpu(g.maxCpuPercent)}`).join(' · ')))))
        : note(t('dashboard.ov.no_busy'))));
    return h('div', null, parts);
  }

  // --- System ---

  const lvlCell = (st, extra = null) => h('td', { class: `lvl-${st.level}` }, st.text, extra);

  function systemView() {
    const s = data.system && typeof data.system === 'object' ? data.system : null;
    if (!s) return note(t('dashboard.ov.no_system'));
    const parts = [note(t('dashboard.ov.collected2', { when: s.checkedAt ? relativeTime(s.checkedAt) : t('dashboard.od.cstate.unknown') }))];
    const raid = Array.isArray(s.raid) ? s.raid : [];
    const disks = Array.isArray(s.disks) ? s.disks : [];
    const { physical, logical } = splitBlocks(s.blocks);
    const lvm = logical.filter((b) => b.kind !== 'raid');
    parts.push(h('section', { class: 'opsd-sec' }, h('h3', null, t('dashboard.ov.disks_h')),
      physical.length ? table([t('dashboard.ov.th_device'), t('dashboard.ov.th_type'), t('dashboard.ov.th_model'), t('dashboard.ov.th_size')], physical.map((b) => h('tr', null,
        h('td', null, h('strong', null, b.name), b.rotational === true ? h('small', { class: 'opsd-sub' }, t('dashboard.ov.rotating')) : b.rotational === false ? h('small', { class: 'opsd-sub' }, t('dashboard.ov.flash')) : null),
        h('td', null, blockKindLabel(b.kind)), h('td', { class: 'opsd-wrap' }, b.model || '–'),
        h('td', { class: 'opsd-num' }, formatDiskSize(b.sizeBytes))))) : note(t('dashboard.ov.no_disks')),
      raid.length ? table(['RAID', t('dashboard.ov.th_raid_type'), t('dashboard.ov.th_raid_size'), t('dashboard.ov.state'), t('dashboard.ov.th_devices')], raid.map((r) => h('tr', null, h('td', null, h('strong', null, r.name)), h('td', null, r.level || '–'),
        h('td', { class: 'opsd-num' }, formatDiskSize(r.sizeBytes)),
        lvlCell(raidState(r), r.status ? h('small', { class: 'opsd-sub' }, `[${r.status}]`) : null),
        h('td', { class: 'opsd-wrap' }, (r.devices || []).join(', ') || '–')))) : note(t('dashboard.ov.no_raid')),
      lvm.length ? table([t('dashboard.ov.th_logical'), t('dashboard.ov.th_type'), t('dashboard.ov.th_name'), t('dashboard.ov.th_size')], lvm.map((b) => h('tr', null, h('td', null, h('strong', null, b.name)), h('td', null, blockKindLabel(b.kind)),
        h('td', { class: 'opsd-wrap' }, b.model || '–'), h('td', { class: 'opsd-num' }, formatDiskSize(b.sizeBytes))))) : null,
      disks.length ? table([t('dashboard.ov.th_device'), t('dashboard.ov.th_model'), t('dashboard.ov.th_size'), 'SMART', t('dashboard.ov.th_temp'), t('dashboard.ov.th_sectors'), t('dashboard.ov.th_poh')], disks.map((d) => h('tr', null,
        h('td', null, h('strong', null, d.device), d.type ? h('small', { class: 'opsd-sub' }, d.type) : null),
        h('td', { class: 'opsd-wrap' }, d.model || '–'),
        h('td', { class: 'opsd-num' }, formatDiskSize(d.sizeBytes)),
        lvlCell(diskState(d)),
        h('td', { class: `opsd-num${Number.isFinite(d.temperatureC) && d.temperatureC >= 55 ? ' lvl-warn' : ''}` }, Number.isFinite(d.temperatureC) ? `${d.temperatureC} °C` : '–'),
        h('td', { class: 'opsd-wrap' }, [Number.isFinite(d.reallocated) ? t('dashboard.ov.s_realloc', { n: d.reallocated }) : null, Number.isFinite(d.pending) ? t('dashboard.ov.s_pending', { n: d.pending }) : null,
          Number.isFinite(d.uncorrectable) ? t('dashboard.ov.s_uncorr', { n: d.uncorrectable }) : null, Number.isFinite(d.percentUsed) ? t('dashboard.ov.s_used', { n: d.percentUsed }) : null,
          Number.isFinite(d.mediaErrors) ? t('dashboard.ov.s_media', { n: d.mediaErrors }) : null].filter(Boolean).join(' · ') || '–'),
        h('td', { class: 'opsd-num' }, Number.isFinite(d.powerOnHours) ? formatInt(d.powerOnHours) : '–'))))
        : note(t('dashboard.ov.no_smart')),
      s.disksAt ? note(t('dashboard.ov.smart_note', { when: relativeTime(s.disksAt) })) : null));
    const fsList = Array.isArray(s.filesystems) ? s.filesystems : [];
    if (fsList.length) {
      parts.push(h('section', { class: 'opsd-sec' }, h('h3', null, t('dashboard.ov.fs_h')),
        table([t('dashboard.ov.th_mount'), t('dashboard.ov.th_type2'), t('dashboard.ov.th_device'), t('dashboard.ov.th_size'), t('dashboard.ov.th_used'), t('dashboard.ov.th_free'), t('dashboard.ov.th_usage')], fsList.map((f) => {
          const r = fsRow(f);
          return h('tr', null, h('td', { class: 'opsd-wrap' }, h('strong', null, r.mount)), h('td', null, r.type), h('td', { class: 'opsd-wrap' }, r.device),
            h('td', { class: 'opsd-num' }, r.total), h('td', { class: 'opsd-num' }, r.used), h('td', { class: 'opsd-num' }, r.free),
            h('td', { class: `opsd-num lvl-${r.level}` }, r.percentText));
        })),
        note(t('dashboard.ov.fs_note'))));
    }
    const k = s.kernel;
    parts.push(h('section', { class: 'opsd-sec' }, h('h3', null, t('dashboard.ov.kernel_err', { h: k?.windowHours || 24 })),
      k ? h('div', null,
        h('div', { class: 'opsd-stats' }, Object.entries(k.counts || {}).map(([kind, n]) => h('div', { class: `opsd-stat lvl-${n ? (kind === 'segfault' ? 'warn' : 'bad') : 'ok'}` },
          h('span', { class: 'opsd-stat-l' }, kernelKindLabel(kind)), h('strong', null, formatInt(n))))),
        Array.isArray(k.recent) && k.recent.length ? table([t('dashboard.ov.th_time'), t('dashboard.ov.th_type'), t('dashboard.ov.th_subject')], k.recent.map((e) => h('tr', null,
          h('td', null, when(e.at)), h('td', null, kernelKindLabel(e.kind)), h('td', { class: 'opsd-wrap' }, e.subject || '–')))) : null)
        : note(t('dashboard.ov.no_kernel_log'))));
    const ts = s.timeSync;
    const mq = s.mailQueue;
    parts.push(h('section', { class: 'opsd-sec' }, h('h3', null, t('dashboard.ov.time_mail')),
      h('dl', { class: 'opsd-kv' },
        h('div', null, h('dt', null, t('dashboard.ov.time_sync')), ts ? h('dd', { class: ts.synchronized === false ? 'lvl-bad' : ts.synchronized ? 'lvl-ok' : '' },
          ts.synchronized === false ? t('dashboard.ov.not_synced') : ts.synchronized ? t('dashboard.ov.synced') : t('dashboard.od.cstate.unknown'), ` · ${ts.source || '–'}`,
          Number.isFinite(ts.offsetSeconds) ? t('dashboard.ov.offset', { v: formatOffset(ts.offsetSeconds) }) : '') : h('dd', null, t('dashboard.ov.not_determinable'))),
        h('div', null, h('dt', null, t('dashboard.ov.mailq')), mq ? h('dd', { class: (mq.deferred || 0) > 50 ? 'lvl-warn' : '' },
          t('dashboard.ov.n_msgs', { n: mq.total, mta: mq.mta }),
          Number.isFinite(mq.deferred) ? t('dashboard.ov.mq_detail', { active: formatInt(mq.active ?? 0), deferred: formatInt(mq.deferred), hold: mq.hold ? t('dashboard.ov.mq_hold', { n: formatInt(mq.hold) }) : '' }) : '')
          : h('dd', null, t('dashboard.ov.no_mta'))))));
    const ssh = s.ssh;
    const jails = Array.isArray(s.fail2ban) ? s.fail2ban : [];
    parts.push(h('section', { class: 'opsd-sec' }, h('h3', null, t('dashboard.ov.security')),
      h('dl', { class: 'opsd-kv' },
        h('div', null, h('dt', null, t('dashboard.ov.ssh_logins', { h: ssh?.windowHours || 24 })), ssh ? h('dd', { class: ssh.failed > 1000 ? 'lvl-warn' : '' },
          t('dashboard.ov.ssh_line', { failed: formatInt(ssh.failed), invalid: formatInt(ssh.invalidUsers), ok: formatInt(ssh.accepted) })) : h('dd', null, t('dashboard.ov.no_ssh')))),
      jails.length ? table([t('dashboard.ov.f2b_jail'), t('dashboard.ov.f2b_now'), t('dashboard.ov.f2b_total'), t('dashboard.ov.f2b_fail_now'), t('dashboard.ov.f2b_fail_total')], jails.map((j) => h('tr', null,
        h('td', null, h('strong', null, j.jail)), h('td', { class: `opsd-num${j.currentlyBanned ? ' lvl-warn' : ''}` }, formatInt(j.currentlyBanned)),
        h('td', { class: 'opsd-num' }, formatInt(j.totalBanned)), h('td', { class: 'opsd-num' }, formatInt(j.currentlyFailed)), h('td', { class: 'opsd-num' }, formatInt(j.totalFailed)))))
        : note(t('dashboard.ov.no_f2b')),
      note(t('dashboard.ov.numbers_only'))));
    const cron = Array.isArray(s.cron) ? s.cron : [];
    parts.push(h('section', { class: 'opsd-sec' }, h('h3', null, t('dashboard.ov.cron_h', { n: cron.length })),
      cron.length ? table([t('dashboard.ov.th_schedule'), t('dashboard.ov.th_user'), t('dashboard.ov.th_file')], cron.map((c) => h('tr', null, h('td', null, h('code', null, c.schedule)), h('td', null, c.user || '–'),
        h('td', { class: 'opsd-wrap opsd-path' }, c.file)))) : note(t('dashboard.ov.no_cron')),
      note(t('dashboard.ov.cron_note'))));
    return h('div', null, parts);
  }

  // --- Änderungen ---


  function changesView() {
    const all = Array.isArray(data.changes) ? data.changes : [];
    if (!all.length) return note(t('dashboard.ov.no_changes'));
    const groups = groupChanges(all, chFilter);
    const seg = h('div', { class: 'seg opsd-subtabs', role: 'tablist', 'aria-label': t('dashboard.ov.th_type') }, [['', t('dashboard.ov.f_all')], ['package', t('dashboard.ov.f_packages')], ['container', t('dashboard.ov.p_containers')], ['service', t('dashboard.ov.p_services')]]
      .map(([k, l]) => h('button', { type: 'button', role: 'tab', class: `seg-btn${chFilter.type === k ? ' on' : ''}`, 'aria-selected': String(chFilter.type === k),
        dataset: { focus: `ch:${k}` }, onclick: () => { chFilter = { ...chFilter, type: k }; render(); } }, l)));
    const search = h('input', { type: 'search', class: 'field-input opsd-search', placeholder: t('dashboard.ov.search'), value: chFilter.query, 'aria-label': t('dashboard.ov.search_changes'),
      dataset: { focus: 'ch-search' }, oninput: (e) => { chFilter = { ...chFilter, query: e.target.value }; render(); } });
    return h('div', null, seg, h('div', { class: 'opsd-actions' }, search),
      groups.length ? groups.map((g) => h('section', { class: 'opsd-sec' }, h('h3', null, when(g.at), h('small', { class: 'opsd-h-sub' }, t('dashboard.ov.n_changes', { n: g.items.length }))),
        table([t('dashboard.ov.th_type'), t('dashboard.ov.th_name'), t('dashboard.ov.th_ver_img')], g.items.map((c) => {
          const kind = changeKind(c.kind);
          return h('tr', null, h('td', { class: `lvl-${kind.level}` }, kind.text), h('td', { class: 'opsd-wrap' }, h('strong', null, c.name)),
            h('td', { class: 'opsd-wrap' }, c.old || c.new ? h('span', { class: 'opsd-path' }, [c.old, c.new].filter(Boolean).join(' → ')) : '–'));
        })))) : note(t('dashboard.ov.no_hits')),
      note(t('dashboard.ov.changes_note')));
  }

  // --- Verfügbarkeit ---

  function availView() {
    const a = data.availability && typeof data.availability === 'object' ? data.availability : null;
    if (!a) return note(t('dashboard.ov.no_avail'));
    const now = Date.parse(a.checkedAt) || Date.now();
    const parts = [];
    if (a.tracked === false) parts.push(note(t('dashboard.ov.untracked')));
    const state = a.online
      ? h('dd', { class: 'lvl-ok' }, t('dashboard.ov.online_for', { since: a.sinceTrackingStart ? t('dashboard.od.since_at_least', { since: sinceText(a.onlineSince, now) }) : sinceText(a.onlineSince, now) }), h('small', { class: 'opsd-sub' }, when(a.onlineSince)))
      : a.offlineSince ? h('dd', { class: 'lvl-bad' }, t('dashboard.ov.unreachable', { since: sinceText(a.offlineSince, now) }), h('small', { class: 'opsd-sub' }, t('dashboard.ov.last_contact', { when: when(a.offlineSince) })))
        : h('dd', null, t('dashboard.ov.no_contact'));
    parts.push(h('dl', { class: 'opsd-kv' },
      h('div', null, h('dt', null, t('dashboard.ov.state')), state),
      h('div', null, h('dt', null, t('dashboard.ov.server_up_since')), h('dd', null, a.bootTime ? `${ageText(a.bootTime, now)}` : '–', a.bootTime ? h('small', { class: 'opsd-sub' }, t('dashboard.ov.start_at', { when: when(a.bootTime) })) : null)),
      h('div', null, h('dt', null, t('dashboard.ov.agent_up_since')), h('dd', null, a.agentStartedAt ? `${ageText(a.agentStartedAt, now)}` : '–', a.agentStartedAt ? h('small', { class: 'opsd-sub' }, t('dashboard.ov.start_at', { when: when(a.agentStartedAt) })) : null)),
      h('div', null, h('dt', null, t('dashboard.ov.tracked_since')), h('dd', null, a.trackingSince ? when(a.trackingSince) : '–'))));
    const w = a.windows || {};
    const labels = { h24: t('dashboard.ov.w_h24'), d7: t('dashboard.ov.w_d7'), d30: t('dashboard.ov.w_d30') };
    parts.push(h('div', { class: 'opsd-stats' }, Object.entries(labels).map(([k, label]) => {
      const x = w[k] || {};
      const covered = Number.isFinite(x.coveredSeconds) ? x.coveredSeconds : 0;
      const full = { h24: 86400, d7: 7 * 86400, d30: 30 * 86400 }[k];
      return h('div', { class: `opsd-stat lvl-${availabilityLevel(x.availabilityPercent)}` },
        h('span', { class: 'opsd-stat-l' }, t('dashboard.ov.avail_x', { label })),
        h('strong', null, formatAvailability(x.availabilityPercent)),
        h('small', null, t('dashboard.ov.outages_dur', { n: x.outages ?? 0, dur: formatDuration(x.downtimeSeconds ?? 0), covered: covered && covered < full ? t('dashboard.ov.covered', { dur: formatDuration(covered) }) : '' })));
    })));
    const last = a.lastOutage;
    parts.push(h('section', { class: 'opsd-sec' }, h('h3', null, t('dashboard.ov.last_outage_h')),
      last ? h('p', { class: `opsd-last ${last.ongoing ? 'lvl-bad' : ''}`.trim() },
        h('strong', null, last.ongoing ? t('dashboard.ov.since_when2', { when: when(last.startedAt), dur: formatDuration(last.durationSeconds) }) : `${when(last.startedAt)} – ${when(last.endedAt)}`),
        h('span', null, last.ongoing ? t('dashboard.ov.ongoing_sfx') : ` · ${formatDuration(last.durationSeconds)} · ${causeLabel(last)}`))
        : note(a.trackingSince ? t('dashboard.ov.no_outage_since', { when: when(a.trackingSince) }) : t('dashboard.ov.no_info'))));
    const list = Array.isArray(a.outages) ? a.outages : [];
    if (list.length) {
      parts.push(h('section', { class: 'opsd-sec' }, h('h3', null, t('dashboard.ov.outages_last', { n: list.length })),
        table([t('dashboard.ov.th_begin'), t('dashboard.ov.th_end'), t('dashboard.ov.th_duration'), t('dashboard.ov.th_cause2')], list.map((o) => h('tr', null,
          h('td', { title: when(o.startedAt) }, shortTime(o.startedAt, now)), h('td', { title: o.ongoing ? null : when(o.endedAt) }, o.ongoing ? '–' : shortTime(o.endedAt, now)),
          h('td', { class: 'opsd-num' }, formatDuration(o.durationSeconds)),
          h('td', { class: o.ongoing ? 'lvl-bad' : o.cause === 'network' ? 'lvl-warn' : '' }, causeLabel(o)))))));
    }
    const f = a.agentFailures;
    const kinds = failureKinds(f);
    parts.push(h('section', { class: 'opsd-sec' }, h('h3', null, t('dashboard.ov.conn_errors')),
      f && (f.total > 0 || f.lastStreak) ? h('div', null,
        kinds.length ? chips(kinds.map((k) => ({ text: `${k.label}: ${formatInt(k.count)}` })), 'opsd-chips-text') : null,
        h('dl', { class: 'opsd-kv' },
          f.lastAt ? h('div', null, h('dt', null, t('dashboard.ov.last_fail')), h('dd', null, when(f.lastAt), f.lastKind ? ` · ${failureKindLabel(f.lastKind)}` : '')) : null,
          f.lastStreak ? h('div', null, h('dt', null, t('dashboard.ov.last_disturb')), h('dd', null, `${when(f.lastStreak.from)} – ${when(f.lastStreak.to)}`,
            h('small', { class: 'opsd-sub' }, t('dashboard.ov.attempts_most', { n: f.lastStreak.attempts, kind: f.lastStreak.kind ? t('dashboard.ov.mostly', { kind: failureKindLabel(f.lastStreak.kind) }) : '' })))) : null))
        : note(t('dashboard.ov.no_failed_conn'))));
    parts.push(note(t('dashboard.ov.avail_note', { secs: a.gapSeconds || 90 })));
    return h('div', null, parts);
  }

  async function load() {
    error = null;
    render();
    try {
      data = await api(`/devices/${encodeURIComponent(deviceId)}/ops`);
    } catch (e) {
      error = e;
    }
    render();
  }

  load();
  return m;
}
