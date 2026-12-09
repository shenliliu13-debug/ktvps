<?php
namespace server\landcloud\logic;

/**
 * Pure pricing and validation rules for native compute upgrades.
 *
 * Upstream charges a prorated amount for the current billing period. Fixed
 * markups are prorated in the same way so an upgrade does not repeat the full
 * period markup. Percentage markups apply directly to the prorated amount.
 */
final class UpgradeRules
{
    public static function submissionFailureRequiresReview($httpStatus)
    {
        $httpStatus = (int)$httpStatus;
        if ($httpStatus < 400 || $httpStatus > 499) {
            return false;
        }
        // These responses do not prove that the mutation was rejected or that
        // no charge occurred, so the worker must keep the original request key.
        return !in_array($httpStatus, [408, 409, 425, 429], true);
    }

    public static function adminFailureNotice($code)
    {
        $code = (string)$code;
        if ($code === 'UPSTREAM_REJECTED_HTTP_403') {
            return '接口权限不足：请为供应商 API Key 开通 services:upgrade 后安全重试';
        }
        if ($code === 'UPSTREAM_REJECTED_HTTP_401') {
            return '供应商 API Key 无效或已过期，请更新密钥后安全重试';
        }
        if ($code === 'UPSTREAM_REJECTED_HTTP_422') {
            return '供应商拒绝本次升级，请核对余额、服务状态和升级配置';
        }
        return '请核对实例实际配置和付款记录后再处理';
    }

    /**
     * Historical purchase snapshots predate v1.4 upgrade metadata. Use the
     * current product mapping only for upgrade capability and preset pricing,
     * while retaining the instance's original plan and configuration snapshot.
     */
    public static function mergePlanUpgradeCapabilities(array $purchasePlan, array $catalogPlan)
    {
        if ((string)($purchasePlan['id'] ?? '') === ''
            || (string)($purchasePlan['id'] ?? '') !== (string)($catalogPlan['id'] ?? '')) {
            return $purchasePlan;
        }
        $purchasePlan['compute_upgrade_enabled'] = !empty($catalogPlan['compute_upgrade_enabled']);
        $purchasePlan['compute_presets'] = is_array($catalogPlan['compute_presets'] ?? null)
            ? $catalogPlan['compute_presets'] : [];
        return $purchasePlan;
    }

    public static function customerDueCents(
        $upstreamDueCents,
        $remainingDays,
        $totalDays,
        array $plan,
        $salePrice,
        array $pricing = []
    ) {
        $upstreamDueCents = (int)$upstreamDueCents;
        $remainingDays = (int)$remainingDays;
        $totalDays = (int)$totalDays;
        if ($upstreamDueCents < 0 || $remainingDays < 0 || $totalDays < 1
            || $remainingDays > $totalDays) {
            throw new \DomainException('升级计费天数或金额异常');
        }

        $pricing = $pricing ?: ComputePresetConfig::pricingFromPlan($plan);
        $pricing = ComputePresetConfig::normalizePricing($plan, $salePrice, $pricing);
        $value = (float)$pricing['value'];
        if ($pricing['mode'] === 'percent') {
            $customer = (int)round($upstreamDueCents * (1 + $value / 100));
        } else {
            $fixedMarkupCents = (int)round($value * 100 * $remainingDays / $totalDays);
            $customer = $upstreamDueCents + $fixedMarkupCents;
        }
        if ($customer < 0 || $customer > 99999999) {
            throw new \DomainException('升级本站价格超出范围');
        }
        return $customer;
    }

    public static function customerRenewalCents(
        $upstreamRenewalCents,
        array $plan,
        $salePrice,
        array $pricing = []
    ) {
        $upstreamRenewalCents = (int)$upstreamRenewalCents;
        if ($upstreamRenewalCents < 0) {
            throw new \DomainException('升级后续费价格异常');
        }
        $amount = ComputePresetConfig::priceAmount(
            $upstreamRenewalCents,
            $plan,
            $salePrice,
            $pricing
        );
        return (int)round((float)$amount * 100);
    }

    public static function amount($cents)
    {
        $cents = (int)$cents;
        if ($cents < 0 || $cents > 99999999) {
            throw new \DomainException('升级金额超出范围');
        }
        return number_format($cents / 100, 2, '.', '');
    }

    public static function renewalAmount($cents)
    {
        $cents = (int)$cents;
        if ($cents < 0 || $cents > 99999999) {
            throw new \DomainException('升级后续费金额超出范围');
        }
        return number_format($cents / 100, 4, '.', '');
    }

    public static function fingerprint(array $quote)
    {
        $canonical = [
            'service_id' => (string)($quote['service_id'] ?? ''),
            'from_cores' => (int)($quote['from']['cores'] ?? 0),
            'from_memory_gb' => (int)($quote['from']['memory_gb'] ?? 0),
            'to_cores' => (int)($quote['to']['cores'] ?? 0),
            'to_memory_gb' => (int)($quote['to']['memory_gb'] ?? 0),
            'monthly_delta_cents' => (int)($quote['monthly_delta_cents'] ?? -1),
            'period_delta_cents' => (int)($quote['period_delta_cents'] ?? -1),
            'remaining_days' => (int)($quote['remaining_days'] ?? -1),
            'total_days' => (int)($quote['total_days'] ?? -1),
            'due_cents' => (int)($quote['due_cents'] ?? -1),
            'renewal_price_after_cents' => (int)($quote['renewal_price_after_cents'] ?? -1),
            'requires_force_stop' => !empty($quote['requires_force_stop']),
        ];
        return hash(
            'sha256',
            json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );
    }

    public static function sameQuote(array $frozen, array $fresh)
    {
        return self::fingerprint($frozen) === self::fingerprint($fresh);
    }

    public static function assertUpgradeTarget(array $quote)
    {
        $fromCores = (int)($quote['from']['cores'] ?? 0);
        $fromMemory = (int)($quote['from']['memory_gb'] ?? 0);
        $toCores = (int)($quote['to']['cores'] ?? 0);
        $toMemory = (int)($quote['to']['memory_gb'] ?? 0);
        if ($fromCores < 1 || $fromMemory < 1 || $toCores < 1 || $toMemory < 1
            || ($toCores < $fromCores)
            || ($toMemory < $fromMemory)
            || ($toCores === $fromCores && $toMemory === $fromMemory)) {
            throw new \DomainException('仅支持提升 CPU 或内存配置');
        }
        return true;
    }

    /**
     * Ensure the upstream quote starts from the configuration stored locally.
     * This prevents an upgrade against a manually changed or mismatched service.
     */
    public static function assertQuoteOrigin(array $quote, array $plan, array $currentPreset = null)
    {
        $fromCores = (int)($quote['from']['cores'] ?? 0);
        $fromMemory = (int)($quote['from']['memory_gb'] ?? 0);
        if ($currentPreset !== null) {
            $expectedCores = (int)($currentPreset['cores'] ?? 0);
            $expectedMemory = (int)($currentPreset['memory_gb'] ?? 0);
        } else {
            $expectedCores = self::leadingPositiveInteger($plan['cpu'] ?? null);
            $expectedMemory = self::leadingPositiveInteger($plan['memory'] ?? null);
        }
        if ($expectedCores < 1 || $expectedMemory < 1
            || $fromCores !== $expectedCores
            || $fromMemory !== $expectedMemory) {
            throw new \DomainException('当前配置与升级报价不一致');
        }
        return true;
    }

    /**
     * Interpret the normalized upstream acceptance response without making a
     * second financial write. Unknown or changed amounts require manual review.
     */
    public static function acceptedResult(
        array $accepted,
        $expectedDueCents,
        $expectedRenewalCents
    ) {
        $status = (string)($accepted['upgrade']['status'] ?? '');
        if ($status === 'refunded') {
            return ['state' => 'failed_confirmed', 'code' => 'UPSTREAM_UPGRADE_REFUNDED'];
        }
        if ($status === 'review') {
            return ['state' => 'manual_review', 'code' => 'UPSTREAM_UPGRADE_REVIEW'];
        }
        if (!in_array($status, ['pending', 'completed'], true)) {
            throw new \DomainException('升级受理状态异常');
        }
        if ((int)($accepted['upgrade']['charged_cents'] ?? -1) !== (int)$expectedDueCents) {
            return ['state' => 'manual_review', 'code' => 'UPSTREAM_CHARGE_MISMATCH'];
        }
        if ((int)($accepted['upgrade']['price_after_cents'] ?? -1) !== (int)$expectedRenewalCents) {
            return ['state' => 'manual_review', 'code' => 'UPSTREAM_RENEWAL_MISMATCH'];
        }
        return [
            'state' => 'processing',
            'code' => $status === 'completed'
                ? 'UPSTREAM_ACCEPTED_COMPLETED' : 'UPSTREAM_ACCEPTED',
        ];
    }

    private static function leadingPositiveInteger($value)
    {
        if (!is_string($value)
            || !preg_match('/(\d+)/', $value, $matches)
            || (int)$matches[1] < 1) {
            return 0;
        }
        return (int)$matches[1];
    }
}
