// Verwaltung → Einstellungen (GET/PATCH /admin/settings, nur Administratoren). Werte aus der Verwaltung haben
// Vorrang vor polder.env; „Zurücksetzen“ entfernt sie wieder. Geheime Werte zeigt der Server nie an – hier nur
// „gesetzt“ und ein Feld zum Ersetzen. Speicherorte sind nur zur Ansicht (Änderung braucht root auf dem Server).

import { api, ApiError } from '../api.js';
import { copyText, field, replaceChildren } from '../dialogs.js';
import { h, toast } from '../dom.js';
import { parseGoogleServices, POLDER_PACKAGE } from '../gservices.js';
import { labels, t } from '../i18n.js';
import { ldapCard } from './adminldap.js';

const SOURCE = labels('admin.settings.source', ['admin', 'env', 'default']);

/** Änderungen eines Formulars als PATCH-Körper (getestet in tests/adminsettings.test.mjs). */
export function settingsPatch(defs, values) {
  const out = {};
  for (const d of defs) {
    if (!(d.key in values)) continue;
    const v = values[d.key];
    if (d.secret) {
      if (v === null) out[d.key] = null;
      else if (typeof v === 'string' && v.trim() !== '') out[d.key] = v;
      continue;
    }
    if (v === null) {
      out[d.key] = null;
      continue;
    }
    const cur = d.value ?? '';
    if (d.type === 'bool') {
      const b = v === true || v === '1';
      if (b !== (cur === '1')) out[d.key] = b;
    } else if (d.type === 'int') {
      const s = String(v).trim();
      if (s !== String(cur)) out[d.key] = s === '' ? null : Number(s);
    } else {
      const s = String(v).trim();
      if (s !== String(cur)) out[d.key] = s === '' ? null : s;
    }
  }
  return out;
}

export function adminSettingsView(ctx) {
  const body = h('div', { class: 'settings-body' });
  const el = h('section', { class: 'view settings' },
    h('header', { class: 'toolbar' }, h('div', { class: 'tb-titles' }, h('h1', { class: 'tb-title' }, t('admin.settings.title')), h('div', { class: 'tb-sub' }, t('admin.settings.subtitle')))),
    h('div', { class: 'settings-scroll' }, body));
  let destroyed = false;

  function control(d, values, inputs) {
    const id = `set-${d.key}`;
    let input;
    if (d.type === 'bool') {
      input = h('input', { type: 'checkbox', id, checked: d.value === '1', onchange: () => { values[d.key] = input.checked; } });
      return h('label', { class: 'setting-switch' }, input, h('span', null, d.label));
    }
    if (d.type === 'enum') {
      input = h('select', { class: 'field-input', id, onchange: () => { values[d.key] = input.value; } },
        (d.options || []).map((o) => h('option', { value: o, selected: o === d.value }, o)));
    } else if (d.type === 'json-secret') {
      input = h('textarea', { class: 'field-input', id, rows: '4', spellcheck: 'false', placeholder: d.isSet ? t('admin.settings.json_set') : t('admin.settings.json_paste'), oninput: () => { values[d.key] = input.value; } });
    } else {
      const type = d.secret ? 'password' : d.type === 'int' ? 'number' : d.type === 'url' ? 'url' : d.type === 'email' ? 'email' : 'text';
      input = h('input', { type, class: 'field-input', id, autocomplete: d.secret ? 'new-password' : 'off', spellcheck: 'false',
        value: d.secret ? '' : (d.value ?? ''), placeholder: d.secret ? (d.isSet ? t('admin.settings.set_replace') : t('admin.settings.not_set')) : (d.default ?? ''),
        min: d.min ?? null, max: d.max ?? null, oninput: () => { values[d.key] = input.value; } });
    }
    if (inputs) inputs[d.key] = input;
    return input;
  }

  function settingRow(d, values, save, inputs) {
    const meta = h('span', { class: 'setting-meta' }, d.secret ? (d.isSet ? t('admin.settings.is_set') : t('admin.settings.not_set')) : SOURCE[d.source] || '');
    const reset = d.source === 'admin'
      ? h('button', { type: 'button', class: 'btn btn-text btn-small', onclick: () => { values[d.key] = null; save(); } }, d.secret ? t('admin.settings.remove') : t('admin.settings.reset'))
      : null;
    const c = control(d, values, inputs);
    if (d.type === 'bool') return h('div', { class: 'setting-row' }, c, h('div', { class: 'setting-foot' }, meta, reset), d.help ? h('p', { class: 'field-hint' }, d.help) : null);
    return h('div', { class: 'setting-row' }, field(d.label, c, d.help || ''), h('div', { class: 'setting-foot' }, meta, reset));
  }

  /** Knopf „google-services.json importieren“: Datei im Browser lesen und die FCM-Felder vorbefüllen (kein Upload). */
  function googleServicesImport(inputs, values) {
    const file = h('input', { type: 'file', accept: '.json,application/json', hidden: true });
    const btn = h('button', { type: 'button', class: 'btn btn-tonal btn-small', onclick: () => file.click() }, t('admin.settings.gs_import'));
    file.onchange = async () => {
      const f = file.files?.[0];
      file.value = '';
      if (!f) return;
      let text;
      try {
        text = await f.text();
      } catch {
        return toast(t('admin.settings.gs_invalid_json'), { error: true });
      }
      const res = parseGoogleServices(text);
      if (!res.ok) {
        const msg = res.error === 'no_client'
          ? t('admin.settings.gs_no_client', { pkg: POLDER_PACKAGE, packages: res.packages.length ? res.packages.join(', ') : t('admin.settings.gs_none') })
          : t('admin.settings.gs_invalid_json');
        return toast(msg, { error: true, timeout: 10000 });
      }
      for (const [k, v] of Object.entries(res.values)) {
        if (!inputs[k]) continue;
        inputs[k].value = v;
        values[k] = v;
      }
      toast(res.missing.length ? t('admin.settings.gs_filled_partial', { fields: res.missing.join(', ') }) : t('admin.settings.gs_filled'), { timeout: 8000 });
    };
    return h('div', { class: 'setting-row' }, h('div', { class: 'setting-foot' }, btn, file), h('p', { class: 'field-hint' }, t('admin.settings.gs_hint', { pkg: POLDER_PACKAGE })));
  }

  /** macOS-App: Einmal-Befehl für das Terminal eines Macs (bauen und hierher hochladen, Polder\Clients\MacosBuild). */
  function macosBuild() {
    const out = h('div');
    const btn = h('button', { type: 'button', class: 'btn btn-tonal btn-small' }, t('admin.settings.mac_create'));
    btn.onclick = async () => {
      btn.disabled = true;
      try {
        const r = await api('/admin/clients/macos-token', { method: 'POST', json: {} });
        const copy = h('button', { type: 'button', class: 'btn btn-text btn-small', title: t('admin.settings.copy_command'),
          onclick: async () => toast((await copyText(r.command)) ? t('admin.settings.command_copied') : t('admin.settings.copy_failed')) }, t('admin.settings.copy_command'));
        replaceChildren(out,
          h('pre', { class: 'mono mac-command' }, r.command),
          h('div', { class: 'setting-foot' }, copy, h('span', { class: 'setting-meta' }, t('admin.settings.mac_expires', { time: new Date(r.expiresAt).toLocaleTimeString() }))),
          r.sourceReady ? null : h('p', { class: 'field-hint' }, t('admin.settings.mac_no_source')));
      } catch (e) {
        toast(e?.message || t('admin.save_failed'), { error: true });
      } finally {
        btn.disabled = false;
      }
    };
    return h('div', { class: 'setting-row' }, h('span', { class: 'field-label' }, t('admin.settings.mac_title')),
      h('p', { class: 'field-hint' }, t('admin.settings.mac_hint')), h('div', { class: 'setting-foot' }, btn), out);
  }

  function render(data) {
    const groups = new Map();
    for (const d of data.settings) {
      if (d.group === 'modules') continue; // eigene Seite: Verwaltung → Module
      if (d.group === 'ldap' && !data.ldap) continue; // älterer Server ohne /admin/ldap
      if (!groups.has(d.group)) groups.set(d.group, { label: d.groupLabel, items: [] });
      groups.get(d.group).items.push(d);
    }
    const cards = [];
    for (const [gk, g] of groups) {
      if (gk === 'ldap') {
        // eigene Karte mit Gruppen-Zuordnung und Verbindungstest
        cards.push(ldapCard(data, data.ldap, () => load()));
        continue;
      }
      const values = {};
      const saveBtn = h('button', { type: 'button', class: 'btn' }, t('common.save'));
      const save = async () => {
        const patch = settingsPatch(g.items, values);
        if (!Object.keys(patch).length) return toast(t('admin.modules.no_changes'));
        saveBtn.disabled = true;
        try {
          const res = await api('/admin/settings', { method: 'PATCH', json: { settings: patch } });
          toast(res.changed.length ? t('admin.settings.saved_background') : t('admin.modules.no_changes'));
          render({ ...res, ldap: data.ldap });
        } catch (e) {
          const f = e instanceof ApiError && e.status === 422 ? e.extra?.fields : null;
          toast(f ? Object.entries(f).map(([k, m]) => `${k}: ${m}`).join(' · ') : (e?.message || t('admin.save_failed')), { error: true, timeout: 8000 });
        } finally {
          saveBtn.disabled = false;
        }
      };
      saveBtn.onclick = save;
      const inputs = {};
      const rows = g.items.map((d) => settingRow(d, values, save, inputs));
      const extra = gk === 'push' ? googleServicesImport(inputs, values) : gk === 'clients' ? macosBuild() : null;
      cards.push(h('div', { class: 'card' }, h('h2', { class: 'card-title' }, g.label), extra, ...rows,
        h('div', { class: 'card-actions' }, saveBtn)));
    }
    const st = data.storage || {};
    const cmd = (label, text) => h('div', { class: 'kv' }, h('span', null, label),
      h('button', { type: 'button', class: 'btn btn-text btn-small', title: t('admin.settings.copy_command'), onclick: async () => toast((await copyText(text)) ? t('admin.settings.command_copied') : t('admin.settings.copy_failed')) }, h('code', null, text)));
    cards.push(h('div', { class: 'card' }, h('h2', { class: 'card-title' }, t('admin.settings.locations')),
      h('p', { class: 'card-note flush' }, t('admin.settings.locations_hint')),
      h('div', { class: 'kv' }, h('span', null, t('admin.settings.loc_data')), h('strong', null, st.dataDir || '–')),
      h('div', { class: 'kv' }, h('span', null, t('admin.settings.loc_restic')), h('strong', null, st.resticDir || (st.dataDir ? `${st.dataDir}/restic` : '–'))),
      h('div', { class: 'kv' }, h('span', null, t('admin.settings.loc_spool')), h('strong', null, st.spoolDir || '–')),
      st.commands ? [cmd(t('admin.settings.cmd_change'), st.commands.changeData), cmd(t('admin.settings.cmd_add'), st.commands.addStorage), cmd(t('admin.settings.cmd_status'), st.commands.status)] : null));
    replaceChildren(body, ...cards);
  }

  async function load() {
    replaceChildren(body, h('div', { class: 'spinner' }));
    try {
      const [data, ldap] = await Promise.all([api('/admin/settings'), api('/admin/ldap').catch(() => null)]);
      data.ldap = ldap;
      if (!destroyed) render(data);
    } catch (e) {
      if (destroyed) return;
      replaceChildren(body, h('div', { class: 'card' }, h('p', { class: 'card-note flush' }, e?.status === 404 ? t('admin.admins_only') : (e?.message || t('admin.settings.load_failed')))));
    }
  }

  load();
  return { el, destroy() { destroyed = true; } };
}
