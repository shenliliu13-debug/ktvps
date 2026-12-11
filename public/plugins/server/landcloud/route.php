<?php
use think\facade\Route;

$origin = isset($_SERVER['HTTP_ORIGIN']) ? $_SERVER['HTTP_ORIGIN'] : '';

Route::group('console/v1', function () {
    Route::get('landcloud/vnc/:token', '\\server\\landcloud\\controller\\home\\CloudController@console');
})->allowCrossDomain([
    'Access-Control-Allow-Origin' => $origin,
    'Access-Control-Allow-Credentials' => 'true',
    'Access-Control-Max-Age' => 600,
])->middleware(\app\http\middleware\Check::class);

Route::group('console/v1', function () {
    $cloud = '\\server\\landcloud\\controller\\home\\CloudController@';
    Route::get('product/:id/landcloud/image', $cloud . 'image');
    Route::get('landcloud/:id', $cloud . 'detail');
    Route::get('landcloud/:id/part', $cloud . 'part');
    Route::get('landcloud/:id/status', $cloud . 'status');
    Route::get('landcloud/:id/remote_info', $cloud . 'remoteInfo');
    Route::get('landcloud/:id/image/check', $cloud . 'checkImage');
    Route::get('landcloud/:id/ip', $cloud . 'ipList');
    Route::get('landcloud/:id/chart', $cloud . 'chart');
    Route::get('landcloud/:id/flow', $cloud . 'flow');
    Route::get('landcloud/:id/log', $cloud . 'log');
    Route::get('landcloud/:id/renew/auto', $cloud . 'autoRenewStatus');
    Route::post('landcloud/:id/upgrade/quote', '\\server\\landcloud\\controller\\home\\UpgradeController@quote');
    Route::post('landcloud/:id/upgrade/order', '\\server\\landcloud\\controller\\home\\UpgradeController@order');

    Route::group('', function () use ($cloud) {
        Route::post('landcloud/:id/on', $cloud . 'on');
        Route::post('landcloud/:id/off', $cloud . 'off');
        Route::post('landcloud/:id/reboot', $cloud . 'reboot');
        Route::post('landcloud/:id/vnc', $cloud . 'vnc');
        Route::post('landcloud/:id/reset_password', $cloud . 'resetPassword');
        Route::post('landcloud/:id/reinstall', $cloud . 'reinstall');
        Route::put('landcloud/:id/renew/auto', $cloud . 'autoRenew');
        Route::put('landcloud/:id/cancellation', $cloud . 'cancellation');
    })->middleware(\app\http\middleware\CheckClientOperatePassword::class);
})->allowCrossDomain([
    'Access-Control-Allow-Origin' => $origin,
    'Access-Control-Allow-Credentials' => 'true',
    'Access-Control-Max-Age' => 600,
])
->middleware(\app\http\middleware\CheckHome::class)
->middleware(\app\http\middleware\ParamFilter::class)
->middleware(\server\mf_dcim\middleware\CheckAuthMiddleware::class)
->middleware(\app\http\middleware\RejectRepeatRequest::class);

Route::group(DIR_ADMIN . '/v1/landcloud', function () {
    $catalog = '\\server\\landcloud\\controller\\admin\\CatalogController@';
    $host = '\\server\\landcloud\\controller\\admin\\CloudController@';
    Route::post('initialize', $catalog . 'initializeSchema');
    Route::get('options', $catalog . 'options');
    Route::get('menus', $catalog . 'menus');
    Route::get('server/:server_id/groups', $catalog . 'groups');
    Route::get('server/:server_id/plans', $catalog . 'plans');
    Route::post('server/:server_id/import', $catalog . 'import');
    Route::get('overview', '\\server\\landcloud\\controller\\admin\\OverviewController@overview');
    Route::get('server/:server_id/probe', '\\server\\landcloud\\controller\\admin\\OverviewController@probe');
    Route::get('expiry/inventory', '\\server\\landcloud\\controller\\admin\\ExpiryController@inventory');
    Route::get('expiry/check/:host_id', '\\server\\landcloud\\controller\\admin\\ExpiryController@check');
    Route::get('stock-sync/status', '\\server\\landcloud\\controller\\admin\\StockSyncController@status');
    Route::post('stock-sync/run', '\\server\\landcloud\\controller\\admin\\StockSyncController@run');
    Route::get('version', '\\server\\landcloud\\controller\\admin\\UpdateController@version');
    Route::get('update/check', '\\server\\landcloud\\controller\\admin\\UpdateController@check');
    Route::post('update/apply', '\\server\\landcloud\\controller\\admin\\UpdateController@apply');
    Route::post('update/upload', '\\server\\landcloud\\controller\\admin\\UpdateController@upload');
    Route::get('host/:id/status', $host . 'status');
    Route::get('host/:id/remote_info', $host . 'remoteInfo');
    Route::group('host', function () use ($host) {
        Route::post(':id/on', $host . 'on');
        Route::post(':id/off', $host . 'off');
        Route::post(':id/reboot', $host . 'reboot');
        Route::post(':id/vnc', $host . 'vnc');
        Route::post(':id/reset_password', $host . 'resetPassword');
        Route::post(':id/reinstall', $host . 'reinstall');
    })->middleware(\app\http\middleware\CheckAdminOperatePassword::class, 'host_operate');
})->middleware(\app\http\middleware\CheckAdmin::class);
