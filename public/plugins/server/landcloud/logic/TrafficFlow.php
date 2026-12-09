<?php
namespace server\landcloud\logic;

/** Converts the upstream traffic summary into IDCsmart's native flow contract. */
final class TrafficFlow
{
    const BYTES_PER_GB = 1000000000;

    public static function fromSummary($traffic)
    {
        if (!is_array($traffic)
            || !array_key_exists('metered', $traffic)
            || !is_bool($traffic['metered'])
            || !isset($traffic['quota_gb'])
            || !is_int($traffic['quota_gb'])
            || $traffic['quota_gb'] < 0) {
            return self::unavailable();
        }
        if (!$traffic['metered']) {
            return [
                'total' => '不限',
                'used' => '0GB',
                'leave' => '不限',
                'reset_flow_date' => '--',
                'total_num' => 0,
                'used_num' => 0,
                'base_flow' => 0,
                'temp_flow' => 0,
                'metered' => false,
            ];
        }
        if (!isset($traffic['used_bytes']) || !is_int($traffic['used_bytes']) || $traffic['used_bytes'] < 0) {
            return self::unavailable();
        }
        $total = isset($traffic['quota_bytes']) && is_int($traffic['quota_bytes']) && $traffic['quota_bytes'] >= 0
            ? self::bytesToGb($traffic['quota_bytes'])
            : (float)$traffic['quota_gb'];
        $used = self::bytesToGb($traffic['used_bytes']);
        $leave = max(round($total - $used, 2), 0);
        return [
            'total' => self::formatGb($total),
            'used' => self::formatGb($used),
            'leave' => self::formatGb($leave),
            'reset_flow_date' => self::resetDate(
                $traffic['period_end'] ?? null,
                $traffic['period'] ?? null
            ),
            'total_num' => round($total, 2),
            'used_num' => round($used, 2),
            'base_flow' => $traffic['quota_gb'],
            'temp_flow' => 0,
            'metered' => true,
            'over_quota' => !empty($traffic['over_quota']),
            'limited' => !empty($traffic['limited']),
            'limit_mbps' => isset($traffic['limit_mbps']) && is_int($traffic['limit_mbps'])
                ? $traffic['limit_mbps'] : null,
        ];
    }

    public static function unavailable()
    {
        return [
            'total' => '--',
            'used' => '--',
            'leave' => '--',
            'reset_flow_date' => '--',
            'total_num' => 0,
            'used_num' => 0,
            'base_flow' => 0,
            'temp_flow' => 0,
            'metered' => null,
        ];
    }

    private static function bytesToGb($bytes)
    {
        return round(((float)$bytes) / self::BYTES_PER_GB, 2);
    }

    private static function formatGb($value)
    {
        $number = number_format((float)$value, 2, '.', '');
        $number = rtrim(rtrim($number, '0'), '.');
        return ($number === '' ? '0' : $number) . 'GB';
    }

    private static function resetDate($periodEnd, $period)
    {
        if (is_int($periodEnd) && $periodEnd > 0) {
            try {
                return (new \DateTimeImmutable('@' . $periodEnd))
                    ->setTimezone(new \DateTimeZone('Asia/Shanghai'))
                    ->format('Y-m-d');
            } catch (\Throwable $e) {
                return '--';
            }
        }
        if (is_string($period) && preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/D', $period, $match)) {
            return (new \DateTimeImmutable(
                $match[1] . '-' . $match[2] . '-01',
                new \DateTimeZone('Asia/Shanghai')
            ))->modify('+1 month')->format('Y-m-d');
        }
        return '--';
    }
}
