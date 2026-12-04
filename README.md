# glpi-wallboard

[![CI](https://github.com/0xNath/glpi-wallboard/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/0xNath/glpi-wallboard/actions/workflows/ci.yml)
[![GLPI](https://img.shields.io/badge/GLPI-11%20%7C%2012-blue.svg)](https://glpi-project.org/)
[![PHP](https://img.shields.io/badge/PHP-%3E%3D%208.2-777bb4.svg)](https://www.php.net/)
[![License: GPL v3+](https://img.shields.io/badge/License-GPLv3%2B-green.svg)](LICENSE)

Real-time dark-mode TV wallboard plugin for Service Desk & DSI in **GLPI 11 and 12**.
Fed live by [`glpi-realtime`](https://github.com/0xNath/glpi-realtime),
[`glpi-hive`](https://github.com/0xNath/glpi-hive),
[`glpi-documentaliste`](https://github.com/0xNath/glpi-documentaliste), and
[`glpi-warroom`](https://github.com/0xNath/glpi-warroom) — with **zero MariaDB polling spam**.

## Screenshots (GLPI 12)

| Dark-Mode Live TV Wallboard (Zero-PII Queue) | Wallboard & Kiosk Security Configuration |
|---|---|
| ![Real-time GLPI 12 dark-mode TV wallboard with live KPIs and zero-PII queue](docs/img/wallboard-live.png) | ![GLPI 12 Wallboard configuration with kiosk IP allowlist and ecosystem feeds](docs/img/wallboard-config.png) |

## Features

- **Service Desk & DSI KPIs**: Aggregated per-entity and per-group counters for unassigned
  tickets, SLA-critical tickets, overdue tickets, open incidents, active technicians, and
  recent changes/problems.
- **Zero PII on TV screens**: Never exposes ticket descriptions, followups, requester emails,
  phone numbers, or credentials. Highlights are stripped and sanitized automatically.
- **Scoped read-only kiosk mode**: Dedicated HMAC-signed kiosk tokens with expiration,
  per-entity scoping, IP/CIDR allowlist, and one-click rotation — plus standard GLPI
  `plugin_wallboard_view` profile authorization.
- **Live ecosystem banners (fail-open)**:
  - `glpi-warroom`: Active major incident banner at the top of the screen.
  - `glpi-hive`: Live ticket storms and correlated Dynatrace Problems (`ai:alerts`).
  - `glpi-documentaliste`: Pending RGPD approval count and daily secret-block counter.
- **Dark-mode responsive TV UI**: Automatic team/entity carousel rotation, live `glpi-realtime`
  WebSocket refresh hook (graceful long-interval fallback), strict CSP (`script-src 'self'`,
  `style-src 'self'`), and `textContent`-only DOM rendering (zero XSS).

## Architecture

```mermaid
flowchart LR
    tv["TV Screen (Dark Mode)<br/>wallboard.js + wallboard.css"]
    php["GLPI Plugin (wallboard)<br/>ajax/snapshot.php"]
    auth["Access + KioskToken<br/>(Right / HMAC + IP + Entity)"]
    snap["Snapshot<br/>(KPI Aggregation + PII Scrub)"]
    feeds["EcosystemFeeds (fail-open)"]
    rt["glpi-realtime<br/>(Live WS refresh)"]
    hive["glpi-hive<br/>(ai:alerts)"]
    doc["glpi-documentaliste<br/>(RGPD / blocks)"]
    war["glpi-warroom<br/>(Major incidents)"]

    tv -- "GET snapshot (on event / fallback)" --> php
    rt -. "live invalidation" .-> tv
    php --> auth
    php --> snap
    php --> feeds
    feeds -.-> hive
    feeds -.-> doc
    feeds -.-> war
```

## Installation

1. Copy `plugin/` into your GLPI `plugins/wallboard/` directory.
2. In GLPI, go to **Setup > Plugins**, install and enable **Wallboard**.
3. Grant `plugin_wallboard_view` to appropriate profiles or issue a scoped kiosk token
   with an IP allowlist under **Setup > Plugins > Wallboard**.
4. Open `/plugins/wallboard/front/wallboard.php` on your Service Desk TV display.

## Running Tests

```bash
find plugin -name '*.php' -print0 | xargs -0 -n1 php -l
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
