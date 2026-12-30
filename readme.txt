=== Moda Interact ===
Contributors: modainteract
Tags: woocommerce, store-management
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.1.12
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Recover abandoned WooCommerce checkouts with branded WhatsApp messages, targeted coupons, and AI-assisted conversations.

== Description ==

Moda Interact helps you bring shoppers back to abandoned WooCommerce checkouts. Connect your store and enable recovery. When shoppers opt in at checkout, Moda Interact can send them branded WhatsApp messages. Moda Interact handles the WhatsApp Business setup, sending number, and message templates.

= How it works =

1. **Choose when to reach out.** Automate recovery messages or review abandoned checkouts and decide which shoppers to contact. Prioritise higher-value baskets and include an eligible WooCommerce coupon in the first message so the shopper can return to checkout with the discount applied.
2. **Recommend products from your store.** When a shopper replies, the AI can look up products in your WooCommerce catalogue and use the conversation to suggest a relevant option. For example, if a shopper wants a lower-priced alternative to an item in their basket, the AI can search your catalogue for a match.
3. **Answer questions using Merchant Knowledge.** On supported plans, add webpages or upload CSV or Excel files in **Recovery settings → Merchant Knowledge**. The AI can refer to your FAQs, delivery information, and return policies when answering questions on WhatsApp.
4. **Take over in your own language.** The AI replies in the shopper’s language. If a shopper writes in French and you work in German, you can read their messages in German, take over, and translate your replies into French before sending. Hand the chat back to the AI whenever you’re ready. Text messages are moderated throughout.

From the Moda Interact page in WooCommerce Admin, you can configure the shopper’s WhatsApp consent prompt, review recovery activity, and manage your plan and recovery credits.

The browser application calls the local WordPress REST API. The PHP runtime stores the installation credential server-side and makes authenticated HTTPS requests to the Moda Interact service; the credential is not exposed to browser JavaScript.

[Source code and build instructions](https://github.com/kodjobaah/moda-interact-woocommerce) are available in the public GitHub repository.

== External services ==

Selecting **Connect Moda Interact** authorizes this plugin to connect the store to the Moda Interact hosted service at https://api.modainteract.com. It sends the WordPress site URL and installation identity when connecting. After connection, the plugin sends merchant settings and checkout and order activity, including basket contents and value, available shopper contact details, and WhatsApp consent records. The service uses this information to identify and restore abandoned checkouts, check outreach eligibility, and report recovery activity. Checkout activity can be sent before a shopper opts in to WhatsApp messages. The service requires recorded WhatsApp consent before sending recovery messages.

When a merchant approves WooCommerce read access, Moda Interact can also read the store information covered by that approval, such as the product and coupon catalogue. Merchant Knowledge web addresses and uploaded files are sent when the merchant adds them. The hosted service uses Meta's WhatsApp Business Platform to deliver messages and receive replies. The Moda Interact privacy policy describes the use of AI and translation providers. The PHP runtime sends the installation credential in an HTTPS Authorization header.

When a merchant on direct billing chooses a paid plan or credit pack, the plugin opens a Stripe-hosted payment page. Stripe receives payment and billing details entered on that page. The merchant's WooCommerce checkout continues to use the store's configured payment methods.

Moda Interact privacy policy: https://www.modainteract.com/privacy.html
Moda Interact terms: https://www.modainteract.com/terms.html
WhatsApp Business terms: https://www.whatsapp.com/legal/business-terms
Stripe privacy policy: https://stripe.com/privacy

The plugin does not initiate a Moda service request merely because it is installed or activated. A connection request is initiated by an administrator, and the merchant bootstrap request is made when the connected overview is loaded.

== Installation ==

1. Install Moda Interact through the WordPress Plugins screen, or upload the plugin ZIP through that screen.
2. Activate Moda Interact and WooCommerce.
3. Open Moda Interact from the WooCommerce Admin navigation and connect the store as an administrator.

== Frequently Asked Questions ==

= Does the plugin send the installation credential to the browser? =

No. The credential remains in server-side WordPress storage and is used by PHP for authenticated HTTPS requests.

= Does installing or activating the plugin connect the store automatically? =

No. An administrator must initiate connection from the Moda Interact page.

= Does deactivating the plugin erase the connection? =

No. Deactivation preserves the locally stored connection record.

== Changelog ==

= 0.1.12 =
* Show the character count and enforce the server-provided limit for merchant replies in WooCommerce.

= 0.1.11 =
* Preserve international checkout phone numbers when the billing country differs.

= 0.1.9 =
* Use WordPress escaping functions in checkout recovery forms and clarify the external-service disclosure.

= 0.1.8 =
* Preserve the shopper's WhatsApp consent choice through checkout and billing phone edits.

= 0.1.7 =
* Keep confirmed WhatsApp consent selected when a shopper reopens the same checkout and edits their billing phone.

= 0.1.6 =
* Keep WhatsApp consent checked and record a fresh grant when the billing phone changes.

= 0.1.5 =
* Improve the WordPress listing and admin description to explain checkout recovery, AI product recommendations, Merchant Knowledge, and multilingual handover.

= 0.1.4 =
* Let merchants resume or cancel unfinished Stripe top-up checkouts

= 0.1.3 =
* Preserve WhatsApp consent when shoppers correct their billing phone during checkout, and record later unchecks and fresh opt-ins in order.

= 0.1.2 =
* Include the GPLv3 license and link to the plugin source and build instructions.
* Improve compatibility with WordPress plugin checks for checkout, recovery, and API handling.
* Accept the shared Italian label Email in localization checks.
* Align the translation domain with the `modainteract` WordPress.org slug.

= 0.1.1 =
* See the [GitHub release notes](https://github.com/kodjobaah/moda-interact-woocommerce/releases/tag/v0.1.1).

= 0.1.0 =
* Initial Moda Interact WooCommerce distribution candidate.
