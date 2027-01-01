#!/usr/bin/env bash
# Build and publish a plugin release from a clean checkout of the tag's commit: the versioned zip, the stable-name zip and
# a SHA-256 file beside each. The updater installs only a zip whose .sha256 matches.
# WordPress names the plugin's folder after the zip's top entry, so the zip holds sgy-connect/ and not its bare contents.
# The Download buttons use releases/latest/download/sgy-connect.zip, so a release without the stable name breaks them.
#   scripts/build-release.sh v0.6.3 [--publish]
set -euo pipefail
TAG="${1:?usage: build-release.sh vX.Y.Z [--publish]}"
cd "$(git rev-parse --show-toplevel)"
[ -z "$(git status --porcelain)" ] || { echo "checkout not clean" >&2; exit 1; }
FILE_VER=$(grep -oP "Version:\s*\K[0-9.]+" sgy-connect/sgy-connect.php | head -1)
[ "${TAG#v}" = "$FILE_VER" ] || { echo "plugin header $FILE_VER does not match $TAG" >&2; exit 1; }
find sgy-connect -name '*.php' -print0 | xargs -0 -n1 php -l >/dev/null
OUT=$(mktemp -d)
zip -qr "$OUT/sgy-connect-$TAG.zip" sgy-connect -x '*.git*'
cp "$OUT/sgy-connect-$TAG.zip" "$OUT/sgy-connect.zip"
( cd "$OUT" && for f in "sgy-connect-$TAG.zip" sgy-connect.zip; do sha256sum "$f" > "$f.sha256"; cat "$f.sha256"; done )
if [ "${2:-}" = "--publish" ]; then
  gh release create "$TAG" --target "$(git rev-parse HEAD)" --generate-notes \
    "$OUT/sgy-connect-$TAG.zip" "$OUT/sgy-connect.zip" "$OUT/sgy-connect-$TAG.zip.sha256" "$OUT/sgy-connect.zip.sha256"
fi
echo "files in $OUT"
