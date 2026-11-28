# Polder – 360°-Aufnahmen (Insta360 X5)

Stand: 2026-10-18 · Status: **umgesetzt** (Server, Web, Android) · Ergänzt `KONZEPT.md` (Kapitel 8 und 12) und `API.md`.

Markierungen: **[E]** = vom Auftraggeber entschieden, **[V]** = technischer Vorschlag, übernommen.

## 1. Ziel und Entscheidungen

- Aufnahmen der **Insta360 X5** (360°-Fotos und -Videos) in der Cloud ablegen und in **App und Web** ansehen: Umsehen per Ziehen, Zoomen (Mausrad/Pinch), in der App optional per Bewegungssensor. [E]
- **Gestreamt wird die Datei, gerendert wird im Browser bzw. in der App** (wie Facebook/Google Files) – keine serverseitige Pflicht-Umwandlung. [E]
- **Der Server wandelt 360°-Videos nicht um** (keine 4K-H.264-Kopie, kein Job, keine Konfiguration dafür). Kann ein Gerät das Original nicht dekodieren, ist der einzige Rückfall das **Proxy-Video der Kamera (LRV)**, sofern gesichert; sonst zeigt der Viewer eine klare Meldung („Dieses Gerät kann das 8K-Original nicht abspielen …“) mit Herunterladen bzw. „Auf Gerät speichern“. [E]
- Vorschaubilder entstehen wie bei allen Videos aus **einem Einzelbild** (bei Dual-Fisheye equirektangular umgerechnet, s. 4.3) – nie aus dem ganzen Video. [E]
- Viewer ohne Fremdbibliothek: eigener schlanker WebGL- bzw. OpenGL-ES-2.0-Code, Shader rechnet jeden Bildpunkt direkt aus dem Original (equirektangular oder Dual-Fisheye) – kein Build-Schritt, keine CDN, CSP unverändert. [V]

## 2. Recherche: Dateiformate der Insta360 X5

| Datei | Inhalt | Bemerkung |
|---|---|---|
| `VID_<YYYYMMDD>_<HHMMSS>_00_<NNN>.insv` | Video, MP4-Container (ISO-BMFF), H.265 (HEVC) oder H.264, bis 7680 × 3840 (8K), bis 180 Mbit/s | **Ab 5,7K liegen beide Linsen als zwei Videospuren in einer Datei** (X4/X5/X4 Air; je Spur quadratisch, z. B. 3840 × 3840 HEVC, Spur 0 = vordere Linse). Darunter (z. B. 4K-360°) ein Bild mit beiden Fisheye-Kreisen nebeneinander. Umbenennen in `.mp4` liefert das ungestitchte Dual-Fisheye. Ältere Modelle (ONE X2, X3 bei 5,7K) schrieben je Linse eine eigene Datei (`_00_`/`_10_`). |
| `LRV_<YYYYMMDD>_<HHMMSS>_01_<NNN>.lrv` (älter: `_11_`) | Proxy-Video der Kamera, MP4, **H.264**, niedrig aufgelöst (X3: 1024 × 512, X4/X5 ähnlich), **beide Fisheye-Kreise in einem Bild** | Gedacht für Vorschau in App/Studio; als leichte **Streaming-Quelle** gut geeignet (jedes Gerät dekodiert es). Die Insta360-App lädt LRV fürs Ansehen über WLAN. |
| `IMG_<YYYYMMDD>_<HHMMSS>_00_<NNN>.insp` | Foto: JPEG mit beiden Fisheye-Bildern nebeneinander (X5: bis 72 MP, z. B. 11904 × 5952), dazu EXIF und eine eingebettete Vorschau | Optional zusätzlich `.dng` (RAW) mit gleichem Namensstamm. |
| Kamera-Anhang (insv/insp) | Proprietärer Anhang **hinter** dem MP4/JPEG: letzte 32 Byte Magic `8db42d694ccc418790edff439fe026bf`; davor Anhanglänge (u32 LE) und Version; Einträge rückwärts verkettet ([Kennung u16][Länge u32] hinter den Daten) | Eintrag **0x101**: Protobuf „ExtraMetadata“ (Feld 1 Seriennummer, 2 Kameramodell, 3 Firmware, **5 `offset`** = Linsenkalibrierung als `_`-getrennte Zahlen: Linsenzahl, je Linse cx, cy, Radius, Gieren, Nicken, Rollen, dann Rohbildgröße; neuere Firmware zusätzlich `offset_v2/v3` mit Kameramodell MEI und Verzeichnung). 0x300 Beschleunigung/Drehrate (Gyro, ~200 Hz), 0x400 Belichtung, 0x600 Zeitstempel, 0x700 GPS, 0x200 Vorschaubild. X4/X5 schreiben zusätzlich ein Verzeichnis (Eintrag 0x0). |
| Export aus Insta360 Studio/App | equirektangular gestitcht: **MP4 mit Spherical-Metadaten** (V2: `st3d`/`sv3d` mit `proj`/`equi` in der Videospur; V1: XML `GSpherical` im `uuid`-Atom), **JPG mit XMP `GPano:ProjectionType=equirectangular`** | Name meist wie das Original mit anderer Endung bzw. Zusatz. Studio-Exporte stabilisieren (Gyro) und blenden die Naht – das kann der eigene Viewer nicht (siehe 8). |

Auslesbarkeit des Anhangs: **Modell, Firmware und `offset` sind mit vertretbarem Aufwand lesbar** (eigener PHP-Parser, ~200 Zeilen, `server/src/Media/Insta360Trailer.php`). Die Kalibrierung wird gespeichert (`projection_params.calibration`, nicht in der API), aber noch nicht genutzt: die Bedeutung der Achsen hängt vom Sensor-Koordinatensystem ab und ist ohne echte X5-Dateien nicht sicher abbildbar. Gyro-Daten (Stabilisierung, Horizontausgleich) bewusst nicht – das wäre eine Umrechnung des ganzen Videos (gegen [E]).

Quellen: Insta360 Developer Integration Guide (Spuren ab 5,7K), Insta360-Handbuch X4 „File Formats“ (Namensschema), exiftool `QuickTimeStream.pl` `ProcessInsta360` (Anhang, Einträge), telemetry-parser `insta360/extra_info.rs` (Protobuf-Felder), insv-stitch (X5-Pipeline, zwei HEVC-Spuren, Kalibrierung), PhotoPrism-Issues #5711/#5843 (X4/X5: zwei 3840 × 3840-HEVC-Spuren, LRV `_01_`, Sichtfeld), jjtt/insta-ffmpeg (X4-LRV, `v360 dfisheye` mit `ih_fov=189.1`), SMC2024-Paper (X3-LRV 1024 × 512 H.264), Google Spatial Media (Spherical Video V1/V2), GPano-Spezifikation.

## 3. Recherche: Wie andere Viewer das lösen

- **WebGL-Kugel bzw. Vollbild-Shader:** Viewer wie Pannellum, Photo Sphere Viewer oder Marzipano zeichnen eine Kugel/einen Würfel mit equirektangularer Textur. Für Dual-Fisheye ist ein **Vollbild-Fragment-Shader** einfacher und genauer: je Bildpunkt Blickrichtung → Winkel zur Linsenachse → Position im Fisheye-Kreis (äquidistant). Kein Vorab-Stitching, gleiche Rechnung für Foto und Video (`<video>`- bzw. SurfaceTexture-Textur).
- **Naht:** Beide Linsen sehen mehr als 180° (X-Serie ~190–204° nutzbar). Im Überlappungsbereich wird **weich überblendet** (Smoothstep über ±4°), statt hart bei 90° umzuschalten. Echte Nahtoptimierung (optischer Fluss, Belichtungsausgleich) machen nur Studio/App beim Export.
- **ffmpeg v360** (`input=dfisheye`, `ih_fov/iv_fov`, `yaw/pitch/roll`) dient als Referenz: Die Mathematik der Viewer ist **identisch** mit ffmpeg (gegengeprüft, siehe 6), damit Server-Vorschau, Web und App dasselbe Bild zeigen und Korrekturwerte austauschbar sind.
- **Spherical-Metadaten:** YouTube/Facebook werten Spherical V1/V2 (Video) bzw. GPano (Foto) aus; ohne Metadaten gilt ein Bild nicht als 360° – ein 2:1-Panorama allein ist kein Beweis.

## 4. Server

### 4.1 Typen und Erkennung
- Neue Endungen: `.insv`, `.lrv` → `video/mp4`; `.insp` → `image/jpeg` (die Container sind MP4/JPEG; so spielen/zeigen Browser und Player sie direkt). Art und MIME kommen bei diesen Endungen immer aus der Endung (die App kennt sie nicht).
- `media.extract` ermittelt zusätzlich (`MetadataExtractor`, `Projection::detect`):
  - **dual_fisheye** (Quelle `camera`): Insta360-Endung oder Kamera-Anhang eines 360°-Modells (X…, ONE X…, ONE RS 1-Inch 360) **und** Bildaufbau passend: zwei gleich große quadratische Videospuren → `layout: two_tracks` (Breite = beide Spuren), sonst ein Bild ≈ 2:1 → `side_by_side`. Eine einzelne Linse bleibt ein normales Medium.
  - **equirectangular** (Quelle `metadata`): nur mit Metadaten (GPano `ProjectionType`, GSpherical, `sv3d`/`equi` bzw. ffprobe „Spherical Mapping“) **und** passendem Seitenverhältnis (2:1; Stereo oben/unten 1:1, nebeneinander 4:1) oder gültigem GPano-Ausschnitt (Teilpanorama). **Kein Fehlalarm** für 2:1-Panoramen ohne Metadaten – die lassen sich manuell umschalten (`PATCH /media/{id}`).
  - `video_codec` (ffprobe `codec_name` der ersten Videospur) für die Quellenwahl der Clients.
- Manuell gesetzte Projektion (`projection_source = manual`) überschreibt die Erkennung nie – auch nicht, wenn der PATCH während eines laufenden Jobs kommt (das UPDATE prüft `projection_source` selbst). Liefert die Datei keine Bildmaße/Spurdaten (unlesbar, Werkzeug ohne Ergebnis), bleibt eine erkannte Projektion stehen. Neuerkennung vorhandener Medien: `bin/polder media:projection-scan` (BETRIEB.md); jedes dabei geprüfte Medium erscheint im Sync-Feed, auch wenn sich nichts ändert.
- Standardwerte (Konfiguration, optional): `INSTA360_PHOTO_FOV_DEG` (204), `INSTA360_VIDEO_FOV_DEG` (190), `INSTA360_ROLL_DEG` (0) – siehe 8.

### 4.2 Verknüpfungen (`Insta360Linker`, Muster `RawPairLinker`)
Schlüssel = Kamera-Dateiname ohne Linsen-/Proxy-Ziffern (`insta_capture_key`: „20250301_101500_008“), gleicher Nutzer, nur bei eindeutiger Zuordnung:
- **`proxy_of`**: LRV → INSV. Das LRV erscheint nicht in der Zeitleiste und nicht als eigene Kachel im Papierkorb (wie der Video-Teil eines Bewegungsfotos), folgt dem Original in Papierkorb/Archiv/endgültiges Löschen und steht in `playback` des Originals. Im Einzelnen:
  - Beim Verknüpfen übernimmt das LRV Papierkorb- und Archiv-Zustand des Originals (auch wenn es erst ankommt, nachdem das Original gelöscht wurde).
  - Endgültiges Löschen des Originals löscht seine Proxys immer mit, unabhängig von deren eigenem Zustand.
  - Wiederherstellen eines Proxys (z. B. aus dem Papierkorb eines älteren Clients) stellt das Original und damit alle seine Proxys wieder her.
  - Sync-Feed: Ändert sich am Proxy etwas, das `playback` des Originals betrifft (Papierkorb, Größe, Codec, Projektion; endgültiges Löschen über die Verknüpfung), erscheint auch das Original als geändert (Trigger, Migration 0017).
- **`edited_from`**: Export (equirektangular laut Metadaten, Nicht-Kamera-Endung) → Original (INSV/INSP). Angezeigt wird der Export, das Original über „Original anzeigen“ – bestehende Client-Logik. Liegt der Export im Papierkorb, meldet der Server die eingehende Verknüpfung beim Original nicht mehr: das Original ist dann wieder sichtbar (archiviert vertritt der Export es weiter, im Archiv). Der Papierkorb-Wechsel des Exports erscheint im Sync-Feed auch beim Original, `POST /media/batch` liefert das Original gleich mit. Gilt für alle `edited_from`-Paare (auch Google-Takeout-Bearbeitungen).

### 4.3 Vorschau
- Dual-Fisheye: **ein Einzelbild** (Foto bzw. Bild bei 1 s) mit ffmpeg `v360=input=dfisheye:output=e` (feste, geprüfte Zahlen; zwei Spuren vorher per `hstack`, Spur 1 links, Spur 0 rechts), auf 1024 × 512 bzw. 2048 × 1024 verkleinert, dann wie immer `vipsthumbnail` → WebP 320 px (2:1). Zeitlimit 180 s, Sandbox wie alle Medienwerkzeuge.
- Equirektangular: normale Vorschau.
- Für Insta360-Endungen erzeugt der Server die Vorschau nach 2 Minuten statt 30 (die Geräte liefern dafür keine, da ihre Vorschau nur einen Fisheye-Kreis zeigen würde) – und erst, wenn `media.extract` die Projektion erkannt hat (`preview.ensure` wartet, solange ein Extract-Job offen ist).
- Ändern sich Projektion oder Parameter eines Dual-Fisheye-Mediums (PATCH, Neuerkennung), verwirft der Server seine Vorschauen (bei neuer Projektion `dual_fisheye` auch die des Geräts) und plant `preview.ensure` ein (`ProjectionPreviews`). Zwischen equirektangular und normal ändert sich die Vorschau nicht.

### 4.4 Streaming
Unverändert `GET /media/{id}/original` mit Range – für das Original wie für das LRV (eigenes Medium). Keine Umwandlung, keine zusätzliche Variante.

## 5. Viewer (Web und App)

Gemeinsame Mathematik (`web/js/sphere.js`, `android/…/data/pano/SphereMath.kt`, Shader in beiden): Koordinaten wie ffmpeg (x rechts, y unten, z vorn); `projectionParams.yawDeg/pitchDeg/rollDeg` = ffmpeg yaw/pitch/roll (Reihenfolge ypr); Dual-Fisheye: rechte Bildhälfte = vordere Linse, linke = hintere (gespiegelt), äquidistant, Kreisrand bei `fovDeg/2`; weiche Naht ±4°. „Kleiner Planet“ = stereografische Projektion mit Blick nach unten.

**Quellenwahl Video:** Original (lokal bzw. Range-Stream), außer bei `layout: two_tracks` (ein Player liefert nur eine Videospur); danach die Proxy-Videos (`playback`). Geprüft wird je Quelle Codec und Größe (Web: `MediaCapabilities.decodingInfo`, sonst `canPlayType`; App: `MediaCodecList` mit `isSizeSupported`/`areSizeAndRateSupported` und Hardware-Dekoder). Erst flüssig dekodierbar, sonst unterstützt (mit Hinweis „kann ruckeln“); scheitert die Wiedergabe mit einem Dekoder-/Formatfehler, kommt die nächste Quelle. Keine Quelle → Meldung mit Herunterladen.

| | Web (`viewer.js`, `panoviewer.js`) | App (`ui/viewer/pano`) |
|---|---|---|
| Rendern | WebGL (1 oder 2), ein Vollbild-Dreieckspaar | OpenGL ES 2.0 in `GLSurfaceView` (`PanoRenderer`) |
| Foto | Original per `fetch`, auf Texturgrenze (≤ 8192) per `createImageBitmap` verkleinert | Coil (gleiche Quellen/Cache wie die Vollansicht), Software-Bitmap ≤ 4096 × 2048 (~32 MB) |
| Video | unsichtbares `<video>` als Textur, Range-Streaming über den Service Worker (ohne SW: ganze Datei) | ExoPlayer → `Surface(SurfaceTexture)` → `GL_TEXTURE_EXTERNAL_OES` (gleiche OkHttp-Datenquelle, Cache, Ladeanzeige mit Prozent/Größe/Geschwindigkeit) |
| Bedienung | Ziehen/Touch, Mausrad/Pinch, Doppelklick = zurücksetzen, Tastatur (Pfeile, +/−, P, 0) bei Fokus, Vollbild, kleiner Planet | Ziehen, Pinch, Doppeltipp = zurücksetzen, kleiner Planet, „Bewegen zum Umsehen“ (Game-Rotation-Vector) |
| Blättern | Pfeiltasten/Knöpfe wie bisher (Pfeile drehen nur bei Fokus in der Ansicht) | 360°-Ansicht wird per Knopf gestartet; solange aktiv, ist das Blättern gesperrt (Zurück bzw. ✕ beendet) |
| Korrektur | „Mehr“: Bild steht Kopf → drehen (`rollDeg` + 180), nicht als 360° anzeigen, 2:1-Panorama als 360° anzeigen | (nur Anzeige; Korrekturen kommen über den Sync) |
| Raster | Kennzeichen „360°“ | Kennzeichen „360°“ |

Sicherheit/Ressourcen: keine externen Skripte; WebGL-Kontext wird beim Schließen freigegeben (`WEBGL_lose_context`); GL-Ressourcen der App auf dem GL-Thread aufgeräumt, Player beim Seitenwechsel freigegeben.

## 6. Prüfung der Mathematik (Gegenprobe gegen ffmpeg)

Ein Koordinaten-Testbild (Rot = u, Grün = v) wurde mit ffmpeg v360 (dfisheye bzw. equirectangular, verschiedene Sichtfelder und Drehungen) umgerechnet und Punkt für Punkt mit `sphere.js` verglichen: größte Abweichung **0,33 % der Bildbreite** (Rundung auf 8 Bit/Nachbarpixel). Referenzpunkte stehen im JVM-Test (`SphereMathTest.matchesFfmpegReferencePoints`). Der WebGL-Viewer wurde zusätzlich in Chromium (SwiftShader) gerendert: vordere/hintere Linse, Pole und Video-Textur an den erwarteten Stellen.

## 7. Sicherung vom Handy

- Der MediaStore führt `.insv/.insp/.lrv` nicht als Bild/Video (unbekannter MIME-Typ, `MEDIA_TYPE_NONE`). Andere Apps sehen sie ab Android 11 nur mit **„Zugriff auf alle Dateien“** (`MANAGE_EXTERNAL_STORAGE`, optional, schon fürs Zurückspielen vorhanden). Mit dieser Berechtigung nimmt der MediaStore-Abgleich sie mit (Abfrage über `MediaStore.Files`, Typ aus der Endung), sonst nicht (Hinweis in den Einstellungen).
- **LRV nur mit Original:** ein `.lrv` wird nur gesichert, wenn im selben Ordner das zugehörige `.insv` (gleicher Aufnahme-Schlüssel) liegt.
- Die Insta360-App speichert heruntergeladene Originale in ihrem **privaten Ordner** (`Android/data/<Paket>/…`), den seit Android 11 keine andere App lesen kann – auch nicht mit „Zugriff auf alle Dateien“. Gesichert werden also Dateien, die der Nutzer nach `DCIM/…` o. ä. kopiert (Kartenleser, Dateimanager, „Exportieren“ der Insta360-App), sowie Exporte (normale JPG/MP4 im MediaStore). Alternativ: Web-Upload vom Rechner (SD-Karte).
- Vorschauen für diese Dateien erzeugt immer der Server.

## 8. Grenzen und offene Punkte

- **Ausrichtung ungeprüft mit echten X5-Dateien:** Welche Bildhälfte die vordere Linse ist und ob die Kreise gedreht gespeichert sind, ist für X4/X5 nicht eindeutig dokumentiert (ein X4-LRV-Beispiel nutzt `roll=180`). Standard ist ffmpeg-Konvention ohne Drehung; steht ein Bild Kopf, korrigiert man es im Web („Mehr“ → drehen, gilt dann für App und Web) oder global per `INSTA360_ROLL_DEG` + `media:projection-scan`. **Mit einer echten X5-Aufnahme prüfen** und die Standardwerte ggf. anpassen.
- **Sichtfeld:** Werte aus Beispielen (Foto 204°, Video 190°); bei sichtbaren Doppelungen/Lücken an der Naht über `projectionParams.fovDeg` (PATCH) bzw. `INSTA360_*_FOV_DEG` nachjustieren. Die Kamerakalibrierung (`offset`) wird gespeichert, aber noch nicht ausgewertet.
- **8K mit zwei Spuren ohne LRV:** Kein Browser/Player liefert beide Spuren gleichzeitig → nur Meldung und Herunterladen (Entscheidung: keine Server-Umwandlung). Ausweg für den Nutzer: LRV mitsichern oder in Insta360 Studio exportieren (Export wird automatisch bevorzugt angezeigt).
- Keine Stabilisierung/Horizontausgleich aus Gyro-Daten, keine Nahtoptimierung – das liefern nur Studio/App-Exporte.
- Ältere Modelle mit getrennten Dateien je Linse (`_00_`/`_10_`) werden nicht zusammengeführt (je Datei ein normales Medium).
- Bereits gespiegelte Medien: Die App ruft nach dem Update (Room-Migration 3 → 4) einmal alle Medien neu ab (`GET /media` seitenweise, fortsetzbar, ohne den Sync-Stand zurückzusetzen), sodass `projection`, `pano_json`, `video_codec` und das Ausblenden der Proxys (`proxy_of`) auch für schon gespiegelte Medien ankommen. Zusätzlich meldet `media:projection-scan` jedes geprüfte Medium im Sync-Feed. Geräte, die eine Vorabversion mit Room 4 ohne diesen Neuabruf installiert hatten, holen die Felder erst über den Feed (nach `media:projection-scan`) bzw. eine Neuanmeldung.
- Vorschauen sind bei den Clients unveränderlich zwischengespeichert (Web: `Cache-Control: immutable`, App: lokale Vorschaudatei/Pakete). Nach einer Projektionsänderung erzeugt der Server eine neue Vorschau; ein Client, der die alte schon hat, zeigt sie bis zum Leeren seines Caches weiter.
- Android: Die 360°-Oberfläche (Compose/GL) wurde lokal nur gegen Compose Desktop und `android.jar` kompiliert; der vollständige Build und die Room-Schema-Datei `4.json` entstehen im CI (einchecken!).
