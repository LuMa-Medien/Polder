#!/usr/bin/env bash
# Test (Gesamtprüfung, niedrig): restic-Downloads werden gegen fest hinterlegte Prüfsummen geprüft, nicht gegen die
# SHA256SUMS derselben Quelle – ein gefälschtes Release samt passender SHA256SUMS muss abgelehnt werden.
# Aufruf: deploy/tests/pinned-checksums-test.sh
set -euo pipefail
cd "$(dirname "$0")/../.."

fail=0
ok() { printf 'ok   %s\n' "$1"; }
bad() { printf 'FAIL %s\n' "$1"; fail=1; }

fake=$(mktemp -d)
trap 'rm -rf "$fake"' EXIT
for arch in arm64 amd64; do
    printf 'gefälscht %s\n' "$arch" | bzip2 > "$fake/restic_0.18.1_darwin_$arch.bz2"
done
(cd "$fake" && sha256sum restic_0.18.1_darwin_*.bz2 > SHA256SUMS)   # passend zur Fälschung
if RESTIC_BASE_URL="file://$fake" bash client/desktop/scripts/fetch-restic.sh 0.18.1 "$fake/out" >/dev/null 2>&1; then
    bad "fetch-restic.sh nimmt gefälschtes Release mit passender SHA256SUMS an"
else
    ok "fetch-restic.sh lehnt gefälschtes Release ab"
fi

# CI-Workflows: restic-Prüfsumme fest im Workflow, keine SHA256SUMS aus derselben Quelle
for wf in .github/workflows/server.yml .github/workflows/client.yml; do
    if grep -q 'restic/releases' "$wf"; then
        if grep -q 'SHA256SUMS' "$wf" || ! grep -qE 'RESTIC_SHA256: "[0-9a-f]{64}"' "$wf"; then
            bad "$wf prüft restic nicht gegen eine fest hinterlegte Prüfsumme"
        else
            ok "$wf: restic-Prüfsumme fest hinterlegt"
        fi
    fi
done

# Windows-Build: Prüfsumme der Standardversion fest hinterlegt
ver=$(sed -nE 's/^RESTIC_VERSION=\$\{RESTIC_VERSION:-([0-9.]+)\}$/\1/p' deploy/bin/polder-build-clients)
if grep -qE "restic_${ver//./\\.}_windows_amd64\.zip\) printf '%s  %s\\\\n' [0-9a-f]{64}" deploy/bin/polder-build-clients; then
    ok "polder-build-clients: Prüfsumme für restic $ver (Windows) fest hinterlegt"
else
    bad "polder-build-clients: keine fest hinterlegte Prüfsumme für restic $ver (Windows)"
fi

exit "$fail"
