<?php
namespace server\landcloud\logic;

use server\landcloud\lib\PlanNamer;

/**
 * Maps an upstream plan to the native specifications created at import time.
 */
class ProductConfig
{
    const FIELDS = [
        'location' => '地区',
        'os' => '操作系统',
        'cpu' => 'CPU',
        'memory' => '内存',
        'disk' => '硬盘',
        'bandwidth' => '带宽',
        'traffic' => '流量',
        'cycle' => '计费周期',
    ];

    const EDITABLE_FIELDS = [
        'location',
        'cpu',
        'memory',
        'disk',
        'bandwidth',
        'traffic',
    ];

    const FIXED_FIELDS = [
        'os',
    ];

    public static function fromPlan(array $plan)
    {
        $traffic = '';
        foreach (['traffic', 'flow'] as $field) {
            if (isset($plan[$field]) && is_string($plan[$field]) && trim($plan[$field]) !== '') {
                $traffic = PlanNamer::clientText($plan[$field]);
                break;
            }
        }
        if ($traffic === '' && isset($plan['traffic_quota_gb']) && is_int($plan['traffic_quota_gb'])) {
            $traffic = $plan['traffic_quota_gb'] === 0
                ? '不限'
                : $plan['traffic_quota_gb'] . ' GB';
        }
        return [
            'location' => PlanNamer::clientText($plan['location'] ?? ''),
            'os' => PresetSystem::NAME,
            'cpu' => PlanNamer::clientText($plan['cpu'] ?? ''),
            'memory' => PlanNamer::clientText($plan['memory'] ?? ''),
            'disk' => PlanNamer::clientText($plan['disk'] ?? ''),
            'bandwidth' => PlanNamer::clientText($plan['bandwidth'] ?? ''),
            'traffic' => $traffic,
            'cycle' => PlanNamer::periodLabel($plan),
        ];
    }

    public static function summary(array $config)
    {
        $parts = [];
        foreach (self::FIELDS as $key => $label) {
            $value = trim((string)($config[$key] ?? ''));
            if ($value !== '') {
                $parts[] = $label . ' ' . $value;
            }
        }
        return implode(' ｜ ', $parts);
    }

}
