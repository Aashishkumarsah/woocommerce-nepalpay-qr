# Contributing

Contributions, bug reports, and pull requests are welcome!

## Compatibility & Code Rules

Before opening a pull request, please follow these rules enforced by our CI suite:

1. **PHP 7.4+ Compatibility**: Avoid PHP 8.0+-only syntax (`str_contains()`, `str_starts_with()`, `str_ends_with()`, `?->`, `match()`).
2. **WooCommerce Override Signatures**: Do **not** add PHP return types or tighten parameter types on overridden WooCommerce parent methods (`WC_Payment_Gateway::process_payment($order_id)`, `WC_Payment_Gateway::is_available()`, `AbstractPaymentMethodType::is_active()`).
3. **WordPress Security Hygiene**:
   - Guard every PHP entry file with `defined('ABSPATH') || exit;`.
   - Escape all output (`esc_html`, `esc_attr`, `esc_url`, `wp_json_encode(..., JSON_HEX_*)`) and sanitize all input (`scalar_param`, `sanitize_text_field`, `absint`).
   - Never log or serialize raw secrets, private keys, tokens, or payer PII.
4. **Never Commit Real Credentials or Test Artifacts**: Never commit `.pfx`, `.pem`, `.key`, `.env`, real merchant IDs, or production `.zip` files.

## Running Tests Locally

```bash
# 1. PHP syntax checks (16 PHP files)
find nepalpay-qr-gateway -name "*.php" -exec php -l {} +

# 2. PHP cryptographic, STOMP & security tests (requires openssl + sodium)
php nepalpay-qr-gateway/tests/php/NepalpayQrTest.php

# 3. JS syntax & Node unit/QR encoder tests (Node 20+)
node --check nepalpay-qr-gateway/assets/js/nepalpay-qr-checkout.js
node --check nepalpay-qr-gateway/assets/js/nepalpay-qr-encoder.js
node --check nepalpay-qr-gateway/assets/js/nepalpay-blocks.js
node --test nepalpay-qr-gateway/tests/node/nepalpay-qr.test.mjs
```
