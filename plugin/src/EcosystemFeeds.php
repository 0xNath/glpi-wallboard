<?php

declare(strict_types=1);

/**
 * Fail-open companion ecosystem feeds for glpi-wallboard:
 * - glpi-hive (ai:alerts, FinOps budget gauge & deflected tickets)
 * - glpi-documentaliste (pending RGPD approvals & daily block counter)
 * - glpi-warroom (active major incident banner, SEV1 takeover, impact timeline & comms cadence)
 * - glpi-oncall (current on-call responder & shift schedule)
 * - glpi-csat-pulse (live CSAT % & weak-signal count)
 * - glpi-changeguard (freeze window status & upcoming CAB count)
 * - glpi-cmdb-drift (Shadow IT & unreconciled asset count)
 * - glpi-onboarding (active arrivals & pending equipment)
 * - glpi-realtime (SSE/WS live push trigger availability)
 *
 * Every feed is strictly fail-open: missing plugins, missing tables, or Valkey errors
 * return clean empty defaults and never break the wallboard.
 *
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Wallboard;

final class EcosystemFeeds
{
    private Config $config;
    /** @var callable(int[]): array<string, mixed>|null */
    private $hiveReader;
    /** @var callable(int[]): array{pending_approvals: int, daily_blocks: int}|null */
    private $documentalisteReader;
    /** @var callable(int[]): array<string, mixed>|null */
    private $warroomReader;
    /** @var callable(int[]): array<string, mixed>|null */
    private $oncallReader;
    /** @var callable(int[]): array<string, mixed>|null */
    private $csatPulseReader;
    /** @var callable(int[]): array<string, mixed>|null */
    private $changeguardReader;
    /** @var callable(int[]): array<string, mixed>|null */
    private $cmdbDriftReader;
    /** @var callable(int[]): array<string, mixed>|null */
    private $onboardingReader;
    /** @var callable(int[]): array<string, mixed>|null */
    private $realtimeReader;

    /**
     * @param Config                                    $config
     * @param callable(int[]): array<mixed>|null        $hiveReader
     * @param callable(int[]): array<string, int>|null  $documentalisteReader
     * @param callable(int[]): array<mixed>|null        $warroomReader
     * @param callable(int[]): array<string, mixed>|null $oncallReader
     * @param callable(int[]): array<string, mixed>|null $csatPulseReader
     * @param callable(int[]): array<string, mixed>|null $changeguardReader
     * @param callable(int[]): array<string, mixed>|null $cmdbDriftReader
     * @param callable(int[]): array<string, mixed>|null $onboardingReader
     * @param callable(int[]): array<string, mixed>|null $realtimeReader
     */
    public function __construct(
        Config $config,
        ?callable $hiveReader = null,
        ?callable $documentalisteReader = null,
        ?callable $warroomReader = null,
        ?callable $oncallReader = null,
        ?callable $csatPulseReader = null,
        ?callable $changeguardReader = null,
        ?callable $cmdbDriftReader = null,
        ?callable $onboardingReader = null,
        ?callable $realtimeReader = null
    ) {
        $this->config = $config;
        $this->hiveReader = $hiveReader;
        $this->documentalisteReader = $documentalisteReader;
        $this->warroomReader = $warroomReader;
        $this->oncallReader = $oncallReader;
        $this->csatPulseReader = $csatPulseReader;
        $this->changeguardReader = $changeguardReader;
        $this->cmdbDriftReader = $cmdbDriftReader;
        $this->onboardingReader = $onboardingReader;
        $this->realtimeReader = $realtimeReader;
    }

    /**
     * Collect all enabled ecosystem feeds for the authorized entity scope (fail-open).
     *
     * @param int[]       $entityIds
     * @param object|null $db
     * @param object|null $valkey
     * @return array<string, mixed>
     */
    public function collect(array $entityIds, ?object $db = null, ?object $valkey = null): array
    {
        return [
            'hive'           => $this->readHiveAlerts($entityIds, $valkey),
            'documentaliste' => $this->readDocumentalisteStats($entityIds, $db),
            'warroom'        => $this->readWarroomIncidents($entityIds, $db, $valkey),
            'oncall'         => $this->readOncallResponder($entityIds, $db, $valkey),
            'csat_pulse'     => $this->readCsatPulse($entityIds, $db, $valkey),
            'changeguard'    => $this->readChangeguard($entityIds, $db, $valkey),
            'cmdb_drift'     => $this->readCmdbDrift($entityIds, $db, $valkey),
            'onboarding'     => $this->readOnboarding($entityIds, $db, $valkey),
            'realtime'       => $this->readRealtimeStatus($entityIds, $db, $valkey),
        ];
    }

    /**
     * Read live alerts, FinOps budget gauge, and deflected tickets from glpi-hive.
     *
     * @param int[]       $entityIds
     * @param object|null $valkey
     * @return array<string, mixed>
     */
    private function readHiveAlerts(array $entityIds, ?object $valkey): array
    {
        $empty = [
            'available'         => false,
            'alerts'            => [],
            'budget_used_pct'   => 0.0,
            'deflected_tickets' => 0,
        ];

        if ((int) $this->config->get('enable_hive_feed') !== 1) {
            return $empty;
        }

        try {
            $rawAlerts = [];
            $budgetUsedPct = 0.0;
            $deflectedTickets = 0;

            if ($this->hiveReader !== null) {
                $data = ($this->hiveReader)($entityIds);
                if (isset($data['alerts']) && is_array($data['alerts'])) {
                    $rawAlerts = $data['alerts'];
                    $budgetUsedPct = (float) ($data['budget_used_pct'] ?? 0.0);
                    $deflectedTickets = (int) ($data['deflected_tickets'] ?? 0);
                } elseif (is_array($data)) {
                    $rawAlerts = $data;
                }
            } elseif ($valkey !== null && method_exists($valkey, 'get')) {
                $prefix = (string) $this->config->get('valkey_prefix');
                $json = $valkey->get($prefix . 'ai:alerts');
                $finopsJson = $valkey->get($prefix . 'ai:finops');
                $foundAny = false;
                if (is_string($json) && $json !== '') {
                    $decoded = json_decode($json, true);
                    if (is_array($decoded)) {
                        $rawAlerts = $decoded;
                        $foundAny = true;
                    }
                }
                if (is_string($finopsJson) && $finopsJson !== '') {
                    $finops = json_decode($finopsJson, true);
                    if (is_array($finops)) {
                        $budgetUsedPct = (float) ($finops['budget_used_pct'] ?? 0.0);
                        $deflectedTickets = (int) ($finops['deflected_tickets'] ?? 0);
                        $foundAny = true;
                    }
                }
                if (!$foundAny) {
                    return $empty;
                }
            } else {
                return $empty;
            }

            $sanitized = [];
            foreach ($rawAlerts as $alert) {
                if (!is_array($alert)) {
                    continue;
                }
                $eid = isset($alert['entities_id']) ? (int) $alert['entities_id'] : null;
                if ($eid !== null && $entityIds !== [] && !in_array($eid, $entityIds, true)) {
                    continue;
                }
                $sanitized[] = [
                    'kind'        => Snapshot::scrubText((string) ($alert['kind'] ?? 'storm'), 24),
                    'severity'    => Snapshot::scrubText((string) ($alert['severity'] ?? 'high'), 16),
                    'title'       => Snapshot::scrubText((string) ($alert['title'] ?? 'Active alert'), 96),
                    'entities_id' => $eid,
                    'count'       => max(0, (int) ($alert['count'] ?? 1)),
                ];
            }

            return [
                'available'         => true,
                'alerts'            => array_slice($sanitized, 0, 5),
                'budget_used_pct'   => round(max(0.0, min(100.0, $budgetUsedPct)), 1),
                'deflected_tickets' => max(0, $deflectedTickets),
            ];
        } catch (\Throwable) {
            return $empty;
        }
    }

    /**
     * Read pending RGPD approval count and daily secret-block counter from glpi-documentaliste.
     *
     * @param int[]       $entityIds
     * @param object|null $db
     * @return array{available: bool, pending_approvals: int, daily_blocks: int}
     */
    private function readDocumentalisteStats(array $entityIds, ?object $db): array
    {
        if ((int) $this->config->get('enable_documentaliste_feed') !== 1) {
            return ['available' => false, 'pending_approvals' => 0, 'daily_blocks' => 0];
        }

        try {
            if ($this->documentalisteReader !== null) {
                $stats = ($this->documentalisteReader)($entityIds);
                return [
                    'available'         => true,
                    'pending_approvals' => max(0, (int) ($stats['pending_approvals'] ?? 0)),
                    'daily_blocks'      => max(0, (int) ($stats['daily_blocks'] ?? 0)),
                ];
            }

            if ($db === null || !method_exists($db, 'tableExists') || !method_exists($db, 'request')) {
                return ['available' => false, 'pending_approvals' => 0, 'daily_blocks' => 0];
            }

            $hasApprovals = $db->tableExists('glpi_plugin_documentaliste_approvals');
            $hasCompliance = $db->tableExists('glpi_plugin_documentaliste_compliance');
            if (!$hasApprovals && !$hasCompliance) {
                return ['available' => false, 'pending_approvals' => 0, 'daily_blocks' => 0];
            }

            $pending = 0;
            if ($hasApprovals) {
                $where = ['status' => 'pending'];
                if ($entityIds !== []) {
                    $where['entities_id'] = $entityIds;
                }
                $iter = $db->request([
                    'COUNT' => 'cpt',
                    'FROM'  => 'glpi_plugin_documentaliste_approvals',
                    'WHERE' => $where,
                ]);
                $row = is_object($iter) && method_exists($iter, 'current') ? $iter->current() : null;
                $pending = is_array($row) ? (int) ($row['cpt'] ?? 0) : 0;
            }

            $dailyBlocks = 0;
            if ($hasCompliance) {
                $where = ['event_date' => gmdate('Y-m-d')];
                if ($entityIds !== []) {
                    $where['entities_id'] = $entityIds;
                }
                $iter = $db->request([
                    'SUM'   => 'blocked_count AS total_blocks',
                    'FROM'  => 'glpi_plugin_documentaliste_compliance',
                    'WHERE' => $where,
                ]);
                $row = is_object($iter) && method_exists($iter, 'current') ? $iter->current() : null;
                $dailyBlocks = is_array($row) ? (int) ($row['total_blocks'] ?? 0) : 0;
            }

            return [
                'available'         => true,
                'pending_approvals' => max(0, $pending),
                'daily_blocks'      => max(0, $dailyBlocks),
            ];
        } catch (\Throwable) {
            return ['available' => false, 'pending_approvals' => 0, 'daily_blocks' => 0];
        }
    }

    /**
     * Read active major incidents, SEV1 status, impact timeline, and comms cadence from glpi-warroom.
     *
     * @param int[]       $entityIds
     * @param object|null $db
     * @param object|null $valkey
     * @return array<string, mixed>
     */
    private function readWarroomIncidents(array $entityIds, ?object $db, ?object $valkey): array
    {
        $empty = [
            'available'             => false,
            'has_active_sev1'       => false,
            'active_incidents'      => [],
            'comms_cadence_minutes' => 0,
            'next_comms_at'         => '',
            'timeline'              => [],
        ];

        if ((int) $this->config->get('enable_warroom_feed') !== 1) {
            return $empty;
        }

        try {
            $raw = [];
            $commsCadence = 0;
            $nextCommsAt = '';
            $rawTimeline = [];

            if ($this->warroomReader !== null) {
                $data = ($this->warroomReader)($entityIds);
                if (isset($data['active_incidents']) && is_array($data['active_incidents'])) {
                    $raw = $data['active_incidents'];
                    $commsCadence = (int) ($data['comms_cadence_minutes'] ?? 0);
                    $nextCommsAt = (string) ($data['next_comms_at'] ?? '');
                    $rawTimeline = is_array($data['timeline'] ?? null) ? $data['timeline'] : [];
                } elseif (is_array($data)) {
                    $raw = $data;
                }
            } elseif ($valkey !== null && method_exists($valkey, 'get')) {
                $prefix = (string) $this->config->get('valkey_prefix');
                $json = $valkey->get($prefix . 'warroom:active');
                if (is_string($json) && $json !== '') {
                    $decoded = json_decode($json, true);
                    if (is_array($decoded)) {
                        if (isset($decoded['active_incidents']) && is_array($decoded['active_incidents'])) {
                            $raw = $decoded['active_incidents'];
                            $commsCadence = (int) ($decoded['comms_cadence_minutes'] ?? 0);
                            $nextCommsAt = (string) ($decoded['next_comms_at'] ?? '');
                            $rawTimeline = is_array($decoded['timeline'] ?? null) ? $decoded['timeline'] : [];
                        } else {
                            $raw = $decoded;
                        }
                    }
                } else {
                    return $empty;
                }
            } elseif ($db !== null && method_exists($db, 'tableExists') && $db->tableExists('glpi_plugin_warroom_incidents')) {
                $where = ['status' => 'active'];
                if ($entityIds !== []) {
                    $where['entities_id'] = $entityIds;
                }
                $iter = $db->request([
                    'SELECT' => ['id', 'entities_id', 'severity', 'title', 'started_at'],
                    'FROM'   => 'glpi_plugin_warroom_incidents',
                    'WHERE'  => $where,
                    'LIMIT'  => 3,
                ]);
                foreach ($iter as $row) {
                    if (is_array($row)) {
                        $raw[] = $row;
                    }
                }
            } else {
                return $empty;
            }

            $incidents = [];
            $hasSev1 = false;
            foreach ($raw as $inc) {
                if (!is_array($inc)) {
                    continue;
                }
                $eid = isset($inc['entities_id']) ? (int) $inc['entities_id'] : null;
                if ($eid !== null && $entityIds !== [] && !in_array($eid, $entityIds, true)) {
                    continue;
                }
                $sev = Snapshot::scrubText((string) ($inc['severity'] ?? 'P1'), 16);
                if (in_array(strtoupper($sev), ['SEV1', 'SEV-1', 'SEV 1', 'P1', 'CRITICAL'], true)) {
                    $hasSev1 = true;
                }
                if ($commsCadence === 0 && isset($inc['comms_cadence_minutes'])) {
                    $commsCadence = max(0, (int) $inc['comms_cadence_minutes']);
                }
                if ($nextCommsAt === '' && isset($inc['next_comms_at'])) {
                    $nextCommsAt = (string) $inc['next_comms_at'];
                }
                $incidents[] = [
                    'id'          => (int) ($inc['id'] ?? 0),
                    'entities_id' => $eid,
                    'severity'    => $sev,
                    'title'       => Snapshot::scrubText((string) ($inc['title'] ?? 'Major Incident'), 96),
                    'started_at'  => Snapshot::scrubText((string) ($inc['started_at'] ?? ''), 32),
                ];
            }

            $timeline = [];
            foreach ($rawTimeline as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $timeline[] = [
                    'at'      => Snapshot::scrubText((string) ($entry['at'] ?? ''), 32),
                    'summary' => Snapshot::scrubText((string) ($entry['summary'] ?? ''), 96),
                ];
            }

            return [
                'available'             => true,
                'has_active_sev1'       => $hasSev1,
                'active_incidents'      => array_slice($incidents, 0, 3),
                'comms_cadence_minutes' => max(0, $commsCadence),
                'next_comms_at'         => Snapshot::scrubText($nextCommsAt, 32),
                'timeline'              => array_slice($timeline, 0, 8),
            ];
        } catch (\Throwable) {
            return $empty;
        }
    }

    /**
     * Read current on-call responder from glpi-oncall (zero personal phone/email PII).
     *
     * @param int[]       $entityIds
     * @param object|null $db
     * @param object|null $valkey
     * @return array<string, mixed>
     */
    private function readOncallResponder(array $entityIds, ?object $db, ?object $valkey): array
    {
        $empty = [
            'available'         => false,
            'current_responder' => '',
            'schedule_name'     => '',
            'escalation_level'  => 1,
            'shift_ends_at'     => '',
        ];

        if ((int) $this->config->get('enable_oncall_feed') !== 1) {
            return $empty;
        }

        try {
            $raw = null;
            if ($this->oncallReader !== null) {
                $raw = ($this->oncallReader)($entityIds);
            } elseif ($valkey !== null && method_exists($valkey, 'get')) {
                $prefix = (string) $this->config->get('valkey_prefix');
                $json = $valkey->get($prefix . 'oncall:current');
                if (is_string($json) && $json !== '') {
                    $decoded = json_decode($json, true);
                    if (is_array($decoded)) {
                        $raw = $decoded;
                    }
                }
            } elseif ($db !== null && method_exists($db, 'tableExists') && $db->tableExists('glpi_plugin_oncall_shifts')) {
                $where = ['is_active' => 1];
                if ($entityIds !== []) {
                    $where['entities_id'] = $entityIds;
                }
                $iter = $db->request([
                    'SELECT' => ['responder_label', 'schedule_name', 'escalation_level', 'shift_ends_at'],
                    'FROM'   => 'glpi_plugin_oncall_shifts',
                    'WHERE'  => $where,
                    'LIMIT'  => 1,
                ]);
                $row = is_object($iter) && method_exists($iter, 'current') ? $iter->current() : null;
                if (is_array($row)) {
                    $raw = [
                        'current_responder' => $row['responder_label'] ?? '',
                        'schedule_name'     => $row['schedule_name'] ?? '',
                        'escalation_level'  => $row['escalation_level'] ?? 1,
                        'shift_ends_at'     => $row['shift_ends_at'] ?? '',
                    ];
                }
            }

            if (!is_array($raw)) {
                return $empty;
            }

            return [
                'available'         => true,
                'current_responder' => Snapshot::scrubText((string) ($raw['current_responder'] ?? 'Unassigned'), 48),
                'schedule_name'     => Snapshot::scrubText((string) ($raw['schedule_name'] ?? 'Primary'), 48),
                'escalation_level'  => max(1, min(5, (int) ($raw['escalation_level'] ?? 1))),
                'shift_ends_at'     => Snapshot::scrubText((string) ($raw['shift_ends_at'] ?? ''), 32),
            ];
        } catch (\Throwable) {
            return $empty;
        }
    }

    /**
     * Read live CSAT % and weak-signal count from glpi-csat-pulse.
     *
     * @param int[]       $entityIds
     * @param object|null $db
     * @param object|null $valkey
     * @return array<string, mixed>
     */
    private function readCsatPulse(array $entityIds, ?object $db, ?object $valkey): array
    {
        $empty = [
            'available'     => false,
            'score_pct'     => 0.0,
            'responses_24h' => 0,
            'weak_signals'  => 0,
            'trend'         => 'flat',
        ];

        if ((int) $this->config->get('enable_csat_pulse_feed') !== 1) {
            return $empty;
        }

        try {
            $raw = null;
            if ($this->csatPulseReader !== null) {
                $raw = ($this->csatPulseReader)($entityIds);
            } elseif ($valkey !== null && method_exists($valkey, 'get')) {
                $prefix = (string) $this->config->get('valkey_prefix');
                $json = $valkey->get($prefix . 'csat:pulse');
                if (is_string($json) && $json !== '') {
                    $decoded = json_decode($json, true);
                    if (is_array($decoded)) {
                        $raw = $decoded;
                    }
                }
            } elseif ($db !== null && method_exists($db, 'tableExists') && $db->tableExists('glpi_plugin_csatpulse_metrics')) {
                $where = [];
                if ($entityIds !== []) {
                    $where['entities_id'] = $entityIds;
                }
                $iter = $db->request([
                    'SELECT' => ['score_pct', 'responses_24h', 'weak_signals', 'trend'],
                    'FROM'   => 'glpi_plugin_csatpulse_metrics',
                    'WHERE'  => $where,
                    'LIMIT'  => 1,
                ]);
                $row = is_object($iter) && method_exists($iter, 'current') ? $iter->current() : null;
                if (is_array($row)) {
                    $raw = $row;
                }
            }

            if (!is_array($raw)) {
                return $empty;
            }

            $trend = strtolower(trim((string) ($raw['trend'] ?? 'flat')));
            if (!in_array($trend, ['up', 'flat', 'down'], true)) {
                $trend = 'flat';
            }

            return [
                'available'     => true,
                'score_pct'     => round(max(0.0, min(100.0, (float) ($raw['score_pct'] ?? 0.0))), 1),
                'responses_24h' => max(0, (int) ($raw['responses_24h'] ?? 0)),
                'weak_signals'  => max(0, (int) ($raw['weak_signals'] ?? 0)),
                'trend'         => $trend,
            ];
        } catch (\Throwable) {
            return $empty;
        }
    }

    /**
     * Read freeze window status & upcoming CAB count from glpi-changeguard.
     *
     * @param int[]       $entityIds
     * @param object|null $db
     * @param object|null $valkey
     * @return array<string, mixed>
     */
    private function readChangeguard(array $entityIds, ?object $db, ?object $valkey): array
    {
        $empty = [
            'available'          => false,
            'freeze_active'      => false,
            'freeze_reason'      => '',
            'upcoming_cab_count' => 0,
            'high_risk_changes'  => 0,
        ];

        if ((int) $this->config->get('enable_changeguard_feed') !== 1) {
            return $empty;
        }

        try {
            $raw = null;
            if ($this->changeguardReader !== null) {
                $raw = ($this->changeguardReader)($entityIds);
            } elseif ($valkey !== null && method_exists($valkey, 'get')) {
                $prefix = (string) $this->config->get('valkey_prefix');
                $json = $valkey->get($prefix . 'changeguard:status');
                if (is_string($json) && $json !== '') {
                    $decoded = json_decode($json, true);
                    if (is_array($decoded)) {
                        $raw = $decoded;
                    }
                }
            } elseif ($db !== null && method_exists($db, 'tableExists') && $db->tableExists('glpi_plugin_changeguard_windows')) {
                $iter = $db->request([
                    'SELECT' => ['freeze_active', 'freeze_reason', 'upcoming_cab_count', 'high_risk_changes'],
                    'FROM'   => 'glpi_plugin_changeguard_windows',
                    'LIMIT'  => 1,
                ]);
                $row = is_object($iter) && method_exists($iter, 'current') ? $iter->current() : null;
                if (is_array($row)) {
                    $raw = $row;
                }
            }

            if (!is_array($raw)) {
                return $empty;
            }

            return [
                'available'          => true,
                'freeze_active'      => !empty($raw['freeze_active']),
                'freeze_reason'      => Snapshot::scrubText((string) ($raw['freeze_reason'] ?? ''), 72),
                'upcoming_cab_count' => max(0, (int) ($raw['upcoming_cab_count'] ?? 0)),
                'high_risk_changes'  => max(0, (int) ($raw['high_risk_changes'] ?? 0)),
            ];
        } catch (\Throwable) {
            return $empty;
        }
    }

    /**
     * Read Shadow IT and unreconciled asset counts from glpi-cmdb-drift.
     *
     * @param int[]       $entityIds
     * @param object|null $db
     * @param object|null $valkey
     * @return array<string, mixed>
     */
    private function readCmdbDrift(array $entityIds, ?object $db, ?object $valkey): array
    {
        $empty = [
            'available'           => false,
            'shadow_it_count'     => 0,
            'unreconciled_assets' => 0,
            'last_scan_at'        => '',
        ];

        if ((int) $this->config->get('enable_cmdb_drift_feed') !== 1) {
            return $empty;
        }

        try {
            $raw = null;
            if ($this->cmdbDriftReader !== null) {
                $raw = ($this->cmdbDriftReader)($entityIds);
            } elseif ($valkey !== null && method_exists($valkey, 'get')) {
                $prefix = (string) $this->config->get('valkey_prefix');
                $json = $valkey->get($prefix . 'cmdb_drift:summary');
                if (is_string($json) && $json !== '') {
                    $decoded = json_decode($json, true);
                    if (is_array($decoded)) {
                        $raw = $decoded;
                    }
                }
            } elseif ($db !== null && method_exists($db, 'tableExists') && $db->tableExists('glpi_plugin_cmdbdrift_findings')) {
                $where = ['status' => 'open'];
                if ($entityIds !== []) {
                    $where['entities_id'] = $entityIds;
                }
                $iter = $db->request([
                    'COUNT' => 'cpt',
                    'FROM'  => 'glpi_plugin_cmdbdrift_findings',
                    'WHERE' => $where,
                ]);
                $row = is_object($iter) && method_exists($iter, 'current') ? $iter->current() : null;
                if (is_array($row)) {
                    $raw = ['shadow_it_count' => (int) ($row['cpt'] ?? 0)];
                }
            }

            if (!is_array($raw)) {
                return $empty;
            }

            return [
                'available'           => true,
                'shadow_it_count'     => max(0, (int) ($raw['shadow_it_count'] ?? 0)),
                'unreconciled_assets' => max(0, (int) ($raw['unreconciled_assets'] ?? 0)),
                'last_scan_at'        => Snapshot::scrubText((string) ($raw['last_scan_at'] ?? ''), 32),
            ];
        } catch (\Throwable) {
            return $empty;
        }
    }

    /**
     * Read active employee arrivals & pending equipment from glpi-onboarding.
     *
     * @param int[]       $entityIds
     * @param object|null $db
     * @param object|null $valkey
     * @return array<string, mixed>
     */
    private function readOnboarding(array $entityIds, ?object $db, ?object $valkey): array
    {
        $empty = [
            'available'         => false,
            'active_arrivals'   => 0,
            'pending_equipment' => 0,
            'upcoming_7d'       => 0,
        ];

        if ((int) $this->config->get('enable_onboarding_feed') !== 1) {
            return $empty;
        }

        try {
            $raw = null;
            if ($this->onboardingReader !== null) {
                $raw = ($this->onboardingReader)($entityIds);
            } elseif ($valkey !== null && method_exists($valkey, 'get')) {
                $prefix = (string) $this->config->get('valkey_prefix');
                $json = $valkey->get($prefix . 'onboarding:summary');
                if (is_string($json) && $json !== '') {
                    $decoded = json_decode($json, true);
                    if (is_array($decoded)) {
                        $raw = $decoded;
                    }
                }
            } elseif ($db !== null && method_exists($db, 'tableExists') && $db->tableExists('glpi_plugin_onboarding_arrivals')) {
                $where = ['status' => 'active'];
                if ($entityIds !== []) {
                    $where['entities_id'] = $entityIds;
                }
                $iter = $db->request([
                    'COUNT' => 'cpt',
                    'FROM'  => 'glpi_plugin_onboarding_arrivals',
                    'WHERE' => $where,
                ]);
                $row = is_object($iter) && method_exists($iter, 'current') ? $iter->current() : null;
                if (is_array($row)) {
                    $raw = ['active_arrivals' => (int) ($row['cpt'] ?? 0)];
                }
            }

            if (!is_array($raw)) {
                return $empty;
            }

            return [
                'available'         => true,
                'active_arrivals'   => max(0, (int) ($raw['active_arrivals'] ?? 0)),
                'pending_equipment' => max(0, (int) ($raw['pending_equipment'] ?? 0)),
                'upcoming_7d'       => max(0, (int) ($raw['upcoming_7d'] ?? 0)),
            ];
        } catch (\Throwable) {
            return $empty;
        }
    }

    /**
     * Read glpi-realtime SSE/WS push trigger status (fail-open).
     *
     * @param int[]       $entityIds
     * @param object|null $db
     * @param object|null $valkey
     * @return array<string, mixed>
     */
    private function readRealtimeStatus(array $entityIds, ?object $db, ?object $valkey): array
    {
        $empty = [
            'available'              => false,
            'transport'              => 'poll',
            'push_trigger_available' => false,
            'channel'                => 'wallboard:refresh',
        ];

        if ((int) $this->config->get('enable_realtime_feed') !== 1) {
            return $empty;
        }

        try {
            $raw = null;
            if ($this->realtimeReader !== null) {
                $raw = ($this->realtimeReader)($entityIds);
            } elseif ($valkey !== null && method_exists($valkey, 'get')) {
                $prefix = (string) $this->config->get('valkey_prefix');
                $json = $valkey->get($prefix . 'realtime:wallboard:status');
                if (is_string($json) && $json !== '') {
                    $decoded = json_decode($json, true);
                    if (is_array($decoded)) {
                        $raw = $decoded;
                    }
                }
            } elseif ($db !== null && method_exists($db, 'tableExists') && $db->tableExists('glpi_configs')) {
                $iter = $db->request([
                    'SELECT' => ['name', 'value'],
                    'FROM'   => 'glpi_configs',
                    'WHERE'  => [
                        'context' => 'plugin:realtime',
                        'name'    => 'ws_url',
                    ],
                    'LIMIT'  => 1,
                ]);
                $row = is_object($iter) && method_exists($iter, 'current') ? $iter->current() : null;
                if (is_array($row) && trim((string) ($row['value'] ?? '')) !== '') {
                    $raw = [
                        'transport'              => 'ws',
                        'push_trigger_available' => true,
                        'channel'                => 'wallboard:refresh',
                    ];
                }
            }

            if (!is_array($raw)) {
                return $empty;
            }

            $transport = strtolower(trim((string) ($raw['transport'] ?? 'ws')));
            if (!in_array($transport, ['ws', 'sse', 'poll'], true)) {
                $transport = 'poll';
            }

            return [
                'available'              => true,
                'transport'              => $transport,
                'push_trigger_available' => !empty($raw['push_trigger_available']) && $transport !== 'poll',
                'channel'                => Snapshot::scrubText((string) ($raw['channel'] ?? 'wallboard:refresh'), 48),
            ];
        } catch (\Throwable) {
            return $empty;
        }
    }
}
