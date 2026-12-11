<?php
namespace server\landcloud\logic;

final class MenuBindingRules
{
    const MODULE = 'idcsmart_common';
    const DEFAULT_MENU_NAME = '云服务器';

    public static function normalizeProductIds($productIds)
    {
        if (!is_array($productIds) && !($productIds instanceof \Traversable)) {
            return [];
        }
        $normalized = [];
        foreach ($productIds as $productId) {
            $productId = (int)$productId;
            if ($productId > 0) {
                $normalized[$productId] = $productId;
            }
        }
        return array_values($normalized);
    }

    public static function decodeProductIds($value)
    {
        if (is_array($value)) {
            return self::normalizeProductIds($value);
        }
        $decoded = json_decode((string)$value, true);
        return is_array($decoded) ? self::normalizeProductIds($decoded) : [];
    }

    public static function isEligibleMenu(array $menu, $requireVisible = true)
    {
        $moduleValue = $menu['module'] ?? '';
        $modules = is_array($moduleValue)
            ? $moduleValue
            : (json_decode((string)$moduleValue, true) ?: explode(',', (string)$moduleValue));
        $modules = array_map('trim', $modules);
        if ((string)($menu['type'] ?? '') !== 'home'
            || (string)($menu['menu_type'] ?? '') !== 'module'
            || !in_array(self::MODULE, $modules, true)) {
            return false;
        }
        return !$requireVisible || (int)($menu['is_show'] ?? 0) === 1;
    }

    public static function mergeProductIds($existing, array $productIds)
    {
        return self::normalizeProductIds(array_merge(
            self::decodeProductIds($existing),
            self::normalizeProductIds($productIds)
        ));
    }

    public static function withoutProductIds($existing, array $productIds)
    {
        $remove = array_fill_keys(self::normalizeProductIds($productIds), true);
        return array_values(array_filter(
            self::decodeProductIds($existing),
            function ($productId) use ($remove) {
                return !isset($remove[(int)$productId]);
            }
        ));
    }
}
