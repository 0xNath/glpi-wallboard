<?php

declare(strict_types=1);

/**
 * AJAX endpoint: return aggregated, zero-PII wallboard snapshot JSON.
 *
 * Authorizes via either GLPI profile right (plugin_wallboard_view) or a scoped read-only
 * KioskToken (X-Wallboard-Token header or token query parameter).
 *
 * @license GPL-3.0-or-later
 */

use GlpiPlugin\Wallboard\Access;
use GlpiPlugin\Wallboard\Config as WallboardConfig;
use GlpiPlugin\Wallboard\EcosystemFeeds;
use GlpiPlugin\Wallboard\LayoutPreset;
use GlpiPlugin\Wallboard\Snapshot;

$kioskTokenHeader = $_SERVER['HTTP_X_WALLBOARD_TOKEN'] ?? null;
$kioskTokenParam = isset($_GET['token']) ? (string) $_GET['token'] : null;
$token = is_string($kioskTokenHeader) && $kioskTokenHeader !== '' ? $kioskTokenHeader : $kioskTokenParam;

// Allow kiosk mode without an interactive GLPI login cookie.
if ($token !== null && $token !== '') {
    define('GLPI_KEEP_CSRF_TOKEN', true);
}

include '../../../inc/includes.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed.']);
    exit;
}

try {
    $config = new WallboardConfig();
    $access = new Access($config);
    $clientIp = (string) ($_SERVER['REMOTE_ADDR'] ?? '');

    $auth = $access->authorize($token, $clientIp);

    $requestedEntities = [];
    if (isset($_GET['entities']) && is_string($_GET['entities']) && trim($_GET['entities']) !== '') {
        $requestedEntities = array_map('intval', explode(',', $_GET['entities']));
    }
    $entities = Access::filterEntities($auth['entities'], $requestedEntities);

    $valkey = null;
    if (class_exists(\Redis::class)) {
        try {
            $r = new \Redis();
            $host = (string) $config->get('valkey_host');
            $port = (int) $config->get('valkey_port');
            if ((int) $config->get('valkey_tls') === 1 && !str_starts_with($host, 'tls://')) {
                $host = 'tls://' . $host;
            }
            if ($r->connect($host, $port, 1.0)) {
                $pass = (string) $config->get('valkey_password');
                if ($pass === '' || $r->auth($pass)) {
                    $dbIdx = (int) $config->get('valkey_db');
                    if ($dbIdx > 0) {
                        $r->select($dbIdx);
                    }
                    $valkey = $r;
                }
            }
        } catch (\Throwable) {
            $valkey = null;
        }
    }

    global $DB;
    $feeds = (new EcosystemFeeds($config))->collect($entities, $DB ?? null, $valkey);
    $snapshot = (new Snapshot($config))->fromGlpiDb($DB, $entities, $auth['groups'], $feeds);
    $requestedPreset = isset($_GET['preset']) && is_string($_GET['preset']) ? $_GET['preset'] : null;
    $snapshot['preset'] = LayoutPreset::resolveEffectivePreset(
        $requestedPreset,
        $auth['preset'] ?? null,
        $feeds,
        $config->isAutoCrisisTakeoverEnabled(),
        $config->getDefaultPreset()
    );
    $snapshot['auth_mode'] = $auth['mode'];
    $snapshot['fallback_refresh_seconds'] = $config->getFallbackRefreshSeconds();
    $snapshot['rotation_interval_seconds'] = $config->getRotationIntervalSeconds();

    http_response_code(200);
    echo json_encode($snapshot, JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    $code = (int) $e->getCode();
    if ($code < 400 || $code > 599) {
        $code = 500;
    }
    http_response_code($code);
    echo json_encode([
        'error' => $code >= 500 ? 'Unable to build wallboard snapshot.' : $e->getMessage(),
    ]);
}
