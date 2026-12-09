<?php
namespace server\landcloud\logic;

use server\idcsmart_common\model\IdcsmartCommonProductModel;
use app\common\model\OrderModel;
use server\landcloud\lib\LandCloudUpgradeGateway;
use think\facade\Db;

final class UpgradeRuntime
{
    private static $prepared = [];
    private static $scheduled = [];

    public static function service()
    {
        return new UpgradeService(function ($serverId) {
            return new LandCloudUpgradeGateway(ServerProvider::clientFromId((int)$serverId));
        });
    }

    public static function preview($hostId, $clientId, array $input)
    {
        return self::service()->preview((int)$hostId, (int)$clientId, $input);
    }

    /**
     * Create the order through IDCsmart's native upgradeConfig() path.
     */
    public static function createNativeOrder($hostId, $clientId, array $input)
    {
        $hostId = (int)$hostId;
        $clientId = (int)$clientId;
        $prepared = self::service()->prepareNativeOrder($hostId, $clientId, $input);
        self::$prepared[$hostId] = $prepared;
        try {
            $result = (new IdcsmartCommonProductModel())->upgradeConfig([
                'host_id' => $hostId,
                'configoption' => [
                    (int)$prepared['target']['option_id'] => (int)$prepared['target']['sub_id'],
                ],
                'cascade_configoption' => isset($input['cascade_configoption'])
                    && is_array($input['cascade_configoption'])
                    ? $input['cascade_configoption'] : [],
                'buy' => !empty($input['buy']),
            ]);
            if ((int)($result['status'] ?? 0) === 200) {
                $orderId = (int)($result['data']['id'] ?? 0);
                if ($orderId > 0
                    && !Db::name('module_landcloud_upgrade')->where('order_id', $orderId)->find()) {
                    try {
                        self::service()->captureOrder($orderId, $prepared);
                    } catch (\Throwable $e) {
                        try {
                            (new OrderModel())->deleteHostUnpaidUpgradeOrder($hostId);
                        } catch (\Throwable $cleanupError) {
                            error_log('LandCloud unpaid upgrade order cleanup requires review.');
                        }
                        throw new \DomainException('升级订单创建未完成，请重新发起升级');
                    }
                }
                $order = Db::name('order')->where('id', $orderId)->find();
                if ($order && $order['status'] === 'Paid'
                    && Db::name('module_landcloud_upgrade')->where('order_id', $orderId)->find()) {
                    self::service()->paid($orderId);
                    self::scheduleProcess($hostId, $orderId);
                }
            }
            return $result;
        } finally {
            unset(self::$prepared[$hostId]);
        }
    }

    public static function orderCreated($orderId)
    {
        $hostId = (int)Db::name('upgrade')->where('order_id', (int)$orderId)
            ->where('type', 'config_option')->value('host_id');
        if ($hostId < 1) {
            return 0;
        }
        $prepared = self::$prepared[$hostId] ?? null;
        try {
            return self::service()->captureOrder((int)$orderId, $prepared);
        } catch (\Throwable $e) {
            // Never throw from the core hook. The wrapper retries the capture
            // and removes the newly created unpaid order if that also fails.
            error_log('LandCloud native upgrade order could not be captured safely.');
            return 0;
        }
    }

    public static function beforePay($orderId)
    {
        try {
            return self::service()->beforePay((int)$orderId);
        } catch (\Throwable $e) {
            return ['status' => 400, 'msg' => '升级价格或账单状态已变化，请重新发起升级'];
        }
    }

    public static function paid($orderId)
    {
        try {
            $count = self::service()->paid((int)$orderId);
            if ($count > 0) {
                $row = Db::name('module_landcloud_upgrade')->where('order_id', (int)$orderId)->find();
                if ($row) {
                    self::scheduleProcess((int)$row['host_id'], (int)$orderId);
                }
            }
            return $count;
        } catch (\Throwable $e) {
            error_log('LandCloud paid upgrade requires local reconciliation.');
            return 0;
        }
    }

    public static function changePackage($hostId, $orderId)
    {
        $row = self::service()->changePackage((int)$hostId, (int)$orderId);
        if (($row['state'] ?? '') !== 'delivered'
            && !in_array($row['state'] ?? '', ['failed_confirmed', 'manual_review'], true)) {
            self::scheduleProcess((int)$hostId, (int)$orderId);
        }
        return $row;
    }

    public static function cron()
    {
        try {
            self::service()->tick();
        } catch (\Throwable $e) {
            error_log('LandCloud upgrade worker stopped safely.');
        }
    }

    public static function adminStatus($hostId)
    {
        try {
            return self::service()->adminStatus((int)$hostId);
        } catch (\Throwable $e) {
            return [];
        }
    }

    private static function scheduleProcess($hostId, $orderId)
    {
        $key = $hostId . ':' . $orderId;
        if (isset(self::$scheduled[$key])) {
            return;
        }
        self::$scheduled[$key] = true;
        register_shutdown_function(function () use ($hostId, $orderId, $key) {
            unset(self::$scheduled[$key]);
            try {
                $row = Db::name('module_landcloud_upgrade')->where('host_id', $hostId)
                    ->where('order_id', $orderId)->find();
                if (!$row || in_array($row['state'], ['delivered', 'failed_confirmed', 'manual_review'], true)) {
                    return;
                }
                self::service()->step((int)$row['id']);
            } catch (\Throwable $e) {
                error_log('LandCloud upgrade will continue from the five-minute worker.');
            }
        });
    }
}
