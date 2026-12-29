#!/usr/bin/env bash
# Usage: package.sh <version>, after "make vendor". Writes dist/<name>-<version>.tgz and dist/SHA256SUMS.
set -euo pipefail
version=${1:?version}
name=snappy-plugin-manager
cd "$(dirname "$0")/.."
test -f "$name/vendor/autoload.php"

rm -rf dist
mkdir -p "dist/$name"
cp -R "$name/index.php" "$name/admin.js" "$name/lib" "$name/templates" "$name/vendor" LICENSE NOTICE "dist/$name/"
rm -rf "dist/$name/vendor/bin"
# marks the copy as managed, so it can update itself once its repository is in the list
printf '{"repo":"non7top/%s","version":"%s"}\n' "$name" "$version" > "dist/$name/.$name.json"
# fixed order, owner and time, so the same commit gives the same bytes
tar -C dist --sort=name --owner=0 --group=0 --numeric-owner --mtime="@$(git log -1 --format=%ct)" \
    -cf - "$name" | gzip -n > "dist/$name-$version.tgz"
rm -rf "dist/${name:?}"
(cd dist && sha256sum ./*.tgz > SHA256SUMS)
