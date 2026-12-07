<?php
namespace server\landcloud\logic;

use think\facade\Db;

/**
 * Keeps imported products attached to IDCsmart's native mf_dcim client menu.
 *
 * Products are sold through idcsmart_common, while paid hosts use the KT
 * supplier server ID. The native DCIM list accepts either module, so it is the
 * correct customer entry for the imported product both before and after
 * fulfilment.
 */
final class NativeMenuBinding
{
    const MODULE = 'mf_dcim';

    public static function attach($productId)
    {
        $productId = (int)$productId;
        if ($productId < 1) {
            throw new \InvalidArgumentException('商品 ID 无效');
        }
        $product = Db::name('product')->where('id', $productId)->find();
        if (!$product || (int)$product['hidden'] === 1) {
            return false;
        }

        $menu = self::visibleMenu();
        if (!$menu) {
            self::createMenu([$productId]);
            return true;
        }

        return self::appendToMenu($menu, [$productId]) > 0;
    }

    public static function attachMany(array $productIds)
    {
        $productIds = self::normalizeProductIds($productIds);
        if (!$productIds) {
            return false;
        }

        $menu = self::visibleMenu();
        if (!$menu) {
            self::createMenu($productIds);
            return true;
        }

        return self::appendToMenu($menu, $productIds) > 0;
    }

    /**
     * Reattaches every valid imported product after the native navigation is
     * saved. This is a local database repair and never calls the supplier.
     */
    public static function repair()
    {
        $commonServerId = NativeProductFactory::commonServerId(false);
        if ($commonServerId < 1) {
            return 0;
        }

        $productIds = self::normalizeProductIds(
            Db::name('module_landcloud_product')->column('product_id')
        );
        if (!$productIds) {
            return 0;
        }

        $validProductIds = Db::name('product')
            ->whereIn('id', $productIds)
            ->where('type', 'server')
            ->where('rel_id', $commonServerId)
            ->where('hidden', 0)
            ->column('id');
        $validProductIds = self::normalizeProductIds($validProductIds);
        if (!$validProductIds) {
            return 0;
        }

        $menu = self::visibleMenu();
        if (!$menu) {
            return 0;
        }

        return self::appendToMenu($menu, $validProductIds);
    }

    private static function visibleMenu()
    {
        return Db::name('menu')
            ->where('type', 'home')
            ->where('menu_type', 'module')
            ->where('module', self::MODULE)
            ->where('is_show', 1)
            ->order('id', 'asc')
            ->find();
    }

    private static function appendToMenu(array $menu, array $productIds)
    {
        $requestedProductIds = self::normalizeProductIds($productIds);
        $existingProductIds = json_decode((string)$menu['product_id'], true);
        if (!is_array($existingProductIds)) {
            $existingProductIds = [];
        }
        $existingProductIds = self::normalizeProductIds($existingProductIds);
        $newProductIds = array_values(array_diff($requestedProductIds, $existingProductIds));
        if (!$newProductIds) {
            return 0;
        }
        $existingProductIds = array_merge($existingProductIds, $newProductIds);
        Db::name('menu')->where('id', (int)$menu['id'])->update([
            'product_id' => json_encode($existingProductIds),
        ]);
        return count($newProductIds);
    }

    private static function createMenu(array $productIds)
    {
        Db::name('menu')->insert([
            'type' => 'home',
            'menu_type' => 'module',
            'name' => '云服务器',
            'language' => '[]',
            'url' => '',
            'icon' => 'icon-a-6',
            'nav_id' => 0,
            'parent_id' => 0,
            'module' => self::MODULE,
            'product_id' => json_encode(self::normalizeProductIds($productIds)),
            'order' => ((int)Db::name('menu')->where('type', 'home')->max('order')) + 1,
            'create_time' => time(),
            'second_reminder' => 0,
            'res_module' => '[]',
            'show_quick_order' => 0,
            'quick_order_url' => '',
            'is_cross_module' => 0,
            'is_show' => 1,
            'select_field' => '',
        ]);
    }

    private static function normalizeProductIds(array $productIds)
    {
        $productIds = array_map('intval', $productIds);
        $productIds = array_filter($productIds, function ($productId) {
            return $productId > 0;
        });
        return array_values(array_unique($productIds));
    }
}
