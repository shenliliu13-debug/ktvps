<?php
declare(strict_types=1);

namespace {
    use server\landcloud\logic\MenuBindingRules;
    use server\landcloud\logic\Version;

    require __DIR__ . '/../public/plugins/server/landcloud/logic/MenuBindingRules.php';
    require __DIR__ . '/../public/plugins/server/landcloud/logic/Version.php';

    function check($condition, $message)
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }

    $common = [
        'id' => 2439,
        'name' => '云服务器',
        'type' => 'home',
        'menu_type' => 'module',
        'module' => 'idcsmart_common',
        'is_show' => 1,
    ];
    check(
        MenuBindingRules::isEligibleMenu($common),
        'A visible common-product menu was rejected'
    );
    $combined = $common;
    $combined['module'] = 'mf_dcim,idcsmart_common';
    check(
        MenuBindingRules::isEligibleMenu($combined),
        'A compatible multi-module menu was rejected'
    );

    $dcim = $common;
    $dcim['module'] = 'mf_dcim';
    check(
        !MenuBindingRules::isEligibleMenu($dcim),
        'An incompatible DCIM menu was accepted'
    );

    $hidden = $common;
    $hidden['is_show'] = 0;
    check(
        !MenuBindingRules::isEligibleMenu($hidden),
        'A hidden menu was accepted for a new import'
    );
    check(
        MenuBindingRules::isEligibleMenu($hidden, false),
        'A persisted hidden menu was not accepted during repair'
    );

    $existing = '[5,110,111,"112",0,-1,110]';
    $merged = MenuBindingRules::mergeProductIds($existing, [112, 113, 0]);
    check(
        $merged === [5, 110, 111, 112, 113],
        'Menu product IDs were not merged and normalized'
    );
    $remaining = MenuBindingRules::withoutProductIds($existing, [110, 112]);
    check(
        $remaining === [5, 111],
        'Managed product IDs were not removed from another menu'
    );

    $index = file_get_contents(
        __DIR__ . '/../public/plugins/addon/landcloud_manager/template/admin/index.html'
    );
    check(
        strpos($index, 'manager.css?v=' . Version::CURRENT) !== false,
        'The admin stylesheet cache key is not tied to the current version'
    );
    check(
        strpos($index, 'manager.js?v=' . Version::CURRENT) !== false,
        'The admin script cache key is not tied to the current version'
    );

    echo "LandCloud menu binding tests passed\n";
}
