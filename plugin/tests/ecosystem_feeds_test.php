<?php

declare(strict_types=1);

/**
 * Unit tests for GlpiPlugin\Wallboard\EcosystemFeeds:
 * - glpi-hive ai:alerts (entity filtered & PII scrubbed)
 * - glpi-documentaliste pending RGPD approvals & daily blocks
 * - glpi-warroom active major incident banner
 * - Strictly fail-open when companions are absent or throw
 *
 * @license GPL-3.0-or-later
 */

require_once __DIR__ . '/bootstrap.php';

use GlpiPlugin\Wallboard\Config;
use GlpiPlugin\Wallboard\EcosystemFeeds;

echo "Running ecosystem_feeds_test.php\n";

wb_test('All ecosystem feeds return sanitized, entity-scoped data when available', static function (): void {
    $config = new Config();
    $feeds = new EcosystemFeeds(
        $config,
        hiveReader: static fn (array $entities): array => [
            ['kind' => 'storm', 'severity' => 'critical', 'title' => 'Mail storm affecting user@corp.local', 'entities_id' => 1, 'count' => 14],
            ['kind' => 'dynatrace', 'severity' => 'high', 'title' => 'Other entity alert', 'entities_id' => 99, 'count' => 2],
        ],
        documentalisteReader: static fn (array $entities): array => [
            'pending_approvals' => 3,
            'daily_blocks'      => 12,
        ],
        warroomReader: static fn (array $entities): array => [
            ['id' => 77, 'entities_id' => 1, 'severity' => 'P1', 'title' => 'ERP outage https://svc:secret@erp.local', 'started_at' => '2026-12-03T22:00:00Z'],
        ]
    );

    $out = $feeds->collect([1]);

    assert_true($out['hive']['available']);
    assert_same(1, count($out['hive']['alerts']), 'Out-of-scope entity 99 alert must be filtered');
    assert_false(str_contains($out['hive']['alerts'][0]['title'], 'user@corp.local'));

    assert_true($out['documentaliste']['available']);
    assert_same(3, $out['documentaliste']['pending_approvals']);
    assert_same(12, $out['documentaliste']['daily_blocks']);

    assert_true($out['warroom']['available']);
    assert_same(1, count($out['warroom']['active_incidents']));
    assert_false(str_contains($out['warroom']['active_incidents'][0]['title'], 'secret'));
});

wb_test('Ecosystem feeds fail open cleanly when companions are absent', static function (): void {
    $feeds = new EcosystemFeeds(new Config());
    $out = $feeds->collect([1], null, null);

    assert_false($out['hive']['available']);
    assert_same([], $out['hive']['alerts']);
    assert_false($out['documentaliste']['available']);
    assert_same(0, $out['documentaliste']['pending_approvals']);
    assert_false($out['warroom']['available']);
    assert_same([], $out['warroom']['active_incidents']);
});

wb_test('Ecosystem feeds fail open when companion readers throw exceptions', static function (): void {
    $feeds = new EcosystemFeeds(
        new Config(),
        hiveReader: static function (): array {
            throw new \RuntimeException('Valkey timeout');
        },
        documentalisteReader: static function (): array {
            throw new \RuntimeException('Table missing');
        },
        warroomReader: static function (): array {
            throw new \RuntimeException('Warroom offline');
        }
    );

    $out = $feeds->collect([1]);
    assert_false($out['hive']['available']);
    assert_false($out['documentaliste']['available']);
    assert_false($out['warroom']['available']);
});

wb_test_summary('ecosystem_feeds_test');
