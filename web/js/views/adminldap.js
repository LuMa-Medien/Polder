// Verwaltung → Einstellungen → „Anmeldung mit LDAP“ (Einstellungen LDAP_* über PATCH /admin/settings, Hilfen unter
// GET /admin/ldap, Verbindungstest POST /admin/ldap/test). Das Bind-Passwort zeigt der Server nie an: hier nur „gesetzt“
// und ein Feld zum Ersetzen. Reine Hilfsfunktionen (getestet in tests/ldap.test.mjs) stehen oben.

import { api, ApiError } from '../api.js';
import { field, replaceChildren } from '../dialogs.js';
import { h, toast } from '../dom.js';
import { labels, t } from '../i18n.js';

export const ORG_ROLE_LABEL = labels('admin.orgrole', ['viewer', 'member', 'admin', 'owner']);
export const STEP_LABEL = labels('admin.ldap.step', ['config', 'connect', 'bind', 'search', 'attributes', 'groups', 'user_bind']);

/** Eine leere Zuordnung (Zeile des Editors). */
export const emptyRule = () => ({ group: '', role: '', instanceAdmin: false, org: '', orgRole: 'member' });

/** Gespeicherte Zuordnungen (JSON-Text oder Liste) → Zeilen des Editors. */
export function rulesFromSetting(value) {
  let list = value;
  if (typeof value === 'string') {
    try {
      list = JSON.parse(value);
    } catch {
      list = [];
    }
  }
  if (!Array.isArray(list)) return [];
  return list.map((r) => ({
    group: String(r.group ?? ''),
    role: r.role ?? '',
    instanceAdmin: r.instanceAdmin === true,
    org: r.org ?? '',
    orgRole: r.orgRole ?? 'member',
  }));
}

/** Zeilen des Editors → Liste für den Server (leere Zeilen entfallen; nur ausgefüllte Felder). */
export function rulesToPayload(rows) {
  return rows
    .filter((r) => String(r.group).trim() !== '')
    .map((r) => {
      const out = { group: String(r.group).trim() };
      if (r.role) out.role = r.role;
      if (r.instanceAdmin) out.instanceAdmin = true;
      if (r.org !== '' && r.org !== null && r.org !== undefined) {
        out.org = Number(r.org);
        out.orgRole = r.orgRole || 'member';
      }
      return out;
    });
}

/** Hat eine Zeile ein Ziel (Rolle, Administrator oder Organisation)? Sonst weist der Server sie ab. */
export const ruleHasTarget = (r) => Boolean(r.role || r.instanceAdmin || (r.org !== '' && r.org !== null && r.org !== undefined));

/**
 * PATCH-Körper für die LDAP-Einstellungen. defs: Einträge aus /admin/settings (group „ldap“), values: Eingaben
 * (Schlüssel → Text/Wahrheitswert, LDAP_GROUP_MAP → Zeilen). Nur Änderungen; leere Texte entfernen den Wert, ein leeres
 * Geheimnis ändert nichts.
 */
export function ldapPatch(defs, values) {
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
    } else if (d.type === 'groupmap') {
      const rules = rulesToPayload(v);
      const cur = rulesToPayload(rulesFromSetting(d.value));
      if (JSON.stringify(rules) !== JSON.stringify(cur)) out[d.key] = rules.length ? rules : null;
    } else if (d.type === 'bool') {
      const b = v === true || v === '1';
      const cur = (d.value ?? d.default ?? '0') === '1';
      if (b !== cur) out[d.key] = b;
    } else {
      const s = String(v).trim();
      if (s !== String(d.value ?? '')) out[d.key] = s === '' ? null : s;
    }
  }
  return out;
}

/** Ergebnis des Verbindungstests als Zeilen: Schritt, Beschriftung, Erfolg, Meldung. */
export function testRows(result) {
  return (result?.steps ?? []).map((s) => ({ step: s.step, label: STEP_LABEL[s.step] || s.step, ok: s.ok === true, message: s.message || '' }));
}

/** Kurzfassung der Gruppen-Zuordnung für den Testnutzer (Rolle, Administrator, Organisationen). */
export function mappingSummary(mapping, info) {
  if (!mapping) return '';
  const parts = [];
  if (mapping.role) parts.push(t('admin.ldap.map_role', { name: info?.roles?.find((r) => r.key === mapping.role)?.name || mapping.role }));
  if (mapping.instanceAdmin) parts.push(t('admin.ldap.map_instance_admin'));
  for (const o of mapping.orgs || []) parts.push(`${info?.orgs?.find((x) => x.id === o.orgId)?.name || t('admin.ldap.map_org', { id: o.orgId })}: ${ORG_ROLE_LABEL[o.role] || o.role}`);
  return parts.length ? parts.join(' · ') : t('admin.ldap.map_none');
}

// --- Oberfläche ----------------------------------------------------------------------------------

/**
 * Karte „Anmeldung mit LDAP“.
 * @param {{settings: any[]}} data Antwort von /admin/settings
 * @param {any} info Antwort von /admin/ldap
 * @param {(res: any) => void} onSaved nach dem Speichern mit der neuen Antwort von /admin/settings
 */
export function ldapCard(data, info, onSaved) {
  const defs = data.settings.filter((d) => d.group === 'ldap');
  const by = Object.fromEntries(defs.map((d) => [d.key, d]));
  const values = {};
  const el = h('div', { class: 'card ldap-card' }, h('h2', { class: 'card-title' }, t('admin.ldap.title')));

  if (info && info.extension === false) {
    el.append(h('p', { class: 'card-note flush ldap-warn' }, t('admin.ldap.no_extension')));
  }
  if (info?.enabled && info.problems?.length) {
    el.append(h('p', { class: 'card-note flush ldap-warn', role: 'alert' }, t('admin.ldap.incomplete', { problems: info.problems.join(' · ') })));
  }

  const meta = (d) => h('span', { class: 'setting-meta' }, d.secret ? (d.isSet ? t('admin.settings.is_set') : t('admin.settings.not_set')) : (labels('admin.settings.source', ['admin', 'env', 'default'])[d.source] || ''));
  const resetBtn = (d) => (d.source === 'admin'
    ? h('button', { type: 'button', class: 'btn btn-text btn-small', onclick: () => { values[d.key] = null; save(); } }, d.secret ? t('admin.settings.remove') : t('admin.settings.reset'))
    : null);

  function bool(key) {
    const d = by[key];
    if (!d) return null;
    const on = (d.value ?? d.default ?? '0') === '1';
    const input = h('input', { type: 'checkbox', id: `ldap-${key}`, checked: on, onchange: () => { values[key] = input.checked; if (key === 'LDAP_ALLOW_PLAIN') plainWarn.classList.toggle('hidden', !input.checked); } });
    return h('div', { class: 'setting-row' }, h('label', { class: 'setting-switch' }, input, h('span', null, d.label)), d.help ? h('p', { class: 'field-hint' }, d.help) : null);
  }

  function text(key, opts = {}) {
    const d = by[key];
    if (!d) return null;
    let input;
    if (d.type === 'pem') {
      input = h('textarea', { class: 'field-input', id: `ldap-${key}`, rows: '4', spellcheck: 'false', placeholder: '-----BEGIN CERTIFICATE-----', oninput: () => { values[key] = input.value; } });
      input.value = d.value ?? '';
    } else {
      input = h('input', {
        type: d.secret ? 'password' : 'text', class: 'field-input', id: `ldap-${key}`, autocomplete: d.secret ? 'new-password' : 'off', spellcheck: 'false',
        value: d.secret ? '' : (d.value ?? ''), placeholder: d.secret ? (d.isSet ? t('admin.settings.set_replace') : t('admin.settings.not_set')) : (opts.placeholder ?? d.default ?? ''),
        oninput: () => { values[key] = input.value; },
      });
    }
    return h('div', { class: 'setting-row' }, field(d.label, input, d.help || ''), h('div', { class: 'setting-foot' }, meta(d), resetBtn(d)));
  }

  const plainWarn = h('p', { class: 'field-error ldap-plain-warn' + ((by.LDAP_ALLOW_PLAIN?.value ?? '0') === '1' ? '' : ' hidden'), role: 'alert' },
    t('admin.ldap.plain_warn'));

  el.append(bool('LDAP_ENABLED'), text('LDAP_URI', { placeholder: 'ldaps://ldap.example.org' }), bool('LDAP_START_TLS'), bool('LDAP_ALLOW_PLAIN'), plainWarn,
    text('LDAP_CA_CERT'), text('LDAP_BIND_DN'), text('LDAP_BIND_PASSWORD'), text('LDAP_USER_BASE'), text('LDAP_USER_FILTER'),
    h('h3', { class: 'ldap-sub' }, t('admin.ldap.attributes')),
    h('div', { class: 'ldap-attrs' }, text('LDAP_ATTR_LOGIN'), text('LDAP_ATTR_EMAIL'), text('LDAP_ATTR_NAME'), text('LDAP_ATTR_ID')),
    h('h3', { class: 'ldap-sub' }, t('admin.ldap.groups')),
    text('LDAP_GROUP_BASE'), text('LDAP_GROUP_FILTER'));

  // Zuordnung Gruppe → Rolle / Organisation
  const rows = rulesFromSetting(by.LDAP_GROUP_MAP?.value);
  values.LDAP_GROUP_MAP = rows;
  const ruleList = h('div', { class: 'ldap-rules' });
  const roleOptions = (sel) => [h('option', { value: '', selected: !sel }, t('admin.ldap.no_role')), ...(info?.roles || []).map((r) => h('option', { value: r.key, selected: r.key === sel }, r.name))];
  const orgOptions = (sel) => [h('option', { value: '', selected: sel === '' }, t('admin.ldap.no_org')), ...(info?.orgs || []).map((o) => h('option', { value: String(o.id), selected: String(o.id) === String(sel) }, o.name))];

  function renderRules() {
    const items = rows.map((r, i) => {
      const group = h('input', { type: 'text', class: 'field-input', value: r.group, placeholder: t('admin.ldap.group_ph'), 'aria-label': t('admin.ldap.group'), spellcheck: 'false', oninput: () => { r.group = group.value; } });
      const role = h('select', { class: 'field-input', 'aria-label': t('admin.ldap.polder_role'), onchange: () => { r.role = role.value; } }, roleOptions(r.role));
      const admin = h('input', { type: 'checkbox', checked: r.instanceAdmin, onchange: () => { r.instanceAdmin = admin.checked; } });
      const org = h('select', { class: 'field-input', 'aria-label': t('admin.ldap.org'), onchange: () => { r.org = org.value; orgRole.disabled = org.value === ''; } }, orgOptions(r.org));
      const orgRole = h('select', { class: 'field-input', 'aria-label': t('admin.orgs.role_in_org'), disabled: r.org === '', onchange: () => { r.orgRole = orgRole.value; } },
        Object.entries(ORG_ROLE_LABEL).map(([k, v]) => h('option', { value: k, selected: k === r.orgRole }, v)));
      return h('div', { class: 'ldap-rule' },
        group, role,
        h('label', { class: 'setting-switch' }, admin, h('span', null, t('admin.access.instance_admin'))),
        org, orgRole,
        h('button', { type: 'button', class: 'btn btn-text btn-small', 'aria-label': t('admin.ldap.remove_rule'), onclick: () => { rows.splice(i, 1); renderRules(); } }, t('admin.orgs.remove')));
    });
    replaceChildren(ruleList, items.length ? items : h('p', { class: 'field-hint' }, t('admin.ldap.no_rules')));
  }
  renderRules();
  el.append(h('div', { class: 'setting-row' },
    h('span', { class: 'field-label' }, by.LDAP_GROUP_MAP?.label || t('admin.ldap.group_map')),
    h('p', { class: 'field-hint' }, t('admin.ldap.group_map_hint')),
    ruleList,
    h('button', { type: 'button', class: 'btn btn-tonal btn-small', onclick: () => { rows.push(emptyRule()); renderRules(); } }, t('admin.ldap.add_rule'))));

  el.append(h('h3', { class: 'ldap-sub' }, t('admin.ldap.accounts')), bool('LDAP_AUTO_CREATE'), bool('LDAP_BLOCK_LOCAL'));

  const saveBtn = h('button', { type: 'button', class: 'btn' }, t('common.save'));
  async function save() {
    for (const r of rows) {
      if (String(r.group).trim() && !ruleHasTarget(r)) {
        toast(t('admin.ldap.rule_needs_target', { group: r.group }), { error: true, timeout: 8000 });
        return;
      }
    }
    const patch = ldapPatch(defs, values);
    if (!Object.keys(patch).length) return toast(t('admin.modules.no_changes'));
    saveBtn.disabled = true;
    try {
      const res = await api('/admin/settings', { method: 'PATCH', json: { settings: patch } });
      toast(res.changed.length ? t('admin.saved') : t('admin.modules.no_changes'));
      onSaved(res);
    } catch (e) {
      const f = e instanceof ApiError && e.status === 422 ? e.extra?.fields : null;
      toast(f ? Object.entries(f).map(([k, m]) => `${by[k]?.label || k}: ${m}`).join(' · ') : (e?.message || t('admin.save_failed')), { error: true, timeout: 10000 });
    } finally {
      saveBtn.disabled = false;
    }
  }
  saveBtn.onclick = save;
  el.append(h('div', { class: 'card-actions' }, saveBtn));
  el.append(testBox(info));
  return el;
}

function testBox(info) {
  const user = h('input', { type: 'text', class: 'field-input', autocomplete: 'off', spellcheck: 'false', 'aria-label': t('admin.ldap.test_user'), placeholder: t('admin.ldap.test_user_ph') });
  const pw = h('input', { type: 'password', class: 'field-input', autocomplete: 'new-password', 'aria-label': t('admin.ldap.test_pw_label'), placeholder: t('admin.ldap.test_pw_ph') });
  const out = h('div', { class: 'ldap-result', 'aria-live': 'polite' });
  const btn = h('button', { type: 'button', class: 'btn btn-tonal' }, t('admin.ldap.test_run'));
  btn.onclick = async () => {
    if (!user.value.trim()) return toast(t('admin.ldap.test_enter_user'));
    btn.disabled = true;
    replaceChildren(out, h('div', { class: 'spinner' }));
    try {
      const res = await api('/admin/ldap/test', { method: 'POST', json: { username: user.value.trim(), ...(pw.value ? { password: pw.value } : {}) } });
      pw.value = ''; // das Passwort wird weder gespeichert noch behalten
      renderResult(res);
    } catch (e) {
      replaceChildren(out, h('p', { class: 'field-error', role: 'alert' }, e?.message || t('admin.ldap.test_failed')));
    } finally {
      btn.disabled = false;
    }
  };
  function renderResult(res) {
    const rows = testRows(res).map((r) => h('li', { class: r.ok ? 'ok' : 'bad' }, h('span', { class: 'ldap-mark', 'aria-hidden': 'true' }, r.ok ? '✓' : '✗'), h('strong', null, `${r.label}: `), r.message));
    const u = res.user;
    replaceChildren(out,
      h('p', { class: res.ok ? 'ldap-ok' : 'field-error' }, res.ok ? t('admin.ldap.test_ok') : t('admin.ldap.test_bad')),
      h('ul', { class: 'ldap-steps' }, rows),
      u ? h('div', { class: 'ldap-user' },
        h('div', { class: 'kv' }, h('span', null, t('admin.ldap.u_login')), h('strong', null, u.login)),
        h('div', { class: 'kv' }, h('span', null, t('admin.ldap.u_email')), h('strong', null, u.email || t('admin.ldap.u_missing'))),
        h('div', { class: 'kv' }, h('span', null, t('admin.roles.name')), h('strong', null, u.displayName || '–')),
        h('div', { class: 'kv' }, h('span', null, t('admin.ldap.groups')), h('strong', null, u.groups.length ? u.groups.map((g) => g.name).join(', ') : t('admin.ldap.u_no_groups'))),
        h('div', { class: 'kv' }, h('span', null, t('admin.ldap.u_mapping')), h('strong', null, mappingSummary(res.mapping, info)))) : null);
  }
  return h('div', { class: 'ldap-test' },
    h('h3', { class: 'ldap-sub' }, t('admin.ldap.test_run')),
    h('p', { class: 'field-hint' }, t('admin.ldap.test_hint')),
    h('div', { class: 'ldap-test-form' }, user, pw, btn), out);
}
