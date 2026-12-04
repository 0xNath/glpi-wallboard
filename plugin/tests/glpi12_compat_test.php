<?php

declare(strict_types=1);

/**
 * GLPI 12 runtime compatibility regression test for glpi-wallboard.
 *
 * Simulates GLPI 12.0.2 where Glpi\Plugin\Hooks::CSRF_COMPLIANT was removed.
 */

namespace Glpi\Plugin {
    if (!class_exists(Hooks::class)) {
        class Hooks
        {
            public const SECURED_CONFIGS = 'secured_configs';
            public const CONFIG_PAGE     = 'config_page';
        }
    }
}

namespace {
    if (!class_exists('Config', false)) {
        final class Config
        {
            /** @var array<string, array<string, mixed>> */
            public static array $store = [];

            /** @return array<string, mixed> */
            public static function getConfigurationValues(string $context): array
            {
                return self::$store[$context] ?? [];
            }

            /** @param array<string, mixed> $values */
            public static function setConfigurationValues(string $context, array $values): void
            {
                self::$store[$context] = array_merge(self::$store[$context] ?? [], $values);
            }
        }
    }

    if (!class_exists('GLPIKey', false)) {
        final class GLPIKey
        {
            public function decrypt(?string $value): ?string
            {
                if ($value === null || $value === '') {
                    return $value;
                }
                return str_starts_with($value, 'ENC:') ? substr($value, 4) : '';
            }
        }
    }

    require_once __DIR__ . '/bootstrap.php';
    require_once dirname(__DIR__) . '/setup.php';

    assert(!defined(\Glpi\Plugin\Hooks::class . '::CSRF_COMPLIANT'), 'Test must simulate GLPI 12 without CSRF_COMPLIANT');

    global $PLUGIN_HOOKS;
    $PLUGIN_HOOKS = [];

    plugin_init_wallboard();

    if (($PLUGIN_HOOKS['secured_configs']['wallboard'] ?? null) !== ['kiosk_signing_secret', 'kiosk_previous_signing_secret', 'valkey_password']) {
        fwrite(STDERR, "FAIL: secured_configs not registered on GLPI 12\n");
        exit(1);
    }

    $meta = plugin_version_wallboard();
    if (($meta['requirements']['glpi']['min'] ?? '') !== '11.0.0' || version_compare((string) ($meta['requirements']['glpi']['max'] ?? '0'), '12.0.99', '<')) {
        fwrite(STDERR, "FAIL: invalid GLPI version requirements\n");
        exit(1);
    }

    // SECURED_CONFIGS values encrypted at rest by GLPIKey must be decrypted on Config load,
    // while plaintext values fall back gracefully.
    \Config::setConfigurationValues(\GlpiPlugin\Wallboard\Config::CONTEXT, [
        'kiosk_signing_secret'          => 'ENC:kiosk-live-secret',
        'kiosk_previous_signing_secret' => 'ENC:kiosk-prev-secret',
        'valkey_password'               => 'plaintext-valkey-pass',
        'valkey_host'                   => 'valkey.internal',
    ]);
    $cfg = new \GlpiPlugin\Wallboard\Config();
    if ($cfg->getKioskSigningSecret() !== 'kiosk-live-secret') {
        fwrite(STDERR, "FAIL: kiosk_signing_secret was not decrypted via GLPIKey\n");
        exit(1);
    }
    if ($cfg->getKioskPreviousSigningSecret() !== 'kiosk-prev-secret') {
        fwrite(STDERR, "FAIL: kiosk_previous_signing_secret was not decrypted via GLPIKey\n");
        exit(1);
    }
    if ($cfg->get('valkey_password') !== 'plaintext-valkey-pass') {
        fwrite(STDERR, "FAIL: plaintext fallback failed for valkey_password\n");
        exit(1);
    }
    if ($cfg->get('valkey_host') !== 'valkey.internal') {
        fwrite(STDERR, "FAIL: non-secured config value altered\n");
        exit(1);
    }

    echo "OK: glpi12_compat_test (wallboard)\n";
}
