<?php
namespace server\landcloud\logic;

use think\facade\Db;

/**
 * Manual, serial, read-only expiry monitor.
 *
 * The monitor never updates local services or calls upstream write endpoints.
 */
class ExpiryMonitor
{
    private $factory;

    public function __construct(callable $factory = null)
    {
        $this->factory = $factory ?: function ($server) {
            return ServerProvider::clientFromServer($server, false);
        };
    }

    private function hosts()
    {
        return Db::name('host')->alias('h')
            ->leftJoin('server s', 's.id=h.server_id')
            ->leftJoin('module_landcloud_purchase k', 'k.host_id=h.id')
            ->where(function ($query) {
                $query->where('s.module', 'landcloud')->whereOr('k.host_id', '>', 0);
            })
            ->where('h.is_delete', 0)
            ->whereIn('h.status', ['Active', 'Suspended']);
    }

    public function inventory($after = 0, $until = 0)
    {
        $after = (int)$after;
        $until = (int)$until;
        if ($until < 1) {
            $until = (int)$this->hosts()->max('h.id');
        }
        if ($after > $until || $after > 2147483647 || $until > 2147483647) {
            throw new \InvalidArgumentException('无效分页范围');
        }
        $ids = $this->hosts()
            ->where('h.id', '>', $after)
            ->where('h.id', '<=', $until)
            ->order('h.id', 'asc')
            ->limit(51)
            ->column('h.id');
        $more = count($ids) > 50;
        $ids = array_slice($ids, 0, 50);
        return [
            'host_ids' => array_map('intval', $ids),
            'next_after' => $more ? (int)end($ids) : 0,
            'until' => $until,
            'total' => (int)$this->hosts()->where('h.id', '<=', $until)->count(),
            'tolerance_seconds' => ExpiryRules::TOLERANCE_SECONDS,
        ];
    }

    public function check($hostId)
    {
        $host = $this->hosts()
            ->where('h.id', (int)$hostId)
            ->field(
                'h.id,h.order_id,h.client_id,h.product_id,h.server_id,h.name,h.status,h.due_time'
            )
            ->find();
        if (!$host) {
            throw new \DomainException('产品不存在、不是 LandCloud 产品，或不在使用中／已暂停范围内');
        }

        $operation = Db::name('module_landcloud_operation')
            ->where('host_id', (int)$host['id'])
            ->field('upstream_service_id')
            ->find();
        $purchase = Db::name('module_landcloud_purchase')
            ->where('host_id', (int)$host['id'])
            ->field('order_id,product_id,client_id,server_id,plan_id,plan_snapshot')
            ->find();
        $product = Db::name('product')
            ->where('id', (int)$host['product_id'])
            ->field('id,name,rel_id,type')
            ->find();
        $clientName = (string)Db::name('client')->where('id', (int)$host['client_id'])->value('username');

        $local = [
            'host_id' => (int)$host['id'],
            'client_id' => (int)$host['client_id'],
            'client_name' => $clientName,
            'product_id' => (int)$host['product_id'],
            'product_name' => (string)($product['name'] ?? ''),
            'host_name' => (string)$host['name'],
            'host_status' => (string)$host['status'],
            'server_id' => (int)($purchase['server_id'] ?? $host['server_id']),
            'local_expiry' => (int)$host['due_time'],
            'upstream_service_id' => '',
            'plan_name' => self::planName($purchase),
        ];

        $bindingError = '';
        $mapping = $purchase ? NativePurchaseBinding::resolve($host, $product) : null;
        $supplier = $purchase ? Db::name('server')->where('id', $purchase['server_id'])->find() : null;
        $serviceId = $operation ? trim((string)$operation['upstream_service_id']) : '';
        if (!$operation || $serviceId === '') {
            $bindingError = '本地未保存上游服务绑定，无法查询';
        } elseif (!$mapping || !$supplier
            || (int)$purchase['product_id'] !== (int)$host['product_id']
            || (int)$purchase['client_id'] !== (int)$host['client_id']
            || (int)$purchase['order_id'] !== (int)$host['order_id']
            || (int)$mapping['server_id'] !== (int)$purchase['server_id']
            || $mapping['plan_id'] !== $purchase['plan_id']) {
            $bindingError = '本地产品、接口或采购快照绑定不一致';
        } elseif ((int)$supplier['status'] !== 1 || (int)$supplier['upstream_use'] !== 0) {
            $bindingError = 'LandCloud 接口未启用或接口用途异常';
        } else {
            $local['upstream_service_id'] = $serviceId;
        }

        $upstream = null;
        $error = $bindingError !== '' ? $bindingError : '';
        if ($error === '') {
            try {
                $client = call_user_func($this->factory, $supplier);
                $upstream = $client->service($serviceId);
                if (isset($upstream['plan_id']) && $upstream['plan_id'] !== $purchase['plan_id']) {
                    $error = '上游服务的套餐绑定已变化';
                }
            } catch (\Throwable $e) {
                $error = (string)$e->getMessage();
            }
        }

        $comparison = ExpiryRules::evaluate($local, $upstream, $error);
        return array_merge($local, $comparison, [
            'upstream_status' => is_array($upstream) ? (string)($upstream['status'] ?? '') : '',
            'checked_at' => time(),
        ]);
    }

    private static function planName($purchase)
    {
        if (!$purchase || !is_string($purchase['plan_snapshot'])) {
            return '';
        }
        $plan = json_decode($purchase['plan_snapshot'], true);
        if (!is_array($plan)) {
            return '';
        }
        $location = isset($plan['location']) && is_string($plan['location'])
            ? trim($plan['location']) : '';
        $name = isset($plan['name']) && is_string($plan['name'])
            ? trim($plan['name']) : '';
        return $location !== '' && $name !== '' ? $location . ' / ' . $name : $name;
    }
}
