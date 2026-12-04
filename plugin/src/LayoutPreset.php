<?php

declare(strict_types=1);

/**
 * Curated multi-screen TV layout presets for glpi-wallboard.
 *
 * Strictly allowlisted profiles selectable via kiosk token claim or preset ID,
 * with automatic Major Incident Takeover (`crisis`) when glpi-warroom reports
 * an active SEV1 incident.
 *
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Wallboard;

final class LayoutPreset
{
    public const PRESET_NOC         = 'noc';
    public const PRESET_SERVICEDESK = 'servicedesk';
    public const PRESET_EXECUTIVE   = 'executive';
    public const PRESET_CRISIS      = 'crisis';

    public const DEFAULT_PRESET = self::PRESET_NOC;

    /** @var string[] */
    public const ALLOWED_PRESETS = [
        self::PRESET_NOC,
        self::PRESET_SERVICEDESK,
        self::PRESET_EXECUTIVE,
        self::PRESET_CRISIS,
    ];

    /** @var string[] */
    private const SEV1_MARKERS = ['SEV1', 'SEV-1', 'SEV 1', 'P1', 'CRITICAL'];

    /**
     * Strict allowlist validation (exact lowercase preset ID).
     */
    public static function isValid(string $presetId): bool
    {
        return in_array($presetId, self::ALLOWED_PRESETS, true);
    }

    /**
     * Normalize an untrusted preset string against the strict allowlist.
     */
    public static function normalize(?string $presetId, string $fallback = self::DEFAULT_PRESET): string
    {
        $safeFallback = self::isValid($fallback) ? $fallback : self::DEFAULT_PRESET;
        if ($presetId === null) {
            return $safeFallback;
        }
        $candidate = strtolower(trim($presetId));
        return self::isValid($candidate) ? $candidate : $safeFallback;
    }

    /**
     * Return all curated layout preset definitions keyed by preset ID.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        return [
            self::PRESET_NOC => [
                'id'                   => self::PRESET_NOC,
                'name'                 => 'NOC Infrastructure',
                'subtitle'             => 'P1/P2 backlog, SLA breach ticker, War Room, CMDB Drift & On-Call',
                'theme_class'          => 'wb-preset-noc',
                'auto_crisis_eligible' => true,
                'widgets'              => [
                    'p1_p2_backlog',
                    'sla_breach_ticker',
                    'warroom_banner',
                    'cmdb_drift_shadow_it',
                    'oncall_responder',
                ],
                'feeds'                => ['warroom', 'cmdb_drift', 'oncall', 'hive', 'realtime'],
            ],
            self::PRESET_SERVICEDESK => [
                'id'                   => self::PRESET_SERVICEDESK,
                'name'                 => 'Helpdesk Floor',
                'subtitle'             => 'Open/unassigned tickets, first-response time, CSAT Pulse & top queues',
                'theme_class'          => 'wb-preset-servicedesk',
                'auto_crisis_eligible' => true,
                'widgets'              => [
                    'open_unassigned_tickets',
                    'avg_first_response',
                    'csat_pulse_live',
                    'top_queues',
                ],
                'feeds'                => ['csat_pulse', 'warroom', 'documentaliste', 'realtime'],
            ],
            self::PRESET_EXECUTIVE => [
                'id'                   => self::PRESET_EXECUTIVE,
                'name'                 => 'IT Leadership',
                'subtitle'             => 'Weekly SLA compliance, ChangeGuard CAB/freeze, Hive FinOps & Onboarding',
                'theme_class'          => 'wb-preset-executive',
                'auto_crisis_eligible' => true,
                'widgets'              => [
                    'weekly_sla_compliance',
                    'changeguard_freeze_cab',
                    'hive_finops_deflection',
                    'onboarding_arrivals',
                ],
                'feeds'                => ['changeguard', 'hive', 'onboarding', 'warroom', 'realtime'],
            ],
            self::PRESET_CRISIS => [
                'id'                   => self::PRESET_CRISIS,
                'name'                 => 'Major Incident Takeover',
                'subtitle'             => 'SEV1 full-screen impact timeline & comms cadence countdown',
                'theme_class'          => 'wb-preset-crisis',
                'auto_crisis_eligible' => false,
                'widgets'              => [
                    'crisis_banner',
                    'impact_timeline',
                    'comms_cadence_countdown',
                    'oncall_responder',
                    'sla_breach_ticker',
                ],
                'feeds'                => ['warroom', 'oncall', 'realtime'],
            ],
        ];
    }

    /**
     * Return a single preset definition by allowlisted ID.
     *
     * @return array<string, mixed>
     */
    public static function get(string $presetId): array
    {
        $all = self::all();
        if (!isset($all[$presetId])) {
            throw new \InvalidArgumentException("Unknown wallboard layout preset: {$presetId}");
        }
        return $all[$presetId];
    }

    /**
     * Detect whether glpi-warroom reports an active SEV1 major incident.
     *
     * @param array<string, mixed> $ecosystemFeeds
     */
    public static function hasActiveSev1(array $ecosystemFeeds): bool
    {
        $warroom = $ecosystemFeeds['warroom'] ?? null;
        if (!is_array($warroom) || empty($warroom['available'])) {
            return false;
        }
        if (!empty($warroom['has_active_sev1'])) {
            return true;
        }
        $incidents = $warroom['active_incidents'] ?? [];
        if (!is_array($incidents)) {
            return false;
        }
        foreach ($incidents as $inc) {
            if (!is_array($inc)) {
                continue;
            }
            $sev = strtoupper(trim((string) ($inc['severity'] ?? '')));
            if (in_array($sev, self::SEV1_MARKERS, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Resolve the effective layout preset for a wallboard request.
     *
     * Security rule: when a kiosk token carries a scoped `preset` claim, it is pinned
     * and cannot be overridden by a query parameter. If `autoCrisisTakeover` is enabled
     * and `glpi-warroom` reports an active SEV1 incident, the screen automatically
     * switches to `crisis`.
     *
     * @param string|null          $requestedPreset
     * @param string|null          $tokenPreset
     * @param array<string, mixed> $ecosystemFeeds
     * @param bool                 $autoCrisisTakeover
     * @param string               $defaultPreset
     * @return array<string, mixed>
     */
    public static function resolveEffectivePreset(
        ?string $requestedPreset,
        ?string $tokenPreset,
        array $ecosystemFeeds = [],
        bool $autoCrisisTakeover = true,
        string $defaultPreset = self::DEFAULT_PRESET
    ): array {
        $pinnedByToken = $tokenPreset !== null && self::isValid($tokenPreset);
        $basePreset = $pinnedByToken
            ? $tokenPreset
            : self::normalize($requestedPreset, $defaultPreset);

        $sev1Active = self::hasActiveSev1($ecosystemFeeds);
        $autoSwitched = $autoCrisisTakeover && $sev1Active && $basePreset !== self::PRESET_CRISIS;
        $effective = $autoSwitched ? self::PRESET_CRISIS : $basePreset;

        return [
            'base_preset'      => $basePreset,
            'effective_preset' => $effective,
            'pinned_by_token'  => $pinnedByToken,
            'auto_switched'    => $autoSwitched,
            'sev1_active'      => $sev1Active,
            'definition'       => self::get($effective),
        ];
    }
}
