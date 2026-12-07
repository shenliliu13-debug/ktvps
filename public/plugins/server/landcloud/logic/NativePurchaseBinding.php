<?php
namespace server\landcloud\logic;

use think\facade\Db;

final class NativePurchaseBinding
{
    public static function hostsForOrder($orderId)
    {
        try {
            $hosts = Db::name('host')->where('order_id', (int)$orderId)->select()->toArray();
            $ids = [];
            foreach ($hosts as $host) {
                $product = Db::name('product')->where('id', (int)$host['product_id'])->find();
                if (self::resolve($host, $product)) {
                    $ids[] = (int)$host['id'];
                }
            }
            return $ids;
        } catch (\Throwable $e) {
            // The hook can be discovered before the first KT interface installs module tables.
            if (strpos($e->getMessage(), '1146') !== false
                && strpos($e->getMessage(), 'module_landcloud_product') !== false) {
                return null;
            }
            throw $e;
        }
    }

    public static function resolve($host, $product)
    {
        if (!$host || !$product || $product['type'] !== 'server') {
            return null;
        }
        $module = Db::name('server')->where('id', (int)$host['server_id'])->value('module');
        if (!in_array($module, ['idcsmart_common', 'landcloud'], true)) {
            return null;
        }
        $mapping = Db::name('module_landcloud_product')->where('product_id', (int)$product['id'])->find();
        if (!$mapping) {
            return null;
        }
        $supplier = Db::name('server')->where('id', (int)$mapping['server_id'])
            ->where('module', 'landcloud')->where('status', 1)->where('upstream_use', 0)->find();
        if (!$supplier) {
            return null;
        }
        if ($module === 'landcloud' && (int)$host['server_id'] !== (int)$mapping['server_id']) {
            return null;
        }
        return $mapping;
    }
}
