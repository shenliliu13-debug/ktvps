<?php
namespace server\landcloud\logic;

use think\facade\Db;

/**
 * Shows positive LandCloud inventory through IDCsmart's native badge while
 * leaving zero stock purchasable.
 *
 * This adapts the already-built product list instead of rewriting the shared
 * SQL field. Other server modules can therefore keep their own inventory hooks
 * without nesting SQL CASE expressions.
 */
final class ProductListStockDisplay
{
    public static function apply(array &$params)
    {
        if (empty($params['clientarea'])) {
            return;
        }
        if (!isset($params['products']) || !is_array($params['products'])) {
            return;
        }
        $productIds = [];
        foreach ($params['products'] as $product) {
            if (is_array($product) && (int)($product['id'] ?? 0) > 0) {
                $productIds[] = (int)$product['id'];
            }
        }
        if (!$productIds) {
            return;
        }
        try {
            $mappedIds = Db::name('module_landcloud_product')
                ->whereIn('product_id', array_values(array_unique($productIds)))
                ->column('product_id');
            self::applyProducts($params['products'], $mappedIds);
        } catch (\Throwable $e) {
            // A product display aid must never break the native product list.
        }
    }

    public static function applyProducts(array &$products, array $mappedIds)
    {
        $mapped = [];
        foreach ($mappedIds as $productId) {
            $productId = (int)$productId;
            if ($productId > 0) {
                $mapped[$productId] = true;
            }
        }
        if (!$mapped) {
            return;
        }
        foreach ($products as &$product) {
            if (!is_array($product)) {
                continue;
            }
            $productId = (int)($product['id'] ?? 0);
            if (!isset($mapped[$productId])) {
                continue;
            }
            $product['stock_control'] = (int)($product['qty'] ?? 0) > 0 ? 1 : 0;
        }
        unset($product);
    }
}
