<?php

declare(strict_types=1);

/**
 * Aggregated Service Desk & DSI KPI snapshot builder for glpi-wallboard.
 *
 * Security invariant: ZERO ticket bodies, ZERO followups, ZERO requester PII, and ZERO
 * secrets ever leave this class. Only numeric KPIs and strictly whitelisted, scrubbed
 * highlights are returned.
 *
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Wallboard;

final class Snapshot
{
    public const STATUS_NEW      = 1;
    public const STATUS_ASSIGNED = 2;
    public const STATUS_PLANNED  = 3;
    public const STATUS_WAITING  = 4;
    public const STATUS_SOLVED   = 5;
    public const STATUS_CLOSED   = 6;

    public const OPEN_STATUSES = [
        self::STATUS_NEW,
        self::STATUS_ASSIGNED,
        self::STATUS_PLANNED,
        self::STATUS_WAITING,
    ];

    public const TYPE_INCIDENT = 1;

    private Config $config;
    /** @var callable(): int */
    private $clock;

    /**
     * @param Config               $config
     * @param callable(): int|null $clock
     */
    public function __construct(Config $config, ?callable $clock = null)
    {
        $this->config = $config;
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * Build a complete wallboard snapshot from raw dataset arrays (or GLPI $DB via fromGlpiDb()).
     *
     * @param int[]                               $entityIds      Authorized entity scope
     * @param int[]                               $groupIds       Optional group filter (empty = all)
     * @param array<int, array<string, mixed>>    $tickets        Open ticket metadata rows
     * @param array<int, array<string, mixed>>    $changesProblems Recent open changes/problems
     * @param array<string, mixed>                $ecosystemFeeds Output from EcosystemFeeds::collect()
     * @param array<int, string>                  $entityNames    Optional map of entity_id => name
     * @return array<string, mixed>
     */
    public function build(
        array $entityIds,
        array $groupIds,
        array $tickets,
        array $changesProblems = [],
        array $ecosystemFeeds = [],
        array $entityNames = []
    ): array {
        $now = ($this->clock)();
        $slaWarnSeconds = $this->config->getSlaWarningMinutes() * 60;
        $allowedEntities = array_values(array_unique(array_map('intval', $entityIds)));
        $allowedGroups = array_values(array_unique(array_filter(array_map('intval', $groupIds), static fn (int $g): bool => $g > 0)));

        $kpis = self::emptyKpis();
        $activeTechIds = [];
        $byEntity = [];
        $byEntityTechs = [];

        foreach ($allowedEntities as $eid) {
            $byEntity[$eid] = [
                'entities_id' => $eid,
                'name'        => self::scrubText($entityNames[$eid] ?? ("Entity #{$eid}"), 48),
                'kpis'        => self::emptyKpis(),
            ];
            $byEntityTechs[$eid] = [];
        }

        $highlights = [];

        foreach ($tickets as $t) {
            $eid = (int) ($t['entities_id'] ?? -1);
            if (!in_array($eid, $allowedEntities, true)) {
                continue;
            }

            $status = (int) ($t['status'] ?? 0);
            if (!in_array($status, self::OPEN_STATUSES, true)) {
                continue;
            }

            $ticketGroups = array_map('intval', (array) ($t['group_ids'] ?? []));
            if ($allowedGroups !== [] && array_intersect($allowedGroups, $ticketGroups) === []) {
                continue;
            }

            $techIds = array_values(array_unique(array_filter(
                array_map('intval', (array) ($t['technician_ids'] ?? [])),
                static fn (int $uid): bool => $uid > 0
            )));

            $isUnassigned = ($techIds === [] && $status === self::STATUS_NEW) || $techIds === [];
            if ($isUnassigned) {
                $kpis['unassigned_tickets']++;
                $byEntity[$eid]['kpis']['unassigned_tickets']++;
            } else {
                foreach ($techIds as $uid) {
                    $activeTechIds[$uid] = true;
                    $byEntityTechs[$eid][$uid] = true;
                }
            }

            if ((int) ($t['type'] ?? 0) === self::TYPE_INCIDENT) {
                $kpis['open_incidents']++;
                $byEntity[$eid]['kpis']['open_incidents']++;
            }

            $slaState = 'ok';
            $ttr = isset($t['time_to_resolve_ts']) ? (int) $t['time_to_resolve_ts'] : null;
            $remainingSeconds = null;
            if ($ttr !== null && $ttr > 0) {
                $remainingSeconds = $ttr - $now;
                if ($ttr <= $now) {
                    $slaState = 'overdue';
                    $kpis['overdue_tickets']++;
                    $byEntity[$eid]['kpis']['overdue_tickets']++;
                } elseif ($ttr <= ($now + $slaWarnSeconds)) {
                    $slaState = 'critical';
                    $kpis['sla_critical_tickets']++;
                    $byEntity[$eid]['kpis']['sla_critical_tickets']++;
                }
            }

            // Highlight urgent, overdue, SLA-critical, or unassigned tickets (strictly sanitized).
            $urgency = max(1, min(5, (int) ($t['urgency'] ?? 3)));
            if ($urgency >= 4) {
                $kpis['p1_p2_backlog']++;
                $byEntity[$eid]['kpis']['p1_p2_backlog']++;
            }
            if ($slaState !== 'ok' || $urgency >= 4 || $isUnassigned) {
                $highlights[] = [
                    'id'                 => (int) ($t['id'] ?? 0),
                    'entities_id'        => $eid,
                    'category'           => self::scrubText((string) ($t['category'] ?? 'Uncategorized'), 48),
                    'title'              => self::scrubText((string) ($t['name'] ?? ''), 96),
                    'urgency'            => $urgency,
                    'sla_state'          => $slaState,
                    'remaining_seconds'  => $remainingSeconds,
                    'unassigned'         => $isUnassigned,
                ];
            }
        }

        // Count recent open changes and problems within entity scope.
        foreach ($changesProblems as $cp) {
            $eid = (int) ($cp['entities_id'] ?? -1);
            if (!in_array($eid, $allowedEntities, true)) {
                continue;
            }
            $status = (int) ($cp['status'] ?? 0);
            if (!in_array($status, self::OPEN_STATUSES, true)) {
                continue;
            }
            $kpis['recent_changes_problems']++;
            $byEntity[$eid]['kpis']['recent_changes_problems']++;
        }

        $kpis['active_technicians'] = count($activeTechIds);
        foreach ($allowedEntities as $eid) {
            $byEntity[$eid]['kpis']['active_technicians'] = count($byEntityTechs[$eid]);
        }

        // Sort highlights: overdue first, then critical, then highest urgency, then lowest ID.
        $slaRank = ['overdue' => 0, 'critical' => 1, 'ok' => 2];
        usort($highlights, static function (array $a, array $b) use ($slaRank): int {
            $r = ($slaRank[$a['sla_state']] ?? 2) <=> ($slaRank[$b['sla_state']] ?? 2);
            if ($r !== 0) {
                return $r;
            }
            $u = $b['urgency'] <=> $a['urgency'];
            if ($u !== 0) {
                return $u;
            }
            return $a['id'] <=> $b['id'];
        });

        $highlights = array_slice($highlights, 0, $this->config->getMaxHighlights());

        $thresholdEval = ThresholdEvaluator::fromConfig($this->config, $this->clock)
            ->evaluate($kpis, $highlights, $ecosystemFeeds);

        return [
            'generated_at' => gmdate('Y-m-d\TH:i:s\Z', $now),
            'entities'     => $allowedEntities,
            'groups'       => $allowedGroups,
            'kpis'         => $kpis,
            'by_entity'    => array_values($byEntity),
            'highlights'   => $highlights,
            'ecosystem'    => $ecosystemFeeds,
            'thresholds'   => $thresholdEval,
            'sla_ticker'   => $thresholdEval['sla_ticker'],
        ];
    }

    /**
     * Collect live ticket & change/problem metadata from GLPI's $DB (no bodies, no PII)
     * and build a snapshot.
     *
     * @param object               $db
     * @param int[]                $entityIds
     * @param int[]                $groupIds
     * @param array<string, mixed> $ecosystemFeeds
     * @return array<string, mixed>
     */
    public function fromGlpiDb(
        object $db,
        array $entityIds,
        array $groupIds = [],
        array $ecosystemFeeds = []
    ): array {
        $tickets = [];
        $changesProblems = [];
        $entityNames = [];

        if ($entityIds === []) {
            return $this->build([], $groupIds, [], [], $ecosystemFeeds, []);
        }

        if (method_exists($db, 'request')) {
            // Entity names
            $entIter = $db->request([
                'SELECT' => ['id', 'name'],
                'FROM'   => 'glpi_entities',
                'WHERE'  => ['id' => $entityIds],
            ]);
            foreach ($entIter as $row) {
                if (is_array($row)) {
                    $entityNames[(int) $row['id']] = (string) ($row['name'] ?? '');
                }
            }

            // Open tickets (strictly metadata columns — NEVER `content`)
            $ticketIter = $db->request([
                'SELECT' => [
                    'glpi_tickets.id',
                    'glpi_tickets.entities_id',
                    'glpi_tickets.name',
                    'glpi_tickets.status',
                    'glpi_tickets.type',
                    'glpi_tickets.urgency',
                    'glpi_tickets.time_to_resolve',
                    'glpi_itilcategories.name AS category',
                ],
                'FROM'      => 'glpi_tickets',
                'LEFT JOIN' => [
                    'glpi_itilcategories' => [
                        'ON' => [
                            'glpi_tickets'        => 'itilcategories_id',
                            'glpi_itilcategories' => 'id',
                        ],
                    ],
                ],
                'WHERE' => [
                    'glpi_tickets.is_deleted'  => 0,
                    'glpi_tickets.entities_id' => $entityIds,
                    'glpi_tickets.status'      => self::OPEN_STATUSES,
                ],
                'LIMIT' => 500,
            ]);

            $ticketMap = [];
            foreach ($ticketIter as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $tid = (int) $row['id'];
                $ttrTs = !empty($row['time_to_resolve']) ? (int) strtotime((string) $row['time_to_resolve'] . ' UTC') : null;
                $ticketMap[$tid] = [
                    'id'                 => $tid,
                    'entities_id'        => (int) $row['entities_id'],
                    'name'               => (string) ($row['name'] ?? ''),
                    'status'             => (int) $row['status'],
                    'type'               => (int) ($row['type'] ?? 0),
                    'urgency'            => (int) ($row['urgency'] ?? 3),
                    'time_to_resolve_ts' => $ttrTs,
                    'category'           => (string) ($row['category'] ?? 'Uncategorized'),
                    'technician_ids'     => [],
                    'group_ids'          => [],
                ];
            }

            if ($ticketMap !== []) {
                $tids = array_keys($ticketMap);
                // Assigned technicians (type = 2 in glpi_tickets_users)
                $tuIter = $db->request([
                    'SELECT' => ['tickets_id', 'users_id'],
                    'FROM'   => 'glpi_tickets_users',
                    'WHERE'  => ['tickets_id' => $tids, 'type' => 2],
                ]);
                foreach ($tuIter as $row) {
                    if (is_array($row) && isset($ticketMap[(int) $row['tickets_id']])) {
                        $ticketMap[(int) $row['tickets_id']]['technician_ids'][] = (int) $row['users_id'];
                    }
                }

                // Assigned groups (type = 2 in glpi_groups_tickets)
                $gtIter = $db->request([
                    'SELECT' => ['tickets_id', 'groups_id'],
                    'FROM'   => 'glpi_groups_tickets',
                    'WHERE'  => ['tickets_id' => $tids, 'type' => 2],
                ]);
                foreach ($gtIter as $row) {
                    if (is_array($row) && isset($ticketMap[(int) $row['tickets_id']])) {
                        $ticketMap[(int) $row['tickets_id']]['group_ids'][] = (int) $row['groups_id'];
                    }
                }
            }

            $tickets = array_values($ticketMap);

            // Recent open changes and problems
            foreach (['glpi_changes', 'glpi_problems'] as $table) {
                $cpIter = $db->request([
                    'SELECT' => ['id', 'entities_id', 'status'],
                    'FROM'   => $table,
                    'WHERE'  => [
                        'is_deleted'  => 0,
                        'entities_id' => $entityIds,
                        'status'      => self::OPEN_STATUSES,
                    ],
                    'LIMIT' => 200,
                ]);
                foreach ($cpIter as $row) {
                    if (is_array($row)) {
                        $changesProblems[] = $row;
                    }
                }
            }
        }

        return $this->build($entityIds, $groupIds, $tickets, $changesProblems, $ecosystemFeeds, $entityNames);
    }

    /**
     * Strip HTML tags, control characters, emails, phone numbers, URL credentials, and
     * common API/bearer token patterns so no PII or secret leaks onto a TV screen.
     */
    public static function scrubText(string $text, int $maxLen = 96): string
    {
        $clean = strip_tags($text);
        $clean = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $clean) ?? $clean;

        // Scrub URLs containing credentials (scheme://user:pass@host)
        $clean = preg_replace('/([a-z][a-z0-9+.-]*:\/\/)[^@\s]+@/i', '$1[REDACTED]@', $clean) ?? $clean;
        // Scrub email addresses
        $clean = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[REDACTED:EMAIL]', $clean) ?? $clean;
        // Scrub common token prefixes (ghp_, AKIA, sk-, Bearer ...)
        $clean = preg_replace('/\b(?:ghp_[A-Za-z0-9]{16,}|AKIA[0-9A-Z]{16}|sk-[A-Za-z0-9]{16,}|Bearer\s+[A-Za-z0-9._-]{12,})\b/i', '[REDACTED:TOKEN]', $clean) ?? $clean;
        // Scrub phone-like sequences (>= 9 digits with optional separators)
        $clean = preg_replace('/(?<!\d)(?:\+?\d[\d\s().-]{8,}\d)(?!\d)/', '[REDACTED:PHONE]', $clean) ?? $clean;

        $clean = trim(preg_replace('/\s+/', ' ', $clean) ?? $clean);
        if (mb_strlen($clean, 'UTF-8') > $maxLen) {
            $clean = rtrim(mb_substr($clean, 0, max(1, $maxLen - 1), 'UTF-8')) . '…';
        }

        return $clean;
    }

    /**
     * @return array<string, int>
     */
    private static function emptyKpis(): array
    {
        return [
            'unassigned_tickets'      => 0,
            'sla_critical_tickets'    => 0,
            'overdue_tickets'         => 0,
            'open_incidents'          => 0,
            'active_technicians'      => 0,
            'recent_changes_problems' => 0,
            'p1_p2_backlog'           => 0,
        ];
    }
}
