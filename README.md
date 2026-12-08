# WooCommerce & WordPress Dynamic QR Gateway for NEPALPAY

[![License: GPL-2.0-or-later](https://img.shields.io/badge/License-GPL--2.0--or--later-blue.svg)](./LICENSE)
[![PHP 7.4+](https://img.shields.io/badge/PHP-7.4%2B-777BB4.svg)](#requirements)
[![WordPress 6.2+](https://img.shields.io/badge/WordPress-6.2%2B-21759B.svg)](#requirements)
[![WooCommerce 8.0+](https://img.shields.io/badge/WooCommerce-8.0%2B-96588A.svg)](#requirements)

Merchant-presented **NEPALPAY Dynamic QR** payment gateway for WordPress and WooCommerce implementing NCHL OpenNPI (`POST /qr/generateQR`), server-side STOMP WebSocket confirmation (`/nqrws` streamed over SSE), `I've paid — Check status` verification (`POST /nQR/v1/merchanttxnreport` + STOMP), and signed server-to-server Payment Confirmation callbacks (`/nepalpay/confirm-payment`).

> **Disclaimer:** This is an independent, community-maintained open-source integration for NCHL OpenNPI / NEPALPAY Dynamic QR merchants. It is **not** affiliated with, maintained by, or endorsed by Nepal Clearing House Limited (NCHL). All trademarks belong to their respective owners. Merchants must obtain valid UAT/Production credentials directly from their acquiring bank or NCHL.

---

## Features

- **WooCommerce & Standalone WordPress**:
  - Full WooCommerce support: Classic Checkout, Checkout Blocks (`AbstractPaymentMethodType`), and High-Performance Order Storage (HPOS).
  - Standalone `[nepalpay_qr_pay]` shortcode works on any WordPress page with or without WooCommerce (`[nepalpay_qr_pay amount="500.00" reference="INV-101" description="Invoice #101"]`).
- **Mobile & Same-Phone UX (`v1.2.x`)**:
  - **Dedicated Payment Page default**: Routes checkouts to `/checkout/order-pay/<id>/?pay_for_order=true&key=...` so switching to a banking app, suspending mobile browser tabs, or pressing Back preserves the order cleanly (with optional **Smart Auto** and **Popup Modal Always** modes in settings).
  - **Save QR image**: Generates a clean, quiet-zoned branded PNG payment slip locally on `<canvas>` (triggers direct download on Android/Desktop and Web Share Files / Save-to-Photos fallback on iOS Safari).
  - **Foreground Wake-Up Check**: Automatically checks transaction status when the customer switches back from their mobile banking app (`visibilitychange`, `pageshow`, `focus`).
  - **Checkout Recovery Banner**: Alerts returning customers on `/checkout/` if their current session already has an unpaid active QR order.
  - **Multi-QR `/verify` & Background Reconciliation**: Checks earlier saved QRs for the same order if regenerated, plus a 5-minute WP-Cron job (`nepalpay_qr_reconcile_pending`) that confirms closed-tab payments via `merchanttxnreport`.
- **Self-Contained Client QR Encoder**:
  - Uses NCHL-provided raster `qrImage` (`data:image/png|jpeg|webp` only) or locally renders valid ISO/IEC 18004 QR Codes (Versions 1–16, Error Correction Level M) directly in the browser without sending payloads to any external QR API.

---

## Security Architecture

- **Credential Isolation**: Zero Basic Auth passwords, API keys, RSA private keys, WebSocket tokens, or pre-completion `validationTraceId` values are ever exposed to the browser or written to logs.
- **Encrypted Storage at Rest**: Sensitive credentials are encrypted in `wp_options` (`autoload = false`) using `libsodium` (`sodium_crypto_secretbox`) or OpenSSL `AES-256-GCM` keyed from WordPress authentication salts (fails closed if salts are missing/default).
- **Separate UAT & Production Blocks**: Rejects `devopennpi` / `devws` hosts or non-HTTPS/WSS URLs when Production mode is enabled, and rejects swapped public/private keys on save.
- **Strict Completion Rules**: Orders only mark paid via atomic conditional updates (`WHERE status <> 'completed'`) after server-verified `COMPLETED` + `debit_status === '000'` (or RSA-signed callback / `merchanttxnreport`), matching NPR currency and order total. Late payments on cancelled orders or mutated cart totals are safely placed `on-hold`.
- **Abuse Controls**: Expiring HMAC session tokens (`tx_token`, `form_token`), REST rate limiting, 3-second outbound cooldown per bill number, SSE concurrency cap (default 5 streams) with atomic DB locks, strict Basic Auth + RSA signature checks on `/confirm-payment`, and safe same-origin redirects.

---

## Requirements

- **PHP:** `7.4` or higher (tested on `7.4` – `8.3`) with `openssl` (and `sodium` recommended)
- **WordPress:** `6.2` or higher
- **WooCommerce:** `8.0` – `9.4` (optional; only required for WooCommerce checkout)

---

## Installation

### Option A: Install from GitHub Release (Recommended)
1. Download `nepalpay-qr-gateway.zip` from the latest [**GitHub Release**](https://github.com/Aashishkumarsah/woocommerce-nepalpay-qr/releases).
2. In WordPress Admin, go to **Plugins → Add New → Upload Plugin**, upload the ZIP, and activate **NEPALPAY Dynamic QR Gateway**.

### Option B: Package from Source
```bash
git clone https://github.com/Aashishkumarsah/woocommerce-nepalpay-qr.git
cd woocommerce-nepalpay-qr
zip -r nepalpay-qr-gateway.zip nepalpay-qr-gateway -x "nepalpay-qr-gateway/tests/*"
```
Or copy `nepalpay-qr-gateway/` (excluding `tests/`) directly into `wp-content/plugins/nepalpay-qr-gateway/`.

---

## Configuration (Sandbox UAT & Production)

1. **Extract Unencrypted RSA Private Key** from your bank-provided `NPI.pfx` on an offline secure machine:
   ```bash
   openssl pkcs12 -in NPI.pfx -nocerts -nodes -out npi-private.pem
   ```
2. Open **WordPress Admin → NEPALPAY QR → Gateway Settings**.
3. Keep **Sandbox Mode (UAT)** checked while testing against NCHL UAT.
4. Enter your Sandbox Merchant & API details (`Terminal ID` defaults to `Terminal1` and must match WebSocket `merchant_id`; `Store Label` defaults to `Store1`).
5. Under **Pre-Flight Diagnostics & Callback URL**, verify:
   - API & WebSocket DNS resolution
   - Canonical token signing test (`SHA256withRSA`)
   - WS API Token encryption test (`RSA/ECB/PKCS1Padding`)
   - **Run Live generateQR Test (NPR 5.00)**
6. Register one of the Payment Confirmation callback URLs with NCHL if enabled by your bank/acquirer:
   - `https://yourdomain.com/nepalpay/confirm-payment`
   - `https://yourdomain.com/wp-json/nepalpay-qr/v1/confirm-payment`
7. Disable **Sandbox Mode (UAT)** only after saving your live Production keys in the **Production Keys** tab.

---

## Confirmation Watch Modes

- **Server SSE (Default):** WordPress connects server-side to `/nqrws` via pure-PHP RFC 6455 WebSocket/STOMP and streams events via Server-Sent Events (with automatic fallback to REST polling if shared hosting buffers/closes SSE streams).
- **Poll Only:** Recommended for strict shared hosting or hosts blocking outbound WebSocket ports — the browser polls `/wp-json/nepalpay-qr/v1/verify` every 5 seconds while NCHL's `merchanttxnreport` and `/confirm-payment` confirm the payment.

---

## Development & Testing

```bash
# PHP syntax lint (requires PHP 7.4+ with openssl & sodium)
find nepalpay-qr-gateway -name "*.php" -exec php -l {} +

# PHP cryptographic, canonical string, STOMP & security tests
php nepalpay-qr-gateway/tests/php/NepalpayQrTest.php

# JS syntax checks & ISO/IEC 18004 QR / frontend tests (requires Node.js 20+)
node --check nepalpay-qr-gateway/assets/js/nepalpay-qr-checkout.js
node --check nepalpay-qr-gateway/assets/js/nepalpay-qr-encoder.js
node --check nepalpay-qr-gateway/assets/js/nepalpay-blocks.js
node --test nepalpay-qr-gateway/tests/node/nepalpay-qr.test.mjs
```

---

## License & Trademarks

- Licensed under the [GNU General Public License v2.0 or later](./LICENSE) (`GPL-2.0-or-later`).
- Note on Branding: Check your agreement with your acquiring bank / NCHL before deploying official payment brand marks on production sites, or configure your own authorized **Logo URL** in **NEPALPAY QR → Gateway Settings**.
