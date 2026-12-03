<?php

declare(strict_types=1);

/**
 * Unit tests for GlpiPlugin\Wallboard\KioskToken:
 * - Issuance & HMAC-SHA256 verification
 * - Expiration enforcement
 * - Token rotation invalidates old tokens
 * - IPv4/IPv6 exact & CIDR allowlist enforcement
 *
 * @license GPL-3.0-or-later
 */

require_once __DIR__ . '/bootstrap.php';

use GlpiPlugin\Wallboard\KioskToken;

echo "Running kiosk_token_test.php\n";

$secret = bin2hex(random_bytes(32));

wb_test('Issued kiosk token verifies within TTL and IP allowlist', static function () use ($secret): void {
    $now = 1700000000;
    $kt = new KioskToken($secret, 1, ['10.20.0.0/16', '2001:db8::/32'], static function () use (&$now): int {
        return $now;
    });

    $token = $kt->issue([2, 1, 2], 3600, [5], 'noc-tv-1');
    $claims = $kt->verify($token, '10.20.42.9');

    assert_true(is_array($claims));
    assert_same([1, 2], $claims['entities']);
    assert_same([5], $claims['groups']);
    assert_same('noc-tv-1', $claims['label']);
    assert_same('wallboard:read', $claims['scope']);

    // IPv6 CIDR match also works.
    assert_true(is_array($kt->verify($token, '2001:db8::abcd')));
});

wb_test('Kiosk token rejects disallowed IP and empty allowlist (fail-closed)', static function () use ($secret): void {
    $now = 1700000000;
    $kt = new KioskToken($secret, 1, ['10.20.0.0/24'], static function () use (&$now): int {
        return $now;
    });
    $token = $kt->issue([1], 3600);

    assert_same(null, $kt->verify($token, '10.20.1.5'));
    assert_same(null, $kt->verify($token, '192.168.1.10'));

    $emptyAllowlist = new KioskToken($secret, 1, [], static function () use (&$now): int {
        return $now;
    });
    assert_same(null, $emptyAllowlist->verify($token, '127.0.0.1'));
});

wb_test('Expired kiosk token is rejected', static function () use ($secret): void {
    $now = 1700000000;
    $kt = new KioskToken($secret, 1, ['127.0.0.1'], static function () use (&$now): int {
        return $now;
    });

    $token = $kt->issue([0], 300);
    $now += 300;
    assert_same(null, $kt->verify($token, '127.0.0.1'));
});

wb_test('Rotating generation invalidates previously issued tokens', static function () use ($secret): void {
    $now = 1700000000;
    $clock = static function () use (&$now): int {
        return $now;
    };

    $gen1 = new KioskToken($secret, 1, ['127.0.0.1'], $clock);
    $oldToken = $gen1->issue([0], 3600);
    assert_true(is_array($gen1->verify($oldToken, '127.0.0.1')));

    $gen2 = new KioskToken($secret, 2, ['127.0.0.1'], $clock);
    assert_same(null, $gen2->verify($oldToken, '127.0.0.1'));

    $newToken = $gen2->issue([0], 3600);
    assert_true(is_array($gen2->verify($newToken, '127.0.0.1')));
});

wb_test('Tampered kiosk token payload or signature is rejected', static function () use ($secret): void {
    $now = 1700000000;
    $kt = new KioskToken($secret, 1, ['127.0.0.1'], static function () use (&$now): int {
        return $now;
    });

    $token = $kt->issue([1], 3600);
    [$p, $s] = explode('.', $token, 2);
    $tamperedPayload = $p . 'A.' . $s;
    $tamperedSig = $p . '.' . strrev($s);

    assert_same(null, $kt->verify($tamperedPayload, '127.0.0.1'));
    assert_same(null, $kt->verify($tamperedSig, '127.0.0.1'));
});

wb_test_summary('kiosk_token_test');
