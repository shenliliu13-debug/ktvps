<?php
namespace server\landcloud\logic;

use think\facade\Cache;
use think\facade\Db;

/**
 * Keeps native product quantities aligned with imported LandCloud plans.
 *
 * Only module tables and the native product stock fields are written. The
 * administrative stock controls stay disabled so unverified or zero upstream
 * stock never blocks a customer from placing and paying for an order.
 */
class StockSync
{
    public const STATUS_ID = 1;
    public const RUN_LOCK = 'landcloud_stock_sync_lock_v1';
    public const MAX_PRODUCTS_PER_RUN = 5000;

    public static function cron()
    {
        try {
            Schema::installStockSyncTable();
            $row = self::statusRow();
            if (!StockSyncRules::automaticRunDue((int)($row['last_started_at'] ?? 0))) {
                return self::result(0, 0, 0, 0, 'skipped', '尚未到库存同步时间');
            }
            return self::refreshAll('定时任务');
        } catch (\Throwable $e) {
            error_log('LandCloud scheduled stock sync skipped safely; existing stock was retained.');
            return self::result(0, 0, 0, 1, 'failed', '库存同步失败，原有库存已保留');
        }
    }

    public static function manual()
    {
        return self::refreshAll('手动同步');
    }

    private static function refreshAll($source)
    {
        if (Cache::get(self::RUN_LOCK)) {
            throw new \DomainException('库存同步正在执行，请稍后刷新状态');
        }
        Cache::set(self::RUN_LOCK, 1, 1800);
        $startedAt = time();
        try {
            Schema::installStockSyncTable();
            self::markRunning($startedAt, $source);
            $mappings = self::mappings();
            if (!$mappings) {
                $result = self::result(0, 0, 0, 0, 'success', '尚未导入可同步的 KT 商品');
            } else {
                $result = self::refreshMappings($mappings);
            }
            self::markFinished($result, $startedAt);
            return $result;
        } catch (\Throwable $e) {
            error_log('LandCloud stock sync skipped safely; existing stock was retained.');
            $result = self::result(0, 0, 0, 1, 'failed', '库存同步失败，原有库存已保留');
            self::markFinished($result, $startedAt);
            return $result;
        } finally {
            Cache::delete(self::RUN_LOCK);
        }
    }

    private static function mappings()
    {
        return Db::name('module_landcloud_product')->alias('m')
            ->join('product p', 'p.id=m.product_id')
            ->join('server s', 's.id=m.server_id')
            ->where('s.module', 'landcloud')
            ->where('s.status', 1)
            ->where('s.upstream_use', 0)
            ->field(
                'm.server_id,m.plan_id,m.product_id,'
                . 'p.qty,p.stock_control,p.sync_stock'
            )
            ->order('m.server_id')
            ->order('m.product_id')
            ->limit(self::MAX_PRODUCTS_PER_RUN)
            ->select()
            ->toArray();
    }

    private static function refreshMappings(array $mappings)
    {
        $byServer = [];
        foreach ($mappings as $mapping) {
            $serverId = (int)$mapping['server_id'];
            if (!isset($byServer[$serverId])) {
                $byServer[$serverId] = [];
            }
            $byServer[$serverId][] = $mapping;
        }

        $updated = 0;
        $failures = 0;
        $checkedServers = 0;
        $checkedProducts = 0;
        foreach ($byServer as $serverId => $serverMappings) {
            $checkedProducts += count($serverMappings);
            try {
                $plansById = StockSyncRules::indexPlans(
                    ServerProvider::clientFromId($serverId)->plans()
                );
                $checkedServers++;
            } catch (\Throwable $e) {
                $failures += count($serverMappings);
                error_log(
                    'LandCloud stock interface #' . (int)$serverId
                    . ' failed safely; existing stock was retained.'
                );
                continue;
            }

            foreach ($serverMappings as $mapping) {
                try {
                    $quantity = StockSyncRules::verifiedQuantity(
                        $plansById,
                        (string)$mapping['plan_id']
                    );
                    if ($quantity === null) {
                        $failures++;
                        continue;
                    }
                    $productId = (int)$mapping['product_id'];
                    $needsUpdate = (int)$mapping['qty'] !== $quantity
                        || (int)$mapping['stock_control'] !== 0
                        || (int)$mapping['sync_stock'] !== 0;
                    if (!$needsUpdate) {
                        continue;
                    }
                    Db::name('product')->where('id', $productId)->update([
                        'qty' => $quantity,
                        'stock_control' => 0,
                        'sync_stock' => 0,
                        'update_time' => time(),
                    ]);
                    $updated++;
                } catch (\Throwable $e) {
                    $failures++;
                    error_log(
                        'LandCloud stock plan sync failed for product #'
                        . (int)$mapping['product_id']
                        . '; existing stock was retained.'
                    );
                }
            }
        }

        $products = count($mappings);
        $state = $failures > 0
            ? ($failures >= $products ? 'failed' : 'partial')
            : 'success';
        $message = $state === 'success'
            ? '库存同步完成，检查 ' . $products . ' 个商品，更新 ' . $updated . ' 个'
            : '库存同步部分完成，检查 ' . $products . ' 个商品，更新 '
                . $updated . ' 个，保留旧库存 ' . $failures . ' 个';
        return self::result(
            $checkedServers,
            $products,
            $updated,
            $failures,
            $state,
            $message
        );
    }

    public static function statusRow()
    {
        return Db::name('module_landcloud_stock_sync')
            ->where('id', self::STATUS_ID)
            ->find();
    }

    private static function markRunning($startedAt, $source)
    {
        try {
            $values = [
                'state' => 'running',
                'last_started_at' => (int)$startedAt,
                'server_count' => 0,
                'product_count' => 0,
                'updated_count' => 0,
                'failed_count' => 0,
                'message' => self::limitMessage($source . '：正在同步库存'),
                'updated_at' => (int)$startedAt,
            ];
            $row = self::statusRow();
            if ($row) {
                Db::name('module_landcloud_stock_sync')
                    ->where('id', self::STATUS_ID)
                    ->update($values);
                Db::name('module_landcloud_stock_sync')
                    ->where('id', self::STATUS_ID)
                    ->inc('run_count')
                    ->update();
            } else {
                Db::name('module_landcloud_stock_sync')->insert($values + [
                    'id' => self::STATUS_ID,
                    'last_finished_at' => 0,
                    'last_success_at' => 0,
                    'run_count' => 1,
                    'created_at' => (int)$startedAt,
                ]);
            }
        } catch (\Throwable $ignored) {
            // Status persistence must never block the inventory refresh.
        }
    }

    private static function markFinished(array $result, $startedAt)
    {
        try {
            $finishedAt = time();
            $state = (string)($result['state'] ?? 'failed');
            $values = [
                'state' => $state,
                'last_finished_at' => $finishedAt,
                'server_count' => (int)($result['servers'] ?? 0),
                'product_count' => (int)($result['products'] ?? 0),
                'updated_count' => (int)($result['updated'] ?? 0),
                'failed_count' => (int)($result['failures'] ?? 0),
                'message' => self::limitMessage((string)($result['message'] ?? '库存同步完成')),
                'updated_at' => $finishedAt,
            ];
            if ($state === 'success') {
                $values['last_success_at'] = $finishedAt;
            }
            if (self::statusRow()) {
                Db::name('module_landcloud_stock_sync')
                    ->where('id', self::STATUS_ID)
                    ->update($values);
            } else {
                Db::name('module_landcloud_stock_sync')->insert($values + [
                    'id' => self::STATUS_ID,
                    'last_started_at' => (int)$startedAt,
                    'last_success_at' => $state === 'success' ? $finishedAt : 0,
                    'run_count' => 1,
                    'created_at' => (int)$startedAt,
                ]);
            }
        } catch (\Throwable $ignored) {
            // Status persistence must never block the inventory refresh.
        }
    }

    private static function result(
        $servers = 0,
        $products = 0,
        $updated = 0,
        $failures = 0,
        $state = 'success',
        $message = ''
    ) {
        return [
            'servers' => (int)$servers,
            'products' => (int)$products,
            'updated' => (int)$updated,
            'failures' => (int)$failures,
            'state' => (string)$state,
            'message' => (string)$message,
        ];
    }

    private static function limitMessage($message)
    {
        return function_exists('mb_substr')
            ? mb_substr((string)$message, 0, 500, 'UTF-8')
            : substr((string)$message, 0, 1500);
    }
}
