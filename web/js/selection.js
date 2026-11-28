// Mehrfachauswahl in Listen wie im Dateimanager – reine Logik (getestet).

/**
 * Neuer Auswahlzustand nach einem Klick.
 * - einfacher Klick: nur dieses Element
 * - Strg/Cmd (toggle): Element zur Auswahl hinzufügen bzw. entfernen
 * - Umschalt (shift): Bereich vom Ankerelement bis hierher (mit toggle: zur bisherigen Auswahl dazu)
 * @param {{selected: Set<string>, anchor: string|null}} state
 * @param {string[]} ids Reihenfolge der sichtbaren Elemente
 */
export function clickSelect(state, ids, id, { shift = false, toggle = false } = {}) {
  if (!ids.includes(id)) return { selected: new Set(state.selected), anchor: state.anchor };
  if (shift && state.anchor && ids.includes(state.anchor)) {
    const a = ids.indexOf(state.anchor);
    const b = ids.indexOf(id);
    const range = ids.slice(Math.min(a, b), Math.max(a, b) + 1);
    const selected = toggle ? new Set(state.selected) : new Set();
    for (const r of range) selected.add(r);
    return { selected, anchor: state.anchor };
  }
  if (toggle) {
    const selected = new Set(state.selected);
    if (selected.has(id)) selected.delete(id);
    else selected.add(id);
    return { selected, anchor: id };
  }
  return { selected: new Set([id]), anchor: id };
}

/** Auswahl auf die noch vorhandenen Elemente beschränken (nach dem Neuladen einer Liste). */
export function pruneSelection(selected, ids) {
  const keep = new Set(ids);
  return new Set([...selected].filter((id) => keep.has(id)));
}

/** Nächstes Element in Pfeilrichtung (delta ±1), begrenzt auf die Liste; ohne Fokus das erste. */
export function stepFocus(ids, currentId, delta) {
  if (!ids.length) return null;
  const i = ids.indexOf(currentId);
  if (i < 0) return delta > 0 ? ids[0] : ids[ids.length - 1];
  return ids[Math.max(0, Math.min(ids.length - 1, i + delta))];
}
