<?php

declare(strict_types=1);

/**
 * Configuration page for glpi-wallboard (Setup > Plugins > Wallboard).
 *
 * @license GPL-3.0-or-later
 */

use GlpiPlugin\Wallboard\Config as WallboardConfig;
use GlpiPlugin\Wallboard\KioskToken;

include '../../../inc/includes.php';

\Session::checkRight('config', UPDATE);

$issuedToken = null;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if ((!defined('GLPI_VERSION') || version_compare((string) GLPI_VERSION, '12.0.0', '<')) && method_exists(\Session::class, 'checkCSRF')) {
        \Session::checkCSRF($_POST);
    }

    if (isset($_POST['rotate_kiosk_tokens'])) {
        $newGen = WallboardConfig::rotateKioskGeneration();
        \Session::addMessageAfterRedirect("Kiosk tokens rotated (generation {$newGen}). Previous tokens are now invalid.", false, INFO);
        \Html::back();
    }

    if (isset($_POST['save_wallboard_config'])) {
        WallboardConfig::save($_POST);
        \Session::addMessageAfterRedirect('Wallboard configuration saved.', false, INFO);
        \Html::back();
    }

    if (isset($_POST['issue_kiosk_token'])) {
        $cfg = new WallboardConfig();
        $rawEntities = trim((string) ($_POST['token_entities'] ?? '0'));
        $entities = array_values(array_filter(
            array_map('intval', explode(',', $rawEntities)),
            static fn (int $e): bool => $e >= 0
        ));
        $ttl = max(300, (int) ($_POST['token_ttl'] ?? $cfg->get('kiosk_default_ttl')));
        $label = (string) ($_POST['token_label'] ?? 'tv');
        $issuedToken = KioskToken::fromConfig($cfg)->issue($entities, $ttl, [], $label);
    }
}

$settings = (new WallboardConfig())->all();

\Html::header('Wallboard', $_SERVER['PHP_SELF'], 'config', 'plugins');

$esc = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

echo '<div class="container-xl py-3">';

if ($issuedToken !== null) {
    echo '<div class="alert alert-success"><strong>New Kiosk Token (copy now, shown once):</strong><br>';
    echo '<code>' . $esc($issuedToken) . '</code></div>';
}

echo '<form method="post" action="' . $esc($_SERVER['PHP_SELF']) . '">';
if ((!defined('GLPI_VERSION') || version_compare((string) GLPI_VERSION, '12.0.0', '<')) && method_exists(\Session::class, 'getNewCSRFToken')) {
    echo \Html::hidden('_glpi_csrf_token', ['value' => \Session::getNewCSRFToken()]);
}
echo '<div class="card mb-4">';
echo '<div class="card-header"><h3 class="card-title">GLPI Wallboard Configuration</h3></div>';
echo '<div class="card-body">';

$kioskChecked = ((int) $settings['kiosk_enabled'] === 1) ? ' checked' : '';
echo '<div class="form-check mb-3">';
echo '<input type="hidden" name="kiosk_enabled" value="0">';
echo '<input class="form-check-input" type="checkbox" id="wb_kiosk" name="kiosk_enabled" value="1"' . $kioskChecked . '>';
echo '<label class="form-check-label" for="wb_kiosk">Enable read-only TV kiosk tokens (current generation: ' . $esc($settings['kiosk_token_generation']) . ')</label>';
echo '</div>';

echo '<div class="mb-3"><label class="form-label">Kiosk IP / CIDR Allowlist (comma-separated)</label>';
echo '<input class="form-control" type="text" name="kiosk_ip_allowlist" value="' . $esc($settings['kiosk_ip_allowlist']) . '"></div>';

echo '<div class="row mb-3">';
echo '<div class="col-md-4"><label class="form-label">Fallback refresh (seconds)</label>';
echo '<input class="form-control" type="number" min="15" max="600" name="fallback_refresh_seconds" value="' . $esc($settings['fallback_refresh_seconds']) . '"></div>';
echo '<div class="col-md-4"><label class="form-label">Entity rotation (seconds)</label>';
echo '<input class="form-control" type="number" min="5" max="600" name="rotation_interval_seconds" value="' . $esc($settings['rotation_interval_seconds']) . '"></div>';
echo '<div class="col-md-4"><label class="form-label">SLA warning threshold (min)</label>';
echo '<input class="form-control" type="number" min="5" max="1440" name="sla_warning_minutes" value="' . $esc($settings['sla_warning_minutes']) . '"></div>';
echo '</div>';

foreach ([
    'enable_hive_feed'           => 'Enable glpi-hive live alerts feed (fail-open)',
    'enable_documentaliste_feed' => 'Enable glpi-documentaliste RGPD/blocks feed (fail-open)',
    'enable_warroom_feed'        => 'Enable glpi-warroom major incident banner (fail-open)',
] as $field => $label) {
    $checked = ((int) $settings[$field] === 1) ? ' checked' : '';
    echo '<div class="form-check mb-2">';
    echo '<input type="hidden" name="' . $esc($field) . '" value="0">';
    echo '<input class="form-check-input" type="checkbox" id="wb_' . $esc($field) . '" name="' . $esc($field) . '" value="1"' . $checked . '>';
    echo '<label class="form-check-label" for="wb_' . $esc($field) . '">' . $esc($label) . '</label>';
    echo '</div>';
}

echo '</div>';
echo '<div class="card-footer d-flex justify-content-between">';
echo '<button class="btn btn-outline-danger" type="submit" name="rotate_kiosk_tokens" value="1">Rotate All Kiosk Tokens</button>';
echo '<button class="btn btn-primary" type="submit" name="save_wallboard_config" value="1">Save</button>';
echo '</div></div></form></div>';

\Html::footer();
