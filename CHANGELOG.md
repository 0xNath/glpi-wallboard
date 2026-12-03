# Changelog

All notable changes to `glpi-wallboard` are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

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
