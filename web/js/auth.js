// Anmeldung (E-Mail und Passwort, optional Google Identity Services) und Token-Speicher.
//
// Token-Speicherung (Abwägung, siehe docs/BETRIEB.md „Web-Oberfläche“):
// - „Angemeldet bleiben“ (Standard): localStorage – übersteht Neustarts, gilt für alle Tabs.
// - sonst sessionStorage – nur dieser Tab, weg beim Schließen; keine lokale Medienliste.
// Ein HttpOnly-Cookie würde das Token vor Skripten verbergen, verlangt aber CSRF-Schutz und eine
// Änderung am Server (Bearer-Vertrag aus docs/API.md). Stattdessen schützt eine strikte CSP
// (nur eigene Skripte + Google GIS, kein Inline-Code, kein eval) vor eingeschleustem Code.

import { api, ApiError } from './api.js';
import { WEB_VERSION } from './config.js';
import { h, icon } from './dom.js';
import { t, locale, chooseLocale, setAccountLocale, setInstanceDefault, LOCALES } from './i18n.js';

const TOKEN_KEY = 'polder.token';
const USER_KEY = 'polder.user';
const INSTALL_KEY = 'polder.installationId';
const REMEMBER_KEY = 'polder.remember';

function storage(kind) {
  try {
    const s = kind === 'local' ? window.localStorage : window.sessionStorage;
    s.getItem('x');
    return s;
  } catch {
    return null;
  }
}

export const session = {
  token: null,
  user: null,
  persistent: false,

  load() {
    for (const [kind, persistent] of [['local', true], ['session', false]]) {
      const s = storage(kind);
      const t = s?.getItem(TOKEN_KEY);
      if (t && /^lmc_[A-Za-z0-9_-]+$/.test(t)) {
        this.token = t;
        this.persistent = persistent;
        try {
          this.user = JSON.parse(s.getItem(USER_KEY) || 'null');
        } catch {
          this.user = null;
        }
        setAccountLocale(this.user?.locale);
        return true;
      }
    }
    return false;
  },

  save(token, user, persistent) {
    this.token = token;
    this.user = user;
    this.persistent = persistent;
    setAccountLocale(user?.locale);
    const s = storage(persistent ? 'local' : 'session');
    const other = storage(persistent ? 'session' : 'local');
    other?.removeItem(TOKEN_KEY);
    other?.removeItem(USER_KEY);
    s?.setItem(TOKEN_KEY, token);
    s?.setItem(USER_KEY, JSON.stringify(user));
  },

  setUser(user) {
    this.user = user;
    setAccountLocale(user?.locale);
    storage(this.persistent ? 'local' : 'session')?.setItem(USER_KEY, JSON.stringify(user));
  },

  clear() {
    this.token = null;
    this.user = null;
    for (const kind of ['local', 'session']) {
      storage(kind)?.removeItem(TOKEN_KEY);
      storage(kind)?.removeItem(USER_KEY);
    }
  },
};

/** Zufällige UUID je Browser (bleibt beim Abmelden erhalten, API.md: installationId). */
export function installationId() {
  const s = storage('local');
  let id = s?.getItem(INSTALL_KEY);
  if (!id || !/^[0-9a-f-]{36}$/.test(id)) {
    id = crypto.randomUUID();
    s?.setItem(INSTALL_KEY, id);
  }
  return id;
}

function browserInfo() {
  const ua = navigator.userAgent;
  const pick = (re) => ua.match(re)?.[1];
  let name = 'Browser';
  let version;
  if ((version = pick(/Edg\/(\d+)/))) name = 'Edge';
  else if ((version = pick(/OPR\/(\d+)/))) name = 'Opera';
  else if ((version = pick(/Firefox\/(\d+)/))) name = 'Firefox';
  else if ((version = pick(/SamsungBrowser\/(\d+)/))) name = 'Samsung Internet';
  else if ((version = pick(/Chrome\/(\d+)/))) name = 'Chrome';
  else if ((version = pick(/Version\/(\d+).*Safari/))) name = 'Safari';
  let os = 'unbekannt';
  if (/Windows/.test(ua)) os = 'Windows';
  else if (/Android/.test(ua)) os = 'Android';
  else if (/iPhone|iPad|iPod/.test(ua)) os = 'iOS';
  else if (/Mac OS X|Macintosh/.test(ua)) os = 'macOS';
  else if (/CrOS/.test(ua)) os = 'ChromeOS';
  else if (/Linux/.test(ua)) os = 'Linux';
  return { name, version, os };
}

export function deviceName() {
  const b = browserInfo();
  return `Browser (${b.name}, ${b.os})`;
}

function deviceModel() {
  const b = browserInfo();
  return b.version ? `${b.name} ${b.version}` : b.name;
}

let gisPromise = null;

function loadGis() {
  if (window.google?.accounts?.id) return Promise.resolve();
  gisPromise ??= new Promise((resolve, reject) => {
    const s = document.createElement('script');
    s.src = 'https://accounts.google.com/gsi/client';
    s.async = true;
    s.onload = () => resolve();
    s.onerror = () => {
      gisPromise = null;
      reject(new Error(t('login.google_load_failed')));
    };
    document.head.appendChild(s);
  });
  return gisPromise;
}

function rememberDefault() {
  try {
    return localStorage.getItem(REMEMBER_KEY) !== '0';
  } catch {
    return false;
  }
}

/** Anmeldewege und Instanzname vom Server (GET /auth/config, ohne Anmeldung). */
export async function loadAuthConfig() {
  try {
    const cfg = await api('/auth/config', { auth: false, retries: 1 });
    if (cfg?.locale) setInstanceDefault(cfg.locale);
    return cfg;
  } catch {
    return null;
  }
}

/** Beschriftung des ersten Felds der Anmeldung: mit LDAP auch Benutzername (getestet in tests/ldap.test.mjs). */
export function loginIdLabel(login) {
  return login?.ldap === true ? t('login.id_email_or_user') : t('login.id_email');
}

/**
 * Anmeldeseite: E-Mail und Passwort, „Mit Google anmelden“ nur, wenn der Server eine Client-ID hat
 * (config.login.google), „Konto anlegen“ je nach Einstellung der Instanz (config.login.registration).
 * onSuccess(user) nach erfolgreicher Anmeldung.
 * @param {HTMLElement} root
 * @param {{message?: string, config?: any, onSuccess: (user:any)=>void}} o
 */
export function renderLogin(root, o) {
  while (root.firstChild) root.firstChild.remove();
  root.className = 'login-root';
  const cfg = o.config || {};
  const instance = cfg.instanceName || 'Polder';
  const registration = cfg.login?.registration || 'approval';
  let registering = false;

  const remember = h('input', { type: 'checkbox', id: 'remember', checked: rememberDefault() });
  const status = h('div', { class: `login-status${o.message ? '' : ' hidden'}` }, o.message || '');
  // Mit LDAP gibt man auch den Benutzernamen ein: dann kein E-Mail-Feld (der Browser würde „alice“ beanstanden)
  const ldap = cfg.login?.ldap === true;
  const idLabel = loginIdLabel(cfg.login);
  const email = h('input', { type: ldap ? 'text' : 'email', class: 'field-input', autocomplete: 'username', required: true, spellcheck: 'false', autocapitalize: 'none', 'aria-label': idLabel, placeholder: idLabel });
  const password = h('input', { type: 'password', class: 'field-input', autocomplete: 'current-password', required: true, 'aria-label': t('login.password'), placeholder: t('login.password') });
  const nameInput = h('input', { type: 'text', class: 'field-input hidden', autocomplete: 'name', maxlength: '100', 'aria-label': t('login.name_optional'), placeholder: t('login.name_optional') });
  const submit = h('button', { type: 'submit', class: 'btn' }, t('login.submit'));
  const form = h('form', { class: 'login-form', novalidate: true }, nameInput, email, password, submit);
  const toggle = registration === 'closed' ? null : h('button', { type: 'button', class: 'btn btn-text', onclick: () => setRegistering(!registering) }, t('login.create_account'));
  const buttonHost = cfg.login?.google ? h('div', { class: 'gis-button' }, h('div', { class: 'spinner' })) : null;
  const card = h(
    'div',
    { class: 'login-card' },
    h('img', { class: 'login-logo', src: '/favicon.svg', alt: '' }),
    h('h1', null, instance),
    h('p', { class: 'login-sub' }, t('login.tagline')),
    form,
    toggle,
    buttonHost ? h('div', { class: 'login-or' }, t('login.or')) : null,
    buttonHost,
    h('label', { class: 'login-remember', for: 'remember' }, remember, h('span', null, t('login.remember')),
      h('span', { class: 'login-hint' }, t('login.remember_hint'))),
    status,
    languageSwitch(() => renderLogin(root, o)),
  );
  const pending = h('div', { class: 'login-card hidden' });
  root.append(card, pending);

  function setRegistering(on) {
    registering = on;
    nameInput.classList.toggle('hidden', !on);
    password.autocomplete = on ? 'new-password' : 'current-password';
    password.placeholder = on ? t('login.password_new') : t('login.password');
    // Registrieren geht nur mit E-Mail-Adresse; die Anmeldung auch mit Benutzernamen (LDAP)
    email.type = on || !ldap ? 'email' : 'text';
    const l = on ? t('login.id_email') : idLabel;
    email.placeholder = l;
    email.setAttribute('aria-label', l);
    submit.textContent = on ? t('login.create_account') : t('login.submit');
    if (toggle) toggle.textContent = on ? t('login.have_account') : t('login.create_account');
    showStatus(on && registration === 'approval' ? t('login.approval_note') : '', false);
  }

  const showStatus = (text, error = true) => {
    status.textContent = text;
    status.classList.toggle('hidden', !text);
    status.classList.toggle('error', error);
  };

  const showAccountState = (code) => {
    card.classList.add('hidden');
    pending.classList.remove('hidden');
    while (pending.firstChild) pending.firstChild.remove();
    const blocked = code === 'account_blocked';
    pending.append(
      icon(blocked ? 'lock' : 'hourglass', 'login-state-icon'),
      h('h1', null, blocked ? t('login.blocked_title') : t('login.pending_title')),
      h('p', { class: 'login-sub' }, blocked
        ? t('login.blocked_text')
        : t('login.pending_text')),
      h('button', { type: 'button', class: 'btn', onclick: () => { pending.classList.add('hidden'); card.classList.remove('hidden'); showStatus(''); } },
        blocked ? t('login.other_account') : t('login.to_login')),
    );
  };

  const persist = () => {
    try {
      localStorage.setItem(REMEMBER_KEY, remember.checked ? '1' : '0');
    } catch {
      /* egal */
    }
    return remember.checked;
  };

  const handleError = (e) => {
    if (e instanceof ApiError && (e.code === 'account_pending' || e.code === 'account_blocked')) {
      showStatus('');
      showAccountState(e.code);
    } else if (e instanceof ApiError && e.code === 'invalid_credentials') {
      showStatus(t(ldap ? 'login.err_credentials_user' : 'login.err_credentials_email'));
    } else if (e instanceof ApiError && e.code === 'ldap_unavailable') {
      showStatus(t('login.err_ldap_unavailable'));
    } else if (e instanceof ApiError && e.code === 'ldap_no_account') {
      showStatus(t('login.err_ldap_no_account'));
    } else if (e instanceof ApiError && e.code === 'ldap_no_email') {
      showStatus(t('login.err_ldap_no_email'));
    } else if (e instanceof ApiError && e.code === 'invalid_google_token') {
      showStatus(t('login.err_google'));
    } else if (e instanceof ApiError && e.code === 'registration_closed') {
      showStatus(t('login.err_registration_closed'));
    } else if (e instanceof ApiError && e.code === 'email_taken') {
      showStatus(t('login.err_email_taken'));
    } else if (e instanceof ApiError && e.status === 422 && e.extra?.fields) {
      showStatus(Object.values(e.extra.fields).join(' · '));
    } else if (e instanceof ApiError && e.code === 'rate_limited') {
      showStatus(t('login.err_rate_limited'));
    } else {
      showStatus(e?.message || t('login.err_failed'));
    }
  };

  const device = () => ({ deviceName: deviceName(), deviceModel: deviceModel(), appVersion: WEB_VERSION, installationId: installationId() });

  form.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    if (!email.value.trim() || !password.value) {
      showStatus(t(ldap && !registering ? 'login.enter_user_password' : 'login.enter_email_password'));
      return;
    }
    const persistent = persist();
    submit.disabled = true;
    showStatus(registering ? t('login.creating') : t('login.signing_in'), false);
    try {
      const res = registering
        ? await api('/auth/register', { method: 'POST', auth: false, retries: 0, json: { email: email.value.trim(), password: password.value, displayName: nameInput.value.trim() || undefined, ...device() } })
        : await api('/auth/password', { method: 'POST', auth: false, retries: 0, json: { email: email.value.trim(), password: password.value, ...device() } });
      session.save(res.token, res.user, persistent);
      showStatus('');
      o.onSuccess(res.user);
    } catch (e) {
      handleError(e);
    } finally {
      submit.disabled = false;
    }
  });

  const onCredential = async (resp) => {
    const persistent = persist();
    showStatus(t('login.signing_in'), false);
    try {
      const res = await api('/auth/google', { method: 'POST', auth: false, retries: 0, json: { idToken: resp.credential, ...device() } });
      session.save(res.token, res.user, persistent);
      showStatus('');
      o.onSuccess(res.user);
    } catch (e) {
      handleError(e);
    }
  };

  if (!buttonHost) return;
  loadGis()
    .then(() => {
      const dark = window.matchMedia('(prefers-color-scheme: dark)').matches;
      window.google.accounts.id.initialize({
        client_id: cfg.login.google.webClientId,
        callback: onCredential,
        auto_select: false,
        cancel_on_tap_outside: true,
        ux_mode: 'popup',
        use_fedcm_for_prompt: true,
        itp_support: true,
        context: 'signin',
      });
      while (buttonHost.firstChild) buttonHost.firstChild.remove();
      window.google.accounts.id.renderButton(buttonHost, {
        type: 'standard',
        theme: dark ? 'filled_black' : 'outline',
        size: 'large',
        text: 'signin_with',
        shape: 'pill',
        logo_alignment: 'left',
        locale: locale(),
        width: 280,
      });
    })
    .catch((e) => {
      while (buttonHost.firstChild) buttonHost.firstChild.remove();
      buttonHost.append(h('button', { type: 'button', class: 'btn btn-tonal', onclick: () => renderLogin(root, o) }, t('login.google_reload')));
      showStatus(t('login.google_blocked', { error: e.message }));
    });
}

/** Sprachwahl auf Anmeldeseite und Einrichtung: merkt sich die Wahl im Browser und baut die Seite neu auf. */
export function languageSwitch(rerender) {
  const select = h('select', { class: 'field-input lang-select', 'aria-label': t('lang.label'), title: t('lang.label') },
    LOCALES.map((l) => h('option', { value: l, selected: l === locale() }, t('lang.name', undefined, l))));
  select.addEventListener('change', () => {
    chooseLocale(select.value);
    rerender();
  });
  return h('div', { class: 'login-lang' }, select);
}

/** Nach dem Abmelden keine automatische Google-Auswahl. */
export function googleSignedOut() {
  try {
    window.google?.accounts?.id?.disableAutoSelect();
  } catch {
    /* egal */
  }
}
