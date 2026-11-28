// Regelmäßig nachladen, solange eine Ansicht sichtbar ist (Geräte-Status alle 10 s).
// Läuft nicht, wenn der Tab im Hintergrund ist; überlappt nie mit sich selbst.

/**
 * @param {() => Promise<any>} fn Aktualisierung
 * @param {number} ms Abstand
 * @returns {() => void} Stopp
 */
export function poll(fn, ms) {
  let stopped = false;
  let running = false;
  const tick = async () => {
    if (stopped || running || document.hidden) return;
    running = true;
    try {
      await fn();
    } catch {
      /* nächster Versuch beim nächsten Takt */
    } finally {
      running = false;
    }
  };
  const timer = setInterval(tick, ms);
  const onVisible = () => { if (!document.hidden) tick(); };
  document.addEventListener('visibilitychange', onVisible);
  return () => {
    stopped = true;
    clearInterval(timer);
    document.removeEventListener('visibilitychange', onVisible);
  };
}
