# Changelog

All notable changes to this project will be documented in this file.

## [1.2.2] - 2026-12-08
### Fixed
- Removed early pre-`init` `__() ` translation call and strict array type hint from `register_cron_schedule()` to prevent WordPress 6.7+ `_load_textdomain_just_in_time` notices corrupting REST `/initiate` JSON responses.
- Enqueued frontend assets cleanly during `wp_enqueue_scripts` on WooCommerce `/checkout/order-pay/` pages.
- Decoded HTML entities and added `JSON_HEX_*` escaping to `data-nepalpay-config` in `[nepalpay_qr_pay]` / receipt widgets so merchant names containing quotes/entities never break JS initialization.
- Suppressed the `/checkout/` recovery banner when already viewing `order-pay` or `order-received`, and removed strict scalar type hints on WP hook callbacks (`register_admin_assets`, `render_receipt_page`, `render_thankyou_details`).
- Raised `POST /initiate` entry rate limit to `60/min` (preventing false `429`s on reload/proxy IPs) while enforcing `20/min` on new outbound `generateQR` calls.
- Added lenient JSON extraction fallback (`parseJsonLenient`) and HTTP error diagnostics in `nepalpay-qr-checkout.js`.

## [1.2.1] - 2026-12-08
### Fixed
- Enforced customer ownership (`order->get_customer_id() === get_current_user_id()`) on session `order_awaiting_payment` redirects and recovery banners.
- Moved awaiting-payment hooks from `WC_Gateway_Nepalpay_QR::__construct()` to plugin boot with one-shot deduplication and Checkout Blocks support.
- Only schedules `nepalpay_qr_reconcile_pending` WP-Cron when the gateway is enabled.
- Checked earlier active sibling QRs on Multi-QR `/verify` before returning early on a cancelled/failed latest QR.
- Added explicit root `width`/`height` attributes to `nepalpay-logo.svg` for Firefox/Safari `<canvas>` rendering, cross-origin taint fallback in `buildBrandedQrPngBlob()`, modal download SVG icon, and complete UI cleanup on terminal states.

## [1.2.0] - 2026-12-08
### Added
- Set **Dedicated Payment Page Always** (`/checkout/order-pay/`) as default `checkout_display_mode`, alongside **Smart Auto** and **Popup Modal Always**.
- Client-side **Save QR image** PNG generator with quiet zone and iOS Web Share / Photos fallback.
- Foreground wake-up auto-check (`visibilitychange`, `pageshow`, `focus`), wall-clock countdown survival, and Back/reload checkout recovery banner.
- Multi-QR sibling verification in `/verify` and 5-minute background WP-Cron reconciliation (`nepalpay_qr_reconcile_pending`).

## [1.1.2] - 2026-11-25
### Fixed
- Corrected ISO/IEC 18004 Version 7+ alignment pattern placement at row 6 / column 6 intersections in `nepalpay-qr-encoder.js`.
- Hardened pre-auth `/watch-sse` IP rate limiting, type-confusion checks, and Basic Auth ordering in `/confirm-payment`.

## [1.1.0] - 2026-11-25
### Added
- Vector NEPALPAY branding SVG, Checkout Popup Modal UX, and separated `ENTR` (watch active) vs `PARSED` (QR scanned) live statuses.

## [1.0.0] - 2026-11-23
### Added
- Initial release: NCHL OpenNPI `/qr/generateQR`, `/nQR/v1/merchanttxnreport`, pure-PHP STOMP `/nqrws` over SSE, signed `/nepalpay/confirm-payment` webhook, Classic + Blocks + HPOS WooCommerce support, `[nepalpay_qr_pay]` shortcode, encrypted secrets storage, and UAT Pre-Flight Diagnostics.
