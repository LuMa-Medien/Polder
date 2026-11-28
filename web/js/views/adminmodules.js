// Verwaltung → Module: welche Bereiche diese Instanz anbietet und welche Startseite gilt
// (GET /admin/modules, PATCH /admin/settings mit MODULES, START_PAGE). Ob ein Konto seine Startseite selbst wählen darf,
// steht im Recht „Startseite wählen“ (Rollen und Rechte).
// Abschalten blendet einen Bereich aus und sperrt seine API; Daten, Jobs und Einstellungen bleiben erhalten.

import { api, ApiError } from '../api.js';
import { t } from '../i18n.js';
import { replaceChildren } from '../dialogs.js';
import { confirmDialog, h, icon, toast } from '../dom.js';
import { AREAS, MODULE_IDS, anyModule, modulesPatch } from '../modules.js';

export function adminModulesView(ctx) {
  const body = h('div', { class: 'settings-body' });
  const el = h('section', { class: 'view settings' },
    h('header', { class: 'toolbar' }, h('div', { class: 'tb-titles' }, h('h1', { class: 'tb-title' }, t('admin.modules.title')), h('div', { class: 'tb-sub' }, t('admin.modules.subtitle')))),
    h('div', { class: 'settings-scroll' }, body));
  let destroyed = false;

  function render(data) {
    const current = { enabled: [...data.enabled], startPage: data.startPageSetting ?? null };
    const form = { enabled: new Set(data.enabled), startPage: current.startPage };
    const saveBtn = h('button', { type: 'button', class: 'btn' }, t('common.save'));
    const startHost = h('div');
    const warnHost = h('div');

    const mods = () => new Set(form.enabled);
    const infoById = new Map(data.modules.map((m) => [m.id, m]));

    function renderStart() {
      const areas = AREAS.filter((a) => anyModule(a.needs, mods()));
      if (form.startPage && !areas.some((a) => a.id === form.startPage)) form.startPage = null;
      const select = h('select', { class: 'field-input', id: 'start-page', 'aria-label': t('admin.modules.default_start'), onchange: () => { form.startPage = select.value || null; } },
        h('option', { value: '', selected: !form.startPage }, t('admin.modules.first_active', { area: areas[0]?.label ?? '–' })),
        areas.map((a) => h('option', { value: a.id, selected: a.id === form.startPage }, a.label)));
      replaceChildren(startHost,
        h('h2', { class: 'card-title' }, t('admin.modules.start_page')),
        h('p', { class: 'card-note flush' }, t('admin.modules.start_hint')),
        h('div', { class: 'setting-row' }, select),
        h('p', { class: 'field-hint' }, t('admin.modules.start_choose_hint')));
    }

    function renderWarn() {
      const off = MODULE_IDS.filter((m) => !form.enabled.has(m));
      const withData = off.filter((m) => infoById.get(m)?.hasData);
      replaceChildren(warnHost, off.length
        ? h('div', { class: 'warn-box', role: 'note' }, icon('info'), h('div', null,
          h('strong', null, t('admin.modules.off_title')),
          h('p', null, `${off.map((m) => infoById.get(m)?.label || m).join(', ')}: ${t('admin.modules.off_text')} ${withData.length ? `${t('admin.modules.off_data')} ` : ''}${t('admin.modules.off_no_delete')}`)))
        : null);
    }

    const rows = data.modules.map((m) => {
      const box = h('input', { type: 'checkbox', id: `mod-${m.id}`, checked: form.enabled.has(m.id), onchange: () => {
        if (box.checked) form.enabled.add(m.id);
        else form.enabled.delete(m.id);
        if (!form.enabled.size) {
          form.enabled.add(m.id);
          box.checked = true;
          toast(t('admin.modules.min_one'), { error: true });
        }
        renderStart();
        renderWarn();
      } });
      return h('div', { class: 'setting-row module-row' },
        h('label', { class: 'setting-switch' }, box, h('span', null, h('strong', null, m.label), m.hasData ? h('span', { class: 'badge', title: t('admin.modules.has_data_hint') }, t('admin.modules.has_data')) : null)),
        h('p', { class: 'field-hint' }, m.description));
    });

    saveBtn.onclick = async () => {
      const patch = modulesPatch(current, { enabled: [...form.enabled], startPage: form.startPage });
      if (!Object.keys(patch).length) return toast(t('admin.modules.no_changes'));
      const turningOff = patch.MODULES ? current.enabled.filter((m) => !patch.MODULES.includes(m)) : [];
      if (turningOff.length) {
        const ok = await confirmDialog({
          title: t('admin.modules.turn_off_title', { modules: turningOff.map((m) => infoById.get(m)?.label || m).join(', ') }),
          text: t('admin.modules.turn_off_text'),
          confirm: t('admin.modules.turn_off'), danger: true,
        });
        if (!ok) return;
      }
      saveBtn.disabled = true;
      try {
        await api('/admin/settings', { method: 'PATCH', json: { settings: patch }, retries: 0 });
        toast(t('admin.saved'));
        await ctx.refreshMe?.();
        if (!destroyed) load();
      } catch (e) {
        const f = e instanceof ApiError && e.status === 422 ? e.extra?.fields : null;
        toast(f ? Object.entries(f).map(([k, m]) => `${k}: ${m}`).join(' · ') : (e?.message || t('admin.save_failed')), { error: true, timeout: 8000 });
      } finally {
        saveBtn.disabled = false;
      }
    };

    renderStart();
    renderWarn();
    replaceChildren(body,
      h('div', { class: 'card' }, h('h2', { class: 'card-title' }, t('admin.modules.active')),
        h('p', { class: 'card-note flush' }, t('admin.modules.devices_hint')),
        ...rows, warnHost),
      h('div', { class: 'card' }, startHost, h('div', { class: 'card-actions' }, saveBtn)));
  }

  async function load() {
    try {
      // Einstellungen lesen nur mit dem Recht admin.settings: ohne gilt die wirksame Startseite als Stand
      const [data, settings] = await Promise.all([api('/admin/modules'), api('/admin/settings').catch(() => null)]);
      if (destroyed) return;
      const sp = settings?.settings.find((s) => s.key === 'START_PAGE');
      render({ ...data, startPageSetting: sp ? (sp.value ?? null) : (data.startPage ?? null) });
    } catch (e) {
      if (destroyed) return;
      replaceChildren(body, h('div', { class: 'card' }, h('p', { class: 'card-note flush' }, e?.status === 404 ? t('admin.admins_only') : (e?.message || t('admin.modules.load_failed')))));
    }
  }

  replaceChildren(body, h('div', { class: 'spinner' }));
  load();
  return { el, destroy() { destroyed = true; } };
}
