#!/usr/bin/env bash
# Baut polder-agent für alle Zielplattformen (ohne CGO) nach dist/.
# Aufruf aus client/:  scripts/build-all.sh [VERSION]
set -euo pipefail
cd "$(dirname "$0")/.."

VERSION=${1:-$(git describe --tags --always --dirty 2>/dev/null || echo dev)}
OUT=${OUT:-dist}
TARGETS=(linux/amd64 linux/arm64 windows/amd64 darwin/amd64 darwin/arm64)

mkdir -p "$OUT"
for t in "${TARGETS[@]}"; do
    os=${t%/*}
    arch=${t#*/}
    name="polder-agent-$os-$arch"
    [[ $os == windows ]] && name+=".exe"
    CGO_ENABLED=0 GOOS=$os GOARCH=$arch go build -trimpath \
        -ldflags "-s -w -X github.com/LuMa-Medien/polder/client/internal/version.Version=$VERSION" \
        -o "$OUT/$name" ./cmd/polder-agent
    (cd "$OUT" && sha256sum "$name" > "$name.sha256")
    printf '%-22s ok\n' "$t"
done
