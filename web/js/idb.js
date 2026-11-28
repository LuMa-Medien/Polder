// Minimale IndexedDB-Hülle für den lokalen Index (nur bei „Angemeldet bleiben“).
// Die schlanken Einträge liegen in Blöcken zu je ~1000 (ein Datensatz je Block): 100.000 Einzel-
// Datensätze zu schreiben dauert in Chrome ~20 s, 100 Blöcke weniger als 2 s.

const DB_NAME = 'polder-web';
const DB_VERSION = 2;

function promisify(req) {
  return new Promise((resolve, reject) => {
    req.onsuccess = () => resolve(req.result);
    req.onerror = () => reject(req.error);
  });
}

export async function openDb() {
  if (!('indexedDB' in self)) return null;
  const req = indexedDB.open(DB_NAME, DB_VERSION);
  req.onupgradeneeded = () => {
    const db = req.result;
    if (!db.objectStoreNames.contains('meta')) db.createObjectStore('meta');
    if (db.objectStoreNames.contains('media')) db.deleteObjectStore('media');
    if (!db.objectStoreNames.contains('chunks')) db.createObjectStore('chunks');
  };
  try {
    return await promisify(req);
  } catch {
    return null; // z. B. privates Fenster ohne IndexedDB
  }
}

function done(tx) {
  return new Promise((resolve, reject) => {
    tx.oncomplete = () => resolve();
    tx.onerror = () => reject(tx.error);
    tx.onabort = () => reject(tx.error);
  });
}

export async function getMeta(db, key) {
  return promisify(db.transaction('meta').objectStore('meta').get(key));
}

export async function putMeta(db, key, value) {
  const tx = db.transaction('meta', 'readwrite');
  tx.objectStore('meta').put(value, key);
  return done(tx);
}

/** @returns {Promise<{key:number, recs:object[]}[]>} */
export async function getAllChunks(db) {
  const tx = db.transaction('chunks');
  const st = tx.objectStore('chunks');
  const [keys, values] = await Promise.all([promisify(st.getAllKeys()), promisify(st.getAll())]);
  return keys.map((key, i) => ({ key, recs: values[i] }));
}

/** puts: Map Blocknummer → Einträge; deletes: Blocknummern. */
export async function writeChunks(db, puts, deletes, clearFirst = false) {
  const tx = db.transaction('chunks', 'readwrite');
  const st = tx.objectStore('chunks');
  if (clearFirst) st.clear();
  for (const [k, recs] of puts) st.put(recs, k);
  for (const k of deletes) st.delete(k);
  return done(tx);
}

export async function clearAll(db) {
  const tx = db.transaction(['meta', 'chunks'], 'readwrite');
  tx.objectStore('meta').clear();
  tx.objectStore('chunks').clear();
  return done(tx);
}

export function deleteDatabase() {
  try {
    indexedDB.deleteDatabase(DB_NAME);
  } catch {
    /* egal */
  }
}
