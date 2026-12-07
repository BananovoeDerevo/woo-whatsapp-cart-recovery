# Woo WhatsApp Cart Recovery

> **Paid commercial plugin.** Production use requires a licence.
> To purchase or ask about setup/pricing, contact **[@sk422 on Telegram](https://t.me/sk422)**.

Woo WhatsApp Cart Recovery saves WooCommerce carts and reminds customers by
**WhatsApp** when checkout is interrupted, with an **email fallback**, optional
one-time discount coupons and a recovered-revenue dashboard.

It is deliberately narrow: one job — recover abandoned WooCommerce carts —
with a setup that a small store can finish without adopting a full marketing
automation suite.

## What's new in 0.5.0

- **Licence-key access** in **WooCommerce → Cart Recovery → Licence access**.
- Offline signed licence keys (domain-bound, with optional expiry) — no licence server or hosting required.
- Automatic **14-day trial** from first use; after the trial, live WhatsApp sending requires an active key. Cart capture, dashboard and email fallback remain available for evaluation.
- Seller tools in `tools/` to generate a signing keypair and issue keys to buyers.

## What's new in 0.4.0

- Diagnostics panel: plugin/WordPress/WooCommerce/PHP versions, next WP-Cron run, provider-configuration checks and the latest delivery error.
- One-click test email next to the WhatsApp test send.
- Per-record admin actions: **Resend now** and **Delete** from the recoveries table.
- Configurable maximum delivery attempts; records that keep failing stop retrying automatically as `failed` (manual resend still possible).

## What's new in 0.3.0

- Separate Meta template language codes for English, Spanish and Portuguese, selected automatically from the store/customer locale.
- If a customer changes their cart after a reminder was already sent, the reminder sequence resets and can remind them again about the updated cart.
- Data-retention cleanup: old records/logs are deleted and old converted orders are anonymised after the configured retention period.
- Admin CSV export of recovery records from **WooCommerce → Cart Recovery**.

## Features

- Saves carts on add-to-cart, cart changes and checkout field entry.
- Optional `[wacr_remember_cart]` form for the cart page (“save my cart and remind me”).
- Optional save-cart popup after add-to-cart for guests (skipped when checkout contact details are already known or the visitor dismisses it).
- Automatic reminder language from the WordPress locale (English/Spanish/Portuguese), falling back to the plugin setting — including separate approved Meta template language codes per language.
- Fresh reminder sequence if the cart contents/contact details change after a reminder was already sent.
- Configurable data retention (delete expired/opted-out records and logs; anonymise old converted orders) and admin CSV export.
- Inbound WhatsApp webhook for STOP/UNSUBSCRIBE-style opt-outs with Meta/Twilio signature verification.
- WhatsApp delivery through the merchant's own:
  - **Meta WhatsApp Cloud API**, or
  - **Twilio WhatsApp**.
- Safe **Dry run** mode: logs intended messages without sending anything.
- Email reminder/fallback through WordPress mail.
- Optional one-time percent coupon generated per recovery record.
- Secure recovery link: restores the saved cart (and coupon) in the customer's
  WooCommerce session, then redirects to cart or checkout.
- Dashboard under **WooCommerce → Cart Recovery**:
  saved carts, WhatsApp/email sends, recovered orders and recovered revenue.
- Message templates/localisation for English, Spanish and Portuguese.
- Delivery logs for troubleshooting provider responses.
- Diagnostics panel, test email, per-record resend/delete actions and a configurable maximum number of delivery attempts.
- Domain-bound signed licence keys with a 14-day trial for live WhatsApp sending (see “Licence keys”).

## Requirements

- WordPress 6.0+
- WooCommerce 8.0+
- PHP 8.0+ with the OpenSSL extension (used to validate licence keys; enabled on most WooCommerce hosts)
- A phone number and WhatsApp sending account with Meta or Twilio
- A pre-approved WhatsApp template if you send outside a provider session window

Provider message fees (Meta/Twilio) are billed by the provider to the
merchant's own account. They are not included in the plugin licence.

## Install

### From GitHub

Clone or download this repository, then copy the `woo-whatsapp-cart-recovery`
folder into:

```text
wp-content/plugins/woo-whatsapp-cart-recovery
```

Then activate **Woo WhatsApp Cart Recovery** in **Plugins**.

### As a ZIP

Create a ZIP whose root folder is `woo-whatsapp-cart-recovery`, then use
**Plugins → Add New → Upload Plugin** in WordPress.

## 10-minute setup

1. Go to **WooCommerce → Cart Recovery**.
2. Leave **Dry run** enabled and choose Meta or Twilio.
3. Add the optional shortcode `[wacr_remember_cart]` to your cart page and/or enable the add-to-cart popup.
4. Use **Send a test WhatsApp message** and **Send a test email** in the dashboard to validate settings; check the Diagnostics panel for missing provider fields or cron problems.
5. Configure timing, email fallback and coupons.
6. Optional but recommended: copy the inbound webhook URL from the dashboard into Meta or Twilio so STOP replies opt the customer out automatically.
7. In **Licence access**, either use the automatic 14-day trial or paste the licence key issued to your domain.
8. Disable **Dry run** only after the test succeeds and the licence status allows live sending.

### Meta WhatsApp Cloud API

1. Create a Meta app with WhatsApp Cloud API access.
2. Use a real sender phone number and a long-lived/system-user access token
   for production (temporary test tokens expire).
3. Create and approve a utility template, for example `cart_recovery`, with:
   - `{{1}}` — customer first name
   - `{{2}}` — recovery link
   - optional `{{3}}` — coupon code
4. In the plugin, enter the phone number ID, access token, template name and
   the EN/ES/PT template language codes for your approved translations.
   Set template variables to **3** only if your approved template really has
   a coupon variable and coupons are enabled.

### Twilio WhatsApp

1. Create a Twilio account and a WhatsApp sender (or use Twilio's approved
   sender flow for your number).
2. Recommended: create an approved content template and paste its Content SID
   (`HX...`) into the plugin. Variables `1`, `2`, `3` are name, link, coupon.
3. Enter Account SID, Auth Token and the WhatsApp From number in the plugin.
4. Without a Content SID the plugin sends a body message, which Twilio only
   accepts inside an open customer-care window.

## How it works

1. A customer adds items to the cart.
2. The plugin saves an item snapshot against the WooCommerce session/customer.
3. Email/phone are captured when the customer fills checkout fields, uses the
   optional remember-cart form or add-to-cart popup, or is logged in.
4. After the configured delay, the plugin sends a WhatsApp reminder.
   If WhatsApp fails, email fallback can be sent immediately; otherwise email
   is the second-step reminder after the configured hours.
5. The recovery link rebuilds the cart in the customer's session and applies
   the generated coupon when enabled.
6. When an order completes with the captured email/phone, the record is marked
   **converted** and its revenue is added to the dashboard total.

## Licence keys

- The plugin starts with a **14-day trial** for live WhatsApp sending from first use.
- After the trial, live WhatsApp sends require an active licence key; cart capture, the dashboard and email fallback remain available.
- Paste the key into **WooCommerce → Cart Recovery → Licence access**.
- Keys are signed offline for a specific domain (for example `shop.example.com`; `www.` is treated as the same host). A store move needs a replacement key — contact **[@sk422](https://t.me/sk422)**.
- No licence server is involved: validation happens locally with the embedded seller public key.

### Seller: issuing keys

The signing private key must never be committed or shared. It is git-ignored at `tools/license-private.pem` by default.

```powershell
# One-time: create the signing keypair, then paste the printed public key
# into includes/class-wacr-license.php (already done for the official build).
php tools/generate-keypair.php

# Issue a one-year key for a buyer's domain.
php tools/generate-license.php --domain=shop.example.com --customer=buyer@example.com --years=1

# Lifetime key / multiple domains.
php tools/generate-license.php --domain=shop.example.com,blog.shop.example.com --customer="Buyer Name" --lifetime
```

## Licence and purchase

This repository is source-available for evaluation and security review.
**Production use requires a paid licence.**

Contact: **[@sk422 on Telegram](https://t.me/sk422)**

Please mention:

- your store URL;
- whether you use Meta or Twilio;
- how many live stores need the licence;
- whether you need setup help.

## Privacy and compliance notes

- Only contact customers who provided their email/phone for their cart/checkout.
- Follow consent, opt-out, consumer-protection and messaging rules in every
  country you sell to; the merchant is responsible for lawful messaging.
- Provider credentials are stored in WordPress options. Protect the admin
  area, limit `manage_woocommerce` access and rotate tokens at the provider if
  staff changes.
- Retention cleanup runs from the scheduler: after the configured
  `data_retention_days` (minimum 30), expired/opted-out/active records and old
  logs are deleted, and converted orders are anonymised (customer/cart details
  removed while keeping the recovered-revenue total).
- WhatsApp template approval and provider account standing are controlled by
  Meta/Twilio and the merchant.

## Development

Syntax-check the PHP files:

```powershell
php -l woo-whatsapp-cart-recovery.php
php -l includes/helpers.php
php -l includes/class-wacr-whatsapp.php
php -l includes/class-wacr-admin.php
php -l uninstall.php
```

Run the dependency-free unit tests for phone normalisation, scheduling,
settings sanitisation, localised messages, Meta/Twilio senders, webhook
signatures/opt-out parsing and popup copy (HTTP is injected/mocked):

```powershell
php tests/run-unit-tests.php
```

## Roadmap

- Shopify version reusing the same recovery-link/alert model.
- Bulk CSV import of existing abandoned carts (where lawfully available).

## Support

Licence purchase, setup help and bug reports:

- **Telegram: [@sk422](https://t.me/sk422)**
- Security reports: see [SECURITY.md](SECURITY.md).
