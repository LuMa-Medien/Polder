# Polder – Dateiformate

Alle Zahlen Big Endian. AEAD = XChaCha20-Poly1305-IETF (libsodium), Tag 16 Byte, Nonce 24 Byte.
Implementierung: `server/src/Crypto/`.

## Schlüssel

- Hauptschlüssel (KEK): `KEY_DIR/kek-<version>`, Base64 von 32 Byte. Liegt nie auf der Storage Box; offline gesichert.
- Pro Datei ein zufälliger Datenschlüssel (DEK, 32 Byte), mit dem KEK verschlüsselt im Dateikopf.
  `verschlüsselter DEK` = Nonce (24) ‖ AEAD(KEK, Nonce, AD, DEK) = 72 Byte.

## LMC1 – Originale

| Offset | Länge | Inhalt |
|---|---|---|
| 0 | 4 | `LMC1` |
| 4 | 1 | Version = 1 |
| 5 | 1 | Flags = 0 |
| 6 | 2 | KEK-Version |
| 8 | 16 | Datei-ID (Blob-UUID, binär) |
| 24 | 4 | Chunkgröße (Standard 1 MiB) |
| 28 | 8 | Klartextgröße |
| 36 | 72 | verschlüsselter DEK, AD = Bytes 0..36 |
| 108 | 16 | Nonce-Präfix (zufällig) |
| 124 | 4 | Länge L des Metadaten-Chiffrats |
| 128 | L | Metadaten: AEAD(DEK, Präfix ‖ `FF×8`, AD = Bytes 0..6 ‖ 8..36 ‖ 108..128), Klartext JSON |
| 128+L | … | Chunks |

Chunk *i* (0-basiert, Anzahl n = max(1, ⌈Größe / Chunkgröße⌉)):
AEAD(DEK, Nonce = Präfix ‖ u64 *i*, AD = Datei-ID ‖ u64 *i* ‖ u8 (1 beim letzten Chunk, sonst 0)), Länge = Klartext + 16.

Eigenschaften: wahlfreier Zugriff (HTTP-Range), Schutz gegen Vertauschen/Abschneiden/Anhängen (Index + Letzter-Flag in AD, exakte Dateilänge geprüft), Schlüsselrotation tauscht nur Bytes 6..8 und 36..108 (Metadaten-AD enthält sie bewusst nicht).

Metadaten-JSON (Stand beim Speichern): `media_id`, `user` (`id`, `google_sub`, `email`), `sha256`, `mime`, `media_type`, `is_raw`, `size`, `taken_at`, `taken_at_offset_min`, `taken_at_source`, `latitude`, `longitude`, `description`, `is_favorite`, `archived_at`, `trashed_at`, `sources[]`. Dient der Wiederherstellung ohne Datenbank (`bin/polder recover:scan`). Die Felder `taken_at_source`, `is_favorite`, `archived_at`, `trashed_at` gibt es seit Review 2; fehlen sie (ältere Dateien), stellt `recover:scan` `taken_at_source = mediastore` ein (gilt als verlässlich, wird von `media.extract` nicht überschrieben). Spätere Änderungen (Favorit, Papierkorb) stehen nicht im Kopf.

### LMC1 Version 2 – geteilte Ablage (Direktmodus, sehr große Dateien)

Für Dateien, die im Direktmodus ohne Spool-Kopie gespeichert werden (`docs/KONZEPT.md` Abschnitt 15). Kopf wie oben, mit zwei Unterschieden:

| Offset | Länge | Inhalt |
|---|---|---|
| 4 | 1 | Version = **2** |
| 5 | 1 | Segment-Exponent *e* (0…10): Chunks je Segmentdatei = 2^*e* (Standard 6 = 64 MiB bei 1-MiB-Chunks) |

- Die **Kopfdatei** `<32 Hex>` endet nach den Metadaten (Länge genau 128 + L), sie enthält keine Chunks.
- Die Chunks liegen in **Segmentdateien** `<32 Hex>.s<k>` (*k* = 0, 1, …, dezimal ohne führende Nullen) im selben Verzeichnis: Segment *k* enthält die Chunks *k*·2^*e* … min(*n*, (*k*+1)·2^*e*) − 1 aneinandergereiht, je Chunk-Klartext + 16. Anzahl Segmente = ⌈*n* / 2^*e*⌉; jede Segmentlänge ist aus Klartextgröße, Chunkgröße und *e* genau bestimmt.
- Chunk-Verschlüsselung, Nonce (Präfix ‖ u64 *i*) und AD (Datei-ID ‖ u64 *i* ‖ Letzter-Flag) sind identisch mit Version 1; *i* ist der Index in der ganzen Datei. Damit fallen Vertauschen (auch von Segmenten), Abschneiden, Austausch zwischen Dateien und fehlende letzte Segmente auf; geprüft werden zusätzlich die exakte Länge jeder Segmentdatei, der Kopfdatei und dass es kein Segment `.s<Anzahl>` gibt (angehängt).
- Byte 5 gehört wie in Version 1 zur AD des DEK und der Metadaten. Schlüsselrotation ändert nur die Kopfdatei.
- Bis der Storage-Worker die Kopfdatei geschrieben und geprüft hat, steht der Kopf ohne Metadatenlänge (Bytes 0…124, DEK mit dem KEK verschlüsselt) in der Datenbank (`direct_uploads.head`, danach `blobs.lmc_head`); nach der Prüfung wird er dort gelöscht.
- Dateien der Version 1 werden unverändert gelesen; neue Dateien unter der Direktmodus-Schwelle werden weiterhin als Version 1 geschrieben.

## LMP1 – Vorschau-Pakete

| Offset | Länge | Inhalt |
|---|---|---|
| 0 | 4 | `LMP1` |
| 4 | 1 | Version = 1 |
| 5 | 1 | Flags = 0 |
| 6 | 2 | KEK-Version |
| 8 | 16 | Paket-ID |
| 24 | 72 | verschlüsselter DEK, AD = Bytes 0..24 |
| 96 | 16 | Nonce-Präfix |
| 112 | … | Einträge |

Eintrag *i*: u32 Länge ‖ AEAD(DEK, Präfix ‖ u64 *i*, AD = Paket-ID ‖ u64 *i*). Klartext = Medien-ID (16) ‖ Variante (u8: 0 thumb, 1 large) ‖ Bilddaten.
In der DB (`previews`): `pack_index` = *i*, `pack_offset` = Position des Längenfelds, `pack_length` = Länge des Chiffrats.

Nach den Einträgen: Index = AEAD(DEK, Präfix ‖ `FF×8`, AD = Paket-ID ‖ `index`), Klartext JSON `[{"i","m","v","o","l"}]`, danach Fußzeile u64 Index-Offset ‖ u32 Index-Länge ‖ `LMPE`.

Pakete werden nie verändert. Neue Vorschauen eines Monats → neues Segment (höchstens 5000 Einträge bzw. 128 MiB). Die nächtliche Zusammenfassung fasst kleine Segmente bis zu dieser Grenze zusammen und schreibt Segmente mit Einträgen endgültig gelöschter Medien neu (auch ein einzelnes Segment), damit deren Vorschauen nicht auf der Storage Box bleiben; alte Segmente werden `superseded` (Löschung erst nach Prüfung des neuen). Ein Monat kann deshalb dauerhaft mehrere Segmente haben.

## LMB1 – Paket-Download an die App (unverschlüsselt über TLS)

`LMB1` ‖ wiederholt { Medien-ID (16) ‖ Variante (u8) ‖ u32 Länge ‖ Bilddaten }.

## Ablage auf der Storage Box

`<STORAGE_DIR>/data/<2 Hex>/<32 Hex>` – Name = Blob-UUID ohne Bindestriche, keine Endung, keine sprechenden Namen. Originale und Pakete liegen gemeinsam; der Typ ergibt sich aus dem Magic. Geteilte Ablage (LMC1 Version 2): zusätzlich `<32 Hex>.s0`, `<32 Hex>.s1`, … daneben (die Segmentnummer verrät nur die Größe, die ohnehin sichtbar ist). Arbeitsdateien beim Schreiben: `<name>.<12 Hex>.part`.
