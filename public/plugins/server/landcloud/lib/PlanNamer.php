<?php
namespace server\landcloud\lib;

class PlanNamer
{
    public static function defaultName(array $plan)
    {
        $location = self::clientText($plan['location'] ?? '');
        $specs = implode(' ', array_filter([
            self::clientText($plan['cpu'] ?? ''),
            self::clientText($plan['memory'] ?? ''),
            self::clientText($plan['disk'] ?? ''),
        ], function ($value) {
            return $value !== '';
        }));
        $name = trim(($location !== '' ? $location . ' · ' : '') . $specs);
        if ($name === '' || preg_match('/land\s*cloud|https?:|www\./i', $name)) {
            $name = '服务器套餐';
        }
        return self::limit($name, 120);
    }

    public static function validateClientName($name)
    {
        $name = trim(preg_replace('/[\x00-\x1f\x7f]/u', ' ', (string)$name));
        if ($name === '') {
            throw new \InvalidArgumentException('请填写本站商品名');
        }
        if (function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') > 120 : strlen($name) > 120) {
            throw new \InvalidArgumentException('本站商品名不能超过 120 个字符');
        }
        if (preg_match('/land\s*cloud|landcloud|https?:|www\./i', $name)) {
            throw new \InvalidArgumentException('本站商品名不能包含上游品牌、域名或网址');
        }
        return $name;
    }

    public static function salePrice($value)
    {
        $raw = trim((string)$value);
        if (!preg_match('/^(0|[1-9][0-9]{0,5})(\.[0-9]{1,2})?$/D', $raw)) {
            throw new \InvalidArgumentException('销售价需填写大于 0 且最多两位小数的金额');
        }
        $number = (float)$raw;
        if ($number <= 0 || $number > 999999.99) {
            throw new \InvalidArgumentException('销售价需在 0.01 到 999999.99 之间');
        }
        return number_format($number, 2, '.', '');
    }

    public static function cents($value)
    {
        $cents = (int)$value;
        return number_format($cents / 100, 2, '.', '');
    }

    public static function periodLabel(array $plan)
    {
        $days = (int)($plan['period_days'] ?? 0);
        $months = (int)($plan['billing_months'] ?? 0);
        if ($days > 0) {
            return $days . ' 天';
        }
        return $months > 0 ? $months . ' 个月' : '周期未知';
    }

    public static function cycle(array $plan)
    {
        $days = (int)($plan['period_days'] ?? 0);
        if ($days > 0) {
            return $days . ' 天';
        }
        $months = (int)($plan['billing_months'] ?? 0);
        if ($months > 0) {
            return $months . ' 个月';
        }
        throw new \DomainException('上游套餐没有可用计费周期');
    }

    public static function clientText($value)
    {
        $value = preg_replace('/\s*(\[[^\]]*\]|\([^)]*\))\s*/u', ' ', (string)$value);
        $value = preg_replace('/\s+/u', ' ', trim($value));
        return self::limit($value, 80);
    }

    private static function limit($value, $length)
    {
        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, $length, 'UTF-8');
        }
        return substr($value, 0, $length);
    }
}
