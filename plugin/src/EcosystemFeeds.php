<?php

declare(strict_types=1);

/**
 * Fail-open companion ecosystem feeds for glpi-wallboard:
 * - glpi-hive (ai:alerts — ticket storms & Dynatrace Problems)
 * - glpi-documentaliste (pending RGPD approvals & daily block counter)
 * - glpi-warroom (active major incident banner)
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
    /** @var callable(int[]): array<int, array<string, mixed>>|null */
    private $hiveReader;
    /** @var callable(int[]): array{pending_approvals: int, daily_blocks: int}|null */
    private $documentalisteReader;
    /** @var callable(int[]): array<int, array<string, mixed>>|null */
    private $warroomReader;

    /**
     * @param Config                                                                $config
     * @param callable(int[]): array<int, array<string, mixed>>|null                $hiveReader
     * @param callable(int[]): array{pending_approvals: int, daily_blocks: int}|null $documentalisteReader
     * @param callable(int[]): array<int, array<string, mixed>>|null                $warroomReader
     */
    public function __construct(
        Config $config,
        ?callable $hiveReader = null,
        ?callable $documentalisteReader = null,
        ?callable $warroomReader = null
    ) {
        $this->config = $config;
        $this->hiveReader = $hiveReader;
        $this->documentalisteReader = $documentalisteReader;
        $this->warroomReader = $warroomReader;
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
        ];
    }

    /**
     * Read live alerts from glpi-hive (ai:alerts).
     *
     * @param int[]       $entityIds
     * @param object|null $valkey
     * @return array{available: bool, alerts: array<int, array<string, mixed>>}
     */
    private function readHiveAlerts(array $entityIds, ?object $valkey): array
    {
        if ((int) $this->config->get('enable_hive_feed') !== 1) {
            return ['available' => false, 'alerts' => []];
        }

        try {
            $rawAlerts = [];
            if ($this->hiveReader !== null) {
                $rawAlerts = ($this->hiveReader)($entityIds);
            } elseif ($valkey !== null && method_exists($valkey, 'get')) {
                $prefix = (string) $this->config->get('valkey_prefix');
                $json = $valkey->get($prefix . 'ai:alerts');
                if (is_string($json) && $json !== '') {
                    $decoded = json_decode($json, true);
                    if (is_array($decoded)) {
                        $rawAlerts = $decoded;
                    }
                }
            } else {
                return ['available' => false, 'alerts' => []];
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
                'available' => true,
                'alerts'    => array_slice($sanitized, 0, 5),
            ];
        } catch (\Throwable) {
            return ['available' => false, 'alerts' => []];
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
     * Read active major incident banner from glpi-warroom.
     *
     * @param int[]       $entityIds
     * @param object|null $db
     * @param object|null $valkey
     * @return array{available: bool, active_incidents: array<int, array<string, mixed>>}
     */
    private function readWarroomIncidents(array $entityIds, ?object $db, ?object $valkey): array
    {
        if ((int) $this->config->get('enable_warroom_feed') !== 1) {
            return ['available' => false, 'active_incidents' => []];
        }

        try {
            $raw = [];
            if ($this->warroomReader !== null) {
                $raw = ($this->warroomReader)($entityIds);
            } elseif ($valkey !== null && method_exists($valkey, 'get')) {
                $prefix = (string) $this->config->get('valkey_prefix');
                $json = $valkey->get($prefix . 'warroom:active');
                if (is_string($json) && $json !== '') {
                    $decoded = json_decode($json, true);
                    if (is_array($decoded)) {
                        $raw = $decoded;
                    }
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
                return ['available' => false, 'active_incidents' => []];
            }

            $incidents = [];
            foreach ($raw as $inc) {
                if (!is_array($inc)) {
                    continue;
                }
                $eid = isset($inc['entities_id']) ? (int) $inc['entities_id'] : null;
                if ($eid !== null && $entityIds !== [] && !in_array($eid, $entityIds, true)) {
                    continue;
                }
                $incidents[] = [
                    'id'          => (int) ($inc['id'] ?? 0),
                    'entities_id' => $eid,
                    'severity'    => Snapshot::scrubText((string) ($inc['severity'] ?? 'P1'), 16),
                    'title'       => Snapshot::scrubText((string) ($inc['title'] ?? 'Major Incident'), 96),
                    'started_at'  => (string) ($inc['started_at'] ?? ''),
                ];
            }

            return [
                'available'        => true,
                'active_incidents' => array_slice($incidents, 0, 3),
            ];
        } catch (\Throwable) {
            return ['available' => false, 'active_incidents' => []];
        }
    }
}
