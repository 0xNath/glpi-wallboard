<?php

declare(strict_types=1);

/**
 * Unit tests for GlpiPlugin\Wallboard\ThresholdEvaluator:
 * - Deterministic traffic-light states (ok / warning / critical) for backlog,
 *   SLA breach risk (<30m remaining), CSAT drop, and active SEV1 crisis
 * - Sorted SLA breach ticker with PII scrubbing
 * - CSS-class-only pulse badges (zero inline styles) & prefers-reduced-motion in CSS
 *
 * @license GPL-3.0-or-later
 */

require_once __DIR__ . '/bootstrap.php';

use GlpiPlugin\Wallboard\ThresholdEvaluator;

echo "Running threshold_evaluator_test.php\n";

wb_test('Healthy metrics return ok state across all dimensions', static function (): void {
    $now = 1700000000;
    $eval = new ThresholdEvaluator(10, 25, 30, 85.0, 75.0, static fn (): int => $now);

    $res = $eval->evaluate(
        ['unassigned_tickets' => 3, 'overdue_tickets' => 0],
        [
            ['id' => 1, 'entities_id' => 1, 'title' => 'Low prio', 'time_to_resolve_ts' => $now + 7200],
        ],
        [
            'csat_pulse' => ['available' => true, 'score_pct' => 94.5, 'weak_signals' => 0],
            'warroom'    => ['available' => true, 'has_active_sev1' => false, 'active_incidents' => []],
        ]
    );

    assert_same('ok', $res['overall']['state']);
    assert_same('ok', $res['metrics']['backlog']['state']);
    assert_same('ok', $res['metrics']['sla_breach']['state']);
    assert_same('ok', $res['metrics']['csat']['state']);
    assert_same('ok', $res['metrics']['crisis']['state']);
    assert_same([], $res['sla_ticker']);
    assert_same('wb-badge wb-state-ok', $res['overall']['badge_class']);
});

wb_test('Backlog, SLA <30m breach risk, CSAT drop, and SEV1 crisis trigger deterministic warning/critical states', static function (): void {
    $now = 1700000000;
    $eval = new ThresholdEvaluator(10, 25, 30, 85.0, 75.0, static fn (): int => $now);

    // Warning tier: backlog=12, ticket with 15m remaining, CSAT=82%
    $warn = $eval->evaluate(
        ['unassigned_tickets' => 12, 'overdue_tickets' => 0],
        [
            ['id' => 10, 'entities_id' => 1, 'title' => 'VPN for alice@corp.local', 'time_to_resolve_ts' => $now + 900],
            ['id' => 11, 'entities_id' => 1, 'title' => 'Far future', 'time_to_resolve_ts' => $now + 3600],
        ],
        [
            'csat_pulse' => ['available' => true, 'score_pct' => 82.0, 'weak_signals' => 1],
        ]
    );

    assert_same('warning', $warn['overall']['state']);
    assert_same('warning', $warn['metrics']['backlog']['state']);
    assert_same('warning', $warn['metrics']['sla_breach']['state']);
    assert_same('warning', $warn['metrics']['csat']['state']);
    assert_same(1, count($warn['sla_ticker']));
    assert_same(10, $warn['sla_ticker'][0]['id']);
    assert_false(str_contains($warn['sla_ticker'][0]['title'], 'alice@corp.local'), 'Ticker title must be PII-scrubbed');
    assert_true(str_contains($warn['overall']['badge_class'], 'wb-pulse-warning'));

    // Critical tier: overdue ticket + active SEV1 + CSAT drop below 75%
    $crit = $eval->evaluate(
        ['unassigned_tickets' => 30, 'overdue_tickets' => 1],
        [
            ['id' => 20, 'entities_id' => 1, 'title' => 'Already breached', 'time_to_resolve_ts' => $now - 120],
            ['id' => 21, 'entities_id' => 1, 'title' => 'Breaching in 5m', 'time_to_resolve_ts' => $now + 300],
        ],
        [
            'csat_pulse' => ['available' => true, 'score_pct' => 68.5, 'weak_signals' => 5],
            'warroom'    => ['available' => true, 'has_active_sev1' => true, 'active_incidents' => [['id' => 1, 'severity' => 'SEV1']]],
        ]
    );

    assert_same('critical', $crit['overall']['state']);
    assert_same('critical', $crit['metrics']['backlog']['state']);
    assert_same('critical', $crit['metrics']['sla_breach']['state']);
    assert_same('critical', $crit['metrics']['csat']['state']);
    assert_same('critical', $crit['metrics']['crisis']['state']);
    assert_same(2, count($crit['sla_ticker']));
    // Ticker sorted most urgent first: -120s before +300s
    assert_same(20, $crit['sla_ticker'][0]['id']);
    assert_same(21, $crit['sla_ticker'][1]['id']);
    assert_true(str_contains($crit['overall']['badge_class'], 'wb-pulse-critical'));
});

wb_test('CSS respects prefers-reduced-motion and badges use CSS classes only (zero inline styles)', static function (): void {
    $css = file_get_contents(dirname(__DIR__) . '/public/wallboard.css');
    assert_true(is_string($css));
    assert_true(str_contains($css, 'prefers-reduced-motion: reduce'), 'wallboard.css must respect prefers-reduced-motion');
    assert_true(str_contains($css, '.wb-pulse-warning'));
    assert_true(str_contains($css, '.wb-pulse-critical'));

    foreach (['ok', 'warning', 'critical'] as $state) {
        $cls = ThresholdEvaluator::badgeClass($state);
        assert_false(str_contains($cls, 'style='), 'Badge descriptor must never contain inline style');
    }
});

wb_test_summary('threshold_evaluator_test');
