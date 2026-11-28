// Offene Einladungen zu geteilten Ordnern (GET /invitations): Zähler für die Seitenleiste und
// das Banner in „Dateien“. Wird beim Start, alle paar Minuten und nach Annehmen/Ablehnen aktualisiert.

import { listInvitations } from './filesapi.js';

const REFRESH_MS = 120_000;

export class Invitations extends EventTarget {
  constructor() {
    super();
    this.items = [];
    this.timer = null;
  }

  get count() {
    return this.items.length;
  }

  async refresh() {
    try {
      const res = await listInvitations();
      this.items = Array.isArray(res?.invitations) ? res.invitations : [];
    } catch {
      return; // Zähler bleibt stehen; Fehler zeigt die Liste selbst
    }
    this.dispatchEvent(new Event('change'));
  }

  start() {
    this.refresh();
    this.timer = setInterval(() => {
      if (!document.hidden) this.refresh();
    }, REFRESH_MS);
  }

  stop() {
    clearInterval(this.timer);
    this.timer = null;
  }

  /** Nach Annehmen/Ablehnen lokal sofort entfernen, dann nachladen. */
  drop(id) {
    this.items = this.items.filter((i) => i.id !== id);
    this.dispatchEvent(new Event('change'));
    this.refresh();
  }
}
