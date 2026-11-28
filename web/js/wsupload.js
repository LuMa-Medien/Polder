// Hochladen über einen Workspace-Link (ohne Konto). Dieselbe fortsetzbare Übertragung und Warteschlange
// wie „Dateien“ (Uploader.runUpload: SHA-256 im Worker, PATCH-Stücke mit Upload-Offset, Wiederaufnahme,
// complete) – nur gegen POST /public/workspace/uploads, mit dem Token im Header statt einer Anmeldung.
// Unterordner beim Hochladen eines Ordners gehen als `relativePath` mit; der Server legt sie an, ohne
// etwas über den Inhalt des Zielordners zu verraten. Ein Upload derselben Datei an dasselbe Ziel über
// denselben Link setzt fort – auch nach dem Neuladen der Seite, wenn man die Dateien erneut auswählt.

import { ApiError } from './api.js';
import { formatBytes } from './fmt.js';
import { t } from './i18n.js';
import { cleanName, nameError, safeMimeType } from './names.js';
import { Uploader } from './upload.js';
import { hashFile } from './uploadcore.js';
import { relativePathFor, summarizeQueue, tooLarge, uploadErrorText } from './workspaces.js';
import { isConsentRejected } from './wsconsent.js';

/** 429/507 können hier auch Tagesgrenze bzw. voller Speicher sein: nicht minutenlang wiederholen. */
const SHORT_RETRY = new Set(['rate_limited', 'insufficient_storage']);
const SHORT_ATTEMPTS = 4;

export class WorkspaceUploader extends Uploader {
  /**
   * @param {import('./wsclient.js').WorkspaceClient} client
   * `it.consent` (beim Hinzufügen festgehalten): { uploaderName, attribution?, usageRightsAccepted? } aus dem
   * Formular der Seite – gilt für alle Dateien einer Auswahl.
   * @param {{maxBytes?: number|null, uploaderName?: () => string, onChange?: () => void, onFinished?: (s: ReturnType<typeof summarizeQueue>) => void, onLocked?: () => void, onConsentRejected?: () => void}} o
   */
  constructor(client, o = {}) {
    super({});
    this.client = client;
    this.opts = o;
    this.maxBytes = o.maxBytes ?? null;
    this.el.classList.add('ws-uploads');
    this.el.setAttribute('aria-label', t('files.wsup.queue'));
    this.input.removeAttribute('accept'); // alle Dateitypen
  }

  precheck(file, dir) {
    const err = nameError(cleanName(file.name));
    if (err) return err;
    const rel = relativePathFor(dir);
    if (rel.error) return rel.error;
    if (tooLarge(file.size, this.maxBytes)) return t('files.wsup.too_big', { size: formatBytes(this.maxBytes) });
    return null;
  }

  uploadEndpoint() {
    return this.client.uploadEndpoint();
  }

  isRetriable(e, attempt) {
    if (e instanceof ApiError && SHORT_RETRY.has(e.code)) return attempt < SHORT_ATTEMPTS;
    return super.isRetriable(e, attempt);
  }

  set(it, state, message = '', progress = null) {
    super.set(it, state, message, progress);
    this.opts.onChange?.();
  }

  async process(it) {
    const { file } = it;
    const signal = it.ctrl.signal;
    const name = cleanName(file.name);
    const rel = relativePathFor(it.dir);
    const sha = await hashFile(file, (p) => {
      if (it.state === 'hashing') this.set(it, 'hashing', t('files.up.hashing', { pct: Math.round(p * 100) }), 0);
    });
    if (signal.aborted) throw new DOMException(t('files.up.aborted'), 'AbortError');
    const modified = Number.isFinite(file.lastModified) && file.lastModified > 0 ? file.lastModified : Date.now();
    const consent = it.consent || null;
    const uploaderName = consent ? consent.uploaderName || '' : (this.opts.uploaderName?.() || '').trim();
    const body = {
      name,
      relativePath: rel.path,
      size: file.size,
      sha256: sha,
      modifiedAt: new Date(modified).toISOString(),
      ...(safeMimeType(file.type) ? { mimeType: safeMimeType(file.type) } : {}),
      uploaderName: uploaderName || null,
      ...(consent && 'attribution' in consent ? { attribution: consent.attribution } : {}),
      ...(consent && 'usageRightsAccepted' in consent ? { usageRightsAccepted: consent.usageRightsAccepted } : {}),
    };
    let out;
    try {
      out = await this.runUpload(it, () => this.client.startUpload(body, signal));
    } catch (e) {
      if (e?.name === 'AbortError' || signal.aborted) throw e;
      if (e instanceof ApiError && e.status === 401) {
        it.locked = true; // nach erneuter Passworteingabe automatisch neu versuchen
        this.client.clearSession();
        this.opts.onLocked?.();
      }
      if (isConsentRejected(e)) {
        // Text zum Nutzungsrecht geändert: nach erneuter Bestätigung automatisch neu versuchen
        it.consentRejected = true;
        this.opts.onConsentRejected?.();
        throw new Error(t('files.wsup.consent_changed'));
      }
      throw new Error(uploadErrorText(e, this.maxBytes));
    }
    // complete liefert nur den tatsächlichen Namen („Foto (2).jpg“, falls es den Namen schon gab)
    const finalName = typeof out.done?.name === 'string' && out.done.name ? out.done.name : name;
    it.finalName = finalName;
    const renamed = finalName !== name;
    const msg = rel.path
      ? t(renamed ? 'files.wsup.done_as_in' : 'files.wsup.done_in', { name: finalName, path: rel.path })
      : t(renamed ? 'files.wsup.done_as' : 'files.wsup.done', { name: finalName });
    this.set(it, 'done', msg, 1);
  }

  finished() {
    this.opts.onFinished?.(summarizeQueue(this.items));
  }
}
