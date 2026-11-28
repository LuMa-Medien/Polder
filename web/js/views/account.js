// Mein Konto: Name, Abmelden und die eigene Startseite (GET/PATCH /me). Die Auswahl der Startseite gibt es nur,
// wenn Administratoren sie erlauben (START_PAGE_USER_CHOICE); sonst steht hier nur, was gilt.

import { api, ApiError } from '../api.js';
import { replaceChildren } from '../dialogs.js';
import { h, icon, toast } from '../dom.js';
import { ORG_ROLES, accountLimits } from '../access.js';
import { AREAS, activeAreas, moduleSet } from '../modules.js';
import { usageRow } from './accessparts.js';
import { t, LOCALES } from '../i18n.js';

/** Optionen der Startseiten-Auswahl: erst „Standard der Instanz“, dann die aktiven Bereiche. */
export function startPageOptions(me) {
  const areas = activeAreas(moduleSet(me));
  const def = areas.find((a) => a.id === me.defaultStartPage) || null;
  return [{ value: '', label: def ? t('account.instance_default_with', { area: def.label }) : t('lang.instance_default') }, ...areas.map((a) => ({ value: a.id, label: a.label }))];
}

export function accountView(ctx) {
  const { session } = ctx;
  const body = h('div', { class: 'settings-body' });
  const el = h('section', { class: 'view settings' },
    h('header', { class: 'toolbar' }, h('div', { class: 'tb-titles' }, h('h1', { class: 'tb-title' }, t('account.title')))),
    h('div', { class: 'settings-scroll' }, body));
  let destroyed = false;

  function render(me) {
    const name = me.displayName || me.email || t('account.account_fallback');
    const account = h('div', { class: 'card' }, h('div', { class: 'acct' },
      h('div', { class: 'avatar big' }, name.trim().charAt(0).toUpperCase()),
      h('div', { class: 'acct-text' }, h('div', { class: 'acct-name' }, name), h('div', { class: 'acct-mail' }, me.email || ''),
        h('div', { class: 'acct-badges' }, me.isAdmin ? h('span', { class: 'badge' }, t('account.admin')) : null)),
      h('button', { type: 'button', class: 'btn btn-tonal', onclick: () => ctx.logout() }, icon('logout'), h('span', null, t('account.sign_out')))));

    const options = startPageOptions(me);
    let startCard;
    if (me.userMayChooseStartPage) {
      const select = h('select', { class: 'field-input', id: 'own-start', 'aria-label': t('account.start_page') },
        options.map((o) => h('option', { value: o.value, selected: o.value === (me.ownStartPage && options.some((x) => x.value === me.ownStartPage) ? me.ownStartPage : '') }, o.label)));
      select.addEventListener('change', async () => {
        select.disabled = true;
        try {
          const res = await api('/me', { method: 'PATCH', json: { startPage: select.value || null }, retries: 0 });
          session.setUser({ ...session.user, ...res });
          ctx.refreshMe?.();
          toast(t('account.start_page_saved'));
          render(res);
        } catch (e) {
          toast(e instanceof ApiError && e.extra?.fields?.startPage ? e.extra.fields.startPage : (e?.message || t('account.save_failed')), { error: true });
          select.disabled = false;
        }
      });
      const gone = me.ownStartPage && !options.some((o) => o.value === me.ownStartPage);
      startCard = h('div', { class: 'card' }, h('h2', { class: 'card-title' }, t('account.start_page')),
        h('p', { class: 'card-note flush' }, t('account.start_page_note')),
        h('div', { class: 'setting-row' }, select),
        gone ? h('p', { class: 'field-hint' }, t('account.start_page_gone', { area: AREAS.find((a) => a.id === me.ownStartPage)?.label || me.ownStartPage })) : null);
    } else {
      const cur = AREAS.find((a) => a.id === me.startPage);
      startCard = h('div', { class: 'card' }, h('h2', { class: 'card-title' }, t('account.start_page')),
        h('p', { class: 'card-note flush' }, t('account.start_page_fixed', { area: cur ? cur.label : t('account.first_active_area') })));
    }
    // Limits (nur gesetzte) mit Nutzung und Mitgliedschaften in Organisationen
    const limits = accountLimits(me);
    const limitCard = limits.length ? h('div', { class: 'card' }, h('h2', { class: 'card-title' }, t('account.limits')),
      h('p', { class: 'card-note flush' }, t('account.limits_note')),
      ...limits.map((l) => usageRow(l.label, l.unit, l.limit, ['retentionDays', 'uploadKbps'].includes(l.key) ? null : l.used))) : null;
    const orgCard = Array.isArray(me.orgs) && me.orgs.length ? h('div', { class: 'card' }, h('h2', { class: 'card-title' }, t('account.orgs')),
      h('ul', { class: 'org-role-help' }, me.orgs.map((o) => h('li', null, h('strong', null, o.name), `: ${ORG_ROLES[o.role]?.label || o.role}`)))) : null;
    const langSelect = h('select', { class: 'field-input', id: 'own-locale', 'aria-label': t('lang.label') },
      h('option', { value: '', selected: !me.locale }, t('account.language_default', { lang: t('lang.name', undefined, me.defaultLocale || 'en') })),
      LOCALES.map((l) => h('option', { value: l, selected: me.locale === l }, t('lang.name', undefined, l))));
    langSelect.addEventListener('change', async () => {
      langSelect.disabled = true;
      try {
        const res = await api('/me', { method: 'PATCH', json: { locale: langSelect.value || null }, retries: 0 });
        session.setUser({ ...session.user, ...res });
        ctx.refreshMe?.();
        render(res);
        toast(t('account.language_saved'));
      } catch (e) {
        toast(e?.message || t('account.save_failed'), { error: true });
        langSelect.disabled = false;
      }
    });
    const langCard = h('div', { class: 'card' }, h('h2', { class: 'card-title' }, t('lang.label')),
      h('p', { class: 'card-note flush' }, t('account.language_hint')), h('div', { class: 'setting-row' }, langSelect));
    replaceChildren(body, account, langCard, startCard, limitCard, orgCard);
  }

  async function load() {
    render({ ...session.user });
    try {
      const me = await api('/me');
      session.setUser(me);
      if (!destroyed) render(me);
    } catch {
      /* gespeicherter Stand bleibt stehen */
    }
  }
  load();
  return { el, destroy() { destroyed = true; } };
}
