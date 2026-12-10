=== MAXFI Payments for WooCommerce ===
Contributors: maxfipayments
Tags: payments, credit card, woocommerce, azerbaijan, payment gateway
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept card payments on the MAXFI payment page or in the MAXFI widget. Card details never touch your website.

== Description ==

MAXFI Payments adds the MAXFI payment method to WooCommerce.

* **Card details stay with MAXFI.** The customer enters the card on the MAXFI payment page or in the MAXFI widget window. Your website never receives card numbers.
* **Connect in one click.** Press "Connect website", approve the connection in the MAXFI merchant portal, and the keys are saved automatically. Entering keys by hand is still possible.
* **Reliable order statuses.** An order becomes paid only after a signed MAXFI event or a status check with MAXFI. Returning to the "thank you" page does not mark an order as paid. Orders that wait longer than 15 minutes without an event are checked automatically.
* **Refunds from the order screen.** Full and partial refunds are sent to MAXFI; a repeated click does not refund twice. Refunds made in the MAXFI merchant portal are recorded in WooCommerce.
* **Block checkout and classic checkout.** Works with the WooCommerce Cart and Checkout blocks and with the classic shortcode checkout. Compatible with High-Performance Order Storage (HPOS).
* **Test mode.** With a test key, payments go to the MAXFI sandbox and no money is charged. Test mode is clearly marked in the settings and on the checkout.
* **Languages.** The payment page opens in the language of your website (Azerbaijani, Russian or English). Translations of the plugin come from translate.wordpress.org.

You need a MAXFI merchant account. Live payments become available after MAXFI enables them for your account; until then the plugin works in test mode.

= External services =

This plugin connects to the MAXFI payment service (`https://maxfi-api.exezine.az`), operated by M.A.X SİSTEMLƏRİ PLYUS LLC. It is required to accept payments.

Data sent and when:

* When you press "Connect website": your website address, webhook address, website name, plugin, WordPress and WooCommerce versions and language. No key is sent.
* When a customer pays: order amount, currency, order number, website language, return addresses and the customer's billing email.
* When you refund an order: payment identifier, amount and the reason you entered.
* Once a day and after an update: plugin, WordPress, WooCommerce and PHP versions, time of the last MAXFI event and configuration problems (for example, a store currency that is not enabled in MAXFI), so you can see in the MAXFI merchant portal that the website works.
* MAXFI sends payment events to `https://your-site/?wc-api=maxfi`; each event is signed and checked.

In widget mode the customer's browser loads the MAXFI widget script from `https://maxfi-api.exezine.az/widget/v1/maxfi.js`.

Terms of use: https://dev.exezine.az/legal/terms
Privacy policy: https://dev.exezine.az/legal/privacy

== Installation ==

1. Install and activate WooCommerce.
2. Install and activate MAXFI Payments.
3. Open WooCommerce → Settings → Payments → MAXFI.
4. Press "Connect website" and approve the connection in the MAXFI merchant portal. Keep the settings page open until it reloads.
5. Enable the payment method and save.

Your website must open over https: MAXFI sends payment events only to https addresses.

To enter keys by hand instead, create keys in the MAXFI merchant portal (Developers → API keys), paste them in the "Keys entered by hand" section and set the webhook URL shown on the settings page in the merchant portal.

== Frequently Asked Questions ==

= Does my website handle card data? =

No. Card details are entered only on the MAXFI side (payment page or widget window).

= Which currencies are supported? =

The currencies enabled for your MAXFI payment channel. If the store currency is not enabled, the payment method is hidden on the checkout and the problem is shown in the MAXFI merchant portal.

= How do I test? =

Use the test mode and the MAXFI test cards, for example 4242 4242 4242 4242 (successful payment) or 4000 0000 0000 0002 (declined).

= What happens if I disconnect the website? =

The plugin removes all MAXFI keys from your site (connected and entered by hand) and turns the payment method off. Also disconnect the website in the MAXFI merchant portal (Integrations → Connected websites) so its keys stop working.

== Changelog ==

= 1.0.0 =
* First release: MAXFI payment page and widget, "Connect website", signed webhooks, automatic status checks, refunds, block checkout, HPOS.

== Upgrade Notice ==

= 1.0.0 =
First release.
