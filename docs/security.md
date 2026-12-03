# Security Model

TV wallboards sit in open-plan offices and NOCs. `glpi-wallboard` assumes anyone walking
past the screen can read what is displayed and enforces defense-in-depth accordingly.

## 1. Zero PII & Zero Ticket Body on TV Screens

- `Snapshot` **never** selects or returns ticket descriptions, followups, solutions,
  requester names, email addresses, phone numbers, or secrets.
- Only aggregated numeric KPIs and strictly whitelisted highlight fields (`id`, `entities_id`,
  `category`, `urgency`, `sla_state`, and a PII-scrubbed, length-capped `title`) are emitted.
- `Snapshot::scrubText()` strips email addresses, phone-like sequences, bearer/API tokens,
  and URLs with credentials (`://user:pass@`) before any title reaches JSON output.

## 2. Dual Scoped Access Control

1. **Authenticated GLPI users**:
   - Must hold the `plugin_wallboard_view` profile right (`READ`).
   - Can only query entities present in their active GLPI session (`$_SESSION['glpiactiveentities']`).
2. **Unattended TV Kiosk Tokens (`KioskToken`)**:
   - Read-only tokens signed with HMAC-SHA256 using a secured signing secret stored via
     `Hooks::SECURED_CONFIGS` (`kiosk_signing_secret`).
   - Verified in constant time (`hash_equals`).
   - Carry explicit `entities` scope, `exp` expiration timestamp, and `gen` generation number.
   - Enforced against a configured IPv4/IPv6 + CIDR allowlist (`kiosk_ip_allowlist`).
   - Rotating the generation counter (`kiosk_token_generation`) immediately invalidates all
     previously issued kiosk tokens without changing GLPI user accounts.

## 3. Strict CSP & XSS Prevention

`front/wallboard.php` emits:

```http
Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self' ws: wss:; object-src 'none'; frame-ancestors 'self'
X-Content-Type-Options: nosniff
Referrer-Policy: no-referrer
```

- Zero inline `<script>` blocks, zero inline `style="..."` attributes, zero `onclick=` handlers.
- Initial configuration is passed via `data-*` attributes on `#wallboard-root`.
- `public/wallboard.js` builds DOM nodes via `document.createElement` and assigns all dynamic
  strings with `.textContent` — never `innerHTML`.
