#!/bin/bash
# Lädt restic für macOS (arm64 + amd64) von den offiziellen GitHub-Releases, prüft beide Dateien gegen fest
# hinterlegte Prüfsummen (bekannte Version; sonst gegen SHA256SUMS derselben Veröffentlichung, mit Warnung) und baut
# daraus mit lipo ein Universal-Binary.
#
#   fetch-restic.sh 0.18.1 dist      → dist/restic (Universal), dist/restic-arm64, dist/restic-amd64
#
# Schlägt eine Prüfsumme fehl, bricht das Skript ab. Läuft auf macOS (lipo, shasum) und Linux (sha256sum;
# dort entstehen nur die beiden Einzeldateien).
set -euo pipefail

VERSION="${1:?Version fehlt (z. B. 0.18.1)}"
OUT="${2:?Zielordner fehlt}"
BASE="${RESTIC_BASE_URL:-https://github.com/restic/restic/releases/download/v${VERSION}}"

sha256_check() { # Datei mit Zeilen „<hash>  <name>“ prüfen
  if command -v shasum >/dev/null 2>&1; then shasum -a 256 -c "$1"; else sha256sum -c "$1"; fi
}

# Fest hinterlegte Prüfsummen (nicht aus derselben Quelle wie die Datei); bei neuer Version ergänzen
pinned_sha() {
  case "$1" in
    restic_0.18.1_darwin_amd64.bz2) echo eb8543ed92ff1ddb67762daebf09f7bea4b0c37d21edb6a910bee3d4f514015f ;;
    restic_0.18.1_darwin_arm64.bz2) echo 193fccc8bb4567b498923bc70261e104ff22be88016f0f108b035dad372ab711 ;;
    *) return 1 ;;
  esac
}

mkdir -p "$OUT"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

for arch in arm64 amd64; do
  asset="restic_${VERSION}_darwin_${arch}.bz2"
  curl -fsSL --retry 3 -o "$tmp/$asset" "${BASE}/${asset}"
  if sha="$(pinned_sha "$asset")"; then
    printf '%s  %s\n' "$sha" "$asset" >"$tmp/$asset.sum"
  else
    echo "Warnung: keine fest hinterlegte Prüfsumme für $asset – Prüfung gegen SHA256SUMS derselben Quelle" >&2
    [ -f "$tmp/SHA256SUMS" ] || curl -fsSL --retry 3 -o "$tmp/SHA256SUMS" "${BASE}/SHA256SUMS"
    # nur die Zeile dieser Datei prüfen (fehlt sie, ist grep → Fehler → Abbruch)
    grep -E "[[:space:]]${asset}\$" "$tmp/SHA256SUMS" >"$tmp/$asset.sum"
  fi
  (cd "$tmp" && sha256_check "$asset.sum")
  bunzip2 -c "$tmp/$asset" >"$OUT/restic-${arch}"
  chmod +x "$OUT/restic-${arch}"
done

if command -v lipo >/dev/null 2>&1; then
  lipo -create -output "$OUT/restic" "$OUT/restic-arm64" "$OUT/restic-amd64"
  chmod +x "$OUT/restic"
  lipo -info "$OUT/restic"
else
  echo "lipo nicht gefunden – nur Einzeldateien erstellt (Universal-Binary entsteht auf macOS)"
fi
