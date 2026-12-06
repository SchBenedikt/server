#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 Aloha Social contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Re-vendor @alohasocial/ui from a core checkout.
#
# Usage: ui/scripts/sync-shared-ui.sh [path-to-core-repo]
#
# Defaults to ../core next to this repository. The script builds the core
# ui package, copies its dist/ into ui/shared-ui/, records the core commit
# in ui/shared-ui/REVISION and reminds you to rebuild the host bundle.
set -euo pipefail

server_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
core_root="$(cd "${1:-$server_root/../core}" && pwd)"
shared="$server_root/ui/shared-ui"

if [ ! -f "$core_root/ui/package.json" ]; then
	echo "error: $core_root does not look like a core checkout (ui/package.json missing)" >&2
	exit 1
fi
if [ ! -d "$core_root/.git" ] && ! git -C "$core_root" rev-parse --git-dir >/dev/null 2>&1; then
	echo "error: $core_root is not a git checkout; REVISION needs the core commit" >&2
	exit 1
fi

echo "== building @alohasocial/ui in $core_root/ui"
(
	cd "$core_root/ui"
	npm ci --no-audit --no-fund
	npm run build
)

echo "== copying dist into $shared"
rm -rf "$shared/dist"
cp -r "$core_root/ui/dist" "$shared/dist"

revision="$(git -C "$core_root" rev-parse HEAD)"
printf '%s\n' "$revision" > "$shared/REVISION"
echo "recorded core revision $revision"

for file in package.json LICENSE README.md; do
	if ! diff -q "$core_root/ui/$file" "$shared/$file" >/dev/null 2>&1; then
		echo "warning: ui/$file differs between core and the vendored copy; review before committing" >&2
	fi
done

cat <<EOF

Done. Next steps:
  (cd "$server_root/ui" && npm run build)   # rebuild public/ui/app.js + app.css
  git add ui/shared-ui public/ui && git commit
EOF
