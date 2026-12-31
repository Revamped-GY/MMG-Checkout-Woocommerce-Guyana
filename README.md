# MMG Checkout for WooCommerce

Accept MMG (Mobile Money Guyana) payments in your WooCommerce store. Customers choose MMG at checkout, pay on MMG's secure page and return to your store, where the order updates automatically.

[Download the latest version](https://github.com/Revamped-GY/MMG-Checkout-Woocommerce-Guyana/releases/latest/download/mmg-checkout-woocommerce.zip) · [Changelog](CHANGELOG.md) · [Plugin page](https://revamped.gy/mmg-woocommerce-plugin-guyana)

![MMG Checkout settings in WordPress](.github/images/settings.png)

## What it does

**At checkout**

- Adds MMG to the classic checkout and the WooCommerce block checkout
- Shows customers a short guide to the MMG login page
- Can also send a payment request to the customer's MMG app, using MMG's Merchant Initiated API
- Converts other currencies to Guyana dollars for stores that do not sell in GYD

**For the store**

- Fills in your account details from the ZIP file MMG sends you
- Switches between Test and Live payments
- Payment requests: send a customer a secure link to pay an invoice
- QR payments: print or share a code for a fixed amount or a product
- Subscriptions: renewal reminders with a payment link
- Payment exports, a monthly summary and an analytics page
- Payment checks on the order screen, setup diagnostics and redacted support files
- Control over which staff roles can use each tool

Subscriptions are reminders. The customer approves each payment, so MMG is never charged automatically.

## Requirements

| | Minimum | Tested up to |
|---|---|---|
| WordPress | 6.0 | 7.1 |
| WooCommerce | 7.0 | 11.3 |
| PHP | 7.4 | 8.4 |

You also need the OpenSSL extension for PHP and an MMG Merchant Checkout account. MMG Merchant Services provides the Sandbox and Live account files.

## Install

1. Download [mmg-checkout-woocommerce.zip](https://github.com/Revamped-GY/MMG-Checkout-Woocommerce-Guyana/releases/latest/download/mmg-checkout-woocommerce.zip).
2. In WordPress, go to **Plugins → Add New Plugin → Upload Plugin**, upload the ZIP and activate it.
3. Go to **MMG Checkout → Settings**. Copy the **Response URL** and send it to MMG Merchant Services when you request your account files.
4. Open **MMG account** and upload the Sandbox ZIP from MMG.
5. Turn on **Accept MMG payments** and place a test order.
6. Upload the Live ZIP, then switch the payment mode to **Live**.

## Updates

WordPress shows new versions on the Plugins and Updates pages, like any other plugin. Turn on automatic updates for MMG Checkout to install them without a click. Each update is checked against its SHA-256 checksum and the Revamped GY release signature before WordPress installs it.

## Solving common problems

| Problem | What to do |
|---|---|
| MMG does not show at checkout | Open **MMG Checkout → Settings**. The status at the top says what is missing. |
| An order stays on Pending payment | Open the order and select **Verify payment**. This needs the optional Merchant Initiated API details. Without them, check the transaction in your MMG dashboard. |
| MMG shows paid but the order did not change | Check that MMG has the same Response URL as your settings page. |
| Payments fail after changing mode | Test details only work in Test mode and Live details only work in Live mode. Upload the matching ZIP. |
| The MMG page stops after switching between Login and QR | Return to checkout and place the order again. This starts a fresh MMG session. |

For more help, go to **MMG Checkout → Support Bundle** and send the file to [Revamped GY](https://revamped.gy). Passwords and keys are removed from it.

## For developers

Settings can be set in `wp-config.php` instead of the database. The Diagnostics page lists the account and API constants.

| Filter | Purpose |
|---|---|
| `mmgwc_gateway_icon_url` | Change the logo at checkout |
| `mmgwc_allowed_api_hosts` | Allow another MMG API domain |
| `mmgwc_allowed_checkout_hosts` | Allow another MMG checkout domain |
| `mmgwc_checkout_session_reuse_seconds` | Change how long a new MMG session can be reused. The default is 15 seconds. |
| `mmgwc_github_repo` | Read updates from a fork |
| `mmgwc_update_public_keys` | Accept releases signed with the key of a fork |

MMG's own documentation covers [Merchant Checkout](https://mmg.gy/developer/Merchant%20Checkout.html) and the [Merchant Initiated API](https://mmg.gy/developer/Merchant%20Initiated.html). See [CONTRIBUTING.md](CONTRIBUTING.md) to work on the code.

## Security

Keys and passwords are encrypted in the database and kept out of the logs. Report security problems privately, as described in [SECURITY.md](SECURITY.md).

## Licence

[GPL version 2](LICENSE) or later. Built and maintained by [Revamped GY](https://revamped.gy). The MMG name and logo belong to MMG.
