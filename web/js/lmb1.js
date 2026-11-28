// LMB1 – Paket-Download der Vorschauen (docs/FORMATE.md):
//   "LMB1" ‖ wiederholt { Medien-ID (16 Byte, UUID binär) ‖ Variante (u8: 0 thumb, 1 large) ‖ u32 BE Länge ‖ Bilddaten }
// Der Parser arbeitet stromweise: Einträge stehen bereit, sobald ihre Bytes angekommen sind.

const MAGIC = [0x4c, 0x4d, 0x42, 0x31]; // "LMB1"
const HEAD = 21;
const MAX_ENTRY = 64 * 1024 * 1024;

export const VARIANTS = ['thumb', 'large'];

export function uuidFromBytes(b, o = 0) {
  let h = '';
  for (let i = 0; i < 16; i++) {
    h += b[o + i].toString(16).padStart(2, '0');
    if (i === 3 || i === 5 || i === 7 || i === 9) h += '-';
  }
  return h;
}

/** Bildtyp anhand der Magic-Bytes (für Blob-Typen; Vorschauen sind WebP oder JPEG). */
export function sniffImageType(b) {
  if (b.length >= 12 && b[0] === 0x52 && b[1] === 0x49 && b[2] === 0x46 && b[3] === 0x46 && b[8] === 0x57 && b[9] === 0x45 && b[10] === 0x42 && b[11] === 0x50) return 'image/webp';
  if (b.length >= 3 && b[0] === 0xff && b[1] === 0xd8 && b[2] === 0xff) return 'image/jpeg';
  if (b.length >= 4 && b[0] === 0x89 && b[1] === 0x50 && b[2] === 0x4e && b[3] === 0x47) return 'image/png';
  if (b.length >= 4 && b[0] === 0x47 && b[1] === 0x49 && b[2] === 0x46 && b[3] === 0x38) return 'image/gif';
  if (b.length >= 12 && b[4] === 0x66 && b[5] === 0x74 && b[6] === 0x79 && b[7] === 0x70 && b[8] === 0x61 && b[9] === 0x76 && b[10] === 0x69) return 'image/avif';
  return 'application/octet-stream';
}

export class Lmb1Parser {
  constructor() {
    this.chunks = [];
    this.first = 0; // Index des ersten Chunks mit ungelesenen Bytes
    this.offset = 0; // Leseposition im ersten Chunk
    this.avail = 0;
    this.state = 'magic';
    this.need = 4;
    this.entry = null;
    this.count = 0;
  }

  /**
   * Nimmt das nächste Stück des Stroms auf und liefert alle damit vollständigen Einträge.
   * @param {Uint8Array} chunk
   * @returns {{id: string, variant: string, data: Uint8Array}[]}
   */
  push(chunk) {
    if (chunk.length > 0) {
      this.chunks.push(chunk);
      this.avail += chunk.length;
    }
    const out = [];
    while (this.avail >= this.need) {
      const bytes = this.take(this.need);
      if (this.state === 'magic') {
        for (let i = 0; i < 4; i++) {
          if (bytes[i] !== MAGIC[i]) throw new Error('Not an LMB1 package');
        }
        this.state = 'head';
        this.need = HEAD;
      } else if (this.state === 'head') {
        const len = ((bytes[17] << 24) >>> 0) + (bytes[18] << 16) + (bytes[19] << 8) + bytes[20];
        if (len > MAX_ENTRY) throw new Error('LMB1 entry too large');
        this.entry = { id: uuidFromBytes(bytes, 0), variant: VARIANTS[bytes[16]] ?? String(bytes[16]) };
        if (len === 0) {
          out.push({ ...this.entry, data: new Uint8Array(0) });
          this.count++;
        } else {
          this.state = 'data';
          this.need = len;
        }
      } else {
        out.push({ ...this.entry, data: bytes });
        this.count++;
        this.state = 'head';
        this.need = HEAD;
      }
    }
    // Verbrauchte Chunks freigeben
    if (this.first > 64) {
      this.chunks = this.chunks.slice(this.first);
      this.first = 0;
    }
    return out;
  }

  /** Prüft, dass der Strom an einer Eintragsgrenze endet. */
  end() {
    if (this.state === 'magic') throw new Error('Empty LMB1 package');
    if (this.state !== 'head' || this.avail !== 0) throw new Error('LMB1 package incomplete');
  }

  take(n) {
    const c = this.chunks[this.first];
    let out;
    if (c.length - this.offset >= n) {
      out = c.subarray(this.offset, this.offset + n);
      this.offset += n;
    } else {
      out = new Uint8Array(n);
      let filled = 0;
      while (filled < n) {
        const cur = this.chunks[this.first];
        const part = Math.min(n - filled, cur.length - this.offset);
        out.set(cur.subarray(this.offset, this.offset + part), filled);
        filled += part;
        this.offset += part;
        if (this.offset === cur.length) {
          this.chunks[this.first] = null;
          this.first++;
          this.offset = 0;
        }
      }
    }
    if (this.first < this.chunks.length && this.offset === this.chunks[this.first].length) {
      this.chunks[this.first] = null;
      this.first++;
      this.offset = 0;
    }
    this.avail -= n;
    return out;
  }
}
