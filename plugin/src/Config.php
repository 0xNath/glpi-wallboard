<?php

declare(strict_types=1);

/**
 * Configuration for glpi-wallboard.
 *
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Wallboard;

final class Config
{
    public const CONTEXT = 'plugin:wallboard';

    /** @var array<string, int|string> */
    public const DEFAULTS = [
        'kiosk_enabled'                 => 0,
        'kiosk_signing_secret'          => '',
        'kiosk_previous_signing_secret' => '',
        'kiosk_rotation_grace_until'    => 0,
        'kiosk_rotation_grace_seconds'  => 3600,
        'kiosk_token_generation'        => 1,
        'kiosk_default_ttl'             => 86400,
        'kiosk_ip_allowlist'            => '127.0.0.1,::1',
        'kiosk_revoked_jtis'            => '',
        'default_preset'                => 'noc',
        'auto_crisis_takeover'          => 1,
        'fallback_refresh_seconds'      => 60,
        'rotation_interval_seconds'     => 30,
        'sla_warning_minutes'           => 60,
        'sla_breach_risk_minutes'       => 30,
        'backlog_warning_threshold'     => 10,
        'backlog_critical_threshold'    => 25,
        'csat_warning_pct'              => 85,
        'csat_critical_pct'             => 75,
        'max_highlights'                => 8,
        'valkey_host'                   => '127.0.0.1',
        'valkey_port'                   => 6379,
        'valkey_db'                     => 0,
        'valkey_password'               => '',
        'valkey_prefix'                 => '',
        'valkey_tls'                    => 0,
        'enable_hive_feed'              => 1,
        'enable_documentaliste_feed'    => 1,
        'enable_warroom_feed'           => 1,
        'enable_oncall_feed'            => 1,
        'enable_csat_pulse_feed'        => 1,
        'enable_changeguard_feed'       => 1,
        'enable_cmdb_drift_feed'        => 1,
        'enable_onboarding_feed'        => 1,
        'enable_realtime_feed'          => 1,
    ];

    /** @var string[] */
    private const SECRET_KEYS = [
        'valkey_password',
        'kiosk_signing_secret',
        'kiosk_previous_signing_secret',
    ];

    /** @var array<string, int|string> */
    private array $values;

    /**
     * @param array<string, mixed>|null $overrides
     */
    public function __construct(?array $overrides = null)
    {
        $stored = [];
        if ($overrides === null && class_exists(\Config::class)) {
            $raw = \Config::getConfigurationValues(self::CONTEXT);
            if (is_array($raw)) {
                $stored = $raw;
                if (class_exists(\GLPIKey::class)) {
                    $glpiKey = new \GLPIKey();
                    if (method_exists($glpiKey, 'decrypt')) {
                        foreach (self::SECRET_KEYS as $securedKey) {
                            if (!isset($stored[$securedKey]) || !is_string($stored[$securedKey]) || $stored[$securedKey] === '') {
                                continue;
                            }
                            try {
                                $decrypted = @$glpiKey->decrypt($stored[$securedKey]);
                                if (is_string($decrypted) && $decrypted !== '') {
                                    $stored[$securedKey] = $decrypted;
                                }
                            } catch (\Throwable) {
                                // Preserve stored value if not encrypted with GLPIKey (e.g. legacy/test value).
                            }
                        }
                    }
                }
            }
        } elseif ($overrides !== null) {
            $stored = $overrides;
        }

        $merged = self::DEFAULTS;
        foreach (self::DEFAULTS as $key => $default) {
            if (!array_key_exists($key, $stored)) {
                continue;
            }
            $merged[$key] = is_int($default) ? (int) $stored[$key] : (string) $stored[$key];
        }

        $merged['kiosk_token_generation'] = max(1, (int) $merged['kiosk_token_generation']);
        $merged['kiosk_default_ttl'] = max(300, min(2592000, (int) $merged['kiosk_default_ttl']));
        $merged['kiosk_rotation_grace_until'] = max(0, (int) $merged['kiosk_rotation_grace_until']);
        $merged['kiosk_rotation_grace_seconds'] = max(60, min(86400, (int) $merged['kiosk_rotation_grace_seconds']));
        $merged['default_preset'] = LayoutPreset::normalize((string) $merged['default_preset']);
        $merged['fallback_refresh_seconds'] = max(15, min(600, (int) $merged['fallback_refresh_seconds']));
        $merged['rotation_interval_seconds'] = max(5, min(600, (int) $merged['rotation_interval_seconds']));
        $merged['sla_warning_minutes'] = max(5, min(1440, (int) $merged['sla_warning_minutes']));
        $merged['sla_breach_risk_minutes'] = max(5, min(180, (int) $merged['sla_breach_risk_minutes']));
        $merged['backlog_warning_threshold'] = max(1, min(1000, (int) $merged['backlog_warning_threshold']));
        $merged['backlog_critical_threshold'] = max((int) $merged['backlog_warning_threshold'], min(5000, (int) $merged['backlog_critical_threshold']));
        $merged['csat_critical_pct'] = max(0, min(100, (int) $merged['csat_critical_pct']));
        $merged['csat_warning_pct'] = max((int) $merged['csat_critical_pct'], min(100, (int) $merged['csat_warning_pct']));
        $merged['max_highlights'] = max(0, min(25, (int) $merged['max_highlights']));

        $this->values = $merged;
    }

    /**
     * @return array<string, int|string>
     */
    public function all(): array
    {
        return $this->values;
    }

    public function get(string $key): int|string
    {
        if (!array_key_exists($key, $this->values)) {
            throw new \InvalidArgumentException("Unknown wallboard config key: {$key}");
        }
        return $this->values[$key];
    }

    public function isKioskEnabled(): bool
    {
        return (int) $this->values['kiosk_enabled'] === 1;
    }

    public function getKioskSigningSecret(): string
    {
        return (string) $this->values['kiosk_signing_secret'];
    }

    public function getKioskPreviousSigningSecret(): string
    {
        return (string) $this->values['kiosk_previous_signing_secret'];
    }

    public function getKioskRotationGraceUntil(): int
    {
        return (int) $this->values['kiosk_rotation_grace_until'];
    }

    public function getKioskRotationGraceSeconds(): int
    {
        return (int) $this->values['kiosk_rotation_grace_seconds'];
    }

    public function getKioskGeneration(): int
    {
        return (int) $this->values['kiosk_token_generation'];
    }

    /**
     * @return string[]
     */
    public function getRevokedJtis(): array
    {
        $raw = (string) $this->values['kiosk_revoked_jtis'];
        $parts = preg_split('/[\s,;]+/', $raw) ?: [];
        return array_values(array_filter(array_map('trim', $parts), static fn (string $p): bool => $p !== ''));
    }

    public function getDefaultPreset(): string
    {
        return (string) $this->values['default_preset'];
    }

    public function isAutoCrisisTakeoverEnabled(): bool
    {
        return (int) $this->values['auto_crisis_takeover'] === 1;
    }

    /**
     * @return string[]
     */
    public function getIpAllowlist(): array
    {
        $raw = (string) $this->values['kiosk_ip_allowlist'];
        $parts = preg_split('/[\s,;]+/', $raw) ?: [];
        return array_values(array_filter(array_map('trim', $parts), static fn (string $p): bool => $p !== ''));
    }

    public function getFallbackRefreshSeconds(): int
    {
        return (int) $this->values['fallback_refresh_seconds'];
    }

    public function getRotationIntervalSeconds(): int
    {
        return (int) $this->values['rotation_interval_seconds'];
    }

    public function getSlaWarningMinutes(): int
    {
        return (int) $this->values['sla_warning_minutes'];
    }

    public function getMaxHighlights(): int
    {
        return (int) $this->values['max_highlights'];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, int|string>
     */
    public static function save(array $input): array
    {
        $filtered = [];
        foreach (self::DEFAULTS as $key => $default) {
            if (!array_key_exists($key, $input)) {
                continue;
            }
            if (in_array($key, self::SECRET_KEYS, true) && trim((string) $input[$key]) === '') {
                continue;
            }
            $filtered[$key] = is_int($default) ? (int) $input[$key] : trim((string) $input[$key]);
        }

        $validated = (new self($filtered))->all();
        foreach (self::SECRET_KEYS as $secretKey) {
            if (!array_key_exists($secretKey, $filtered)) {
                unset($validated[$secretKey]);
            }
        }

        if (class_exists(\Config::class)) {
            \Config::setConfigurationValues(self::CONTEXT, $validated);
        }

        return $validated;
    }

    /**
     * Rotate kiosk token generation (immediately invalidates all previously issued v1 tokens).
     */
    public static function rotateKioskGeneration(): int
    {
        $current = new self();
        $nextGen = $current->getKioskGeneration() + 1;
        if (class_exists(\Config::class)) {
            \Config::setConfigurationValues(self::CONTEXT, [
                'kiosk_token_generation' => $nextGen,
            ]);
        }
        return $nextGen;
    }

    /**
     * Perform zero-downtime dual-key HMAC secret rotation with a grace window.
     *
     * @return array{grace_until: int, grace_seconds: int}
     */
    public static function rotateKioskSecretGraceful(?int $graceSeconds = null): array
    {
        $current = new self();
        $window = $graceSeconds !== null ? max(60, min(86400, $graceSeconds)) : $current->getKioskRotationGraceSeconds();
        $prevSecret = $current->getKioskSigningSecret();
        $newSecret = bin2hex(random_bytes(32));
        $graceUntil = time() + $window;

        if (class_exists(\Config::class)) {
            \Config::setConfigurationValues(self::CONTEXT, [
                'kiosk_previous_signing_secret' => $prevSecret,
                'kiosk_signing_secret'          => $newSecret,
                'kiosk_rotation_grace_until'    => $graceUntil,
            ]);
        }

        return [
            'grace_until'   => $graceUntil,
            'grace_seconds' => $window,
        ];
    }
}
