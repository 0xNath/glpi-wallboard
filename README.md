# glpi-wallboard

[![CI](https://github.com/0xNath/glpi-wallboard/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/0xNath/glpi-wallboard/actions/workflows/ci.yml)
[![GLPI](https://img.shields.io/badge/GLPI-11%20%7C%2012-blue.svg)](https://glpi-project.org/)
[![PHP](https://img.shields.io/badge/PHP-%3E%3D%208.2-777bb4.svg)](https://www.php.net/)
[![License: GPL v3+](https://img.shields.io/badge/License-GPLv3%2B-green.svg)](LICENSE)

Real-time dark-mode TV wallboard plugin for Service Desk & DSI in **GLPI 11 and 12**.
Fed live by [`glpi-realtime`](https://github.com/0xNath/glpi-realtime),
[`glpi-warroom`](https://github.com/0xNath/glpi-warroom),
[`glpi-oncall`](https://github.com/0xNath/glpi-oncall),
[`glpi-csat-pulse`](https://github.com/0xNath/glpi-csat-pulse),
[`glpi-changeguard`](https://github.com/0xNath/glpi-changeguard),
[`glpi-cmdb-drift`](https://github.com/0xNath/glpi-cmdb-drift),
[`glpi-hive`](https://github.com/0xNath/glpi-hive),
[`glpi-onboarding`](https://github.com/0xNath/glpi-onboarding), and
[`glpi-documentaliste`](https://github.com/0xNath/glpi-documentaliste) — with **zero MariaDB polling spam**.

## Screenshots (GLPI 12)

| Dark-Mode Live TV Wallboard (Zero-PII Queue) | Wallboard & Kiosk Security Configuration |
|---|---|
| ![Real-time GLPI 12 dark-mode TV wallboard with live KPIs and zero-PII queue](docs/img/wallboard-live.png) | ![GLPI 12 Wallboard configuration with kiosk IP allowlist and ecosystem feeds](docs/img/wallboard-config.png) |

## Features (`v0.2.0`)

- **Multi-Screen Layout Presets (`LayoutPreset`)**: 4 strictly allowlisted TV screen profiles selectable via kiosk token claim or preset ID:
  - `noc` (**NOC Infrastructure**): P1/P2 backlog, SLA breach ticker, `glpi-warroom` active SEV1 banner, `glpi-cmdb-drift` Shadow IT count, `glpi-oncall` current responder.
  - `servicedesk` (**Helpdesk Floor**): Open/unassigned tickets, first-response metrics, `glpi-csat-pulse` live CSAT % & weak-signal count, priority queues.
  - `executive` (**IT Leadership**): Weekly SLA compliance, `glpi-changeguard` freeze window status & upcoming CAB count, `glpi-hive` FinOps budget gauge & deflected tickets, `glpi-onboarding` active arrivals.
  - `crisis` (**Major Incident Takeover**): Automatically takes over the screen when `glpi-warroom` reports an active SEV1, displaying the impact timeline and comms cadence countdown.
- **Zero-Downtime Kiosk Token Rotation & Scoped Claims (`KioskTokenManager`)**: Dual-key HMAC-SHA256 rotation (`current_secret` + `previous_secret` grace window) with constant-time `hash_equals` verification, per-token `jti` revocation list, strict `preset` pinning, `entity_ids` scoping, `expires_at` enforcement, and IPv4/IPv6 CIDR allowlist.
- **SLA Breach Ticker & Alert Threshold Engine (`ThresholdEvaluator`)**: Deterministic traffic-light states (`ok` / `warning` / `critical`) for backlog, SLA breach risk (`<30m` remaining), CSAT drop, and active SEV1 crisis — rendered with CSS-class-only pulse badges that respect `prefers-reduced-motion`.
- **Expanded Fail-Open Ecosystem Feeds (`EcosystemFeeds`)**: Zero fatal errors when any companion plugin is absent (`glpi-warroom`, `glpi-oncall`, `glpi-csat-pulse`, `glpi-changeguard`, `glpi-cmdb-drift`, `glpi-hive`, `glpi-onboarding`, `glpi-documentaliste`, `glpi-realtime`).
- **Zero PII & Strict CSP**: Never exposes ticket descriptions, followups, requester emails, phone numbers, or credentials. Enforces `script-src 'self'`, `style-src 'self'`, zero inline scripts/styles/handlers, and `textContent`-only DOM rendering.

## Architecture

```mermaid
flowchart LR
    tv["TV Screen (Dark Mode)<br/>wallboard.js + wallboard.css"]
    php["GLPI Plugin (wallboard)<br/>ajax/snapshot.php"]
    auth["Access + KioskTokenManager<br/>(Dual-Key HMAC + IP + Preset + JTI)"]
    preset["LayoutPreset<br/>(noc / servicedesk / executive / crisis)"]
    snap["Snapshot + ThresholdEvaluator<br/>(KPIs + SLA Ticker + PII Scrub)"]
    feeds["EcosystemFeeds (fail-open)"]
    rt["glpi-realtime<br/>(WS / SSE push trigger)"]

    tv -- "GET snapshot (on event / fallback)" --> php
    rt -. "live invalidation" .-> tv
    php --> auth
    php --> preset
    php --> snap
    php --> feeds
```

## Installation

1. Copy `plugin/` into your GLPI `plugins/wallboard/` directory.
2. In GLPI, go to **Setup > Plugins**, install and enable **Wallboard**.
3. Grant `plugin_wallboard_view` to appropriate profiles or issue a scoped kiosk token
   (pinned to a screen preset and entity list) with an IP allowlist under **Setup > Plugins > Wallboard**.
4. Open `/plugins/wallboard/front/wallboard.php` on your Service Desk or NOC TV display.

## Running Tests

```bash
find plugin -name '*.php' -print0 | xargs -0 -n1 php -l
node --check plugin/public/wallboard.js
for t in plugin/tests/*_test.php; do php "$t" || exit 1; done
```

## Documentation

- [Architecture](docs/architecture.md)
- [Security model](docs/security.md)
- [Ecosystem integrations](docs/integrations.md)
- [Roadmap](docs/roadmap.md)
- [Changelog](CHANGELOG.md)

## License

[GPL-3.0-or-later](LICENSE).
