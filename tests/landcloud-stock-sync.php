<?php
declare(strict_types=1);

namespace {
    use server\landcloud\logic\ProductListStockDisplay;
    use server\landcloud\logic\StockSyncRules;

    require __DIR__ . '/../public/plugins/server/landcloud/logic/StockSyncRules.php';
    require __DIR__ . '/../public/plugins/server/landcloud/logic/ProductListStockDisplay.php';

    function check($condition, $message)
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }

    function expectFailure(callable $callback, $message)
    {
        try {
            $callback();
        } catch (\DomainException $exception) {
            return;
        }
        throw new \RuntimeException($message);
    }

    $plans = StockSyncRules::indexPlans([
        ['id' => 'zero', 'available' => 0, 'availability_unverified' => false],
        ['id' => 'five', 'available' => 5, 'availability_unverified' => false],
        ['id' => 'unknown', 'available' => 9, 'availability_unverified' => true],
        ['id' => 'invalid', 'available' => '9', 'availability_unverified' => false],
    ]);
    check(StockSyncRules::verifiedQuantity($plans, 'zero') === 0,
        'Verified zero inventory was not preserved as zero');
    check(StockSyncRules::verifiedQuantity($plans, 'five') === 5,
        'Verified inventory was not returned');
    check(StockSyncRules::verifiedQuantity($plans, 'unknown') === null,
        'Unverified inventory must retain the previous quantity');
    check(StockSyncRules::verifiedQuantity($plans, 'missing') === null,
        'Missing plans must retain the previous quantity');
    expectFailure(function () use ($plans) {
        StockSyncRules::verifiedQuantity($plans, 'invalid');
    }, 'A missing quantity was accepted');

    check(StockSyncRules::automaticRunDue(0, 1000), 'First scheduled run was skipped');
    check(!StockSyncRules::automaticRunDue(1000, 1899), 'Scheduled sync ignored the 15 minute interval');
    check(StockSyncRules::automaticRunDue(1000, 1900), 'Scheduled sync did not resume after 15 minutes');
    check(!StockSyncRules::runningIsStale(1000, 2799), 'A fresh running task was treated as stale');
    check(StockSyncRules::runningIsStale(1000, 2800), 'A stale running task was not detected');

    $products = [
        ['id' => 71, 'module' => 'idcsmart_common', 'qty' => 5, 'stock_control' => 0],
        ['id' => 72, 'module' => 'idcsmart_common', 'qty' => 0, 'stock_control' => 0],
        ['id' => 90, 'module' => 'ipipd', 'qty' => 5, 'stock_control' => 1],
    ];
    ProductListStockDisplay::applyProducts($products, [71, 72]);
    check($products[0]['stock_control'] === 1,
        'Positive LandCloud inventory was not shown');
    check($products[1]['stock_control'] === 0,
        'Zero LandCloud inventory was not left unrestricted');
    check($products[2]['stock_control'] === 1,
        'Another module inventory was unexpectedly changed');
    $compatible = $products;
    ProductListStockDisplay::applyProducts($compatible, [71, 72]);
    check($products === $compatible,
        'Repeated product-list stock hooks were not idempotent');

    $adminProducts = [
        ['id' => 71, 'qty' => 5, 'stock_control' => 0],
    ];
    ProductListStockDisplay::applyProducts($adminProducts, []);
    check($adminProducts[0]['stock_control'] === 0,
        'Admin product query was unexpectedly modified');

    echo "LandCloud stock sync tests passed\n";
}
