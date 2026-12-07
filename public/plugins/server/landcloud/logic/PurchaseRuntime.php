<?php
namespace server\landcloud\logic;

use server\landcloud\lib\LandCloudPurchaseGateway;
use think\facade\Db;

class PurchaseRuntime
{
    public static function owns($hostId)
    {
        $host = Db::name('host')->where('id', (int)$hostId)->find();
        if (!$host) {
            return false;
        }
        $product = Db::name('product')->where('id', (int)$host['product_id'])->find();
        return NativePurchaseBinding::resolve($host, $product) !== null;
    }

    private static function localService()
    {
        return new PurchaseService(function () {
            throw new \DomainException('本地快照流程禁止访问上游');
        });
    }

    public static function service()
    {
        return new PurchaseService(function ($serverId) {
            return new LandCloudPurchaseGateway(ServerProvider::clientFromId($serverId));
        });
    }

    public static function created($hostId)
    {
        if (!self::owns($hostId)) {
            return;
        }
        self::localService()->capture((int)$hostId, strtoupper((string)configuration('currency_code')));
    }

    public static function nativeOrderCreated($orderId)
    {
        foreach (NativePurchaseBinding::hostsForOrder($orderId) ?? [] as $hostId) {
            self::localService()->capture((int)$hostId, strtoupper((string)configuration('currency_code')));
        }
    }

    public static function beforePay($orderId)
    {
        try {
            $native = NativePurchaseBinding::hostsForOrder($orderId);
            if (!$native && ($native === null ||
                !Db::name('module_landcloud_purchase')->where('order_id', (int)$orderId)->value('host_id'))) {
                return;
            }
            if ($native && Db::name('module_landcloud_purchase')->where('order_id', (int)$orderId)
                ->whereIn('host_id', $native)->count() != count($native)) {
                throw new \DomainException('缺少原生商品的采购快照');
            }
            self::localService()->beforePayment((int)$orderId);
        } catch (\Throwable $e) {
            return ['status' => 400, 'msg' => '订单金额或产品归属异常，请刷新订单后重试'];
        }
    }

    public static function paid($orderId)
    {
        $queued = false;
        try {
            self::localService()->paid((int)$orderId);
            $queued = true;
        } catch (\Throwable $e) {
            error_log('LandCloud payment enqueue requires review; inspect local order and snapshot records.');
        }
        if ($queued) {
            self::dispatchPaid((int)$orderId);
        }
    }

    public static function dispatchPaid($orderId)
    {
        try {
            self::localService()->paid((int)$orderId);
            $hostIds = Db::name('module_landcloud_operation')->alias('o')
                ->join('module_landcloud_purchase p', 'p.host_id=o.host_id')
                ->where('p.order_id', (int)$orderId)->column('o.host_id');
            $service = self::service();
            foreach ($hostIds as $hostId) {
                try {
                    $service->step((int)$hostId);
                    $operation = Db::name('module_landcloud_operation')->where('host_id', (int)$hostId)->find();
                    if ($operation && in_array($operation['state'], ['processing', 'uncertain'], true)
                        && $operation['upstream_order_id'] !== '') {
                        Db::name('module_landcloud_operation')->where('host_id', (int)$hostId)
                            ->update(['next_at' => time(), 'lease_until' => 0]);
                        $service->step((int)$hostId);
                    }
                } catch (\Throwable $e) {
                    error_log('LandCloud immediate fulfilment will retry from the durable worker state.');
                }
            }
            return count($hostIds);
        } catch (\Throwable $e) {
            error_log('LandCloud immediate fulfilment unavailable; the paid order remains queued.');
            return 0;
        }
    }

    public static function manualOpen($hostId)
    {
        if (!self::owns($hostId)) {
            throw new \DomainException('产品不属于 LandCloud 接口');
        }
        return self::service()->resume((int)$hostId);
    }

    public static function customer($hostId, $clientId)
    {
        return self::localService()->customer((int)$hostId, (int)$clientId);
    }

    public static function adminStatus($hostId)
    {
        return self::localService()->adminStatus((int)$hostId);
    }

    public static function cron()
    {
        try {
            $paidOrders = Db::name('module_landcloud_purchase')->alias('p')
                ->join('order o', 'o.id=p.order_id')
                ->leftJoin('module_landcloud_operation op', 'op.host_id=p.host_id')
                ->where('o.status', 'Paid')->whereNull('op.host_id')
                ->limit(10)->column('p.order_id');
            foreach (array_unique($paidOrders) as $orderId) {
                self::paid((int)$orderId);
            }
            self::service()->tick();
        } catch (\Throwable $e) {
            error_log('LandCloud worker stopped safely; inspect schema, server network and operation state.');
        }
    }
}
