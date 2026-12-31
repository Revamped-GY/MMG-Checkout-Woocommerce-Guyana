#!/usr/bin/env bash
# Check the plugin with the current PHP, or with every supported PHP version:
#   bin/test.sh
#   bin/test.sh --all    (needs Docker)
set -euo pipefail
cd "$(dirname "$0")/.."

if [ "${1:-}" = "--all" ]; then
	for version in 7.4 8.0 8.1 8.2 8.3 8.4; do
		docker run --rm -v "$PWD:/plugin:ro" -w /plugin "php:${version}-cli" bash bin/test.sh
	done
	exec bash bin/test.sh
fi

if ! lint=$(find . -name '*.php' -not -path './build/*' -not -path './vendor/*' -print0 | xargs -0 -n1 php -l 2>&1); then
	grep -v '^No syntax errors' <<<"$lint"
	exit 1
fi

# Orders in classic storage are found with meta_key and meta_value only.
if grep -rn "'meta_query'" includes; then
	echo "WooCommerce ignores meta_query for orders in classic storage. Use meta_key and meta_value."
	exit 1
fi

for test in tests/run-*.php; do
	output=$(php "$test" 2>&1) || { echo "$output"; echo "Failed: $test"; exit 1; }
	if grep -qE '^(PHP )?(Warning|Notice|Deprecated|Fatal error):' <<<"$output"; then
		echo "$output"
		echo "PHP messages in: $test"
		exit 1
	fi
done

if command -v node >/dev/null; then
	for script in assets/js/*.js; do
		node --check "$script"
	done
fi

header=$(sed -nE 's/^ \* Version: *//p' mmg-checkout-woocommerce.php)
constant=$(sed -nE "s/^define\( 'MMGWC_VERSION', '(.+)' \);/\1/p" mmg-checkout-woocommerce.php)
stable=$(sed -nE 's/^Stable tag: *//p' readme.txt)
if [ "$header" != "$constant" ] || [ "$header" != "$stable" ] || ! grep -qF "## [$header]" CHANGELOG.md || ! grep -qF "= $header =" readme.txt; then
	echo "Version $header must match in the plugin header, MMGWC_VERSION, the Stable tag and both changelogs."
	exit 1
fi

echo "PHP $(php -r 'echo PHP_VERSION;'): all checks passed for version $header"
