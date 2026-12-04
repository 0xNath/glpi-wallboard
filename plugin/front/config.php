<?php

declare(strict_types=1);

/**
 * Configuration page for glpi-wallboard (Setup > Plugins > Wallboard).
 *
 * Uses native GLPI Tabler styling and guarded GLPI 11/12 CSRF helpers.
 *
 * @license GPL-3.0-or-later
 */

use GlpiPlugin\Wallboard\Config as WallboardConfig;
use GlpiPlugin\Wallboard\KioskTokenManager;
use GlpiPlugin\Wallboard\LayoutPreset;

include '../../../inc/includes.php';

\Session::checkRight('config', UPDATE);

$issuedToken = null;
$issuedPreset = null;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if ((!defined('GLPI_VERSION') || version_compare((string) GLPI_VERSION, '12.0.0', '<')) && method_exists(\Session::class, 'checkCSRF')) {
        \Session::checkCSRF($_POST);
    }

    if (isset($_POST['rotate_kiosk_secret_graceful'])) {
        $grace = (int) ($_POST['kiosk_rotation_grace_seconds'] ?? 3600);
        $res = WallboardConfig::rotateKioskSecretGraceful($grace);
        \Session::addMessageAfterRedirect(
            'Dual-key kiosk secret rotated. Previous key remains valid for ' . (int) $res['grace_seconds'] . ' seconds.',
            false,
            INFO
        );
        \Html::back();
    }

    if (isset($_POST['rotate_kiosk_tokens'])) {
        $newGen = WallboardConfig::rotateKioskGeneration();
        \Session::addMessageAfterRedirect("Kiosk tokens rotated (generation {$newGen}). Legacy v1 tokens are now invalid.", false, INFO);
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
        if ($entities === []) {
            $entities = [0];
        }
        $ttl = max(300, (int) ($_POST['token_ttl'] ?? $cfg->get('kiosk_default_ttl')));
        $label = (string) ($_POST['token_label'] ?? 'tv');
        $preset = LayoutPreset::normalize((string) ($_POST['token_preset'] ?? $cfg->getDefaultPreset()));
        $issuedToken = KioskTokenManager::fromConfig($cfg)->issue($entities, $preset, $ttl, $label);
        $issuedPreset = $preset;
    }
}

$settings = (new WallboardConfig())->all();
$presets = LayoutPreset::all();

\Html::header('Wallboard', $_SERVER['PHP_SELF'], 'config', 'plugins');

$esc = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$csrfField = '';
if ((!defined('GLPI_VERSION') || version_compare((string) GLPI_VERSION, '12.0.0', '<')) && method_exists(\Session::class, 'getNewCSRFToken')) {
    $csrfField = \Html::hidden('_glpi_csrf_token', ['value' => \Session::getNewCSRFToken()]);
}

echo '<div class="container-xl py-3">';

if ($issuedToken !== null) {
    echo '<div class="alert alert-success"><strong>New Scoped Kiosk Token (preset: ' . $esc($issuedPreset) . ', shown once):</strong><br>';
    echo '<code>' . $esc($issuedToken) . '</code></div>';
}

echo '<form method="post" action="' . $esc($_SERVER['PHP_SELF']) . '">';
echo $csrfField;
echo '<div class="card mb-4">';
echo '<div class="card-header"><h3 class="card-title">GLPI Wallboard Configuration</h3></div>';
echo '<div class="card-body">';

$kioskChecked = ((int) $settings['kiosk_enabled'] === 1) ? ' checked' : '';
echo '<div class="form-check mb-3">';
echo '<input type="hidden" name="kiosk_enabled" value="0">';
echo '<input class="form-check-input" type="checkbox" id="wb_kiosk" name="kiosk_enabled" value="1"' . $kioskChecked . '>';
echo '<label class="form-check-label" for="wb_kiosk">Enable read-only TV kiosk tokens (generation: ' . $esc($settings['kiosk_token_generation']) . ')</label>';
echo '</div>';

echo '<div class="row mb-3">';
echo '<div class="col-md-6"><label class="form-label" for="wb_default_preset">Default Layout Preset</label>';
echo '<select class="form-select" id="wb_default_preset" name="default_preset">';
foreach ($presets as $pid => $pdef) {
    $sel = ($settings['default_preset'] === $pid) ? ' selected' : '';
    echo '<option value="' . $esc($pid) . '"' . $sel . '>' . $esc($pdef['name']) . ' (' . $esc($pid) . ')</option>';
}
echo '</select></div>';
echo '<div class="col-md-6"><label class="form-label" for="wb_grace_sec">Dual-Key Rotation Grace Window (seconds)</label>';
echo '<input class="form-control" id="wb_grace_sec" type="number" min="60" max="86400" name="kiosk_rotation_grace_seconds" value="' . $esc($settings['kiosk_rotation_grace_seconds']) . '"></div>';
echo '</div>';

$autoCrisisChecked = ((int) $settings['auto_crisis_takeover'] === 1) ? ' checked' : '';
echo '<div class="form-check mb-3">';
echo '<input type="hidden" name="auto_crisis_takeover" value="0">';
echo '<input class="form-check-input" type="checkbox" id="wb_auto_crisis" name="auto_crisis_takeover" value="1"' . $autoCrisisChecked . '>';
echo '<label class="form-check-label" for="wb_auto_crisis">Auto-switch to Major Incident Takeover (crisis) when glpi-warroom reports active SEV1</label>';
echo '</div>';

echo '<div class="mb-3"><label class="form-label">Kiosk IP / CIDR Allowlist (comma-separated)</label>';
echo '<input class="form-control" type="text" name="kiosk_ip_allowlist" value="' . $esc($settings['kiosk_ip_allowlist']) . '"></div>';

echo '<div class="mb-3"><label class="form-label">Revoked Kiosk Token JTIs (comma-separated)</label>';
echo '<input class="form-control" type="text" name="kiosk_revoked_jtis" value="' . $esc($settings['kiosk_revoked_jtis']) . '"></div>';

echo '<div class="row mb-3">';
echo '<div class="col-md-3"><label class="form-label">Fallback refresh (s)</label>';
echo '<input class="form-control" type="number" min="15" max="600" name="fallback_refresh_seconds" value="' . $esc($settings['fallback_refresh_seconds']) . '"></div>';
echo '<div class="col-md-3"><label class="form-label">Entity rotation (s)</label>';
echo '<input class="form-control" type="number" min="5" max="600" name="rotation_interval_seconds" value="' . $esc($settings['rotation_interval_seconds']) . '"></div>';
echo '<div class="col-md-3"><label class="form-label">SLA warning (min)</label>';
echo '<input class="form-control" type="number" min="5" max="1440" name="sla_warning_minutes" value="' . $esc($settings['sla_warning_minutes']) . '"></div>';
echo '<div class="col-md-3"><label class="form-label">SLA breach risk ticker (min)</label>';
echo '<input class="form-control" type="number" min="5" max="180" name="sla_breach_risk_minutes" value="' . $esc($settings['sla_breach_risk_minutes']) . '"></div>';
echo '</div>';

echo '<h4 class="mb-2">Companion Ecosystem Feeds (Fail-Open)</h4>';
foreach ([
    'enable_warroom_feed'        => 'glpi-warroom (Major incident banner, SEV1 takeover & timeline)',
    'enable_oncall_feed'         => 'glpi-oncall (Current on-call responder & shift schedule)',
    'enable_csat_pulse_feed'     => 'glpi-csat-pulse (Live CSAT % & weak-signal count)',
    'enable_changeguard_feed'    => 'glpi-changeguard (Freeze window status & upcoming CAB count)',
    'enable_cmdb_drift_feed'     => 'glpi-cmdb-drift (Shadow IT & unreconciled asset count)',
    'enable_hive_feed'           => 'glpi-hive (Live alerts, FinOps budget gauge & deflected tickets)',
    'enable_onboarding_feed'     => 'glpi-onboarding (Active arrivals & pending equipment)',
    'enable_documentaliste_feed' => 'glpi-documentaliste (RGPD approvals & daily block counter)',
    'enable_realtime_feed'       => 'glpi-realtime (SSE/WS push trigger status)',
] as $field => $label) {
    $checked = ((int) $settings[$field] === 1) ? ' checked' : '';
    echo '<div class="form-check mb-2">';
    echo '<input type="hidden" name="' . $esc($field) . '" value="0">';
    echo '<input class="form-check-input" type="checkbox" id="wb_' . $esc($field) . '" name="' . $esc($field) . '" value="1"' . $checked . '>';
    echo '<label class="form-check-label" for="wb_' . $esc($field) . '">' . $esc($label) . '</label>';
    echo '</div>';
}

echo '</div>';
echo '<div class="card-footer d-flex flex-wrap gap-2 justify-content-between">';
echo '<div class="d-flex gap-2">';
echo '<button class="btn btn-outline-warning" type="submit" name="rotate_kiosk_secret_graceful" value="1">Rotate Signing Secret (Zero-Downtime)</button>';
echo '<button class="btn btn-outline-danger" type="submit" name="rotate_kiosk_tokens" value="1">Invalidate Legacy Tokens</button>';
echo '</div>';
echo '<button class="btn btn-primary" type="submit" name="save_wallboard_config" value="1">Save</button>';
echo '</div></div></form>';

echo '<form method="post" action="' . $esc($_SERVER['PHP_SELF']) . '">';
echo $csrfField;
echo '<div class="card">';
echo '<div class="card-header"><h3 class="card-title">Issue Scoped Kiosk Token</h3></div>';
echo '<div class="card-body"><div class="row g-3">';
echo '<div class="col-md-3"><label class="form-label" for="wb_tok_preset">Screen Preset</label>';
echo '<select class="form-select" id="wb_tok_preset" name="token_preset">';
foreach ($presets as $pid => $pdef) {
    echo '<option value="' . $esc($pid) . '">' . $esc($pdef['name']) . '</option>';
}
echo '</select></div>';
echo '<div class="col-md-3"><label class="form-label" for="wb_tok_entities">Entity IDs (comma-separated)</label>';
echo '<input class="form-control" id="wb_tok_entities" type="text" name="token_entities" value="0"></div>';
echo '<div class="col-md-3"><label class="form-label" for="wb_tok_ttl">TTL (seconds)</label>';
echo '<input class="form-control" id="wb_tok_ttl" type="number" min="300" max="2592000" name="token_ttl" value="' . $esc($settings['kiosk_default_ttl']) . '"></div>';
echo '<div class="col-md-3"><label class="form-label" for="wb_tok_label">Screen Label</label>';
echo '<input class="form-control" id="wb_tok_label" type="text" name="token_label" value="noc-tv-1"></div>';
echo '</div></div>';
echo '<div class="card-footer d-flex justify-content-end">';
echo '<button class="btn btn-success" type="submit" name="issue_kiosk_token" value="1">Issue Kiosk Token</button>';
echo '</div></div></form></div>';

\Html::footer();
