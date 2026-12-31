#!/usr/bin/env bash
# Publish the version on main as a GitHub release. Stores see it on their next update check.
set -euo pipefail
cd "$(dirname "$0")/.."

git fetch -q origin main --tags
if [ -n "$(git status --porcelain)" ] || [ "$(git rev-parse HEAD)" != "$(git rev-parse origin/main)" ]; then
	echo "Release from a clean checkout of origin/main."
	exit 1
fi

if [ -z "${MMGWC_SIGNING_KEY_COMMAND:-}" ]; then
	echo "Set MMGWC_SIGNING_KEY_COMMAND to a command that prints the release signing key."
	exit 1
fi

version=$(sed -nE 's/^ \* Version: *//p' mmg-checkout-woocommerce.php)
tag="v${version}"
if ! [[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
	echo "Version $version must have three parts, such as 2.17.0."
	exit 1
fi
if git rev-parse -q --verify "refs/tags/$tag" >/dev/null; then
	echo "$tag already exists. Raise the version first."
	exit 1
fi

# Set MMGWC_TEST_COMMAND to run the tests on another machine.
bash -c "${MMGWC_TEST_COMMAND:-bash bin/test.sh --all}"
bash bin/build.sh

name="mmg-checkout-woocommerce-v${version}.zip"
awk -v heading="## [$version]" 'index($0, heading) == 1 { found = 1; next } found && /^## \[/ { exit } found' CHANGELOG.md > build/notes.md
if ! grep -q '[^[:space:]]' build/notes.md; then
	echo "CHANGELOG.md has no notes for $version."
	exit 1
fi

bash -c "$MMGWC_SIGNING_KEY_COMMAND" | php bin/sign.php "$version" "build/$name" > "build/$name.sig"

# One command uploads every file before the release becomes visible.
gh release create "$tag" "build/$name" "build/$name.sha256" "build/$name.sig" build/mmg-checkout-woocommerce.zip \
	--target "$(git rev-parse HEAD)" --title "$tag" --notes-file build/notes.md --latest
