#!/usr/bin/env bash
# Builds the local bridge (#605) for the release: one program per platform
# and a SHA-256 list beside them.
#
#   bin/build-bridge.sh <version> <bridge source dir> <out dir>
#
# The binaries are static (no cgo) and carry the version through -ldflags.
# The Windows one is built without a console window: a double click shows a
# message box, and `status` and `version` attach the terminal they ran from.
set -euo pipefail

version="${1:?version}"
src="${2:?bridge source dir}"
out="${3:?out dir}"

if ! printf '%s' "$version" | grep -Eq '^[0-9A-Za-z.+-]+$'; then
	echo "Bad version '$version'." >&2
	exit 1
fi
if [ ! -f "$src/go.mod" ]; then
	echo "No bridge in '$src'." >&2
	exit 1
fi

mkdir -p "$out"
out="$(cd "$out" && pwd)"
flags="-s -w -X main.version=$version"

build() {
	local goos="$1" file="$2" extra="$3"
	(cd "$src" && CGO_ENABLED=0 GOOS="$goos" GOARCH=amd64 \
		go build -trimpath -ldflags "$flags $extra" -o "$out/$file" .)
	echo "Built $file"
}

build windows "waitcast-bridge-$version-windows-amd64.exe" "-H=windowsgui"
build linux "waitcast-bridge-$version-linux-amd64" ""

(cd "$out" && sha256sum "waitcast-bridge-$version-windows-amd64.exe" "waitcast-bridge-$version-linux-amd64" \
	> "waitcast-bridge-$version.sha256")
cat "$out/waitcast-bridge-$version.sha256"
