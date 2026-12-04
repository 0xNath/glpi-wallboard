<?php

declare(strict_types=1);

/**
 * Deterministic SLA Breach Ticker & Alert Threshold Engine for glpi-wallboard.
 *
 * Computes traffic-light states (`ok` / `warning` / `critical`) for:
 * - Ticket backlog
 * - SLA breach risk (<30m remaining or overdue)
 * - CSAT drop (from glpi-csat-pulse)
 * - Active SEV1 crisis (from glpi-warroom)
 *
 * Emits CSS-class-only badge descriptors (zero inline styles) that respect
 * `prefers-reduced-motion` in wallboard.css.
 *
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Wallboard;

final class ThresholdEvaluator
{
    public const STATE_OK       = 'ok';
    public const STATE_WARNING  = 'warning';
    public const STATE_CRITICAL = 'critical';

    private const SEVERITY_RANK = [
        self::STATE_OK       => 0,
        self::STATE_WARNING  => 1,
        self::STATE_CRITICAL => 2,
    ];

    private int $backlogWarning;
    private int $backlogCritical;
    private int $slaBreachRiskMinutes;
    private float $csatWarningPct;
    private float $csatCriticalPct;
    /** @var callable(): int */
    private $clock;

    /**
     * @param int                  $backlogWarning
     * @param int                  $backlogCritical
     * @param int                  $slaBreachRiskMinutes
     * @param float                $csatWarningPct
     * @param float                $csatCriticalPct
     * @param callable(): int|null $clock
     */
    public function __construct(
        int $backlogWarning = 10,
        int $backlogCritical = 25,
        int $slaBreachRiskMinutes = 30,
        float $csatWarningPct = 85.0,
        float $csatCriticalPct = 75.0,
        ?callable $clock = null
    ) {
        $this->backlogWarning = max(1, $backlogWarning);
        $this->backlogCritical = max($this->backlogWarning, $backlogCritical);
        $this->slaBreachRiskMinutes = max(5, $slaBreachRiskMinutes);
        $this->csatCriticalPct = max(0.0, min(100.0, $csatCriticalPct));
        $this->csatWarningPct = max($this->csatCriticalPct, min(100.0, $csatWarningPct));
        $this->clock = $clock ?? static fn (): int => time();
    }

    public static function fromConfig(Config $config, ?callable $clock = null): self
    {
        return new self(
            (int) $config->get('backlog_warning_threshold'),
            (int) $config->get('backlog_critical_threshold'),
            (int) $config->get('sla_breach_risk_minutes'),
            (float) $config->get('csat_warning_pct'),
            (float) $config->get('csat_critical_pct'),
            $clock
        );
    }

    /**
     * Evaluate all wallboard alert thresholds and build the SLA breach ticker.
     *
     * @param array<string, mixed>             $kpis
     * @param array<int, array<string, mixed>> $ticketsOrHighlights Items containing optional time_to_resolve_ts / remaining_seconds
     * @param array<string, mixed>             $ecosystemFeeds
     * @return array<string, mixed>
     */
    public function evaluate(array $kpis, array $ticketsOrHighlights = [], array $ecosystemFeeds = []): array
    {
        $backlogCount = max(0, (int) ($kpis['unassigned_tickets'] ?? 0));
        $backlogState = $this->evaluateBacklog($backlogCount);

        $ticker = $this->buildSlaBreachTicker($ticketsOrHighlights);
        $overdueCount = max(
            (int) ($kpis['overdue_tickets'] ?? 0),
            count(array_filter($ticker, static fn (array $item): bool => $item['remaining_seconds'] <= 0))
        );
        $slaState = $this->evaluateSlaBreach($overdueCount, count($ticker));

        $csatState = $this->evaluateCsat($ecosystemFeeds['csat_pulse'] ?? null);
        $crisisState = $this->evaluateCrisis($ecosystemFeeds);

        $overall = self::highestState([$backlogState, $slaState, $csatState, $crisisState]);

        return [
            'overall' => [
                'state'       => $overall,
                'badge_class' => self::badgeClass($overall),
            ],
            'metrics' => [
                'backlog' => [
                    'state'       => $backlogState,
                    'value'       => $backlogCount,
                    'badge_class' => self::badgeClass($backlogState),
                ],
                'sla_breach' => [
                    'state'        => $slaState,
                    'overdue'      => $overdueCount,
                    'at_risk_30m'  => count($ticker),
                    'badge_class'  => self::badgeClass($slaState),
                ],
                'csat' => [
                    'state'       => $csatState,
                    'badge_class' => self::badgeClass($csatState),
                ],
                'crisis' => [
                    'state'       => $crisisState,
                    'sev1_active' => LayoutPreset::hasActiveSev1($ecosystemFeeds),
                    'badge_class' => self::badgeClass($crisisState),
                ],
            ],
            'sla_ticker' => $ticker,
        ];
    }

    public function evaluateBacklog(int $unassignedCount): string
    {
        if ($unassignedCount >= $this->backlogCritical) {
            return self::STATE_CRITICAL;
        }
        if ($unassignedCount >= $this->backlogWarning) {
            return self::STATE_WARNING;
        }
        return self::STATE_OK;
    }

    public function evaluateSlaBreach(int $overdueCount, int $atRiskCount): string
    {
        if ($overdueCount > 0) {
            return self::STATE_CRITICAL;
        }
        if ($atRiskCount > 0) {
            return self::STATE_WARNING;
        }
        return self::STATE_OK;
    }

    /**
     * @param mixed $csatFeed
     */
    public function evaluateCsat(mixed $csatFeed): string
    {
        if (!is_array($csatFeed) || empty($csatFeed['available'])) {
            return self::STATE_OK;
        }
        $score = isset($csatFeed['score_pct']) ? (float) $csatFeed['score_pct'] : 100.0;
        $weakSignals = max(0, (int) ($csatFeed['weak_signals'] ?? 0));

        if ($score < $this->csatCriticalPct) {
            return self::STATE_CRITICAL;
        }
        if ($score < $this->csatWarningPct || $weakSignals >= 3) {
            return self::STATE_WARNING;
        }
        return self::STATE_OK;
    }

    /**
     * @param array<string, mixed> $ecosystemFeeds
     */
    public function evaluateCrisis(array $ecosystemFeeds): string
    {
        if (LayoutPreset::hasActiveSev1($ecosystemFeeds)) {
            return self::STATE_CRITICAL;
        }
        $warroom = $ecosystemFeeds['warroom'] ?? null;
        if (is_array($warroom) && !empty($warroom['available']) && !empty($warroom['active_incidents'])) {
            return self::STATE_WARNING;
        }
        return self::STATE_OK;
    }

    /**
     * Build a sorted SLA breach ticker for tickets that are overdue or have less than
     * `$slaBreachRiskMinutes` (default 30m) remaining before breach.
     *
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    public function buildSlaBreachTicker(array $items): array
    {
        $now = ($this->clock)();
        $riskWindowSec = $this->slaBreachRiskMinutes * 60;
        $ticker = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $remaining = null;
            if (isset($item['remaining_seconds']) && is_numeric($item['remaining_seconds'])) {
                $remaining = (int) $item['remaining_seconds'];
            } elseif (isset($item['time_to_resolve_ts']) && is_numeric($item['time_to_resolve_ts']) && (int) $item['time_to_resolve_ts'] > 0) {
                $remaining = (int) $item['time_to_resolve_ts'] - $now;
            }

            if ($remaining === null || $remaining > $riskWindowSec) {
                continue;
            }

            $state = $remaining <= 0 ? self::STATE_CRITICAL : self::STATE_WARNING;
            $ticker[] = [
                'id'                => (int) ($item['id'] ?? 0),
                'entities_id'       => (int) ($item['entities_id'] ?? 0),
                'title'             => Snapshot::scrubText((string) ($item['title'] ?? ($item['name'] ?? 'Ticket')), 72),
                'category'          => Snapshot::scrubText((string) ($item['category'] ?? 'Uncategorized'), 32),
                'remaining_seconds' => $remaining,
                'state'             => $state,
                'badge_class'       => self::badgeClass($state),
            ];
        }

        usort($ticker, static function (array $a, array $b): int {
            $r = $a['remaining_seconds'] <=> $b['remaining_seconds'];
            return $r !== 0 ? $r : ($a['id'] <=> $b['id']);
        });

        return array_slice($ticker, 0, 10);
    }

    /**
     * Return CSS-only badge classes for a traffic-light state (zero inline styles).
     */
    public static function badgeClass(string $state): string
    {
        return match ($state) {
            self::STATE_CRITICAL => 'wb-badge wb-state-critical wb-pulse-critical',
            self::STATE_WARNING  => 'wb-badge wb-state-warning wb-pulse-warning',
            default              => 'wb-badge wb-state-ok',
        };
    }

    /**
     * @param string[] $states
     */
    public static function highestState(array $states): string
    {
        $best = self::STATE_OK;
        $bestRank = 0;
        foreach ($states as $state) {
            $rank = self::SEVERITY_RANK[$state] ?? 0;
            if ($rank > $bestRank) {
                $bestRank = $rank;
                $best = $state;
            }
        }
        return $best;
    }
}
