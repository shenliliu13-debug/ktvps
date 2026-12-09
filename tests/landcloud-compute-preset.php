<?php
declare(strict_types=1);

namespace {
    use server\landcloud\logic\ComputePresetConfig;

    require __DIR__ . '/../public/plugins/server/landcloud/lib/PlanNamer.php';
    require __DIR__ . '/../public/plugins/server/landcloud/logic/ComputePresetConfig.php';

    function check($condition, $message)
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }

    function expectFailure(callable $callback, $message)
    {
        try {
            $callback();
        } catch (\DomainException $exception) {
            return;
        }
        throw new \RuntimeException($message);
    }

    $plan = [
        'id' => 'plan-1',
        'name' => 'Plan 1',
        'location' => 'Seoul',
        'cpu' => '1 core',
        'memory' => '1 GB',
        'disk' => '20 GB',
        'bandwidth' => '20 Mbps',
        'currency' => 'CNY',
        'initial_price_cents' => 2500,
        'renewal_price_cents' => 2700,
        'billing_months' => 1,
        'period_days' => 30,
        'compute_upgrade_enabled' => true,
        'compute_presets' => [[
            'id' => '2c4g',
            'cores' => 2,
            'memory_gb' => 4,
            'period_cents' => 7000,
        ]],
    ];

    $fixed = ComputePresetConfig::normalizePricing($plan, '30.00', [
        'mode' => 'fixed',
        'value' => 5,
    ]);
    check($fixed['mode'] === 'fixed', 'Fixed pricing mode was not preserved');
    check(ComputePresetConfig::priceAmount(7000, $plan, '30.00', $fixed) === '75.00',
        'Fixed markup was not applied to the preset');

    $percent = ComputePresetConfig::normalizePricing($plan, '30.00', [
        'mode' => 'percent',
        'value' => 20,
    ]);
    check(ComputePresetConfig::priceAmount(7000, $plan, '30.00', $percent) === '84.00',
        'Percentage markup was not applied to the preset');

    $inferred = ComputePresetConfig::normalizePricing($plan, '30.00');
    check($inferred['mode'] === 'fixed' && (float)$inferred['value'] === 5.0,
        'Legacy fixed markup was not inferred');
    $discount = ComputePresetConfig::normalizePricing($plan, '20.00');
    check($discount['mode'] === 'percent' && (float)$discount['value'] === -20.0,
        'Below-cost sale price was not converted to proportional pricing');
    check(ComputePresetConfig::priceAmount(7000, $plan, '20.00', $discount) === '56.00',
        'Proportional discount was not applied to the preset');

    expectFailure(function () use ($plan) {
        ComputePresetConfig::normalizePricing($plan, '30.00', [
            'mode' => 'percent',
            'value' => 10,
        ]);
    }, 'Mismatched pricing metadata was accepted');

    $legacyPlan = $plan;
    unset($legacyPlan['compute_upgrade_enabled']);
    check(ComputePresetConfig::availableUpgradePresets($legacyPlan, 1, 1) === [],
        'Disabled plan exposed an upgrade preset');
    check(ComputePresetConfig::availableUpgradePresets($plan, 1, 1)[0]['id'] === '2c4g',
        'Larger compute preset was not exposed');
    check(ComputePresetConfig::availableUpgradePresets($plan, 2, 4) === [],
        'Current compute preset was exposed as an upgrade');
    check(ComputePresetConfig::availableUpgradePresets($plan, 4, 8) === [],
        'Downgrade preset was exposed as an upgrade');

    check(ComputePresetConfig::optionalMemoryPresetId(['21' => 1]) === 21,
        'Native optional-memory selection was not parsed');
    expectFailure(function () {
        ComputePresetConfig::optionalMemoryPresetId([]);
    }, 'Empty native optional-memory selection was accepted');
    expectFailure(function () {
        ComputePresetConfig::optionalMemoryPresetId(['21' => 2]);
    }, 'Multiple compute preset quantity was accepted');
    expectFailure(function () {
        ComputePresetConfig::optionalMemoryPresetId(['21' => 1, '22' => 1]);
    }, 'Multiple compute presets were accepted');

    check(ComputePresetConfig::presetLabel($plan['compute_presets'][0]) === '2 核 / 4 GB',
        'Preset label is incorrect');
    check(ComputePresetConfig::upgradePresetLabel($plan['compute_presets'][0]) === '2核4G',
        'Upgrade preset label is incorrect');
    check(ComputePresetConfig::baseLabel($plan) === '基础配置（1 core / 1 GB）',
        'Base option label is incorrect');
    $displayMappings = ComputePresetConfig::displayMappings($plan);
    check(count($displayMappings) === 2, 'Compute display mappings are incomplete');
    check($displayMappings[0]['label'] === '基础配置（1 core / 1 GB）'
        && $displayMappings[0]['cpu'] === '1 core'
        && $displayMappings[0]['memory'] === '1 GB',
        'Base compute display mapping is incorrect');
    check($displayMappings[1]['label'] === '2 核 / 4 GB'
        && $displayMappings[1]['cpu'] === '2 核'
        && $displayMappings[1]['memory'] === '4 GB',
        'Preset compute display mapping is incorrect');
    check(ComputePresetConfig::selectionIdForPlan($plan) === 'base',
        'Legacy purchase snapshot was not mapped to the base option');
    $upgradedPlan = $plan;
    $upgradedPlan['_landcloud_compute_preset'] = [
        'id' => '2c4g',
        'cores' => 2,
        'memory_gb' => 4,
        'period_cents' => 7000,
    ];
    check(ComputePresetConfig::selectionIdForPlan($upgradedPlan) === '2c4g',
        'Current purchase preset was not retained');
    $stalePlan = $upgradedPlan;
    $stalePlan['_landcloud_compute_preset']['id'] = 'removed-preset';
    check(ComputePresetConfig::selectionIdForPlan($stalePlan) === null,
        'Removed purchase preset was silently converted to the base option');

    $option = ['id' => 10, 'hidden' => 0];
    $subs = [
        ['id' => 20, 'product_configoption_id' => 10, 'option_param' => 'base'],
        ['id' => 21, 'product_configoption_id' => 10, 'option_param' => '2c4g'],
    ];
    check(ComputePresetConfig::resolveRows(
        $option,
        [['configoption_id' => 10, 'configoption_sub_id' => 20]],
        $subs,
        $plan
    ) === null, 'Base configuration was not resolved as no preset');
    $selected = ComputePresetConfig::resolveRows(
        $option,
        [['configoption_id' => 10, 'configoption_sub_id' => 21]],
        $subs,
        $plan
    );
    check($selected['id'] === '2c4g', 'Native preset selection was not resolved');

    $fromHostSnapshot = ComputePresetConfig::resolveBaseOptions(
        $option,
        ['configoption' => ['10' => '21']],
        $subs,
        $plan
    );
    check($fromHostSnapshot['id'] === '2c4g',
        'Persisted base_config_options selection was not resolved before host_configoption rows exist');
    check(ComputePresetConfig::resolveBaseOptions(
        $option,
        json_encode(['configoption' => ['10' => 20]]),
        $subs,
        $plan
    ) === null, 'Persisted base compute configuration was not resolved');
    expectFailure(function () use ($option, $subs, $plan) {
        ComputePresetConfig::resolveBaseOptions(
            $option,
            ['configoption' => ['10' => 999]],
            $subs,
            $plan
        );
    }, 'Nonexistent persisted native preset was accepted');
    expectFailure(function () use ($option, $subs, $plan) {
        ComputePresetConfig::resolveBaseOptions(
            $option,
            ['configoption' => []],
            $subs,
            $plan
        );
    }, 'Missing persisted native preset was accepted');

    expectFailure(function () use ($option, $subs, $plan) {
        ComputePresetConfig::resolveRows(
            $option,
            [['configoption_id' => 10, 'configoption_sub_id' => 999]],
            $subs,
            $plan
        );
    }, 'Nonexistent native preset was accepted');
    expectFailure(function () use ($plan) {
        ComputePresetConfig::resolveRows(
            null,
            [],
            [],
            $plan
        );
    }, 'Missing native preset option was accepted');
    check(ComputePresetConfig::resolveRows(
        ['id' => 10, 'hidden' => 1],
        [],
        [],
        array_merge($plan, ['compute_presets' => []])
    ) === null, 'Hidden option without presets should resolve as base');

    ComputePresetConfig::validatePresetSnapshot($plan, $selected);
    expectFailure(function () use ($plan, $selected) {
        $changed = $plan;
        $changed['compute_presets'][0]['period_cents'] = 8000;
        ComputePresetConfig::validatePresetSnapshot($changed, $selected);
    }, 'Changed upstream preset price was accepted');
    expectFailure(function () use ($plan, $selected) {
        $changed = $plan;
        $changed['compute_presets'][0]['memory_gb'] = 8;
        ComputePresetConfig::validatePresetSnapshot($changed, $selected);
    }, 'Changed upstream preset specification was accepted');

    check(ComputePresetConfig::upstreamAmountCents($plan, null) === 2500,
        'Base upstream amount is incorrect');
    check(ComputePresetConfig::upstreamAmountCents($plan, $selected) === 9500,
        'Preset upstream amount is incorrect');

    $stored = ComputePresetConfig::withPricingMetadata($plan, '30.00', $fixed);
    check(ComputePresetConfig::pricingFromPlan($stored)['mode'] === 'fixed',
        'Pricing metadata was not retained in the plan snapshot');

    echo "LandCloud compute preset tests passed\n";
}
