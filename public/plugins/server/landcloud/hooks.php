<?php
use server\landcloud\logic\PurchaseRuntime;
use server\landcloud\logic\RenewalRuntime;
use server\landcloud\logic\NativeMenuBinding;
use server\landcloud\logic\Version;
use think\facade\Db;

add_hook('after_host_create', function ($param) {
    PurchaseRuntime::created((int)($param['id'] ?? 0));
});
add_hook('after_order_create', function ($param) {
    PurchaseRuntime::nativeOrderCreated((int)($param['id'] ?? 0));
});
add_hook('order_paid', function ($param) {
    $orderId = (int)($param['id'] ?? 0);
    PurchaseRuntime::paid($orderId);
    RenewalRuntime::paid($orderId);
});
add_hook('before_order_pay', function ($param) {
    $orderId = (int)($param['order_id'] ?? 0);
    return RenewalRuntime::beforePay($orderId) ?: PurchaseRuntime::beforePay($orderId);
});
add_hook('five_minute_cron', function ($param) {
    try {
        NativeMenuBinding::repair();
    } catch (\Throwable $e) {
        // Menu repair must not block purchase or renewal processing.
    }
    PurchaseRuntime::cron();
    RenewalRuntime::cron();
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
    $clientId = (int)($param['client_id'] ?? 0);
    if ($hostId < 1 || $clientId < 1) {
        return [];
    }

    try {
        $delivery = PurchaseRuntime::customer($hostId, $clientId);
    } catch (\Throwable $e) {
        return [];
    }
    if (($delivery['state'] ?? '') !== 'failed_confirmed') {
        return [];
    }

    return [
        'body' => '<div id="landcloud-native-status-bridge" data-host-id="' . $hostId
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
        $isLandcloudProduct = (bool)Db::name('module_landcloud_product')
            ->where('product_id', $productId)
            ->value('product_id');
    } catch (\Throwable $e) {
        return [];
    }
    if (!$isLandcloudProduct) {
        return [];
    }

    return [
        'body' => '<script src="/plugins/server/landcloud/template/cart/native-os-label.js?v='
            . rawurlencode(Version::CURRENT) . '"></script>',
    ];
});
