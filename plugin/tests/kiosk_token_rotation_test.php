<?php

declare(strict_types=1);

/**
 * Unit tests for GlpiPlugin\Wallboard\KioskTokenManager:
 * - Dual-key zero-downtime HMAC secret rotation (current_secret + previous_secret grace window)
 * - Expiry after grace window rejects previous-key tokens
 * - Scoped claims (preset, entity_ids, expires_at, label, jti)
 * - Revoked JTI rejection
 * - Constant-time signature tampering rejection & IP allowlist enforcement
 * - Integration with Access::authorize()
 *
 * @license GPL-3.0-or-later
 */

require_once __DIR__ . '/bootstrap.php';

use GlpiPlugin\Wallboard\Access;
use GlpiPlugin\Wallboard\Config;
use GlpiPlugin\Wallboard\KioskTokenManager;

echo "Running kiosk_token_rotation_test.php\n";

wb_test('Dual-key rotation keeps old tokens valid during grace window and rejects after grace expires', static function (): void {
    $now = 1700000000;
    $clock = static function () use (&$now): int {
        return $now;
    };

    $secret1 = bin2hex(random_bytes(32));
    $mgr = new KioskTokenManager($secret1, '', 0, ['10.10.0.0/16'], [], $clock);

    $oldToken = $mgr->issue([1, 2], 'noc', 7200, 'noc-screen-1');
    $claimsBefore = $mgr->verify($oldToken, '10.10.1.5');
    assert_true(is_array($claimsBefore));
    assert_same('current', $claimsBefore['verified_with']);
    assert_same('noc', $claimsBefore['preset']);
    assert_same([1, 2], $claimsBefore['entity_ids']);
    assert_same('noc-screen-1', $claimsBefore['label']);

    // Rotate secret with 1800s grace window.
    $rot = $mgr->rotateSecret(null, 1800);
    assert_same($secret1, $rot['previous_secret']);
    assert_true($rot['current_secret'] !== $secret1);
    assert_same($now + 1800, $rot['grace_until']);

    // Issue a new token signed by the new key.
    $newToken = $mgr->issue([1], 'executive', 7200, 'exec-tv');

    // Within grace window: BOTH old and new tokens verify!
    $now += 900;
    $oldDuringGrace = $mgr->verify($oldToken, '10.10.1.5');
    assert_true(is_array($oldDuringGrace), 'Old token must still verify during grace window');
    assert_same('previous', $oldDuringGrace['verified_with']);

    $newDuringGrace = $mgr->verify($newToken, '10.10.1.5');
    assert_true(is_array($newDuringGrace), 'New token must verify with current key');
    assert_same('current', $newDuringGrace['verified_with']);
    assert_same('executive', $newDuringGrace['preset']);

    // After grace window expires: old token is rejected, new token remains valid!
    $now += 901;
    assert_same(null, $mgr->verify($oldToken, '10.10.1.5'), 'Old token must be rejected after grace window');
    assert_true(is_array($mgr->verify($newToken, '10.10.1.5')), 'New token must remain valid after grace window');
});

wb_test('Revoked JTI immediately invalidates a single kiosk token without affecting others', static function (): void {
    $now = 1700000000;
    $clock = static fn (): int => $now;
    $secret = bin2hex(random_bytes(32));

    $mgr = new KioskTokenManager($secret, '', 0, ['127.0.0.1'], [], $clock);
    $tokA = $mgr->issue([1], 'noc', 3600, 'tv-a', [], 'jti-alpha');
    $tokB = $mgr->issue([1], 'servicedesk', 3600, 'tv-b', [], 'jti-beta');

    assert_true(is_array($mgr->verify($tokA, '127.0.0.1')));
    assert_true(is_array($mgr->verify($tokB, '127.0.0.1')));

    $mgr->revokeJti('jti-alpha');
    assert_true($mgr->isRevoked('jti-alpha'));
    assert_same(null, $mgr->verify($tokA, '127.0.0.1'), 'Revoked token must be rejected');
    assert_true(is_array($mgr->verify($tokB, '127.0.0.1')), 'Non-revoked token must remain valid');
});

wb_test('Invalid preset claim, expiration, tampered signature, and disallowed IP are rejected', static function (): void {
    $now = 1700000000;
    $clock = static function () use (&$now): int {
        return $now;
    };
    $secret = bin2hex(random_bytes(32));
    $mgr = new KioskTokenManager($secret, '', 0, ['192.168.10.0/24'], [], $clock);

    assert_throws(\InvalidArgumentException::class, static fn () => $mgr->issue([1], 'invalid_preset', 3600));

    $tok = $mgr->issue([3], 'servicedesk', 600, 'hd-tv');
    assert_same(null, $mgr->verify($tok, '192.168.11.5'), 'Disallowed IP must be rejected');

    [$p, $s] = explode('.', $tok, 2);
    assert_same(null, $mgr->verify($p . '.' . strrev($s), '192.168.10.5'), 'Tampered signature must be rejected');

    $now += 600;
    assert_same(null, $mgr->verify($tok, '192.168.10.5'), 'Expired token must be rejected');
});

wb_test('Access::authorize() returns preset claim for v2 kiosk tokens', static function (): void {
    $now = 1700000000;
    $clock = static fn (): int => $now;
    $secret = bin2hex(random_bytes(32));

    $cfg = new Config([
        'kiosk_enabled'        => 1,
        'kiosk_signing_secret' => $secret,
        'kiosk_ip_allowlist'   => '10.0.0.0/8',
    ]);
    $mgr = new KioskTokenManager($secret, '', 0, ['10.0.0.0/8'], [], $clock);
    $tok = $mgr->issue([4, 5], 'executive', 3600, 'dsi-tv');

    $access = new Access($cfg, null, null, null, $mgr);
    $auth = $access->authorize($tok, '10.1.2.3');

    assert_same('kiosk', $auth['mode']);
    assert_same([4, 5], $auth['entities']);
    assert_same('executive', $auth['preset']);
    assert_same('dsi-tv', $auth['label']);
});

wb_test_summary('kiosk_token_rotation_test');
