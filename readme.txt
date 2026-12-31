=== MMG Checkout for WooCommerce ===
Contributors: revampedgy
Tags: mmg, guyana, payment gateway, mobile money, woocommerce
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 2.21.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

Accept MMG (Mobile Money Guyana) payments in WooCommerce on the classic and block checkout.

== Description ==

MMG Checkout for WooCommerce lets stores in Guyana take MMG payments online. Customers choose MMG at checkout, pay on MMG's secure page and return to your store, where the order updates automatically.

= At checkout =

* Works with the classic checkout and the WooCommerce block checkout
* Shows customers a short guide to the MMG login page
* Can send a payment request to the customer's MMG app, using MMG's optional Merchant Initiated API
* Can accept an MMG transfer to your merchant number: the customer, or someone paying for them, enters the MMG transaction ID at checkout and the order waits on hold until you find the payment in the MMG merchant portal (classic checkout and Guyana dollars only)
* Converts other currencies to Guyana dollars for stores that do not sell in GYD

= For the store =

* Fills in your account details from the ZIP file MMG sends you
* Switches between Test and Live payments
* Payment requests: send a customer a secure link to pay an invoice
* QR payments: print or share a code for a fixed amount or a product
* Subscriptions: renewal reminders with a payment link
* Payment exports, a monthly summary and an analytics page
* Payment checks on the order screen, setup diagnostics and redacted support files
* Control over which staff roles can use each tool

Subscriptions are reminders. The customer approves each payment, so MMG is never charged automatically.

= What you need =

* An MMG Merchant Checkout account. MMG Merchant Services provides the Sandbox and Live account files.
* WooCommerce 7.0 or newer
* The OpenSSL extension for PHP, which most hosts include

== Installation ==

1. Go to Plugins → Add New Plugin → Upload Plugin, upload the ZIP and activate it.
2. Go to MMG Checkout → Settings. Copy the Response URL and send it to MMG Merchant Services when you request your account files.
3. Open MMG account and upload the Sandbox ZIP from MMG.
4. Turn on Accept MMG payments and place a test order.
5. Upload the Live ZIP, then switch the payment mode to Live.

== Frequently Asked Questions ==

= Why does MMG not show at checkout? =

Open MMG Checkout → Settings. The status at the top says what is missing.

= An order is stuck on Pending payment. What do I do? =

Open the order and select Verify payment. This needs the optional Merchant Initiated API details. Without them, check the transaction in your MMG dashboard.

= MMG shows paid but the order did not change. Why? =

Check that MMG has the same Response URL as your settings page. Also check that the account details match the payment mode.

= Payments stopped working after I changed the mode. Why? =

Test details only work in Test mode and Live details only work in Live mode. Upload the ZIP for the mode you use.

= Does it charge customers automatically? =

No. Subscriptions send a reminder with a payment link. The customer approves each payment.

= Can my store sell in US dollars? =

Yes. Turn on conversion under Settings → Currency. The order is charged in Guyana dollars at the current rate, rounded to the nearest 100 GYD.

= Where are my MMG keys kept? =

Keys and passwords are encrypted in your WordPress database. You can also set them in wp-config.php. They are never written to the logs.

== Changelog ==

= 2.21.1 =

* QR links keep working when the store or its cache plugin empties the cache.
* Stores that convert to GYD get a warning when the exchange rate cannot be updated, before customers can no longer pay with MMG.
* Fixed: an MMG transfer order whose payment belongs to another order goes on hold, even when the request that found this out was cut off.
* Fixed: a short database fault no longer lets a new order use the MMG transaction ID of an existing order.

= 2.21.0 =

* Fixed: staff can save, verify and resend MMG orders again from the order screen.
* Fixed: a payment is finished even when the request that reported it was cut off, and WooCommerce no longer cancels an order whose MMG payment is still being checked.
* Fixed: the payment link in subscription reminders works. Before, WooCommerce did not accept it in plain text email.
* Fixed: a paid renewal counts when its product was switched off or deleted, and cancelling a subscription closes its open renewal order.
* Fixed: QR codes for links over 106 characters can be scanned, and each customer of a link that takes many payments gets their own order.
* Analytics and exports count all three MMG payment methods and only paid orders, so totals can differ from earlier versions.
* A subscription renewed early keeps the days already paid for.
* "Stop after missed periods" now allows the number you set. It stopped one period early.
* Settings show when MMG refuses the API sign-in and when a payment arrived for a deleted order.

= 2.20.0 =

* New payment method: MMG transfer with a transaction ID. The customer, or someone paying for them, sends the total to your MMG merchant number in the MMG app and enters the transaction ID at checkout. The order waits on hold until you find the payment in the MMG merchant portal. Classic checkout only.
* One live MMG payment now pays one order across MMG Checkout, approval requests and MMG transfer, even when the settings or API host change. A transaction ID already used by another order is refused; the ID of an order that was deleted can be used again after a warning to check the payment date.

= 2.19.2 =

* Fixed: bookings paid with MMG Checkout failed in booking plugins such as Amelia, because the saved payment method name included the logo's HTML. The name is now plain text.
* Orders placed with earlier versions show "MMG Checkout" instead of HTML.

= 2.19.1 =

* Security: only administrators can change the MMG account details, including through WooCommerce's Payments screen and REST API.
* The Importer is for administrators only. It now refuses key files that cannot be read.
* Without MMG Transaction Lookup, the order note asks staff to check the amount in the MMG merchant portal.
* An MMG payment for an order put on hold during payment now completes the order.
* Payment responses that wait for a busy order are retried instead of going to manual review.

= 2.19.0 =

* Every MMG Checkout admin page uses the design of the settings page and works on phones.
* The menu lists daily work first. Role Manager is now Staff access and Features Manager is now Features.
* Payment requests and subscriptions can be filtered by status, with counts.
* The product and customer search boxes on Create payment request and Subscriptions load again.
* Stop after missed periods in the subscription settings is saved.

= 2.18.0 =

* Subscription renewals can be paid with MMG app approval.
* While a renewal payment is being checked, the customer is not asked to pay again.
* With Lock renewal price on, renewals charge the locked price. A one-off coupon no longer lowers it.
* Send reminder says when no reminder was sent.
* Security: one-click and automatic updates need a valid Revamped GY release signature.

= 2.17.0 =

* New settings page with clear sections, a payment status and a layout that works on phones.
* Settings save without reloading the page. Only the fields you change are saved.
* The MMG ZIP file can be uploaded on the settings page. Test and Live details each have their own tab.
* Wrong keys and addresses are reported beside the field before anything is saved.
* Manage under WooCommerce → Settings → Payments opens the new page, and the switch there now controls app approval.
* An imported account works without entering the MMG checkout address.
* The MMG logo has the right size beside app approval on the classic checkout.
* Checkout loads a much smaller MMG logo file.
* A locked or rejected MMG API sign-in is reported to the store, and the customer is asked to choose another way to pay.
* A one-time QR link reuses its unpaid order when two people open it at the same moment.
* Every field on the admin pages has a label for screen readers.
* The Logs page works with current WooCommerce versions.
* Expired payment requests and renewal links no longer take payment. Payment requests accept MMG only.
* A cancelled payment no longer closes a QR link, a payment request, a renewal link or an order created by staff.
* Security: credentials are encrypted on every save and are never returned by the WooCommerce REST API.
* Security: My Invoices and My Subscriptions show only records linked to the signed-in account.
* Security: MMG sign-ins pause after a rejection and app approval requests are limited.
* Security: test payments cannot pay orders in a live store and unusual exchange rates are refused.
* Security: safer CSV exports, staff access, updates and uninstall.
* Tested with WooCommerce 11.3.

= 2.16.3 =

* Updates keep the plugin in the folder it was installed in, so a site that installed from a renamed folder stays active after updating.
* Added the Update URI header so WordPress never offers a wordpress.org plugin with the same slug as an update.
* The subscribers CSV export protects cells against spreadsheet formulas, as the payments export already did.
* The CSV exports no longer raise PHP 8.4 deprecation notices.
* Release packages contain only the files the plugin needs, and each release also has a fixed-name copy for the latest download link.
* Tested with WordPress 7.1 and WooCommerce 11.2.

= 2.16.2 =

* Restored normal hosted checkout when optional Merchant Initiated API fields are empty.
* Accepted the encrypted MMG Checkout Response using exact session, mode, order and transaction checks.
* Renamed the shared optional fields to Merchant Initiated API and removed the extra authorisation checkbox.
* Kept Transaction Lookup as an additional check when its documented fields are configured.
* Preserved stored merchant settings during the update.
* Imported optional Sandbox and Live Merchant Initiated Postman environments in MMG's JSON field order.
* Made definitely rejected approval requests retryable while keeping uncertain requests protected from duplicates.
* Replaced both hosted walkthrough images and added the OTP step.
* Prevented repeated public QR requests from creating unbounded or duplicate payable orders.
* Restricted payment-request links and renewal links to the correct object and customer.
* Expanded support-bundle redaction for API headers, tokens, passwords and private keys.

= 2.16.1 =

* Separated shared API fields from approval-only settings.
* Prevented protected plaintext and encrypted storage values from appearing in settings forms.
* Preserved stored credentials when replacement fields are left blank and flagged unreadable values for re-entry.

Older versions are listed in the [full changelog](https://github.com/Revamped-GY/MMG-Checkout-Woocommerce-Guyana/blob/main/CHANGELOG.md).

== Upgrade Notice ==

= 2.21.1 =
QR links outlive an emptied cache, and stores that convert to GYD are warned about an old exchange rate. Your settings are kept.

= 2.21.0 =
Fixes the order screen, subscription payment links and payments whose confirmation was cut off. Totals in Analytics now count all MMG methods. Your settings are kept.

= 2.20.0 =
Adds an optional MMG transfer payment method, off until you turn it on and enter your MMG merchant number. One live MMG payment now pays one order across all MMG payment methods. Your settings are kept.

= 2.19.2 =
Fixes bookings paid with MMG Checkout in Amelia and other booking plugins. Your settings are kept.

= 2.19.1 =
Security update. Only administrators can change the MMG account details. Your settings are kept.

= 2.17.0 =
New settings page and a security update. Your saved settings and MMG account details are kept.
