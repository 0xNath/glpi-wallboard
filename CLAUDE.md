# CLAUDE.md

Project rulebook for `glpi-wallboard` (real-time dark-mode TV wallboard for GLPI 11 and 12).

## Language & Communication

- Answer the maintainer in **French**.
- Write all code, comments, documentation, and commit messages in **English**.

## Target Platform & Standards

- **GLPI**: 11.0.0 – 12.0.99
- **PHP**: >= 8.2 (`declare(strict_types=1);` in all `plugin/src/` files)
- **Plugin key**: `wallboard`
- **Namespace**: `GlpiPlugin\Wallboard`
- **License**: `GPL-3.0-or-later`
- **Fail-open init**: `plugin_init_wallboard()` registers `Hooks::SECURED_CONFIGS` before a
  `try { ... } catch (\Throwable)` wrapper so GLPI never permanently deactivates the plugin
  on transient errors.

## Non-Negotiable Security & Operational Invariants

1. **Zero PII & zero ticket body on TV screens**:
   - `Snapshot` outputs strictly aggregated KPIs (`unassigned_tickets`, `sla_critical_tickets`,
     `overdue_tickets`, `open_incidents`, `active_technicians`, `recent_changes_problems`) and
     sanitized item highlights (ID, entity ID, category, scrubbed/truncated title).
   - Ticket descriptions, followups, requester emails, phone numbers, and secrets are NEVER
     included in JSON responses or DOM output.
2. **Entity-scoped authorization & Kiosk Tokens**:
   - Interactive users require the `plugin_wallboard_view` profile right and entity access.
   - Unattended TV displays use read-only scoped kiosk tokens (`KioskToken`): HMAC-SHA256
     signed (constant-time `hash_equals`), bounded expiration, strict entity allowlist, IP/CIDR
     allowlist, and immediate invalidation on token rotation (`token_generation`).
3. **Zero MariaDB polling spam**:
   - When `glpi-realtime` is present, `wallboard.js` subscribes to live invalidation events
     and fetches debounced snapshots only when data changes (cached in Valkey when available).
   - When `glpi-realtime` is absent, falls back gracefully to a configurable long refresh
     interval (default 60s, minimum 15s).
4. **Strict CSP & DOM safety**:
   - `front/wallboard.php` enforces `script-src 'self'; style-src 'self'`.
   - Zero inline `<script>` tags, zero `onclick=` handlers, zero inline `style=` attributes.
   - `public/wallboard.js` renders all dynamic values with `textContent` (never `innerHTML`).
5. **Fail-open companion feeds**:
   - `EcosystemFeeds` reads `glpi-hive` (`ai:alerts`), `glpi-documentaliste` (RGPD approvals
     & daily block count), and `glpi-warroom` (active major incident banner) strictly fail-open.

## Verification ("Verify, do not assume")

```bash
find plugin -name '*.php' -print0 | xargs -0 -n1 php -l
for t in plugin/tests/*_test.php; do php "$t" || exit 1; done
```

Report actual command output. Never claim tests passed without running them.
