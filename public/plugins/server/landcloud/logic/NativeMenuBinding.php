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

        $menu = Db::name('menu')
            ->where('type', 'home')
            ->where('menu_type', 'module')
            ->where('module', self::MODULE)
            ->where('is_show', 1)
            ->order('id', 'asc')
            ->find();

        if (!$menu) {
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
                'product_id' => json_encode([$productId]),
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
            return true;
        }

        $productIds = json_decode((string)$menu['product_id'], true);
        if (!is_array($productIds)) {
            $productIds = [];
        }
        $productIds = array_values(array_unique(array_map('intval', $productIds)));
        if (in_array($productId, $productIds, true)) {
            return false;
        }
        $productIds[] = $productId;
        Db::name('menu')->where('id', (int)$menu['id'])->update([
            'product_id' => json_encode($productIds),
        ]);
        return true;
    }

    public static function attachMany(array $productIds)
    {
        $changed = false;
        foreach ($productIds as $productId) {
            $changed = self::attach((int)$productId) || $changed;
        }
        return $changed;
    }
}
