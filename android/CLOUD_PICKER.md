# CloudMediaProvider (experimentell, Debug und Release)

**Status: experimentell.** Der Provider (`provider.PolderMediaProvider`) ist in beiden Builds enthalten (Release `com.lumamedien.polder`, Debug `com.lumamedien.polder.debug`) und zeigt die Cloud-Medien in der System-Bildauswahl (Photo Picker). In den Android-Einstellungen „Einstellungen für Cloud-Medien“ der Bildauswahl erscheinen nur Apps, die das Gerät per `device_config` als Cloud-Anbieter erlaubt – normale Apps können sich dort **nicht selbst eintragen; ohne adb gibt es keinen Eintrag.** Die Aktivierung hängt von Android-Version und Hersteller ab und kann ohne Vorwarnung nicht mehr funktionieren. Aktiv ist pro Gerät immer nur **ein** Anbieter (Auswahl in den Einstellungen der Bildauswahl); erlaubt werden können mehrere.

## Voraussetzungen
- Android 13 oder neuer (`CloudMediaProvider` ab API 33; auf Android 12 und älter ist der Provider im Manifest per Ressource `polder_cloud_picker_enabled` deaktiviert, damit die App nicht abstürzt).
- App installiert, angemeldet, erste Synchronisierung abgeschlossen.
- USB-Debugging, `adb` am Rechner.
- Aufrufen darf den Provider nur der MediaProvider (Schutz-Berechtigung `com.android.providers.media.permission.MANAGE_CLOUD_MEDIA_PROVIDERS`).

## Aktivierung per adb
Beide Anbieter eintragen, damit **Google Fotos erhalten bleibt** (die Liste ersetzt den bisherigen Wert):
```bash
# Release-App und Google Fotos als erlaubte Cloud-Anbieter
adb shell device_config put mediaprovider allowed_cloud_providers "com.google.android.apps.photos,com.lumamedien.polder"
# Ohne diese Zeile überschreibt Googles Server-Synchronisierung der Gerätekonfiguration die Liste wieder
adb shell device_config set_sync_disabled_for_tests persistent
# Funktion einschalten (falls nötig)
adb shell device_config put mediaprovider cloud_media_feature_enabled true
# Kontrolle
adb shell device_config get mediaprovider allowed_cloud_providers
```
Für den Debug-Build `com.lumamedien.polder.debug` statt `com.lumamedien.polder` eintragen (oder beide).

Danach Einstellungen → „Einstellungen für Cloud-Medien“ (bzw. Bildauswahl → Drei-Punkte-Menü → Einstellungen) öffnen und „Polder“ als Cloud-Anbieter wählen. Die genaue Stelle unterscheidet sich je nach Gerät und Android-Version.

Geht es nicht, probiere den anderen Namensraum (je nach Version liegt der Schlüssel dort):
```bash
adb shell device_config put storage_native_boot allowed_cloud_providers "com.google.android.apps.photos,com.lumamedien.polder"
```
Nach Änderungen die Bildauswahl beenden, bei Bedarf `adb shell am force-stop com.google.android.providers.media.module` und `adb shell am force-stop com.lumamedien.polder`.

Zurücksetzen (Rückweg):
```bash
adb shell device_config delete mediaprovider allowed_cloud_providers
adb shell device_config delete mediaprovider cloud_media_feature_enabled
# Server-Synchronisierung der Gerätekonfiguration wieder zulassen
adb shell device_config set_sync_disabled_for_tests none
```

## Was der Provider liefert
- Sammlungs-Kennung: Hash aus Konto-ID, E-Mail und Fassung (`CloudPickerLogic.COLLECTION_VERSION`, derzeit 2); Kontoname = E-Mail. Eine neue Fassung lässt die Bildauswahl ihren Cloud-Bestand einmal verwerfen und vollständig neu laden (Fassung 2: damit schon übernommene Einträge ihre lokale Kopie kennen). Tippen auf das Konto in den Einstellungen der Bildauswahl öffnet die App.
- Synchronisierungsstand: größter Stand aller Cloud-Medien; Stand eines Mediums = größerer Wert aus `updated_at` (bzw. `created_at`) und `local_ref_changed_at` (Millisekunden, `ProviderQueries.GENERATION`). Medien tragen ihren eigenen Wert als `SYNC_GENERATION`. `local_ref_changed_at` setzen die SQLite-Trigger, sobald sich die erste lokale Kopie (`local_id`/`local_uri`) tatsächlich ändert – auf „bisher größter Stand + 1“ (größter `updated_at` bzw. `local_ref_changed_at`, beide indiziert), bewusst ohne Geräteuhr: Eine vorgehende Uhr höbe den Stand über spätere Server-Zeitstempel (Änderungen gingen verloren), eine nachgehende ließe ihn unter dem schon abgeholten Stand (Verknüpfung käme nie an).
- Medien: in der Zeitleiste sichtbare Cloud-Medien (nicht im Papierkorb, nicht archiviert, nicht verknüpft-ausgeblendet), neueste zuerst, seitenweise (Seitenmarke `o:<Versatz>`, Standard 500 je Seite). Spalten: ID, Aufnahmezeit, Stand, Größe, konkreter MIME-Typ, GIF-Kennung, Dauer (nur Videos), Favorit, Breite/Höhe (Anzeigemaße – der Server dreht sie bereits um die EXIF-Orientierung, daher Orientierung 0), `MEDIA_STORE_URI` = erste lokale Kopie (siehe unten). Bei Änderungen zwischen zwei Seiten kann ein Eintrag doppelt vorkommen oder fehlen (Versatz-Seiten).
- Lokale Kopie (`MEDIA_STORE_URI`): `content://media/<Volume>/(images/media|video/media|file)/<MediaStore-ID>` aus `local_uri`, nur wenn die ID im URI zu `local_id` passt (sonst leer, `CloudPickerLogic.mediaStoreUri`). Verhalten der Bildauswahl (AOSP MediaProvider, `PickerDbFacade` auf `main`, geprüft über den GitHub-Spiegel `aosp-mirror/platform_packages_providers_mediaprovider`):
  - `cursorToContentValue` liest nur die ID (`ContentUris.parseId`: letztes Pfadsegment als Zahl, Authority/Pfad werden nicht geprüft; ein nicht-numerisches Segment wirft und lässt die Seite scheitern) und speichert sie als `local_id`.
  - Tabelle `media` hat `UNIQUE(local_id, is_visible)`. Ein Cloud-Eintrag wird nur ausgeblendet (`is_visible = NULL`), wenn dabei schon ein **sichtbarer lokaler** Eintrag mit derselben ID existiert (`AddMediaOperation`: Einfügen scheitert → als ausgeblendet einfügen; kommt das lokale Medium später, blendet `demoteCloudMediaToHidden` den Cloud-Eintrag aus).
  - Lokale Einträge stammen aus dem MediaStore desselben Nutzers/Profils, nur Bilder/Videos, nicht im Papierkorb, nicht ausstehend (`IS_PENDING`), nur eingebundene Volumes (`ExternalDbFacade`). Ist das lokale Medium dort nicht (mehr) sichtbar, bleibt bzw. wird der Cloud-Eintrag sichtbar: Verschwindet es (gelöscht, Papierkorb, „Speicher freigeben“), meldet der MediaProvider es als gelöscht und `promoteCloudMediaToVisible` blendet den Cloud-Eintrag wieder ein.
  - Alben: Mit lokaler Entsprechung zeigt die Bildauswahl im Album das lokale Medium (`album_media` ohne `cloud_id`), sonst das Cloud-Medium.
  - Grenze: Wird die Verknüpfung in Polder aufgehoben (`local_id` leer), behält die Bildauswahl die alte `local_id` (fehlende Spalte überschreibt nichts); solange das alte lokale Medium noch sichtbar ist, bleibt der Cloud-Eintrag ausgeblendet (keine Doppelung, das lokale Medium wird gezeigt).
- Berücksichtigte Argumente: Jeder Cursor meldet in `EXTRA_HONORED_ARGS`, was er beachtet hat (Stand bei inkrementeller Abfrage und bei gelöschten Medien, Album-ID beim Albuminhalt, Seitengröße/-marke). **Ohne diese Angabe verwirft die Bildauswahl inkrementelle und Album-Synchronisierungen** (bis zu dieser Version fehlte sie: Sammlungen blieben leer, Änderungen kamen erst nach einem vollständigen Neuladen an).
- Gelöscht: Medien, die nicht mehr in dieser Menge sind (Papierkorb, Archiv, ausgeblendet) und deren Stand neuer ist als der angefragte. Endgültig gelöschte Medien (aus der Datenbank entfernt) kennt der Provider nicht.
- Sammlungen (Alben): zuerst die **eigenen Alben** (Google-Takeout- bzw. Server-Alben aus der lokalen Datenbank; sie kommen mit der normalen Synchronisierung: Erstsync `GET /albums`, danach Sync-Feed), dann die **Herkunfts-Kategorien** (Kamera, Screenshots, WhatsApp …). Je Album: Zähler, Cover (Server-Cover, falls sichtbar, sonst neuestes Medium), Datum des neuesten Mediums; leere Alben fehlen. Fordert die anfragende App nur Bilder oder nur Videos an, zählen auch die Alben nur diese. Alle Alben enthalten nur Medien, die auch die Hauptabfrage liefert (kein Archiv). **Favoriten und Videos** zeigt die Bildauswahl selbst als zusammengeführte Alben (lokal + Cloud, aus der Favoriten-Kennung bzw. dem MIME-Typ) – der Provider liefert dafür keine eigenen, sonst stünden sie doppelt da.
- Änderungen: Nach Änderungen in der lokalen Datenbank (Medien, Alben, Album-Zuordnung – z. B. nach einer Synchronisierung) meldet der Provider `MediaStore.notifyCloudMediaChangedEvent`; die Bildauswahl lädt dann neu. Ohne Anmeldung liefert der Provider nichts und verweigert das Öffnen.
- Vorschau im Raster: Thumb (~320 px) aus dem dauerhaften Speicher, bei kleinerer Anfrage verkleinert.
- „Vorschau anzeigen“ (große Vorschau): in der angefragten Größe (längste Kante, 768–2560 px). Bilder über denselben Lade-Weg und Disk-Cache wie die Vollansicht der App: lokale Kopie, bei RAW/HEIC die große Server-Vorschau (2048 px), sonst das Original; speicherschonend direkt auf die Zielgröße dekodiert, EXIF-Drehung beachtet. Videos: Standbild aus der lokalen Kopie, sonst große Server-Vorschau, sonst Thumb. Ohne Netz oder nach 45 s kommt das Thumb. Abbrechen (Wischen zum nächsten Bild) beendet das Laden sofort.
- Vorschau-Cache: JPEG in `cacheDir/cloudpicker/`, atomar geschrieben; über 128 MB werden die am längsten nicht genutzten Dateien gelöscht (bis 96 MB). Beim Abmelden ohne lokale Daten gelöscht.
- Video-Vorschau: Die Bildauswahl spielt Videos über den Provider ab (ExoPlayer direkt in die Anzeige der Bildauswahl, gestreamt mit Range-Anfragen über dieselbe angemeldete Verbindung und denselben Video-Cache wie der Viewer; bei lokaler Kopie aus dieser). Schleife und Stummschaltung steuert die Bildauswahl; bei Netzfehlern bietet sie „Erneut versuchen“ an.
- Original: lokale Kopie, sonst gestreamt über Range-Anfragen (wie der DocumentsProvider).

## Es erscheinen Google-Fotos-Sammlungen statt der eigenen
Die Bildauswahl zeigt unter „Sammlungen“ immer die Alben des **aktiven** Cloud-Anbieters (dazu „Favoriten“, „Videos“ und lokale Ordner wie „Kamera“). Stehen dort Google-Fotos-Alben, ist fast immer noch Google Fotos aktiv – „erlaubt“ (per `device_config`) heißt nicht „ausgewählt“; aktiv ist immer nur **ein** Anbieter. Seltener zeigt die Bildauswahl noch einen alten Stand aus ihrer eigenen Datenbank.

1. **Aktiven Anbieter prüfen** (Windows PowerShell; in bash `grep -E` statt `Select-String`):
   ```powershell
   adb shell dumpsys activity provider com.google.android.providers.media.module/com.android.providers.media.MediaProvider | Select-String -Pattern "mCloudProviderInfo|cachedAuthority|allAvailableCloudProviders"
   ```
   Erwartet: `com.lumamedien.polder.cloudpicker` (Debug: `com.lumamedien.polder.debug.cloudpicker`) in `mCloudProviderInfo`/`cachedAuthority`. Steht dort `com.google.android.apps.photos.cloudpicker`, ist Google Fotos aktiv. Fehlt Polder in `allAvailableCloudProviders`, ist die App nicht erlaubt (Abschnitt „Aktivierung per adb“) oder nicht angemeldet. Heißt das Modul anders: `adb shell pm list packages | Select-String "media.module"` (z. B. `com.android.providers.media.module`).
2. **Polder auswählen:** Bildauswahl öffnen (in einer App „Foto auswählen“ oder `adb shell am start -a android.provider.action.PICK_IMAGES`) → Drei-Punkte-Menü → Einstellungen → „Cloud-Medien-App“ → **Polder**. Ist Polder schon gewählt und die Anzeige trotzdem alt: kurz „Keine“ wählen und dann wieder **Polder** – das setzt den Cloud-Teil der Bildauswahl-Datenbank zurück und lädt alles neu.
3. **Bildauswahl und Medienanbieter neu starten** (startet von selbst wieder; Fotos und MediaStore bleiben erhalten):
   ```powershell
   adb shell am force-stop com.google.android.providers.media.module
   adb shell am force-stop com.google.android.photopicker
   adb shell am force-stop com.lumamedien.polder
   ```
   (`com.google.android.photopicker` gibt es nur bei der neuen Bildauswahl; fehlt das Paket, passiert nichts.) **Nicht** `pm clear` auf das Medien-Modul anwenden – das löscht die MediaStore-Datenbank des Geräts.
4. **Konfiguration kontrollieren** (falls der Eintrag „Polder“ fehlt oder nach einiger Zeit wieder verschwindet):
   ```powershell
   adb shell device_config get mediaprovider allowed_cloud_providers
   adb shell device_config get mediaprovider cloud_media_feature_enabled
   adb shell device_config get_sync_disabled_for_tests
   ```
   Erwartet: Liste mit `com.lumamedien.polder`, `true`, `persistent`. Sonst die Befehle aus „Aktivierung per adb“ erneut ausführen und Schritt 3 wiederholen.
5. **Cloud-Medien neu laden:** In Polder die Zeitleiste nach unten ziehen (synchronisieren). Danach meldet der Provider die Änderungen, und die Bildauswahl lädt beim nächsten Öffnen neu. Sammlungen fragt die Bildauswahl bei jedem Öffnen des Reiters neu ab; den Inhalt eines Albums lädt sie beim Öffnen des Albums.
6. **Kontrolle im Log** (während die Bildauswahl offen ist):
   ```powershell
   adb logcat -s PickerSyncController PickerDataLayer PickerDataLayerV2 RemotePreviewHandler CloudMediaProvider
   ```
   „Unspecified honored args“ oder „Mismatched media collection id“ dürfen nicht mehr erscheinen; „Failed to fetch cloud albums“ deutet auf einen Fehler im Provider (dann den vollständigen Log mitschicken).

## Fehlersuche
```bash
adb logcat -s CloudMediaProvider PickerSyncController PickerDbFacade PickerDataLayer MediaProvider
```
Typische Ursachen: Anbieter nicht in `allowed_cloud_providers`, anderer Anbieter aktiv (siehe oben), App nicht angemeldet (Sammlungs-Kennung leer), Android-Version ohne Cloud-Picker-Unterstützung des Herstellers. Vorschau bleibt unscharf: Server nicht erreichbar oder Zeitüberschreitung (dann kommt absichtlich das Thumb); Video spielt nicht: Fehlermeldung der Bildauswahl beachten („Erneut versuchen“ bei Netzfehlern).
