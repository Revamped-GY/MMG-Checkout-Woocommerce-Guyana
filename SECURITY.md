# Security Policy

MMG Checkout for WooCommerce handles live payment data. Please treat any potential issue accordingly.

## Reporting a vulnerability

If you find a security issue, do not open a public GitHub issue. Use [Report a vulnerability](https://github.com/Revamped-GY/MMG-Checkout-Woocommerce-Guyana/security/advisories/new) on GitHub or email **support@revamped.gy** with the subject line `MMG Checkout security`.

A useful report contains:

- The plugin version (see WP Admin → Plugins, or `MMGWC_VERSION` in `mmg-checkout-woocommerce.php`)
- WordPress and WooCommerce versions
- PHP version
- A short description of the impact and the steps to reproduce
- Any logs, requests or order ids that help verify the issue (with secrets redacted)

You will get an acknowledgement within five working days. If the issue is confirmed, we will agree a disclosure timeline before any public details are shared.

## In scope

- The MMG payment gateway and its callback handler
- The credential importer, settings storage and at-rest encryption
- The self-hosted updater and any package integrity checks
- The QR Payments, Payment Requests, Subscriptions and Support Bundle modules
- The custom REST or AJAX endpoints exposed by the plugin

## Out of scope

- Third-party plugins, themes or hosting issues that are not caused by this plugin
- Vulnerabilities in WordPress core or WooCommerce core (please report those upstream)
- Misconfigured credentials supplied by the merchant (for example a leaked private key the merchant pasted into a public document)
- Issues that require a malicious administrator with `manage_options` to be useful, since that role can already modify any plugin file

## Hardening guidance for stores

- Keep `MMGWC_LIVE_PRIVATE_KEY` and the other live credentials out of the database where possible by defining them as constants in `wp-config.php`. The Diagnostics page lists every supported constant.
- Run WordPress and WooCommerce on the latest stable releases. Keep PHP on a supported branch.
- Limit which roles can open Settings, Logs, Support bundle, Features and Staff access. Only administrators can give that access, change the MMG account details or use the Importer.
- Review the access tokens, webhook secrets and API credentials any other plugin holds. Compromise of a different plugin can still expose payment data on the same site.

## What the plugin already does

- Encrypts protected settings (private keys, secret keys, API credentials) at rest using AES-256-GCM derived from `AUTH_KEY` and `SECURE_AUTH_SALT`. Existing plaintext values from older versions are still readable.
- Never logs raw tokens, secret keys or PEM blocks. The logger redacts known sensitive keys, bearer headers and PEM blocks recursively.
- Verifies the host of the update package, refuses non-HTTPS download URLs and requires the exact release ZIP name.
- Requires and verifies the update package SHA-256 and an Ed25519 release signature before WordPress can unpack or install it. The private key is not stored on GitHub or on a web server.
- Lets only administrators change the MMG account details (payment mode, merchant and client IDs, keys, MMG addresses and API credentials), on the plugin's pages and through WooCommerce's Payments screen and REST API.
- For hosted checkout, accepts the documented decrypted Checkout Response only when its random per-checkout merchant transaction ID, credential mode, MMG transaction ID and immutable order and merchant snapshot all match. Optional Transaction Lookup is also required to match when it reports a final transaction state. The Checkout Response does not state the amount, so without a Lookup answer the order note asks staff to check the amount in the MMG merchant portal.
- For Merchant Initiated checkout, keeps the order unpaid until Transaction Lookup matches the immutable amount, currency, merchant, mode and transaction identifiers and reports a completed payment.
- Returns a single generic error for any decryption failure to avoid oracle leakage.
- Uses POST plus a nonce or an exact order-key capability for state-changing customer and admin actions, so authorisation values do not leak in referer or browser history.
- Treats all customer and webhook input as untrusted.
- Keeps credentials out of WooCommerce REST API responses and encrypts them on every save.
- Pauses MMG sign-ins after a rejection and limits app approval requests for each phone and address.
- Refuses exchange rates outside a fixed range or far from the last good rate.

## WooCommerce concurrency boundary

The plugin serialises its own payment paths with a per-order lock and reloads the WooCommerce order before and after settlement. WooCommerce does not provide a legacy-storage and HPOS compatible compare-and-set operation for the final `payment_complete()` write. An administrator, REST request, automation or another gateway can therefore change the same order after the final plugin read. If the plugin detects a changed or closed order, it preserves the authenticated MMG settlement evidence, keeps the competing WooCommerce state and requires manual review. It does not ask the customer to pay again.

Site-specific integrations should use WooCommerce CRUD methods and should avoid changing an order while an MMG payment is being verified.

## Supported versions

Only the latest release receives security fixes. WordPress offers it as a normal plugin update.

## Published advisories

There are no published advisories for this plugin.
