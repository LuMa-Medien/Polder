// Kopplungscode eines Geräts (docs/API.md „Kopplung“): 8 Zeichen, angezeigt als XXXX-XXXX.

export const PAIR_CODE_LENGTH = 8;

/** Nur Buchstaben und Ziffern, Großbuchstaben, höchstens 8 Zeichen („abcd 2345“ → „ABCD2345“). */
export function normalizePairCode(input) {
  return String(input ?? '')
    .toUpperCase()
    .replace(/[^A-Z0-9]/g, '')
    .slice(0, PAIR_CODE_LENGTH);
}

/** Anzeigeform beim Tippen: nach vier Zeichen kommt der Bindestrich („ABCD23“ → „ABCD-23“). */
export function formatPairCode(input) {
  const s = normalizePairCode(input);
  return s.length > 4 ? `${s.slice(0, 4)}-${s.slice(4)}` : s;
}

export function isCompletePairCode(input) {
  return normalizePairCode(input).length === PAIR_CODE_LENGTH;
}
