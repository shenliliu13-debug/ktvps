<?php
namespace server\landcloud\logic;

/** Pure inventory rules shared by stock synchronization and regression tests. */
final class StockSyncRules
{
    public const INTERVAL_SECONDS = 900;
    public const STALE_SECONDS = 1800;

    /**
     * Return the verified quantity for a mapped plan.
     *
     * Null deliberately means "unknown": callers must retain the previous
     * quantity instead of treating a missing or unverified plan as zero stock.
     */
    public static function verifiedQuantity(array $plansById, $planId)
    {
        $planId = is_scalar($planId) ? trim((string)$planId) : '';
        if ($planId === '' || !array_key_exists($planId, $plansById)) {
            return null;
        }
        $plan = $plansById[$planId];
        if (!is_array($plan)
            || !array_key_exists('available', $plan)
            || !array_key_exists('availability_unverified', $plan)
            || !is_int($plan['available'])
            || $plan['available'] < 0
            || !is_bool($plan['availability_unverified'])) {
            throw new \DomainException('套餐库存字段格式异常');
        }
        if ($plan['availability_unverified']) {
            return null;
        }
        return (int)$plan['available'];
    }

    public static function indexPlans(array $plans)
    {
        $indexed = [];
        foreach ($plans as $plan) {
            if (!is_array($plan)
                || !isset($plan['id'])
                || !is_string($plan['id'])
                || $plan['id'] === '') {
                throw new \DomainException('套餐列表缺少有效套餐 ID');
            }
            if (isset($indexed[$plan['id']])) {
                throw new \DomainException('套餐列表存在重复套餐');
            }
            $indexed[$plan['id']] = $plan;
        }
        return $indexed;
    }

    public static function automaticRunDue($lastStartedAt, $now = null, $interval = self::INTERVAL_SECONDS)
    {
        $now = $now === null ? time() : (int)$now;
        $lastStartedAt = (int)$lastStartedAt;
        return $lastStartedAt < 1 || $now - $lastStartedAt >= max(1, (int)$interval);
    }

    public static function runningIsStale($lastStartedAt, $now = null, $staleAfter = self::STALE_SECONDS)
    {
        $now = $now === null ? time() : (int)$now;
        $lastStartedAt = (int)$lastStartedAt;
        return $lastStartedAt > 0 && $now - $lastStartedAt >= max(1, (int)$staleAfter);
    }
}
