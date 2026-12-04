<?php

/**
 * glpi-wallboard: real-time dark-mode Service Desk & DSI TV wallboard for GLPI 11 and 12.
 *
 * Fed live by glpi-realtime, glpi-hive, glpi-documentaliste, and glpi-warroom with zero
 * MariaDB polling spam and zero PII on TV screens.
 *
 * @license GPL-3.0-or-later
 */

use Glpi\Plugin\Hooks;

define('PLUGIN_WALLBOARD_VERSION', '0.2.0');
define('PLUGIN_WALLBOARD_MIN_GLPI', '11.0.0');
define('PLUGIN_WALLBOARD_MAX_GLPI', '12.0.99');

spl_autoload_register(static function (string $class): void {
    $prefix = 'GlpiPlugin\\Wallboard\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

/**
 * @return array<string, mixed>
 */
function plugin_version_wallboard(): array
{
    return [
        'name'         => 'Wallboard',
        'version'      => PLUGIN_WALLBOARD_VERSION,
        'author'       => 'glpi-wallboard contributors',
        'license'      => 'GPL-3.0-or-later',
        'homepage'     => 'https://github.com/0xNath/glpi-wallboard',
        'requirements' => [
            'glpi' => ['min' => PLUGIN_WALLBOARD_MIN_GLPI, 'max' => PLUGIN_WALLBOARD_MAX_GLPI],
            'php'  => ['min' => '8.2'],
        ],
    ];
}

function plugin_wallboard_check_prerequisites(): bool
{
    if (version_compare(PHP_VERSION, '8.2.0', '<')) {
        echo 'PHP 8.2 or higher is required for glpi-wallboard.';
        return false;
    }

    return true;
}

/**
 * @param bool $verbose
 */
function plugin_wallboard_check_config($verbose = false): bool
{
    return true;
}

function plugin_init_wallboard(): void
{
    global $PLUGIN_HOOKS;

    if (defined(Hooks::class . '::CSRF_COMPLIANT')) {
        $PLUGIN_HOOKS[Hooks::CSRF_COMPLIANT]['wallboard'] = true;
    } else {
        $PLUGIN_HOOKS['csrf_compliant']['wallboard'] = true;
    }

    // Kiosk signing secret and Valkey password encrypted with GLPIKey.
    // Registered before the try block so they are never skipped.
    $PLUGIN_HOOKS[Hooks::SECURED_CONFIGS]['wallboard'] = [
        'kiosk_signing_secret',
        'kiosk_previous_signing_secret',
        'valkey_password',
    ];

    // Fail-open initialization: never let a transient opcache mismatch or backend outage
    // cause GLPI to permanently deactivate the plugin.
    try {
        if (class_exists('Session') && Session::haveRight('config', UPDATE)) {
            $PLUGIN_HOOKS[Hooks::CONFIG_PAGE]['wallboard'] = 'front/config.php';
        }
    } catch (\Throwable) {
        // Fail open: GLPI continues unaffected.
    }
}
