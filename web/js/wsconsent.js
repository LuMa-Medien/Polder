// Urhebernennung und Nutzungsrechte bei Workspace-Link-Uploads (docs/API.md „Urhebernennung und
// Nutzungsrechte bei Link-Uploads“) – reine Logik ohne DOM: Vorgabetext, Prüfung der Benutzernamen,
// Zustand des Formulars auf der öffentlichen Seite, Einstellungen im Link-Dialog, Anzeige in Verwaltung,
// Aktivität und Datei-Details. Alle Angaben kommen von Fremden: nur als Text einsetzen, Profil-Links
// nur aus geprüften Benutzernamen bauen.

import { ApiError } from './api.js';
import { dateTime, parseIso } from './dates.js';
import { number, quote, t } from './i18n.js';

export const USAGE_TEXT_MIN = 20;
export const USAGE_TEXT_MAX = 4000;
/** Freitext für eine weitere Plattform (ohne Profil-Link). */
export const OTHER_MAX = 50;
export const MAX_UPLOADER_NAME = 100;
export const INSTAGRAM_RE = /^[A-Za-z0-9._]{1,30}$/;
export const TIKTOK_RE = /^[A-Za-z0-9._]{2,24}$/;

// eslint-disable-next-line no-control-regex
const CONTROL = /[\u0000-\u001f\u007f-\u009f]/;
// eslint-disable-next-line no-control-regex
const CONTROL_EXCEPT_NL_TAB = /[\u0000-\u0008\u000b-\u001f\u007f-\u009f]/;
const HTML = /<\s*\/?\s*[A-Za-z!?]/;
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

const chars = (s) => [...s].length;

/** Vorgabetext für „Nutzungsrecht einholen“ (der Eigentümer kann ihn ändern). */
export function defaultUsageText(ownerName) {
  const owner = String(ownerName ?? '').trim() || t('files.consent.default_owner');
  return t('files.consent.default_text', { owner });
}

/** Text so, wie ihn der Server speichert (LF, ohne Leerraum am Rand). */
export function normalizeUsageText(text) {
  return String(text ?? '').replace(/\r\n?/g, '\n').normalize('NFC').trim();
}

/** Fehlermeldung zum Nutzungsrechtstext oder null. */
export function usageTextError(text) {
  const s = normalizeUsageText(text);
  if (!s) return t('files.consent.text_required');
  const n = chars(s);
  if (n < USAGE_TEXT_MIN) return t('files.consent.min_chars', { n: USAGE_TEXT_MIN });
  if (n > USAGE_TEXT_MAX) return t('files.consent.max_chars', { n: number(USAGE_TEXT_MAX) });
  if (CONTROL_EXCEPT_NL_TAB.test(s)) return t('files.consent.no_control_nl');
  if (HTML.test(s)) return t('files.consent.plain_text');
  return null;
}

// --- Benutzernamen ------------------------------------------------------------------------

/** Leerraum am Rand und ein führendes „@“ entfernen (wie der Server). */
export function cleanHandle(value) {
  let s = String(value ?? '').trim();
  if (s.startsWith('@')) s = s.slice(1).trim();
  return s;
}

/** Fehlermeldung zu einem Benutzernamen ('instagram' | 'tiktok' | 'other') oder null (leer ist erlaubt). */
export function handleError(kind, value) {
  const s = cleanHandle(value);
  if (!s) return null;
  if (kind === 'instagram') return INSTAGRAM_RE.test(s) ? null : t('files.consent.ig_invalid');
  if (kind === 'tiktok') return TIKTOK_RE.test(s) ? null : t('files.consent.tt_invalid');
  if (CONTROL.test(s)) return t('files.consent.no_control');
  if (chars(s) > OTHER_MAX) return t('files.consent.max_chars', { n: OTHER_MAX });
  return null;
}

// --- Öffentliche Seite --------------------------------------------------------------------

/** Was die Upload-Seite abfragen muss: aus GET /public/workspace. */
export function consentRequirements(info) {
  const text = info?.usageRights?.enabled && typeof info.usageRights.text === 'string' ? info.usageRights.text : null;
  const textId = text && typeof info.usageRights.textId === 'string' ? info.usageRights.textId : null;
  return { attribution: !!info?.attributionEnabled, usage: !!(text && textId), text: textId ? text : null, textId };
}

/**
 * Zustand des Formulars über dem Ablagebereich. Die Angaben gelten für alle Dateien der Auswahl.
 * @param {{name?: string, credit?: boolean, instagram?: string, tiktok?: string, other?: string, accepted?: boolean}} f
 * @param {ReturnType<typeof consentRequirements>} req
 * @returns {{errors: Record<string, string>, ready: boolean, blocked: string|null,
 *            payload: {uploaderName: string|null, attribution?: object|null, usageRightsAccepted?: string|null}|null}}
 */
export function consentFormState(f, req) {
  const errors = {};
  const name = String(f?.name ?? '').trim();
  if (CONTROL.test(name)) errors.name = t('files.consent.name_control');
  else if (chars(name) > MAX_UPLOADER_NAME) errors.name = t('files.consent.max_chars', { n: MAX_UPLOADER_NAME });
  const payload = { uploaderName: name || null };
  if (req?.attribution) {
    const handles = {};
    for (const kind of ['instagram', 'tiktok', 'other']) {
      const err = handleError(kind, f?.[kind]);
      if (err) errors[kind] = err;
      handles[kind] = cleanHandle(f?.[kind]) || null;
    }
    const credit = !!f?.credit;
    if (credit && !name && !handles.instagram && !handles.tiktok && !handles.other && !errors.instagram && !errors.tiktok && !errors.other) {
      errors.credit = t('files.consent.credit_needs_who');
    }
    const any = handles.instagram || handles.tiktok || handles.other;
    payload.attribution = credit || any ? { creditRequired: credit, ...handles } : null;
  }
  let blocked = null;
  if (req?.usage) {
    if (f?.accepted) payload.usageRightsAccepted = req.textId;
    else blocked = t('files.consent.read_first');
  }
  const valid = !Object.keys(errors).length;
  if (!blocked && !valid) blocked = t('files.consent.check_fields');
  return { errors, ready: valid && !blocked, blocked, payload: valid && !blocked ? payload : null };
}

/** 422 wegen geänderten (oder fehlenden) Nutzungsrechtstexts: Seite muss neu bestätigen lassen. */
export function isConsentRejected(e) {
  return e instanceof ApiError && e.status === 422 && !!e.extra?.fields?.usageRightsAccepted;
}

/**
 * Text in Absätze und Zeilen zerlegen (zum Einsetzen als Textknoten mit <br>, nie als HTML).
 * @returns {string[][]} Absätze → Zeilen
 */
export function textParagraphs(text) {
  const s = normalizeUsageText(text);
  if (!s) return [];
  return s.split(/\n\s*\n/).map((p) => p.split('\n').map((l) => l.trimEnd())).filter((p) => p.some((l) => l));
}

// --- Verwaltung ---------------------------------------------------------------------------

/**
 * Felder „Urhebernennung abfragen“ / „Nutzungsrecht einholen“ im Link-Dialog prüfen.
 * Beim Bearbeiten gehen nur Änderungen mit.
 * @param {{attribution: boolean, usage: boolean, text: string}} f
 * @param {object|null} link bisheriger WorkspaceLink
 * @returns {{errors: {usageText?: string}, payload: object}}
 */
export function linkConsentPayload(f, link = null) {
  const errors = {};
  const payload = {};
  const attribution = !!f?.attribution;
  if (!link || attribution !== !!link.attributionEnabled) payload.attributionEnabled = attribution;
  const usage = !!f?.usage;
  const text = normalizeUsageText(f?.text);
  const before = link?.usageRights || { enabled: false, text: null };
  if (usage) {
    const err = usageTextError(text);
    if (err) errors.usageText = err;
  }
  const rights = {};
  if (!link || usage !== !!before.enabled) rights.enabled = usage;
  // Text nur mitschicken, wenn eingeschaltet und geändert (ausgeschaltet bleibt der alte Text gespeichert)
  if (usage && !errors.usageText && text !== normalizeUsageText(before.text)) rights.text = text;
  if (Object.keys(rights).length) payload.usageRights = rights;
  return { errors, payload };
}

/** Kurzhinweis für die Link-Karte, z. B. „Urhebernennung wird abgefragt · Nutzungsrecht wird eingeholt“; '' wenn aus. */
export function consentSummary(link) {
  if (!link?.canUpload) return '';
  return [
    link.attributionEnabled ? t('files.consent.sum_attribution') : null,
    link.usageRights?.enabled ? t('files.consent.sum_usage') : null,
  ].filter(Boolean).join(' · ');
}

/** Adresse der CSV aller Link-Uploads (Pfad ohne „/api/v1“) oder null bei ungültiger ID. */
export function workspaceCsvPath(workspaceId) {
  return UUID.test(String(workspaceId ?? '')) ? `/workspaces/${String(workspaceId).toLowerCase()}/uploads.csv` : null;
}

/** Dateiname für die CSV-Datei. */
export function workspaceCsvName(name) {
  const clean = String(name ?? '').replace(/[/\\:*?"<>|\u0000-\u001f]+/g, '-').trim() || t('files.consent.csv_default'); // eslint-disable-line no-control-regex
  return t('files.consent.csv_name', { name: clean });
}

// --- Anzeige ------------------------------------------------------------------------------

/**
 * Benutzernamen zum Anzeigen: Instagram/TikTok mit Profil-Link (nur, wenn der Name gültig ist), weitere Plattform nur Text.
 * Profil-Links wie in der App: `https://www.instagram.com/<name>/`, `https://www.tiktok.com/@<name>`.
 * @returns {{kind: string, label: string, text: string, href: string|null}[]}
 */
export function socialLinks(attribution) {
  const out = [];
  const ig = cleanHandle(attribution?.instagram);
  if (ig) out.push({ kind: 'instagram', label: 'Instagram', text: `@${ig}`, href: INSTAGRAM_RE.test(ig) ? `https://www.instagram.com/${ig}/` : null });
  const tt = cleanHandle(attribution?.tiktok);
  if (tt) out.push({ kind: 'tiktok', label: 'TikTok', text: `@${tt}`, href: TIKTOK_RE.test(tt) ? `https://www.tiktok.com/@${tt}` : null });
  const bm = String(attribution?.other ?? '').trim();
  if (bm) out.push({ kind: 'other', label: t('files.consent.other_platform'), text: bm, href: null });
  return out;
}

/** Eine Zeile zur Urhebernennung: „Urhebernennung gewünscht: Max · Instagram @max“ bzw. ''. */
export function creditLine(attribution, uploaderName = null) {
  const name = String(uploaderName ?? '').trim();
  const handles = socialLinks(attribution).map((s) => `${s.label} ${s.text}`);
  const who = [name || null, ...handles].filter(Boolean).join(' · ');
  if (attribution?.creditRequired) return who ? t('files.consent.credit_only', { who }) : t('files.consent.credit_only_plain');
  return who ? t('files.consent.from_who', { who }) : '';
}

/** Zusatz für einen Upload in der Aktivität („Urhebernennung: … · Nutzungsrecht bestätigt“) bzw. ''. */
export function activityConsent(item) {
  if (item?.action !== 'upload') return '';
  const parts = [];
  const handles = socialLinks(item.attribution).map((s) => `${s.label} ${s.text}`).join(', ');
  if (item.attribution?.creditRequired) parts.push(handles ? t('files.consent.act_credit', { handles }) : t('files.consent.act_credit_wanted'));
  else if (handles) parts.push(handles);
  if (item.usageRightsAccepted === true) parts.push(t('files.consent.act_usage'));
  return parts.join(' · ');
}

/**
 * Zeilen der Sektion „Über Workspace-Link hochgeladen“ in den Datei-Details.
 * @returns {{rows: {label: string, value: string}[], socials: ReturnType<typeof socialLinks>, credit: boolean,
 *            accepted: boolean, textId: string|null}|null}
 */
export function workspaceUploadInfo(wu) {
  if (!wu || typeof wu !== 'object') return null;
  const when = parseIso(wu.at);
  const rows = [
    { label: t('files.consent.row_uploaded'), value: when === null ? '–' : dateTime(when) },
    { label: t('files.consent.row_link'), value: wu.linkLabel ? quote(wu.linkLabel) : '–' },
    { label: t('files.consent.row_name'), value: String(wu.uploaderName ?? '').trim() || t('files.consent.not_given') },
  ];
  const credit = !!wu.attribution?.creditRequired;
  rows.push({ label: t('files.consent.row_credit'), value: credit ? t('files.consent.credit_yes') : t('files.consent.credit_no') });
  const accepted = !!wu.usageRights?.accepted;
  rows.push({ label: t('files.consent.row_usage'), value: accepted ? t('files.consent.usage_yes') : t('files.consent.usage_no') });
  return { rows, socials: socialLinks(wu.attribution), credit, accepted, textId: accepted ? wu.usageRights?.textId || null : null };
}

// --- Kennzeichnung in Listen und Einzelansicht --------------------------------------------

// eslint-disable-next-line no-control-regex
const CONTROL_ALL = /[\u0000-\u001f\u007f-\u009f]/g;

/**
 * Angaben zur Urhebernennung einer Datei: angemeldet aus `workspaceUpload` (attribution + uploaderName), auf der
 * Ansehen-Link-Seite aus `attribution` (enthält uploaderName). null = nichts anzuzeigen (Ordner, keine Angaben).
 * @returns {{required: boolean, name: string|null, socials: ReturnType<typeof socialLinks>}|null}
 */
export function nodeCredit(node) {
  if (!node || typeof node !== 'object' || node.kind === 'folder') return null;
  const wu = node.workspaceUpload && typeof node.workspaceUpload === 'object' ? node.workspaceUpload : null;
  const raw = wu ? wu.attribution : node.attribution;
  const attribution = raw && typeof raw === 'object' ? raw : null;
  const name = String((wu ? wu.uploaderName : attribution?.uploaderName) ?? '').replace(CONTROL_ALL, '').trim() || null;
  const socials = socialLinks(attribution);
  const required = attribution?.creditRequired === true;
  if (!required && !name && !socials.length) return null;
  return { required, name, socials };
}

/** „Max · Instagram @max.mtb · TikTok @max“ (Name zuerst, dann die Benutzernamen) bzw. ''. */
function creditWho(credit) {
  return [credit.name, ...credit.socials.map((s) => `${s.label} ${s.text}`)].filter(Boolean).join(' · ');
}

/**
 * Kennzeichen für Liste und Raster. Pflicht: deutlich „Nennung: @max.mtb“ (erster Benutzername, sonst der Name);
 * nur Angaben: dezent „von Max“. `label` = vollständiger Text für Tooltip und Screenreader.
 * @param {ReturnType<typeof nodeCredit>} credit
 * @returns {{required: boolean, text: string, label: string}|null}
 */
export function creditMark(credit) {
  if (!credit) return null;
  const who = creditWho(credit);
  if (credit.required) {
    const primary = credit.socials[0]?.text || credit.name;
    return {
      required: true,
      text: primary ? t('files.consent.mark_credit', { who: primary }) : t('files.consent.mark_credit_req'),
      label: who ? t('files.consent.credit_only', { who }) : t('files.consent.credit_only_plain'),
    };
  }
  const primary = credit.name || credit.socials[0]?.text;
  return { required: false, text: t('files.consent.mark_by', { who: primary }), label: t('files.consent.from_who', { who }) };
}

/**
 * Text für „Credit kopieren“: „📷 @max.mtb (Instagram) · @max (TikTok) · Max (Weitere Plattform)“ – nur angegebene
 * Benutzernamen; ohne Benutzernamen der Name („📷 Max“), ohne alles ''.
 */
export function creditText(credit) {
  if (!credit) return '';
  const parts = credit.socials.map((s) => `${s.text} (${s.label})`);
  if (!parts.length && credit.name) parts.push(credit.name);
  return parts.length ? `📷 ${parts.join(' · ')}` : '';
}

/**
 * Inhalt der Leiste in der Einzelansicht: Überschrift und Teile (Name als Text, Benutzernamen mit geprüftem
 * Profil-Link bzw. ohne), dazu der Kopiertext.
 * @returns {{required: boolean, heading: string, parts: {label: string|null, text: string, href: string|null}[], copy: string}|null}
 */
export function creditBar(credit) {
  if (!credit) return null;
  const parts = [
    ...(credit.name ? [{ label: null, text: credit.name, href: null }] : []),
    ...credit.socials.map((s) => ({ label: s.label, text: s.text, href: s.href })),
  ];
  return {
    required: credit.required,
    heading: credit.required ? t('files.consent.heading_required') : t('files.consent.heading_by'),
    parts,
    copy: creditText(credit),
  };
}

/** Gibt es unter den Einträgen eine Datei mit Pflicht zur Urhebernennung? */
export function anyCreditRequired(items) {
  return Array.isArray(items) && items.some((n) => nodeCredit(n)?.required);
}

/** Filter „Nur mit Urhebernennung“: nur Dateien mit Pflicht (Ordner fallen weg), Reihenfolge bleibt. */
export function filterCreditRequired(items) {
  return Array.isArray(items) ? items.filter((n) => nodeCredit(n)?.required === true) : [];
}

/**
 * Zählzeile unter dem aktiven Filter, z. B. „3 Dateien mit Urhebernennung“; solange weitere Seiten fehlen, mit dem
 * ehrlichen Zusatz, dass nur die geladenen Einträge gefiltert sind.
 */
export function creditFilterSummary(count, more = false) {
  const n = Number(count) || 0;
  const head = t('files.consent.filter_count', { n });
  return more ? t('files.consent.filter_more', { head }) : head;
}
