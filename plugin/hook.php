<?php

/**
 * Install and uninstall hooks for glpi-wallboard.
 *
 * @license GPL-3.0-or-later
 */

use GlpiPlugin\Wallboard\Access;
use GlpiPlugin\Wallboard\Config as WallboardConfig;

function plugin_wallboard_install(): bool
{
    if (class_exists('Config')) {
        $current = \Config::getConfigurationValues(WallboardConfig::CONTEXT);
        $defaults = WallboardConfig::DEFAULTS;
        if (!isset($current['kiosk_signing_secret']) || (string) $current['kiosk_signing_secret'] === '') {
            $defaults['kiosk_signing_secret'] = bin2hex(random_bytes(32));
        }
        $missing = array_diff_key($defaults, $current);
        if ($missing !== []) {
            \Config::setConfigurationValues(WallboardConfig::CONTEXT, $missing);
        }
    }

    Access::install();

    return true;
}

function plugin_wallboard_uninstall(): bool
{
    if (class_exists('Config')) {
        \Config::deleteConfigurationValues(
            WallboardConfig::CONTEXT,
            array_keys(WallboardConfig::DEFAULTS)
        );
    }

    Access::uninstall();

    return true;
}
