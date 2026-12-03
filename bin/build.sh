#!/usr/bin/env bash
# Build the installable ZIP and its checksum in build/ from the committed files.
set -euo pipefail
cd "$(dirname "$0")/.."

version=$(sed -nE 's/^ \* Version: *//p' mmg-checkout-woocommerce.php)
name="mmg-checkout-woocommerce-v${version}.zip"

rm -rf build
mkdir -p build/mmg-checkout-woocommerce
git archive HEAD mmg-checkout-woocommerce.php uninstall.php readme.txt LICENSE includes assets | tar -x -C build/mmg-checkout-woocommerce
find build -type d -exec chmod 755 {} +
find build -type f -exec chmod 644 {} +

cd build
zip -qrX "$name" mmg-checkout-woocommerce
sha256sum "$name" > "$name.sha256"
# Fixed name for the "latest" download link. WordPress installs the versioned ZIP.
cp "$name" mmg-checkout-woocommerce.zip
rm -rf mmg-checkout-woocommerce
cat "$name.sha256"
