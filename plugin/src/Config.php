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
        'kiosk_enabled'             => 0,
        'kiosk_signing_secret'      => '',
        'kiosk_token_generation'    => 1,
        'kiosk_default_ttl'         => 86400,
        'kiosk_ip_allowlist'        => '127.0.0.1,::1',
        'fallback_refresh_seconds'  => 60,
        'rotation_interval_seconds' => 30,
        'sla_warning_minutes'       => 60,
        'max_highlights'            => 8,
        'valkey_host'               => '127.0.0.1',
        'valkey_port'               => 6379,
        'valkey_db'                 => 0,
        'valkey_password'           => '',
        'valkey_prefix'             => '',
        'valkey_tls'                => 0,
        'enable_hive_feed'          => 1,
        'enable_documentaliste_feed'=> 1,
        'enable_warroom_feed'       => 1,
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
        $merged['fallback_refresh_seconds'] = max(15, min(600, (int) $merged['fallback_refresh_seconds']));
        $merged['rotation_interval_seconds'] = max(5, min(600, (int) $merged['rotation_interval_seconds']));
        $merged['sla_warning_minutes'] = max(5, min(1440, (int) $merged['sla_warning_minutes']));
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

    public function getKioskGeneration(): int
    {
        return (int) $this->values['kiosk_token_generation'];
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
            if (in_array($key, ['valkey_password', 'kiosk_signing_secret'], true) && trim((string) $input[$key]) === '') {
                continue;
            }
            $filtered[$key] = is_int($default) ? (int) $input[$key] : trim((string) $input[$key]);
        }

        $validated = (new self($filtered))->all();
        foreach (['valkey_password', 'kiosk_signing_secret'] as $secretKey) {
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
     * Rotate kiosk token generation (immediately invalidates all previously issued tokens).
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
}
