# Security Policy

## Supported Versions

| Version | Supported |
| --- | --- |
| `1.2.x` | Yes |
| `< 1.2.0` | Upgrade to latest `1.2.x` |

## Security Invariants

This plugin enforces strict server-side boundaries:
- Bank/API/WebSocket/Callback secrets are stored encrypted (`libsodium` / `AES-256-GCM`) and never sent to browsers or written unredacted to logs.
- WebSocket (`/nqrws`) connections run server-side over PHP TLS sockets and stream status updates via SSE; browsers never receive WS tokens or connect directly to NCHL.
- Payment completion requires server-verified `COMPLETED` (`debit_status === '000'`) and matching NPR order total + currency.
- Test and dev artifacts are excluded from production release `.zip` packages.

## Reporting a Vulnerability

**Please do not report security vulnerabilities via public GitHub issues.**

If you discover a security bug or bypass, report it privately using **GitHub Security Advisories** (**Security → Advisories → Report a vulnerability**) on this repository with:
- Affected file(s) and plugin version
- Steps to reproduce or proof-of-concept
- Potential impact

We will acknowledge receipt promptly, investigate, and publish a patched release before public disclosure.
