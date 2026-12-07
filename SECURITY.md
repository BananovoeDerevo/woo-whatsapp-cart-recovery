# Security policy

## Paid product

Woo WhatsApp Cart Recovery is a paid commercial plugin. Production use
requires a licence from SK422 — contact **[@sk422 on Telegram](https://t.me/sk422)**.

## Reporting a vulnerability

Please report suspected vulnerabilities privately to
**[@sk422 on Telegram](https://t.me/sk422)**. Include:

- affected version and file/function;
- a minimal reproduction;
- impact and whether exploit code exists;
- your contact details for coordination.

Please do not open a public issue with exploit details before the licensor
has had a reasonable chance to review and prepare a fix.

## Handling notes for site owners

- Keep WordPress, WooCommerce and this plugin updated.
- Restrict the **WooCommerce → Cart Recovery** page to trusted administrators
  (`manage_woocommerce` capability holders).
- Treat Meta/Twilio credentials as secrets. Rotate them if staff changes or
  if an admin account may have been compromised.
- Test in Dry run mode before enabling live WhatsApp sends.
