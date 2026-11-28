// Web Worker: SHA-256 einer Datei, ohne die Oberfläche zu blockieren.
// Bis 256 MiB mit WebCrypto in einem Stück (schnell), darüber stückweise (sha256.js).

import { Sha256, bytesToHex } from './sha256.js';

const WHOLE_MAX = 256 * 1024 * 1024;
const SLICE = 8 * 1024 * 1024;
const cancelled = new Set();

self.onmessage = async (e) => {
  const { type, id, file } = e.data || {};
  if (type === 'cancel') {
    cancelled.add(id);
    return;
  }
  if (type !== 'hash') return;
  try {
    let hex;
    if (file.size <= WHOLE_MAX && self.crypto?.subtle) {
      const buf = await file.arrayBuffer();
      hex = bytesToHex(await self.crypto.subtle.digest('SHA-256', buf));
    } else {
      const h = new Sha256();
      for (let pos = 0; pos < file.size; pos += SLICE) {
        if (cancelled.has(id)) throw new Error('abgebrochen');
        const chunk = new Uint8Array(await file.slice(pos, pos + SLICE).arrayBuffer());
        h.update(chunk);
        self.postMessage({ type: 'progress', id, done: Math.min(file.size, pos + SLICE), total: file.size });
      }
      hex = h.hex();
    }
    self.postMessage({ type: 'done', id, hex });
  } catch (err) {
    self.postMessage({ type: 'error', id, message: String(err?.message || err) });
  } finally {
    cancelled.delete(id);
  }
};
