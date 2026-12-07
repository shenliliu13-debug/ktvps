<?php
namespace server\landcloud\logic;

/** Pure renewal decisions. Network and database code stays in RenewalService. */
class RenewalRules
{
    const EXPIRY_TOLERANCE = 60;
    const MAX_CALENDAR_MONTH_EXTRA = 86400;

    public static function classifyService(array $snapshot, array $service)
    {
        $serviceId = (string)($snapshot['upstream_service_id'] ?? '');
        if ($serviceId === '' || (string)($service['id'] ?? '') !== $serviceId) {
            return self::decision('manual_review', 'SERVICE_CONFLICT');
        }
        $planId = (string)($snapshot['plan_id'] ?? '');
        if ($planId !== '' && (string)($service['plan_id'] ?? '') !== $planId) {
            return self::decision('manual_review', 'SERVICE_PLAN_CHANGED');
        }
        $currency = strtoupper((string)($snapshot['currency'] ?? ''));
        if ($currency !== '' && strtoupper((string)($service['currency'] ?? '')) !== $currency) {
            return self::decision('manual_review', 'SERVICE_CURRENCY_CHANGED');
        }
        $periodDays = (int)($snapshot['period_days'] ?? 0);
        if ($periodDays > 0 && (int)($service['period_days'] ?? 0) > 0
            && (int)$service['period_days'] !== $periodDays) {
            return self::decision('manual_review', 'SERVICE_PERIOD_CHANGED');
        }
        $expiresAt = $service['expires_at'] ?? null;
        if (!is_int($expiresAt) || $expiresAt < 1) {
            return self::decision('processing', 'UPSTREAM_EXPIRY_PENDING');
        }
        $status = strtolower((string)($service['status'] ?? ''));
        if (in_array($status, ['failed', 'terminated'], true)) {
            return self::decision('failed_confirmed', 'UPSTREAM_SERVICE_' . strtoupper($status));
        }
        $before = (int)($snapshot['before_expiry'] ?? 0);
        $expected = (int)($snapshot['expected_expiry'] ?? 0);
        if ($expected < 1 || $expected <= $before) {
            return self::decision('manual_review', 'LOCAL_EXPIRY_INVALID');
        }
        if ($expiresAt >= $expected
            && $expiresAt - $expected <= self::MAX_CALENDAR_MONTH_EXTRA) {
            if ($status === 'active') {
                return self::decision('delivered', 'UPSTREAM_RENEWED', $expiresAt);
            }
            return self::decision('processing', 'UPSTREAM_REACTIVATION_PENDING');
        }
        if (abs($expiresAt - $expected) <= self::EXPIRY_TOLERANCE) {
            if ($status === 'active') {
                return self::decision('delivered', 'UPSTREAM_RENEWED', $expiresAt);
            }
            return self::decision('processing', 'UPSTREAM_REACTIVATION_PENDING');
        }
        if (abs($expiresAt - $before) <= self::EXPIRY_TOLERANCE) {
            return self::decision('processing', 'UPSTREAM_EXPIRY_UNCHANGED');
        }
        return self::decision('manual_review', 'UPSTREAM_EXPIRY_CHANGED');
    }

    public static function preflight(array $snapshot, array $service)
    {
        $classification = self::classifyService($snapshot, $service);
        if ($classification['state'] !== 'processing'
            || $classification['code'] !== 'UPSTREAM_EXPIRY_UNCHANGED') {
            return $classification;
        }
        $status = strtolower((string)($service['status'] ?? ''));
        if (in_array($status, ['active', 'grace'], true)) {
            return self::decision('submit', 'UPSTREAM_READY');
        }
        if (in_array($status, ['delivery', 'operating'], true)) {
            return self::decision('processing', 'UPSTREAM_OPERATION_PENDING');
        }
        return self::decision('manual_review', 'UPSTREAM_STATUS_UNSUPPORTED');
    }

    public static function confirmedRejection(\Throwable $exception)
    {
        if ($exception->getCode() === 409) {
            return false;
        }
        return in_array((int)$exception->getCode(), [400, 401, 403, 404, 405, 410, 415, 422, 429], true);
    }

    private static function decision($state, $code, $confirmedExpiry = 0)
    {
        return [
            'state' => $state,
            'code' => $code,
            'confirmed_expiry' => (int)$confirmedExpiry,
        ];
    }
}
