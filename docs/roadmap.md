# Roadmap

## v0.1.0 (Current)

- Aggregated Service Desk & DSI KPI snapshots per entity/group with zero-PII sanitization.
- `plugin_wallboard_view` right + HMAC-signed read-only kiosk tokens (expiration, entity
  scope, IP/CIDR allowlist, rotation).
- Fail-open `EcosystemFeeds` (`glpi-hive`, `glpi-documentaliste`, `glpi-warroom`).
- CSP-strict dark-mode TV UI with automatic team/entity rotation and `glpi-realtime` live
  refresh hook.
- Unit test suite and GitHub Actions CI.

## v0.2.0 (Planned)

- Per-group rotation profiles (e.g. Level 1 / Infrastructure / Security rotation slides).
- Optional soundless visual pulse animations on new P1/SLA-critical tickets.
- PHPStan static analysis against GLPI 11 and GLPI 12 stubs in CI.

## v0.3.0 (Planned)

- Playwright visual regression tests in 1920x1080 and 3840x2160 (4K TV) viewports.
- Prometheus `/metrics` summary export for DSI monitoring stacks.
