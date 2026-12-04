<?php

declare(strict_types=1);

/**
 * Unit tests for GlpiPlugin\Wallboard\EcosystemFeeds:
 * - glpi-hive (ai:alerts, FinOps budget gauge, deflected tickets)
 * - glpi-documentaliste (pending RGPD approvals & daily blocks)
 * - glpi-warroom (active major incidents, SEV1 flag, timeline & comms cadence)
 * - glpi-oncall (current responder & schedule)
 * - glpi-csat-pulse (live CSAT % & weak-signal count)
 * - glpi-changeguard (freeze window & upcoming CAB count)
 * - glpi-cmdb-drift (Shadow IT & unreconciled assets)
 * - glpi-onboarding (active arrivals & pending equipment)
 * - glpi-realtime (SSE/WS push trigger status)
 * - Strictly fail-open when any companion plugin is absent or throws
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
            'alerts' => [
                ['kind' => 'storm', 'severity' => 'critical', 'title' => 'Mail storm affecting user@corp.local', 'entities_id' => 1, 'count' => 14],
                ['kind' => 'dynatrace', 'severity' => 'high', 'title' => 'Other entity alert', 'entities_id' => 99, 'count' => 2],
            ],
            'budget_used_pct'   => 64.2,
            'deflected_tickets' => 128,
        ],
        documentalisteReader: static fn (array $entities): array => [
            'pending_approvals' => 3,
            'daily_blocks'      => 12,
        ],
        warroomReader: static fn (array $entities): array => [
            'active_incidents' => [
                ['id' => 77, 'entities_id' => 1, 'severity' => 'SEV1', 'title' => 'ERP outage https://svc:secret@erp.local', 'started_at' => '2026-12-03T22:00:00Z'],
            ],
            'comms_cadence_minutes' => 15,
            'next_comms_at'         => '2026-12-03T22:30:00Z',
            'timeline'              => [
                ['at' => '22:05Z', 'summary' => 'Failover initiated by ops@corp.local'],
            ],
        ],
        oncallReader: static fn (array $entities): array => [
            'current_responder' => 'SRE Primary (+33 6 11 22 33 44)',
            'schedule_name'     => 'Infra 24/7',
            'escalation_level'  => 1,
            'shift_ends_at'     => '08:00Z',
        ],
        csatPulseReader: static fn (array $entities): array => [
            'score_pct'     => 91.4,
            'responses_24h' => 47,
            'weak_signals'  => 2,
            'trend'         => 'up',
        ],
        changeguardReader: static fn (array $entities): array => [
            'freeze_active'      => true,
            'freeze_reason'      => 'Year-end freeze',
            'upcoming_cab_count' => 6,
            'high_risk_changes'  => 1,
        ],
        cmdbDriftReader: static fn (array $entities): array => [
            'shadow_it_count'     => 9,
            'unreconciled_assets' => 21,
            'last_scan_at'        => '2026-12-03T21:00:00Z',
        ],
        onboardingReader: static fn (array $entities): array => [
            'active_arrivals'   => 5,
            'pending_equipment' => 2,
            'upcoming_7d'       => 8,
        ],
        realtimeReader: static fn (array $entities): array => [
            'transport'              => 'ws',
            'push_trigger_available' => true,
            'channel'                => 'wallboard:refresh',
        ]
    );

    $out = $feeds->collect([1]);

    assert_true($out['hive']['available']);
    assert_same(1, count($out['hive']['alerts']), 'Out-of-scope entity 99 alert must be filtered');
    assert_false(str_contains($out['hive']['alerts'][0]['title'], 'user@corp.local'));
    assert_same(64.2, $out['hive']['budget_used_pct']);
    assert_same(128, $out['hive']['deflected_tickets']);

    assert_true($out['documentaliste']['available']);
    assert_same(3, $out['documentaliste']['pending_approvals']);
    assert_same(12, $out['documentaliste']['daily_blocks']);

    assert_true($out['warroom']['available']);
    assert_true($out['warroom']['has_active_sev1']);
    assert_same(1, count($out['warroom']['active_incidents']));
    assert_false(str_contains($out['warroom']['active_incidents'][0]['title'], 'secret'));
    assert_same(15, $out['warroom']['comms_cadence_minutes']);
    assert_false(str_contains($out['warroom']['timeline'][0]['summary'], 'ops@corp.local'));

    assert_true($out['oncall']['available']);
    assert_false(str_contains($out['oncall']['current_responder'], '11 22 33 44'), 'Phone PII must be scrubbed');
    assert_same('Infra 24/7', $out['oncall']['schedule_name']);

    assert_true($out['csat_pulse']['available']);
    assert_same(91.4, $out['csat_pulse']['score_pct']);
    assert_same(2, $out['csat_pulse']['weak_signals']);
    assert_same('up', $out['csat_pulse']['trend']);

    assert_true($out['changeguard']['available']);
    assert_true($out['changeguard']['freeze_active']);
    assert_same(6, $out['changeguard']['upcoming_cab_count']);

    assert_true($out['cmdb_drift']['available']);
    assert_same(9, $out['cmdb_drift']['shadow_it_count']);
    assert_same(21, $out['cmdb_drift']['unreconciled_assets']);

    assert_true($out['onboarding']['available']);
    assert_same(5, $out['onboarding']['active_arrivals']);
    assert_same(2, $out['onboarding']['pending_equipment']);

    assert_true($out['realtime']['available']);
    assert_true($out['realtime']['push_trigger_available']);
    assert_same('ws', $out['realtime']['transport']);
});

wb_test('Ecosystem feeds fail open cleanly when all companions are absent', static function (): void {
    $feeds = new EcosystemFeeds(new Config());
    $out = $feeds->collect([1], null, null);

    foreach (['hive', 'documentaliste', 'warroom', 'oncall', 'csat_pulse', 'changeguard', 'cmdb_drift', 'onboarding', 'realtime'] as $key) {
        assert_false($out[$key]['available'], "Feed {$key} must report available=false when absent");
    }
    assert_same([], $out['hive']['alerts']);
    assert_same(0, $out['documentaliste']['pending_approvals']);
    assert_same([], $out['warroom']['active_incidents']);
    assert_false($out['warroom']['has_active_sev1']);
    assert_same(0, $out['cmdb_drift']['shadow_it_count']);
    assert_same(0, $out['onboarding']['active_arrivals']);
    assert_false($out['realtime']['push_trigger_available']);
});

wb_test('Ecosystem feeds fail open when every companion reader throws exceptions', static function (): void {
    $boom = static function (): array {
        throw new \RuntimeException('Companion unavailable');
    };

    $feeds = new EcosystemFeeds(
        new Config(),
        hiveReader: $boom,
        documentalisteReader: $boom,
        warroomReader: $boom,
        oncallReader: $boom,
        csatPulseReader: $boom,
        changeguardReader: $boom,
        cmdbDriftReader: $boom,
        onboardingReader: $boom,
        realtimeReader: $boom
    );

    $out = $feeds->collect([1]);
    foreach (['hive', 'documentaliste', 'warroom', 'oncall', 'csat_pulse', 'changeguard', 'cmdb_drift', 'onboarding', 'realtime'] as $key) {
        assert_false($out[$key]['available'], "Feed {$key} must fail open when reader throws");
    }
});

wb_test_summary('ecosystem_feeds_test');
