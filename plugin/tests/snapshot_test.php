<?php

declare(strict_types=1);

/**
 * Unit tests for GlpiPlugin\Wallboard\Snapshot:
 * - KPI aggregation per entity and group
 * - Entity scoping isolation
 * - Zero-PII / zero-body / zero-secret sanitization guarantee
 *
 * @license GPL-3.0-or-later
 */

require_once __DIR__ . '/bootstrap.php';

use GlpiPlugin\Wallboard\Config;
use GlpiPlugin\Wallboard\Snapshot;

echo "Running snapshot_test.php\n";

wb_test('KPI aggregation computes unassigned, overdue, SLA-critical, incidents, technicians, changes/problems', static function (): void {
    $now = 1700000000;
    $config = new Config(['sla_warning_minutes' => 60, 'max_highlights' => 10]);
    $snapshot = new Snapshot($config, static fn (): int => $now);

    $tickets = [
        // Entity 1, unassigned, overdue incident
        [
            'id' => 101, 'entities_id' => 1, 'name' => 'Core router down',
            'status' => Snapshot::STATUS_NEW, 'type' => Snapshot::TYPE_INCIDENT,
            'urgency' => 5, 'time_to_resolve_ts' => $now - 60,
            'category' => 'Network', 'technician_ids' => [], 'group_ids' => [10],
        ],
        // Entity 1, assigned to tech 7, SLA critical (in 30 min)
        [
            'id' => 102, 'entities_id' => 1, 'name' => 'VPN slowness',
            'status' => Snapshot::STATUS_ASSIGNED, 'type' => Snapshot::TYPE_INCIDENT,
            'urgency' => 4, 'time_to_resolve_ts' => $now + 1800,
            'category' => 'Network', 'technician_ids' => [7], 'group_ids' => [10],
        ],
        // Entity 2, assigned to tech 7 & 8, healthy SLA, request (type=2)
        [
            'id' => 103, 'entities_id' => 2, 'name' => 'New laptop request',
            'status' => Snapshot::STATUS_ASSIGNED, 'type' => 2,
            'urgency' => 2, 'time_to_resolve_ts' => $now + 7200,
            'category' => 'Hardware', 'technician_ids' => [7, 8], 'group_ids' => [20],
        ],
        // Entity 1, solved (must be excluded)
        [
            'id' => 104, 'entities_id' => 1, 'name' => 'Already solved',
            'status' => Snapshot::STATUS_SOLVED, 'type' => Snapshot::TYPE_INCIDENT,
            'urgency' => 5, 'time_to_resolve_ts' => $now - 10,
            'category' => 'Network', 'technician_ids' => [9], 'group_ids' => [10],
        ],
        // Entity 99 (outside authorized scope -> must be excluded!)
        [
            'id' => 999, 'entities_id' => 99, 'name' => 'Secret entity ticket',
            'status' => Snapshot::STATUS_NEW, 'type' => Snapshot::TYPE_INCIDENT,
            'urgency' => 5, 'time_to_resolve_ts' => $now - 500,
            'category' => 'Secret', 'technician_ids' => [], 'group_ids' => [10],
        ],
    ];

    $changesProblems = [
        ['id' => 50, 'entities_id' => 1, 'status' => Snapshot::STATUS_ASSIGNED],
        ['id' => 51, 'entities_id' => 2, 'status' => Snapshot::STATUS_NEW],
        ['id' => 52, 'entities_id' => 99, 'status' => Snapshot::STATUS_NEW], // out of scope
    ];

    $out = $snapshot->build([1, 2], [], $tickets, $changesProblems, [], [1 => 'HQ', 2 => 'Branch']);

    assert_same(1, $out['kpis']['unassigned_tickets']);
    assert_same(1, $out['kpis']['overdue_tickets']);
    assert_same(1, $out['kpis']['sla_critical_tickets']);
    assert_same(2, $out['kpis']['open_incidents']);
    assert_same(2, $out['kpis']['active_technicians']); // techs 7 and 8
    assert_same(2, $out['kpis']['recent_changes_problems']);
    assert_same(2, count($out['by_entity']));

    // Out-of-scope ticket #999 must never appear in highlights.
    $json = json_encode($out, JSON_THROW_ON_ERROR);
    assert_false(str_contains($json, 'Secret entity ticket'));
});

wb_test('Zero-PII and zero-secret guarantee scrubs emails, phones, URL credentials, tokens, and HTML', static function (): void {
    $now = 1700000000;
    $snapshot = new Snapshot(new Config(), static fn (): int => $now);

    $tickets = [
        [
            'id'                 => 201,
            'entities_id'        => 1,
            'name'               => '<b>Reset</b> for alice.dupont@corp.local call +33 6 12 34 56 78 https://admin:SuperPass123@db.internal ghp_1234567890abcdef123456',
            'content'            => 'PRIVATE_BODY_MUST_NEVER_LEAK_XYZ',
            'requester_email'    => 'bob@corp.local',
            'status'             => Snapshot::STATUS_NEW,
            'type'               => Snapshot::TYPE_INCIDENT,
            'urgency'            => 5,
            'time_to_resolve_ts' => $now - 10,
            'category'           => 'Access',
            'technician_ids'     => [],
        ],
    ];

    $out = $snapshot->build([1], [], $tickets);
    $json = json_encode($out, JSON_THROW_ON_ERROR);

    assert_false(str_contains($json, 'PRIVATE_BODY_MUST_NEVER_LEAK_XYZ'), 'Ticket body must never leak');
    assert_false(str_contains($json, 'alice.dupont@corp.local'), 'Email must be scrubbed');
    assert_false(str_contains($json, 'bob@corp.local'), 'Requester email must never leak');
    assert_false(str_contains($json, 'SuperPass123'), 'URL password must be scrubbed');
    assert_false(str_contains($json, 'ghp_1234567890abcdef123456'), 'API token must be scrubbed');
    assert_false(str_contains($json, '<b>'), 'HTML tags must be stripped');
});

wb_test_summary('snapshot_test');
