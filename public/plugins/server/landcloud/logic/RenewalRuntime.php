<?php
namespace server\landcloud\logic;

use server\landcloud\lib\LandCloudRenewalGateway;

class RenewalRuntime
{
    private static $scheduledOrders = [];

    public static function service()
    {
        return new RenewalService(function ($serverId) {
            return new LandCloudRenewalGateway(ServerProvider::clientFromId($serverId));
        });
    }

    public static function durationPrice($hostId)
    {
        return self::service()->durationPrice((int)$hostId);
    }

    public static function beforePay($orderId)
    {
        try {
            $local = new RenewalService(function () {
                throw new \DomainException('续费付款检查禁止访问上游');
            });
            return $local->beforePay((int)$orderId);
        } catch (\Throwable $e) {
            return ['status' => 400, 'msg' => '续费账单金额、产品归属或原有效期异常，请刷新后重试'];
        }
    }

    public static function paid($orderId)
    {
        try {
            $local = new RenewalService(function () {
                throw new \DomainException('续费付款入队禁止访问上游');
            });
            $count = $local->paid((int)$orderId);
            if ($count > 0) {
                self::scheduleFinalize((int)$orderId);
            }
            return $count;
        } catch (\Throwable $e) {
            error_log('LandCloud paid renewal requires local reconciliation.');
            return 0;
        }
    }

    /**
     * The native renewal add-on can finish updating due_time after this module's
     * order_paid listener has run. Reconcile once at request shutdown so a paid
     * renewal is submitted immediately instead of waiting for a missing cron.
     */
    private static function scheduleFinalize($orderId)
    {
        if ($orderId < 1 || isset(self::$scheduledOrders[$orderId])) {
            return;
        }
        self::$scheduledOrders[$orderId] = true;
        register_shutdown_function(function () use ($orderId) {
            unset(self::$scheduledOrders[$orderId]);
            try {
                self::service()->reconcileOrder($orderId, true);
            } catch (\Throwable $e) {
                error_log('LandCloud paid renewal remains queued for retry.');
            }
        });
    }

    public static function nativeRenew($hostId)
    {
        $service = self::service();
        $row = $service->adoptNative((int)$hostId);
        $service->step((int)$row['id']);
        return $service->latest((int)$row['id']);
    }

    public static function cron()
    {
        try {
            self::service()->tick();
        } catch (\Throwable $e) {
            error_log('LandCloud renewal worker stopped safely.');
        }
    }

    public static function adminStatus($hostId)
    {
        try {
            $local = new RenewalService(function () {
                throw new \DomainException('后台状态读取禁止访问上游');
            });
            return $local->adminStatus((int)$hostId);
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function reconcileHost($hostId)
    {
        try {
            self::service()->reconcileHost((int)$hostId, true);
        } catch (\Throwable $e) {
            error_log('LandCloud host renewal remains queued for retry.');
        }
    }
}
