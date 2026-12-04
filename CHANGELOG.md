# Changelog

All notable changes to `glpi-wallboard` are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.2.0] - 2026-12-04

### Added

- **Multi-Screen Layout Presets (`LayoutPreset`)**: 4 strictly allowlisted TV screen profiles (`noc`, `servicedesk`, `executive`, `crisis`) selectable via kiosk token claim or preset ID, with automatic Major Incident Takeover (`crisis`) when `glpi-warroom` reports an active SEV1.
- **Dual-Key Zero-Downtime Kiosk Token Rotation (`KioskTokenManager`)**: `current_secret` + `previous_secret` grace window rotation with constant-time `hash_equals` verification, scoped claims (`preset`, `entity_ids`, `expires_at`, `label`, `jti`), and `revoked_jti` list. Both `kiosk_signing_secret` and `kiosk_previous_signing_secret` are registered in `Hooks::SECURED_CONFIGS`.
- **SLA Breach Ticker & Alert Threshold Engine (`ThresholdEvaluator`)**: Deterministic traffic-light states (`ok` / `warning` / `critical`) for backlog, SLA breach risk (`<30m` remaining), CSAT drop, and active SEV1 crisis, rendered with CSS-class-only pulse badges respecting `prefers-reduced-motion`.
- **Expanded Fail-Open Ecosystem Feed Aggregator (`EcosystemFeeds`)**: Added fail-open readers for `glpi-oncall`, `glpi-csat-pulse`, `glpi-changeguard`, `glpi-cmdb-drift`, `glpi-onboarding`, and `glpi-realtime` SSE/WS push trigger status, plus FinOps budget/deflection metrics on `glpi-hive` and impact timeline/comms cadence on `glpi-warroom`.
- **Admin UI & TV UI upgrades**: Added preset selector, graceful dual-key rotation action, and scoped token issuance form to `front/config.php` (native Tabler styling, guarded GLPI 12 CSRF helpers), and SLA breach ticker + Crisis Takeover panel to `front/wallboard.php` (strict CSP, zero inline styles/scripts).
- **Unit tests**: Added `layout_preset_test.php`, `kiosk_token_rotation_test.php`, `threshold_evaluator_test.php`, and expanded `ecosystem_feeds_test.php`.

## [0.1.0] - 2026-12-03

### Added

- Initial release of `glpi-wallboard` for GLPI 11 and 12 (PHP >= 8.2).
- Aggregated Service Desk & DSI KPI snapshots (`Snapshot`) per entity/group with strict
  zero-PII/zero-body sanitization.
- Authorization (`Access`) supporting both GLPI `plugin_wallboard_view` profile right and
  HMAC-SHA256 read-only kiosk tokens (`KioskToken`) with expiration, entity scoping,
  IP/CIDR allowlist, and rotation.
- Fail-open `EcosystemFeeds` integrating `glpi-hive` (`ai:alerts`), `glpi-documentaliste`
  (pending RGPD approvals & daily block counter), and `glpi-warroom` (active major incident
  banner).
- CSP-strict dark-mode TV UI (`front/wallboard.php`, `public/wallboard.css`,
  `public/wallboard.js`) with automatic team/entity rotation, `glpi-realtime` live refresh
  hook, and `textContent`-only DOM rendering.
- Configuration UI (`front/config.php`) with `Hooks::SECURED_CONFIGS` for kiosk signing
  secret and Valkey password.
- Standalone PHP unit test suite and GitHub Actions CI workflow.
