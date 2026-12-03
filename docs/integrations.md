# Ecosystem Integrations

`glpi-wallboard` integrates with four companion plugins in the `0xNath` GLPI ecosystem.
Every integration is **strictly fail-open**: if a companion plugin or Valkey is absent or
returns an error, the wallboard continues displaying GLPI KPIs without interruption.

## 1. `glpi-realtime` (Live Refresh)

- `public/wallboard.js` listens for `glpi-realtime` browser events (`glpi-realtime:event`)
  and optionally connects to the configured WebSocket path (`<meta name="glpi-realtime-ws-path">`).
- Incoming events schedule a debounced snapshot refresh, eliminating constant DB polling.

## 2. `glpi-hive` (`ai:alerts`)

- `EcosystemFeeds` reads active ticket storm alerts and correlated Dynatrace Problems from
  Valkey key `ai:alerts` (or the configured prefix).
- Only sanitized alert titles, severity, entity ID, and count are displayed.

## 3. `glpi-documentaliste` (RGPD & Secret Guard)

- Reads pending RGPD approval request count (`glpi_plugin_documentaliste_approvals` where
  `status = 'pending'`) and today's blocked/redacted secret count
  (`glpi_plugin_documentaliste_compliance`).
- Zero raw secrets or PII are ever queried or displayed.

## 4. `glpi-warroom` (Major Incident Banner)

- Checks for active major incidents / war rooms and renders a high-contrast top banner
  showing incident ID, severity, title (scrubbed), and elapsed duration.
