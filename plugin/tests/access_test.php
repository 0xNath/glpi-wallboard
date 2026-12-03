<?php

declare(strict_types=1);

/**
 * Unit tests for GlpiPlugin\Wallboard\Access and CSP/XSS UI invariants.
 *
 * @license GPL-3.0-or-later
 */

require_once __DIR__ . '/bootstrap.php';

use GlpiPlugin\Wallboard\Access;
use GlpiPlugin\Wallboard\Config;
use GlpiPlugin\Wallboard\KioskToken;

echo "Running access_test.php\n";

wb_test('Session mode requires plugin_wallboard_view right and active entities', static function (): void {
    $cfg = new Config();

    $allowed = new Access($cfg, null, static fn (): bool => true, static fn (): array => [0, 3]);
    $auth = $allowed->authorize(null, '10.0.0.5');
    assert_same('session', $auth['mode']);
    assert_same([0, 3], $auth['entities']);

    $denied = new Access($cfg, null, static fn (): bool => false, static fn (): array => [0]);
    assert_throws(\RuntimeException::class, static fn () => $denied->authorize(null, '10.0.0.5'), 403);
});

wb_test('Kiosk mode enforces enabled flag, valid token, IP allowlist, and entity scope', static function (): void {
    $secret = bin2hex(random_bytes(32));
    $now = 1700000000;
    $clock = static fn (): int => $now;

    $disabledCfg = new Config(['kiosk_enabled' => 0, 'kiosk_signing_secret' => $secret, 'kiosk_ip_allowlist' => '10.0.0.0/8']);
    $kt = new KioskToken($secret, 1, ['10.0.0.0/8'], $clock);
    $token = $kt->issue([5, 6], 3600);

    $accessDisabled = new Access($disabledCfg, $kt);
    assert_throws(\RuntimeException::class, static fn () => $accessDisabled->authorize($token, '10.1.2.3'), 403);

    $enabledCfg = new Config(['kiosk_enabled' => 1, 'kiosk_signing_secret' => $secret, 'kiosk_ip_allowlist' => '10.0.0.0/8']);
    $accessEnabled = new Access($enabledCfg, $kt);
    $auth = $accessEnabled->authorize($token, '10.1.2.3');
    assert_same('kiosk', $auth['mode']);
    assert_same([5, 6], $auth['entities']);

    // Entity filter intersects and denies out-of-scope entities.
    assert_same([5], Access::filterEntities($auth['entities'], [5, 99]));
    assert_throws(\RuntimeException::class, static fn () => Access::filterEntities($auth['entities'], [99]), 403);
});

wb_test('Strict CSP header and zero innerHTML/inline scripts in wallboard UI', static function (): void {
    $csp = Access::cspHeader();
    assert_true(str_contains($csp, "script-src 'self'"));
    assert_true(str_contains($csp, "style-src 'self'"));
    assert_false(str_contains($csp, 'unsafe-inline'));

    $js = file_get_contents(dirname(__DIR__) . '/public/wallboard.js');
    assert_true(is_string($js));
    assert_false(str_contains($js, 'innerHTML'), 'wallboard.js must never use innerHTML');
    assert_false(str_contains($js, 'outerHTML'), 'wallboard.js must never use outerHTML');
    assert_true(str_contains($js, 'textContent'), 'wallboard.js must render via textContent');
});

wb_test_summary('access_test');
