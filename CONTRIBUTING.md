# Contributing

Bug reports and pull requests are welcome. For a larger change, open an issue first so we can agree on the approach. Report security problems privately as described in [SECURITY.md](SECURITY.md).

## Set up

Clone the repository into `wp-content/plugins/mmg-checkout-woocommerce` on a WordPress site with WooCommerce active. There is no build step. Use MMG Sandbox credentials only.

## Test

```
bin/test.sh          # current PHP version
bin/test.sh --all    # PHP 7.4 to 8.4, needs Docker
```

This checks PHP and JavaScript syntax, runs the tests in `tests/` and confirms the version numbers match.

## Code

- PHP uses tabs. JavaScript uses two spaces.
- Escape output with `esc_html`, `esc_attr`, `esc_url` or `wp_kses_post`.
- Every form and AJAX handler checks a nonce and a capability before it reads other request data.
- Read settings with `MMGWC_Settings::get()` and write them with `MMGWC_Settings::update_partial_checked()`. This keeps `wp-config.php` overrides and encryption working.
- Add new secret settings to `MMGWC_Secure_Store::protected_keys()`.
- Use `$wpdb->prepare()` for every query with a variable in it.
- Change order data through WooCommerce CRUD methods so it works with both order storage types.
- Text is in plain UK English.

## Release

1. Set the same version in the plugin header, `MMGWC_VERSION` and the `Stable tag` in `readme.txt`.
2. Add the changes to `CHANGELOG.md` and `readme.txt`.
3. Merge to `main`, then run `bin/release.sh` from a clean checkout of `main` with `MMGWC_SIGNING_KEY_COMMAND` set to a command that prints the release signing key.

The script tests the code, builds the ZIP with its SHA-256 checksum and signature and publishes them as a GitHub release. Stores refuse a release without a valid signature. Stores are offered the update on their next WordPress update check.
