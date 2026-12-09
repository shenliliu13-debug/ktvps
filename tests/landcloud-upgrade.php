<?php
declare(strict_types=1);

namespace {
    use server\landcloud\logic\UpgradeRules;

    require __DIR__ . '/../public/plugins/server/landcloud/lib/PlanNamer.php';
    require __DIR__ . '/../public/plugins/server/landcloud/logic/ComputePresetConfig.php';
    require __DIR__ . '/../public/plugins/server/landcloud/logic/UpgradeRules.php';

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
        'period_days' => 31,
        'compute_upgrade_enabled' => true,
        'compute_presets' => [[
            'id' => '2c4g',
            'cores' => 2,
            'memory_gb' => 4,
            'period_cents' => 7000,
        ]],
    ];
    $fixed = ['mode' => 'fixed', 'value' => 5];
    $percent = ['mode' => 'percent', 'value' => 20];

    $legacyPlan = $plan;
    unset($legacyPlan['compute_upgrade_enabled'], $legacyPlan['compute_presets']);
    $legacyPlan['cpu'] = '1 core';
    $legacyPlan['_landcloud_pricing'] = $fixed;
    $mergedPlan = UpgradeRules::mergePlanUpgradeCapabilities($legacyPlan, $plan);
    check($mergedPlan['compute_upgrade_enabled'] === true,
        'Current upgrade capability was not merged into a legacy purchase snapshot');
    check($mergedPlan['compute_presets'][0]['id'] === '2c4g',
        'Current presets were not merged into a legacy purchase snapshot');
    check($mergedPlan['cpu'] === '1 core' && $mergedPlan['_landcloud_pricing'] === $fixed,
        'Legacy plan details or pricing metadata were overwritten');
    $otherPlan = $plan;
    $otherPlan['id'] = 'plan-2';
    check(UpgradeRules::mergePlanUpgradeCapabilities($legacyPlan, $otherPlan) === $legacyPlan,
        'Capabilities from a different plan were merged');

    check(UpgradeRules::customerDueCents(4517, 20, 31, $plan, '30.00', $fixed) === 4840,
        'Prorated fixed markup is incorrect');
    check(UpgradeRules::customerDueCents(4517, 20, 31, $plan, '30.00', $percent) === 5420,
        'Percentage upgrade markup is incorrect');
    check(UpgradeRules::customerRenewalCents(9700, $plan, '30.00', $fixed) === 10200,
        'Fixed renewal markup is incorrect');
    check(UpgradeRules::customerRenewalCents(9700, $plan, '30.00', $percent) === 11640,
        'Percentage renewal markup is incorrect');

    $quote = [
        'service_id' => 'service-1',
        'from' => ['cores' => 1, 'memory_gb' => 1],
        'to' => ['cores' => 2, 'memory_gb' => 4],
        'monthly_delta_cents' => 7000,
        'period_delta_cents' => 7000,
        'remaining_days' => 20,
        'total_days' => 31,
        'due_cents' => 4517,
        'renewal_price_after_cents' => 9700,
        'requires_force_stop' => true,
    ];
    check(UpgradeRules::fingerprint($quote) === UpgradeRules::fingerprint($quote),
        'Stable quote fingerprint changed');
    $changed = $quote;
    $changed['due_cents'] = 4518;
    check(!UpgradeRules::sameQuote($quote, $changed), 'Changed quote was accepted');
    check(UpgradeRules::assertUpgradeTarget($quote), 'Valid upgrade target was rejected');

    expectFailure(function () use ($quote) {
        $same = $quote;
        $same['to'] = ['cores' => 1, 'memory_gb' => 1];
        UpgradeRules::assertUpgradeTarget($same);
    }, 'Same-size upgrade was accepted');
    expectFailure(function () use ($quote) {
        $downgrade = $quote;
        $downgrade['from'] = ['cores' => 2, 'memory_gb' => 4];
        $downgrade['to'] = ['cores' => 1, 'memory_gb' => 4];
        UpgradeRules::assertUpgradeTarget($downgrade);
    }, 'CPU downgrade was accepted');
    expectFailure(function () use ($quote) {
        $downgrade = $quote;
        $downgrade['from'] = ['cores' => 1, 'memory_gb' => 4];
        $downgrade['to'] = ['cores' => 2, 'memory_gb' => 1];
        UpgradeRules::assertUpgradeTarget($downgrade);
    }, 'Memory downgrade was accepted');
    expectFailure(function () use ($plan, $fixed) {
        UpgradeRules::customerDueCents(4517, 32, 31, $plan, '30.00', $fixed);
    }, 'Invalid remaining days were accepted');

    check(UpgradeRules::assertQuoteOrigin(
        $quote,
        $plan,
        ['cores' => 1, 'memory_gb' => 1]
    ), 'Matching quote origin was rejected');
    expectFailure(function () use ($quote, $plan) {
        UpgradeRules::assertQuoteOrigin($quote, $plan, ['cores' => 2, 'memory_gb' => 2]);
    }, 'Mismatched quote origin was accepted');
    check(UpgradeRules::assertQuoteOrigin($quote, $plan, null),
        'Base-plan quote origin was rejected');
    foreach ([401, 403, 422] as $rejectedStatus) {
        check(UpgradeRules::submissionFailureRequiresReview($rejectedStatus),
            'Definitive upstream rejection was not routed to manual review');
    }
    foreach ([0, 408, 409, 425, 429, 500, 503] as $retryableStatus) {
        check(!UpgradeRules::submissionFailureRequiresReview($retryableStatus),
            'Ambiguous or retryable upstream failure was marked definitive');
    }
    check(
        strpos(UpgradeRules::adminFailureNotice('UPSTREAM_REJECTED_HTTP_403'), 'services:upgrade') !== false,
        'Admin failure notice does not explain the required upgrade scope'
    );

    $accepted = [
        'upgrade' => [
            'status' => 'pending',
            'charged_cents' => 4517,
            'price_after_cents' => 9700,
        ],
    ];
    check(UpgradeRules::acceptedResult($accepted, 4517, 9700)['state'] === 'processing',
        'Valid upstream acceptance was rejected');
    $review = $accepted;
    $review['upgrade']['status'] = 'review';
    check(UpgradeRules::acceptedResult($review, 4517, 9700)['state'] === 'manual_review',
        'Upstream review was not routed to manual review');
    $refunded = $accepted;
    $refunded['upgrade']['status'] = 'refunded';
    check(UpgradeRules::acceptedResult($refunded, 4517, 9700)['state'] === 'failed_confirmed',
        'Refunded upgrade was not marked failed');
    $changedCharge = $accepted;
    $changedCharge['upgrade']['charged_cents'] = 4518;
    check(UpgradeRules::acceptedResult($changedCharge, 4517, 9700)['state'] === 'manual_review',
        'Changed upstream charge was not routed to manual review');
    $changedRenewal = $accepted;
    $changedRenewal['upgrade']['price_after_cents'] = 9701;
    check(UpgradeRules::acceptedResult($changedRenewal, 4517, 9700)['state'] === 'manual_review',
        'Changed renewal price was not routed to manual review');

    echo "LandCloud upgrade tests passed\n";
}
