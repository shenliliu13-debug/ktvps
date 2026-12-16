<?php
use server\landcloud\logic\PurchaseRuntime;
use server\landcloud\logic\RenewalRuntime;
use server\landcloud\logic\NativeMenuBinding;
use server\landcloud\logic\UpgradeRuntime;
use server\landcloud\logic\StockSync;
use server\landcloud\logic\ProductListStockDisplay;
use server\landcloud\logic\Version;
use server\landcloud\logic\ComputePresetConfig;
use server\landcloud\logic\PluginVersionSync;
use think\facade\Db;

// The bundled updater replaces files outside PluginModel. Repair historical
// registrations on the first request that loads this version of the module.
try {
    PluginVersionSync::repairIfNeeded();
} catch (\Throwable $e) {
    error_log('KT plugin database version self-heal deferred');
}

add_hook('after_host_create', function ($param) {
    PurchaseRuntime::created((int)($param['id'] ?? 0));
});
add_hook('after_order_create', function ($param) {
    $orderId = (int)($param['id'] ?? 0);
    PurchaseRuntime::nativeOrderCreated($orderId);
    UpgradeRuntime::orderCreated($orderId);
});
add_hook('order_paid', function ($param) {
    $orderId = (int)($param['id'] ?? 0);
    PurchaseRuntime::paid($orderId);
    RenewalRuntime::paid($orderId);
    UpgradeRuntime::paid($orderId);
});
add_hook('before_order_pay', function ($param) {
    $orderId = (int)($param['order_id'] ?? 0);
    return RenewalRuntime::beforePay($orderId)
        ?: PurchaseRuntime::beforePay($orderId)
        ?: UpgradeRuntime::beforePay($orderId);
});
add_hook('five_minute_cron', function ($param) {
    try {
        NativeMenuBinding::repair();
    } catch (\Throwable $e) {
        // Menu repair must not block purchase or renewal processing.
    }
    StockSync::cron();
    PurchaseRuntime::cron();
    RenewalRuntime::cron();
    UpgradeRuntime::cron();
});
add_hook('after_product_list', function ($param) {
    ProductListStockDisplay::apply($param);
});
add_hook('clientarea_index', function () {
    try {
        NativeMenuBinding::repair();
    } catch (\Throwable $e) {
        // A navigation repair failure must not block the customer area.
    }
});
add_hook('clientarea_view_append', function ($param) {
    if (($param['page_type'] ?? '') !== 'clientarea_index'
        || ($param['view_html'] ?? '') !== 'productdetail') {
        return [];
    }

    $hostId = (int)request()->param('id', 0);
    if ($hostId < 1) {
        return [];
    }

    if (!PurchaseRuntime::owns($hostId)) {
        return [];
    }
    $scripts = '<script src="/plugins/server/landcloud/template/clientarea/upgrade-adapter.js?v='
        . rawurlencode(Version::CURRENT) . '"></script>';
    $operationState = (string)Db::name('module_landcloud_operation')
        ->where('host_id', $hostId)
        ->value('state');
    if ($operationState !== 'failed_confirmed') {
        return ['body' => $scripts];
    }

    return [
        'body' => $scripts . '<div id="landcloud-native-status-bridge" data-host-id="' . $hostId
            . '" hidden></div><script src="/plugins/server/landcloud/template/clientarea/status-fix.js"></script>',
    ];
});
add_hook('cart_view_append', function ($param) {
    if (($param['page_type'] ?? '') !== 'cart'
        || ($param['view_html'] ?? '') !== 'goods') {
        return [];
    }

    $productId = (int)request()->param('id', 0);
    if ($productId < 1) {
        return [];
    }

    try {
        $mapping = Db::name('module_landcloud_product')
            ->where('product_id', $productId)
            ->field('product_id,plan_snapshot')
            ->find();
    } catch (\Throwable $e) {
        return [];
    }
    if (!$mapping) {
        return [];
    }

    $plan = json_decode((string)$mapping['plan_snapshot'], true);
    $presetMappings = is_array($plan) ? ComputePresetConfig::displayMappings($plan) : [];
    $presetPayload = json_encode(
        $presetMappings,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    );

    return [
        'body' => '<div id="product-compute-presets" data-mappings="'
            . htmlspecialchars((string)$presetPayload, ENT_QUOTES, 'UTF-8')
            . '" hidden></div><script src="/plugins/server/landcloud/template/cart/native-os-label.js?v='
            . rawurlencode(Version::CURRENT)
            . '"></script><script src="/plugins/server/landcloud/template/cart/compute-preset-sync.js?v='
            . rawurlencode(Version::CURRENT) . '"></script>',
    ];
});
