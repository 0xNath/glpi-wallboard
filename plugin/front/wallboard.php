<?php

declare(strict_types=1);

/**
 * Full-screen dark-mode TV Wallboard page (CSP-strict, zero inline scripts/styles).
 *
 * @license GPL-3.0-or-later
 */

use GlpiPlugin\Wallboard\Access;
use GlpiPlugin\Wallboard\Config as WallboardConfig;
use GlpiPlugin\Wallboard\LayoutPreset;

$token = isset($_GET['token']) ? (string) $_GET['token'] : '';

include '../../../inc/includes.php';

header('Content-Security-Policy: ' . Access::cspHeader());
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

$config = new WallboardConfig();
$access = new Access($config);
$clientIp = (string) ($_SERVER['REMOTE_ADDR'] ?? '');

try {
    $auth = $access->authorize($token !== '' ? $token : null, $clientIp);
} catch (\Throwable $e) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Access denied: ' . $e->getMessage();
    exit;
}

$requestedPreset = isset($_GET['preset']) && is_string($_GET['preset']) ? $_GET['preset'] : null;
$initialPreset = ($auth['preset'] ?? null) !== null
    ? LayoutPreset::normalize($auth['preset'], $config->getDefaultPreset())
    : LayoutPreset::normalize($requestedPreset, $config->getDefaultPreset());
$presetDef = LayoutPreset::get($initialPreset);

global $CFG_GLPI;
$rootDoc = rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/');
$esc = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

$snapshotUrl = $rootDoc . '/plugins/wallboard/ajax/snapshot.php';
$cssUrl = $rootDoc . '/plugins/wallboard/public/wallboard.css';
$jsUrl = $rootDoc . '/plugins/wallboard/public/wallboard.js';

?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>GLPI Wallboard — Service Desk &amp; DSI</title>
    <link rel="stylesheet" href="<?= $esc($cssUrl) ?>">
</head>
<body>
    <main id="wallboard-root"
          class="<?= $esc((string) $presetDef['theme_class']) ?>"
          data-snapshot-url="<?= $esc($snapshotUrl) ?>"
          data-kiosk-token="<?= $esc($token) ?>"
          data-preset="<?= $esc($initialPreset) ?>"
          data-fallback-refresh="<?= (int) $config->getFallbackRefreshSeconds() ?>"
          data-rotation-interval="<?= (int) $config->getRotationIntervalSeconds() ?>">
        <section id="warroom-banner" class="banner banner-hidden" aria-live="assertive"></section>

        <header class="wb-header">
            <div class="wb-title-block">
                <h1 class="wb-title">GLPI Service Desk &amp; DSI</h1>
                <span id="wb-preset-pill" class="wb-pill wb-pill-preset"><?= $esc((string) $presetDef['name']) ?></span>
                <span id="wb-entity-pill" class="wb-pill">All Entities</span>
                <span id="wb-health-badge" class="wb-badge wb-state-ok" aria-label="Overall health state">OK</span>
            </div>
            <div class="wb-meta">
                <span id="wb-live-indicator" class="wb-status wb-status-idle">Connecting…</span>
                <time id="wb-clock" class="wb-clock">--:--:--</time>
            </div>
        </header>

        <section id="wb-crisis-panel" class="crisis-panel crisis-hidden" aria-live="assertive">
            <div class="crisis-header">
                <h2 class="crisis-title">MAJOR INCIDENT TAKEOVER (SEV1)</h2>
                <span id="wb-crisis-comms" class="wb-badge wb-state-critical wb-pulse-critical">Comms cadence: --</span>
            </div>
            <ul id="wb-crisis-timeline" class="crisis-timeline"></ul>
        </section>

        <section id="wb-sla-ticker-bar" class="sla-ticker-bar sla-ticker-hidden" aria-label="SLA Breach Ticker">
            <span class="sla-ticker-label">SLA BREACH TICKER</span>
            <ul id="wb-sla-ticker" class="sla-ticker-list"></ul>
        </section>

        <section class="wb-kpi-grid" aria-label="Key Performance Indicators">
            <article class="kpi-card kpi-warn">
                <span class="kpi-label">Unassigned Tickets</span>
                <strong id="kpi-unassigned" class="kpi-value">--</strong>
            </article>
            <article class="kpi-card kpi-danger">
                <span class="kpi-label">Overdue Tickets</span>
                <strong id="kpi-overdue" class="kpi-value">--</strong>
            </article>
            <article class="kpi-card kpi-amber">
                <span class="kpi-label">SLA Critical</span>
                <strong id="kpi-sla-critical" class="kpi-value">--</strong>
            </article>
            <article class="kpi-card kpi-info">
                <span class="kpi-label">Open Incidents</span>
                <strong id="kpi-incidents" class="kpi-value">--</strong>
            </article>
            <article class="kpi-card kpi-ok">
                <span class="kpi-label">Active Technicians</span>
                <strong id="kpi-technicians" class="kpi-value">--</strong>
            </article>
            <article class="kpi-card kpi-neutral">
                <span class="kpi-label">Changes &amp; Problems</span>
                <strong id="kpi-changes-problems" class="kpi-value">--</strong>
            </article>
        </section>

        <section class="wb-lower-grid">
            <article class="wb-panel">
                <h2 class="panel-title">Priority Queue (Zero-PII View)</h2>
                <ul id="wb-highlights" class="highlight-list"></ul>
            </article>

            <aside class="wb-panel">
                <h2 class="panel-title">Ecosystem Live Signals</h2>
                <div id="wb-ecosystem" class="ecosystem-stack"></div>
            </aside>
        </section>
    </main>

    <script src="<?= $esc($jsUrl) ?>" defer></script>
</body>
</html>
