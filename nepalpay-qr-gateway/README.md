# NEPALPAY Dynamic QR Gateway for WordPress & WooCommerce

Merchant-presented **NEPALPAY Dynamic QR** payment gateway implementing NCHL OpenNPI (`POST /qr/generateQR`), server-side STOMP WebSocket confirmation (`/nqrws`), `I've paid — Check status` verification (`POST /nQR/v1/merchanttxnreport` + server-side STOMP), and signed HTTP Payment Confirmation callbacks (`/nepalpay/confirm-payment`).

> **Disclaimer:** Independent open-source integration for NCHL OpenNPI / NEPALPAY Dynamic QR merchants; not affiliated with or endorsed by NCHL.

## Features

- **WooCommerce Gateway (`nepalpay_qr`)**: Compatible with Classic Checkout, WooCommerce Checkout Blocks, and High-Performance Order Storage (HPOS).
- **Standalone Shortcode (`[nepalpay_qr_pay]`)**: Works on any WordPress page with or without WooCommerce (`[nepalpay_qr_pay amount="500.00" reference="INV-101" description="SaaS Plan"]`).
- **Mobile & Gallery Payment Flow**:
  - Defaults to WooCommerce's dedicated `/checkout/order-pay/` page (**Smart Auto** and **Popup Modal** modes also configurable).
  - Client-side **Save QR image** branded PNG slip (desktop/Android download + iOS Photos Share Sheet).
  - Foreground wake-up status check when returning from mobile banking apps, checkout recovery banner on Back/reload, Multi-QR `/verify`, and 5-minute background WP-Cron reconciliation.
- **Production-Hardened Credential Isolation**:
  - Zero WebSocket credentials, encrypted `api_token`, or pre-completion `validationTraceId` values ever leave the WordPress server.
  - Encrypts Basic Auth Password, API Key, RSA Private Key (PEM), WebSocket API Token, and Callback Basic Auth Password in `wp_options` (`autoload = false`) via libsodium / AES-256-GCM using WordPress salts (fails closed if salts are missing/default).
  - Enforces `https://` and `wss://` URLs in Production, explicit TLS verification (`sslverify => true`), and separated Sandbox (UAT) vs Production credential blocks.
- **Built-in NCHL & Security Guardrails**:
  - Exact canonical string format (`acquirerId,merchantId,merchantCategoryCode,transactionCurrency,transactionAmount,billNumber,userId` with commas and no spaces) + `SHA256withRSA` signing.
  - Enforces Terminal ID binding (`terminalLabel` in `generateQR` === `merchant_id` in WebSocket `/nqrws`) and rejects swapped public/private keys on save.
  - Atomic idempotent order completion (`UPDATE ... WHERE status <> 'completed'`) strictly on server-verified `COMPLETED` (`debit_status === '000'`) and matching NPR order total.
  - Expiring HMAC session tokens, IP/order rate limiting, outbound verification cooldowns, SSE concurrency cap, strict Basic Auth + RSA signature verification on `/nepalpay/confirm-payment`, and a self-contained ISO/IEC 18004 client QR encoder.

## Installation

1. Upload `nepalpay-qr-gateway.zip` via **Plugins → Add New → Upload Plugin** (or copy `nepalpay-qr-gateway/` excluding `tests/` into `wp-content/plugins/`).
2. Activate **NEPALPAY Dynamic QR Gateway**.
3. Configure your authorized **NEPALPAY Logo URL** in Settings or verify the bundled asset complies with your merchant branding terms.

## Configuration (UAT / Production)

1. Extract the unencrypted RSA private key PEM from your bank-provided `NPI.pfx` on an offline secure machine:
   ```bash
   openssl pkcs12 -in NPI.pfx -nocerts -nodes -out npi-private.pem
   ```
2. In WordPress Admin, open **NEPALPAY QR → Gateway Settings**.
3. Keep **Sandbox Mode (UAT)** enabled while testing with UAT credentials.
4. Fill in the **Sandbox (UAT)** Merchant/`generateQR` block (`Store1` / `Terminal1` defaults unless portal-created custom labels exist) and WebSocket block.
5. Check **Pre-Flight Diagnostics & Callback URL** to verify DNS resolution, RSA signing, WS token encryption, and **Run Live generateQR Test (NPR 5.00)**.
6. Register either Payment Confirmation URL with NCHL if enabled:
   - `https://yourdomain.com/nepalpay/confirm-payment`
   - `https://yourdomain.com/wp-json/nepalpay-qr/v1/confirm-payment`

## Watch Modes (Server-Only)

- **Server SSE (Default)**: WordPress PHP connects server-side to `/nqrws` and streams updates via Server-Sent Events (with a site-wide concurrency cap of 5 streams and automatic fallback to polling on shared hosts).
- **Poll Only**: Browser polls WordPress `/verify` every 5 seconds while awaiting NCHL's `merchanttxnreport` / `confirm-payment` webhook.

## Testing

```bash
node --test tests/node/nepalpay-qr.test.mjs
php tests/php/NepalpayQrTest.php
```

## License

Licensed under `GPL-2.0-or-later`. See [LICENSE](./LICENSE).
