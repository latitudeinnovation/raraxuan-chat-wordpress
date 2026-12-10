#!/usr/bin/env bash
# Usage: bin/release.sh 1.2.0
# Sets the version in the three places, commits, tags v1.2.0 and pushes.
# GitHub Actions then builds the zip and publishes the release.
set -euo pipefail

VERSION="${1:?Usage: bin/release.sh 1.2.0}"
[[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "Version must look like 1.2.0"; exit 1; }
cd "$(dirname "$0")/.."

[ -z "$(git status --porcelain)" ] || { echo "Commit or stash your changes first."; exit 1; }

sed -i.bak -E "s/^( \* Version: +).*/\1$VERSION/" raraxuan-chat.php
sed -i.bak -E "s/(define\('RARAXUAN_CHAT_VERSION', ')[^']+/\1$VERSION/" raraxuan-chat.php
sed -i.bak -E "s/^Stable tag: .*/Stable tag: $VERSION/" readme.txt
rm -f raraxuan-chat.php.bak readme.txt.bak

git add raraxuan-chat.php readme.txt
git commit -m "release: v$VERSION"
git tag "v$VERSION"
git push origin HEAD "v$VERSION"
echo "Pushed v$VERSION. Release appears at Actions → Release in about a minute."
