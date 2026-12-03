# Architecture

`glpi-wallboard` is a GLPI 11/12 plugin (`plugins/wallboard/`, namespace
`GlpiPlugin\Wallboard`) delivering a real-time dark-mode TV wallboard for Service Desk
and DSI teams without hammering MariaDB.

## Modules (`plugin/src/`)

| Class | Responsibility |
| --- | --- |
| `Config` | Reads and validates plugin settings (`plugin:wallboard`), refresh/rotation intervals, IP allowlist, kiosk token generation counter, and secured secrets. |
| `KioskToken` | Issues and verifies HMAC-SHA256 read-only kiosk tokens with expiration, entity allowlist, IP/CIDR allowlist, and instant invalidation on rotation. |
| `Access` | Dual authorization gate: interactive GLPI sessions (`plugin_wallboard_view` right + entity access) OR scoped read-only kiosk tokens. |
| `Snapshot` | Computes aggregated KPIs (`unassigned_tickets`, `sla_critical_tickets`, `overdue_tickets`, `open_incidents`, `active_technicians`, `recent_changes_problems`) and strictly PII-scrubbed highlights per entity/group. |
| `EcosystemFeeds` | Fail-open reader for `glpi-hive` (`ai:alerts`), `glpi-documentaliste` (pending RGPD approvals & daily block counters), and `glpi-warroom` (active major incident banner). |

## Zero MariaDB Polling Spam

1. **Event-driven refresh**: When `glpi-realtime` is present, `public/wallboard.js` listens for
   live ticket/event notifications and triggers a debounced fetch of `ajax/snapshot.php`
   (at most once every few seconds).
2. **Graceful fallback**: When `glpi-realtime` is absent, `wallboard.js` uses a long-interval
   timer (default 60s, minimum 15s) and pauses while the tab is hidden (`document.hidden`).
3. **Optional short-TTL cache**: Snapshots can be served from Valkey for a few seconds so
   multiple TV screens watching the same entity share one computation.
