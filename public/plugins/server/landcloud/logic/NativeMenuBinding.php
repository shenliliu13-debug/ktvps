<?php
namespace server\landcloud\logic;

use think\facade\Db;

/**
 * Binds imported products to a native idcsmart_common customer menu.
 *
 * The IDCsmart navigation editor filters products by the selected menu's
 * module. Imported KT products therefore must never be attached to mf_dcim.
 */
final class NativeMenuBinding
{
    const MODULE = MenuBindingRules::MODULE;

    public static function attach($productId)
    {
        return self::assignMany([$productId], 0);
    }

    public static function attachMany(array $productIds)
    {
        return self::assignMany($productIds, 0);
    }

    public static function assignMany(array $productIds, $menuId)
    {
        Schema::installProductMenuTable();
        $productIds = MenuBindingRules::normalizeProductIds($productIds);
        if (!$productIds) {
            throw new \InvalidArgumentException('请选择要关联的商品');
        }

        $validProductIds = self::validProductIds($productIds);
        if (count($validProductIds) !== count($productIds)) {
            throw new \DomainException('部分商品已删除、隐藏或不再是通用原生商品');
        }

        $menu = self::resolveMenu($menuId);
        $changed = self::appendToMenu($menu, $validProductIds);
        self::saveMappings($validProductIds, (int)$menu['id']);
        $changed += self::detachFromOtherMenus((int)$menu['id'], $validProductIds);

        return [
            'menu' => self::menuPayload($menu),
            'product_ids' => $validProductIds,
            'changed' => $changed,
        ];
    }

    public static function availableMenus()
    {
        $menus = Db::name('menu')
            ->alias('m')
            ->leftJoin('menu p', 'p.id=m.parent_id')
            ->where('m.type', 'home')
            ->where('m.menu_type', 'module')
            ->where('m.is_show', 1)
            ->field('m.id,m.name,m.type,m.menu_type,m.module,m.is_show,m.parent_id,m.product_id,p.name parent_name')
            ->order('m.parent_id', 'asc')
            ->order('m.order', 'asc')
            ->select()
            ->toArray();
        $menus = array_values(array_filter($menus, function ($menu) {
            return MenuBindingRules::isEligibleMenu($menu, true);
        }));
        return array_map(function ($menu) {
            $payload = self::menuPayload($menu);
            $payload['product_count'] = count(MenuBindingRules::decodeProductIds($menu['product_id'] ?? ''));
            return $payload;
        }, $menus);
    }

    /**
     * Restores every managed product to its persisted native menu after the
     * navigation editor saves or removes a menu. Supplier APIs are never used.
     */
    public static function repair()
    {
        Schema::installProductMenuTable();
        $productIds = MenuBindingRules::normalizeProductIds(
            Db::name('module_landcloud_product')->column('product_id')
        );
        $validProductIds = self::validProductIds($productIds);
        if (!$validProductIds) {
            return 0;
        }

        $groups = [];
        $defaultMenu = null;
        foreach ($validProductIds as $productId) {
            $mapping = Db::name('module_landcloud_product_menu')
                ->where('product_id', (int)$productId)
                ->find();
            $menu = $mapping
                ? Db::name('menu')->where('id', (int)$mapping['menu_id'])->find()
                : null;
            if (!$menu || !MenuBindingRules::isEligibleMenu($menu, false)) {
                if ($defaultMenu === null) {
                    $defaultMenu = self::resolveMenu(0);
                }
                $menu = $defaultMenu;
                self::saveMappings([(int)$productId], (int)$menu['id']);
            }
            $menuId = (int)$menu['id'];
            if (!isset($groups[$menuId])) {
                $groups[$menuId] = [
                    'menu' => $menu,
                    'product_ids' => [],
                ];
            }
            $groups[$menuId]['product_ids'][] = (int)$productId;
        }

        $changed = 0;
        foreach ($groups as $group) {
            $changed += self::appendToMenu($group['menu'], $group['product_ids']);
            $changed += self::detachFromOtherMenus(
                (int)$group['menu']['id'],
                $group['product_ids']
            );
        }
        return $changed;
    }

    private static function resolveMenu($menuId)
    {
        $menuId = (int)$menuId;
        if ($menuId > 0) {
            $menu = Db::name('menu')->where('id', $menuId)->find();
            if (!$menu || !MenuBindingRules::isEligibleMenu($menu, true)) {
                throw new \InvalidArgumentException('请选择可用的会员中心菜单');
            }
            return $menu;
        }

        $menus = Db::name('menu')
            ->where('type', 'home')
            ->where('menu_type', 'module')
            ->where('name', MenuBindingRules::DEFAULT_MENU_NAME)
            ->order('id', 'asc')
            ->select()
            ->toArray();
        foreach ($menus as $menu) {
            if (MenuBindingRules::isEligibleMenu($menu, false)) {
                return $menu;
            }
        }
        return self::createDefaultMenu();
    }

    private static function createDefaultMenu()
    {
        $id = Db::name('menu')->insertGetId([
            'type' => 'home',
            'menu_type' => 'module',
            'name' => MenuBindingRules::DEFAULT_MENU_NAME,
            'language' => '[]',
            'url' => '',
            'icon' => 'icon-a-6',
            'nav_id' => 0,
            'parent_id' => 0,
            'module' => self::MODULE,
            'product_id' => '[]',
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
        $menu = Db::name('menu')->where('id', (int)$id)->find();
        if (!$menu) {
            throw new \RuntimeException('创建会员中心菜单失败');
        }
        return $menu;
    }

    private static function appendToMenu(array $menu, array $productIds)
    {
        $existing = MenuBindingRules::decodeProductIds($menu['product_id'] ?? '');
        $merged = MenuBindingRules::mergeProductIds($existing, $productIds);
        if ($merged === $existing) {
            return 0;
        }
        Db::name('menu')->where('id', (int)$menu['id'])->update([
            'product_id' => json_encode($merged),
        ]);
        return count(array_diff($merged, $existing));
    }

    private static function detachFromOtherMenus($targetMenuId, array $productIds)
    {
        $menus = Db::name('menu')
            ->where('type', 'home')
            ->where('menu_type', 'module')
            ->select()
            ->toArray();
        $changed = 0;
        foreach ($menus as $menu) {
            if ((int)$menu['id'] === (int)$targetMenuId) {
                continue;
            }
            $existing = MenuBindingRules::decodeProductIds($menu['product_id'] ?? '');
            $remaining = MenuBindingRules::withoutProductIds($existing, $productIds);
            if ($remaining === $existing) {
                continue;
            }
            Db::name('menu')->where('id', (int)$menu['id'])->update([
                'product_id' => json_encode($remaining),
            ]);
            $changed += count($existing) - count($remaining);
        }
        return $changed;
    }

    private static function saveMappings(array $productIds, $menuId)
    {
        $now = time();
        foreach ($productIds as $productId) {
            $mapping = Db::name('module_landcloud_product_menu')
                ->where('product_id', (int)$productId)
                ->find();
            if ($mapping) {
                if ((int)$mapping['menu_id'] !== (int)$menuId) {
                    Db::name('module_landcloud_product_menu')
                        ->where('product_id', (int)$productId)
                        ->update([
                            'menu_id' => (int)$menuId,
                            'updated_at' => $now,
                        ]);
                }
                continue;
            }
            Db::name('module_landcloud_product_menu')->insert([
                'product_id' => (int)$productId,
                'menu_id' => (int)$menuId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    private static function validProductIds(array $productIds)
    {
        $productIds = MenuBindingRules::normalizeProductIds($productIds);
        if (!$productIds) {
            return [];
        }
        $commonServerId = NativeProductFactory::commonServerId(false);
        if ($commonServerId < 1) {
            return [];
        }
        return MenuBindingRules::normalizeProductIds(
            Db::name('product')
                ->whereIn('id', $productIds)
                ->where('type', 'server')
                ->where('rel_id', $commonServerId)
                ->where('hidden', 0)
                ->column('id')
        );
    }

    private static function menuPayload(array $menu)
    {
        return [
            'id' => (int)$menu['id'],
            'name' => (string)$menu['name'],
            'parent_id' => (int)($menu['parent_id'] ?? 0),
            'parent_name' => (string)($menu['parent_name'] ?? ''),
        ];
    }
}
