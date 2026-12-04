<?php

declare(strict_types=1);

/**
 * Unit tests for GlpiPlugin\Wallboard\LayoutPreset:
 * - Strict allowlist validation of all 4 presets (noc, servicedesk, executive, crisis)
 * - Rejection / normalization of untrusted preset IDs
 * - Kiosk token preset pinning (query param cannot override token claim)
 * - Automatic SEV1 crisis takeover when glpi-warroom reports active SEV1
 *
 * @license GPL-3.0-or-later
 */

require_once __DIR__ . '/bootstrap.php';

use GlpiPlugin\Wallboard\LayoutPreset;

echo "Running layout_preset_test.php\n";

wb_test('All 4 curated layout presets are valid and return complete definitions', static function (): void {
    $expected = ['noc', 'servicedesk', 'executive', 'crisis'];
    assert_same($expected, LayoutPreset::ALLOWED_PRESETS);

    $all = LayoutPreset::all();
    assert_same(4, count($all));
    foreach ($expected as $id) {
        assert_true(LayoutPreset::isValid($id), "Preset {$id} must be valid");
        $def = LayoutPreset::get($id);
        assert_same($id, $def['id']);
        assert_true(is_string($def['name']) && $def['name'] !== '');
        assert_true(is_string($def['theme_class']) && str_starts_with($def['theme_class'], 'wb-preset-'));
        assert_true(is_array($def['widgets']) && $def['widgets'] !== []);
    }
});

wb_test('Strict allowlist rejects path traversal, XSS, and unknown presets', static function (): void {
    assert_false(LayoutPreset::isValid(''));
    assert_false(LayoutPreset::isValid('NOC'));
    assert_false(LayoutPreset::isValid('../etc/passwd'));
    assert_false(LayoutPreset::isValid('<script>alert(1)</script>'));
    assert_false(LayoutPreset::isValid('unknown'));

    assert_same('noc', LayoutPreset::normalize('../etc/passwd'));
    assert_same('executive', LayoutPreset::normalize('  EXECUTIVE  '));
    assert_same('servicedesk', LayoutPreset::normalize('invalid', 'servicedesk'));

    assert_throws(\InvalidArgumentException::class, static fn () => LayoutPreset::get('malicious'));
});

wb_test('Kiosk token preset claim pins the screen and cannot be overridden by query param', static function (): void {
    $resolved = LayoutPreset::resolveEffectivePreset(
        requestedPreset: 'noc',
        tokenPreset: 'executive',
        ecosystemFeeds: [],
        autoCrisisTakeover: true
    );

    assert_true($resolved['pinned_by_token']);
    assert_same('executive', $resolved['base_preset']);
    assert_same('executive', $resolved['effective_preset']);
    assert_false($resolved['auto_switched']);
});

wb_test('Active SEV1 from glpi-warroom triggers automatic crisis takeover', static function (): void {
    $feedsWithSev1 = [
        'warroom' => [
            'available'        => true,
            'has_active_sev1'  => true,
            'active_incidents' => [
                ['id' => 42, 'severity' => 'SEV1', 'title' => 'Core DC Outage'],
            ],
        ],
    ];

    $resolved = LayoutPreset::resolveEffectivePreset(
        requestedPreset: 'servicedesk',
        tokenPreset: 'servicedesk',
        ecosystemFeeds: $feedsWithSev1,
        autoCrisisTakeover: true
    );

    assert_true($resolved['sev1_active']);
    assert_true($resolved['auto_switched']);
    assert_same('servicedesk', $resolved['base_preset']);
    assert_same('crisis', $resolved['effective_preset']);
    assert_same('wb-preset-crisis', $resolved['definition']['theme_class']);

    // When auto-takeover is disabled, stay on base preset.
    $noAuto = LayoutPreset::resolveEffectivePreset(
        requestedPreset: 'servicedesk',
        tokenPreset: 'servicedesk',
        ecosystemFeeds: $feedsWithSev1,
        autoCrisisTakeover: false
    );
    assert_false($noAuto['auto_switched']);
    assert_same('servicedesk', $noAuto['effective_preset']);
});

wb_test('Non-SEV1 warroom incident does not trigger crisis takeover', static function (): void {
    $feedsWithSev2 = [
        'warroom' => [
            'available'        => true,
            'has_active_sev1'  => false,
            'active_incidents' => [
                ['id' => 43, 'severity' => 'SEV2', 'title' => 'Minor degradation'],
            ],
        ],
    ];

    assert_false(LayoutPreset::hasActiveSev1($feedsWithSev2));
    $resolved = LayoutPreset::resolveEffectivePreset('noc', null, $feedsWithSev2, true);
    assert_false($resolved['auto_switched']);
    assert_same('noc', $resolved['effective_preset']);
});

wb_test_summary('layout_preset_test');
