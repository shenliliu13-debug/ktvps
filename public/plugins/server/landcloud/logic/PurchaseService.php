<?php
namespace server\landcloud\logic;

use server\landcloud\lib\PurchaseGateway;
use think\facade\Db;

/** Durable paid-order fulfilment state machine. It never trusts browser fields. */
class PurchaseService
{
    private $gatewayFactory;
    private $clock;

    public function __construct(callable $gatewayFactory, callable $clock = null)
    {
        $this->gatewayFactory = $gatewayFactory;
        $this->clock = $clock ?: function () {
            return time();
        };
    }

    private function now()
    {
        return (int)call_user_func($this->clock);
    }

    private function table($name)
    {
        return Db::name('module_landcloud_' . $name);
    }

    /** Called by after_host_create while the native order transaction is open. */
    public function capture($hostId, $currency)
    {
        $hostId = (int)$hostId;
        if ($hostId < 1 || !is_string($currency) || !preg_match('/^[A-Z]{3}$/D', $currency)) {
            throw new \DomainException('付款前订单快照参数无效');
        }
        return Db::transaction(function () use ($hostId, $currency) {
            $host = Db::name('host')->where('id', $hostId)->lock(true)->find();
            if (!$host || $host['status'] !== 'Unpaid' || (int)$host['is_delete'] !== 0
                || (int)$host['is_sub'] !== 0 || (int)$host['is_ontrial'] !== 0) {
                throw new \DomainException('只接受订单所属的正式产品');
            }
            $existing = $this->table('purchase')->where('host_id', $hostId)->find();
            if ($existing) {
                if ((int)$existing['order_id'] !== (int)$host['order_id']
                    || (int)$existing['client_id'] !== (int)$host['client_id']
                    || (int)$existing['product_id'] !== (int)$host['product_id']) {
                    throw new \DomainException('主机编号关联了其他订单的采购记录');
                }
                return;
            }
            $order = Db::name('order')->where('id', (int)$host['order_id'])->lock(true)->find();
            if (!$order || $order['status'] !== 'Unpaid'
                || (int)$order['client_id'] !== (int)$host['client_id'] || (int)$host['client_id'] < 1) {
                throw new \DomainException('订单状态或产品归属不匹配');
            }
            $product = Db::name('product')->where('id', (int)$host['product_id'])->find();
            $mapping = NativePurchaseBinding::resolve($host, $product);
            if (!$mapping
                || (int)$product['auto_setup'] !== 0 || (int)$product['natural_month_prepaid'] !== 0
                || $host['billing_cycle'] !== 'recurring_prepayment') {
                throw new \DomainException('商品接口或计费设置不满足采购条件');
            }
            $plan = json_decode((string)$mapping['plan_snapshot'], true);
            if (!is_array($plan) || ($plan['id'] ?? '') !== (string)$mapping['plan_id']
                || strtoupper((string)($plan['currency'] ?? '')) !== $currency) {
                throw new \DomainException('上游套餐快照无效或币种不一致');
            }
            $computePreset = ComputePresetConfig::resolveSelection(
                $hostId,
                (int)$product['id'],
                $plan,
                $host['base_config_options'] ?? null
            );
            if ($computePreset !== null) {
                $plan['_landcloud_compute_preset'] = $computePreset;
            }
            $periodDays = (int)$mapping['period_days'];
            if ($periodDays < 1) {
                $periodDays = (int)$mapping['billing_months'] * 30;
            }
            if ($periodDays < 1 || (int)$host['billing_cycle_time'] !== $periodDays * 86400) {
                throw new \DomainException('商品计费周期与付款快照不一致');
            }
            $unitPrice = $this->amount($host['first_payment_amount']);
            if ($this->compare($unitPrice, '0.00') <= 0) {
                throw new \DomainException('产品首次付款金额异常');
            }
            $this->table('purchase')->insert([
                'host_id' => $hostId,
                'order_id' => (int)$host['order_id'],
                'item_id' => 0,
                'product_id' => (int)$host['product_id'],
                'client_id' => (int)$host['client_id'],
                'server_id' => (int)$mapping['server_id'],
                'plan_id' => (string)$mapping['plan_id'],
                'plan_snapshot' => json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'currency' => $currency,
                'period_days' => $periodDays,
                'unit_price' => $unitPrice,
                'upstream_initial_price_cents' => (int)$mapping['upstream_initial_price_cents'],
                'create_time' => $this->now(),
            ]);
            Db::name('host')->where('id', $hostId)
                ->whereIn('status', ['Unpaid', 'Pending'])
                ->update([
                    'server_id' => (int)$mapping['server_id'],
                    'update_time' => $this->now(),
                ]);
        });
    }

    public function beforePayment($orderId)
    {
        $orderId = (int)$orderId;
        if ($orderId < 1) {
            return 0;
        }
        return Db::transaction(function () use ($orderId) {
            $order = Db::name('order')->where('id', $orderId)->lock(true)->find();
            if (!$order || $order['status'] !== 'Unpaid') {
                throw new \DomainException('订单状态已变化');
            }
            $snapshots = $this->table('purchase')->where('order_id', $orderId)->lock(true)->select()->toArray();
            foreach ($snapshots as &$snapshot) {
                $snapshot = $this->hydrateSnapshot($snapshot);
                list($host, $item) = $this->authority($snapshot, true);
                if ((int)$host['client_id'] !== (int)$order['client_id']
                    || (int)$item['client_id'] !== (int)$order['client_id']
                    || $item['amount'] !== $snapshot['unit_price']) {
                    throw new \DomainException('产品付款子项异常');
                }
            }
            unset($snapshot);
            return count($snapshots);
        });
    }

    /** Queue every paid host exactly once. No upstream request is made here. */
    public function paid($orderId)
    {
        $rows = $this->table('purchase')->where('order_id', (int)$orderId)->select()->toArray();
        foreach ($rows as &$snapshot) {
            $snapshot = $this->hydrateSnapshot($snapshot);
            Db::transaction(function () use ($snapshot) {
                $operation = $this->table('operation')->where('host_id', (int)$snapshot['host_id'])->lock(true)->find();
                if ($operation) {
                    return;
                }
                list($host, $item) = $this->authority($snapshot, false, true);
                $hostId = (int)$snapshot['host_id'];
                $externalNo = 'l2c-' . bin2hex(random_bytes(16));
                $this->table('operation')->insert([
                    'host_id' => $hostId,
                    'item_id' => (int)$item['id'],
                    'external_no' => $externalNo,
                    'state' => 'ready',
                    'attempts' => 0,
                    'polls' => 0,
                    'next_at' => $this->now(),
                    'lease_token' => '',
                    'lease_until' => 0,
                    'last_code' => 'PAYMENT_CONFIRMED',
                    'error_reference' => '',
                    'created_at' => $this->now(),
                    'submitted_at' => 0,
                    'updated_at' => $this->now(),
                ]);
                $this->table('purchase')->where('host_id', $hostId)->update(['item_id' => (int)$item['id']]);
                Db::name('host')->where('id', $hostId)->whereIn('status', ['Unpaid', 'Pending'])
                    ->update([
                        'server_id' => (int)$snapshot['server_id'],
                        'status' => 'Pending',
                        'active_time' => 0,
                        'due_time' => 0,
                        'update_time' => $this->now(),
                    ]);
            });
        }
        unset($snapshot);
        return count($rows);
    }

    private function snapshot($hostId)
    {
        $row = $this->table('purchase')->where('host_id', (int)$hostId)->find();
        if (!$row) {
            throw new \DomainException('缺少付款前采购快照，禁止自动采购');
        }
        return $this->hydrateSnapshot($row);
    }

    private function hydrateSnapshot(array $row)
    {
        $plan = json_decode((string)$row['plan_snapshot'], true);
        if (!is_array($plan)) {
            throw new \DomainException('采购快照无效');
        }
        $computePreset = $plan['_landcloud_compute_preset'] ?? null;
        unset($plan['_landcloud_compute_preset']);
        $row['plan'] = $plan;
        $row['compute_preset'] = $computePreset;
        return $row;
    }

    /** Revalidate native payment, ownership, amount and product configuration. */
    private function authority(array $snapshot, $beforePayment = false, $allowUnpaid = false)
    {
        $order = Db::name('order')->where('id', (int)$snapshot['order_id'])->lock(true)->find();
        $host = Db::name('host')->where('id', (int)$snapshot['host_id'])->lock(true)->find();
        $product = Db::name('product')->where('id', (int)$snapshot['product_id'])->find();
        $mapping = NativePurchaseBinding::resolve($host, $product);
        if (!$order || !$host || !$product || !$mapping) {
            throw new \DomainException('订单、产品或上游映射不存在');
        }
        ComputePresetConfig::validatePresetSnapshot(
            is_array($snapshot['plan'] ?? null) ? $snapshot['plan'] : [],
            $snapshot['compute_preset'] ?? null
        );
        $expectedStatus = $beforePayment ? 'Unpaid' : 'Paid';
        if ($order['status'] !== $expectedStatus
            || (!$beforePayment && $this->compare($order['amount_unpaid'], '0.00') !== 0)
            || $this->compare($order['refund_amount'], '0.00') !== 0
            || (int)$order['is_refund'] !== 0 || (int)$order['is_recycle'] !== 0
            || (string)$mapping['plan_id'] !== (string)$snapshot['plan_id']
            || (int)$product['auto_setup'] !== 0 || (int)$product['natural_month_prepaid'] !== 0
            || (int)$mapping['server_id'] !== (int)$snapshot['server_id']
            || (int)$host['client_id'] !== (int)$snapshot['client_id']
            || (int)$order['client_id'] !== (int)$snapshot['client_id']
            || (int)$host['order_id'] !== (int)$snapshot['order_id']
            || (int)$host['product_id'] !== (int)$snapshot['product_id']
            || (int)$host['is_delete'] !== 0 || (int)$host['is_sub'] !== 0 || (int)$host['is_ontrial'] !== 0
            || $host['billing_cycle'] !== 'recurring_prepayment'
            || (int)$host['billing_cycle_time'] !== (int)$snapshot['period_days'] * 86400
            || $this->amount($host['first_payment_amount']) !== $snapshot['unit_price']) {
            throw new \DomainException('订单付款、退款、计费或产品归属需人工核实');
        }
        if (!$beforePayment && !$allowUnpaid && !in_array($host['status'], ['Pending', 'Failed'], true)) {
            throw new \DomainException('产品状态不适合执行开通');
        }
        if ($allowUnpaid && !in_array($host['status'], ['Unpaid', 'Pending', 'Failed'], true)) {
            throw new \DomainException('产品状态不适合进入开通队列');
        }
        $items = Db::name('order_item')->where('order_id', (int)$snapshot['order_id'])->lock(true)->select()->toArray();
        $total = '0.00';
        $hostItems = [];
        foreach ($items as $item) {
            $total = $this->add($total, $item['amount'] ?? 0);
            if ((int)$item['host_id'] === (int)$snapshot['host_id'] && $item['type'] === 'host') {
                $hostItems[] = $item;
            }
        }
        if ($this->compare($total, $order['amount']) !== 0 || count($hostItems) !== 1) {
            throw new \DomainException('订单总额或产品子项不完整');
        }
        $item = $hostItems[0];
        if ((int)$item['client_id'] !== (int)$snapshot['client_id']
            || (int)$item['product_id'] !== (int)$snapshot['product_id']
            || (int)$item['rel_id'] !== (int)$snapshot['host_id']
            || $item['amount'] !== $snapshot['unit_price']) {
            throw new \DomainException('付款子项归属或金额不匹配');
        }
        return [$host, $item];
    }

    private function gateway(array $snapshot)
    {
        $gateway = call_user_func($this->gatewayFactory, (int)$snapshot['server_id']);
        if (!$gateway instanceof PurchaseGateway) {
            throw new \DomainException('上游采购网关不可用');
        }
        return $gateway;
    }

    public function tick()
    {
        $hostIds = $this->table('operation')
            ->whereIn('state', ['ready', 'submitting', 'processing', 'uncertain'])
            ->where('next_at', '<=', $this->now())
            ->where('lease_until', '<=', $this->now())
            ->order('next_at', 'asc')
            ->limit(10)
            ->column('host_id');
        $started = microtime(true);
        foreach ($hostIds as $hostId) {
            if (microtime(true) - $started > 40) {
                break;
            }
            try {
                $this->step((int)$hostId);
            } catch (\Throwable $e) {
                $this->table('operation')->where('host_id', (int)$hostId)
                    ->whereIn('state', ['ready', 'submitting', 'processing', 'uncertain'])
                    ->update([
                        'next_at' => $this->now() + 300,
                        'last_code' => 'LOCAL_RETRY_REQUIRED',
                        'updated_at' => $this->now(),
                    ]);
            }
        }
        return count($hostIds);
    }

    public function step($hostId)
    {
        $hostId = (int)$hostId;
        $operation = $this->table('operation')->where('host_id', $hostId)->find();
        if (!$operation || !in_array($operation['state'], ['ready', 'submitting', 'processing', 'uncertain'], true)
            || (int)$operation['next_at'] > $this->now() || (int)$operation['lease_until'] > $this->now()) {
            return;
        }
        $snapshot = $this->snapshot($hostId);
        $gateway = $this->gateway($snapshot);
        if ($operation['state'] === 'submitting') {
            $this->table('operation')->where('host_id', $hostId)->where('state', 'submitting')->update([
                'state' => 'uncertain',
                'lease_token' => '',
                'lease_until' => 0,
                'next_at' => $this->now() + 300,
                'last_code' => 'SUBMIT_LEASE_EXPIRED',
                'updated_at' => $this->now(),
            ]);
            return;
        }
        if ($operation['state'] === 'ready') {
            $fresh = $gateway->quote($snapshot['plan_id']);
            $plan = $fresh['plan'] ?? null;
            $freshPeriodDays = is_array($plan) ? (int)($plan['period_days'] ?? 0) : 0;
            if ($freshPeriodDays < 1 && is_array($plan)) {
                $freshPeriodDays = (int)($plan['billing_months'] ?? 0) * 30;
            }
            if (!is_array($plan) || ($plan['id'] ?? '') !== $snapshot['plan_id']
                || strtoupper((string)($plan['currency'] ?? '')) !== $snapshot['currency']
                || $freshPeriodDays !== (int)$snapshot['period_days']
                || (int)($plan['initial_price_cents'] ?? -1) !== (int)$snapshot['upstream_initial_price_cents']) {
                $this->hold($hostId, 'manual_review', 'UPSTREAM_PLAN_CHANGED');
                return;
            }
            try {
                ComputePresetConfig::validatePresetSnapshot($plan, $snapshot['compute_preset'] ?? null);
            } catch (\Throwable $e) {
                $this->hold($hostId, 'manual_review', 'UPSTREAM_COMPUTE_PRESET_CHANGED');
                return;
            }
            if (!$plan['purchase_enabled']) {
                $this->hold($hostId, 'ready', 'UPSTREAM_SALES_PAUSED', 600);
                return;
            }
            if ($plan['availability_unverified'] || (int)$plan['available'] < 1) {
                // The customer order is already paid. Keep it queued and retry
                // provisioning after the upstream replenishes; never block checkout.
                $this->hold($hostId, 'ready', 'WAITING_UPSTREAM_STOCK', 300);
                return;
            }
            $resolved = $snapshot;
            $resolved['plan'] = $plan;
            $resolved['terms_version'] = (string)($fresh['terms_version'] ?? '');
            if ($resolved['terms_version'] === '') {
                $this->hold($hostId, 'ready', 'UPSTREAM_TERMS_UNAVAILABLE', 300);
                return;
            }
            $token = bin2hex(random_bytes(16));
            $claimed = Db::transaction(function () use ($hostId, $resolved, $token) {
                list($host, $item) = $this->authority($resolved);
                $operation = $this->table('operation')->where('host_id', $hostId)->lock(true)->find();
                if (!$operation || $operation['state'] !== 'ready' || (int)$operation['attempts'] !== 0
                    || (int)$operation['lease_until'] > $this->now()
                    || (int)$operation['item_id'] !== (int)$item['id']
                    || $this->table('delivery')->where('host_id', $hostId)->find()) {
                    return false;
                }
                return $this->table('operation')->where('host_id', $hostId)
                    ->where('state', 'ready')->where('attempts', 0)->update([
                        'state' => 'submitting',
                        'attempts' => 1,
                        'submitted_at' => $this->now(),
                        'next_at' => $this->now() + 180,
                        'lease_token' => $token,
                        'lease_until' => $this->now() + 180,
                        'last_code' => 'SUBMITTING',
                        'updated_at' => $this->now(),
                    ]) === 1;
            });
            if (!$claimed) {
                return;
            }
            try {
                $order = $gateway->createOrder($resolved, (string)$operation['external_no']);
                if (strtoupper((string)$order['currency']) !== $snapshot['currency']
                    || (int)$order['amount_cents'] !== ComputePresetConfig::upstreamAmountCents(
                        $snapshot['plan'],
                        $snapshot['compute_preset'] ?? null
                    )) {
                    $this->recordAccepted($hostId, $token, $order, 'manual_review', 'UPSTREAM_AMOUNT_CHANGED');
                    return;
                }
                $this->recordAccepted($hostId, $token, $order, 'processing', 'UPSTREAM_ORDER_ACCEPTED');
            } catch (\Throwable $e) {
                $this->table('operation')->where('host_id', $hostId)->where('lease_token', $token)
                    ->where('state', 'submitting')->update([
                        'state' => 'uncertain',
                        'lease_until' => 0,
                        'next_at' => $this->now() + 300,
                        'last_code' => 'SUBMIT_UNCONFIRMED',
                        'updated_at' => $this->now(),
                    ]);
                return;
            }
        }
        $operation = $this->table('operation')->where('host_id', $hostId)->find();
        if (!$operation || !in_array($operation['state'], ['processing', 'uncertain'], true)) {
            return;
        }
        if ((string)$operation['upstream_order_id'] === '') {
            return;
        }
        $this->poll($hostId, $snapshot, $operation, $gateway);
    }

    private function hold($hostId, $state, $code, $delay = 300)
    {
        $this->table('operation')->where('host_id', (int)$hostId)
            ->whereIn('state', ['ready', 'submitting', 'processing', 'uncertain'])
            ->update([
                'state' => $state,
                'lease_token' => '',
                'lease_until' => 0,
                'next_at' => $this->now() + (int)$delay,
                'last_code' => substr((string)$code, 0, 48),
                'updated_at' => $this->now(),
            ]);
    }

    private function recordAccepted($hostId, $token, array $order, $state, $code)
    {
        $this->table('operation')->where('host_id', (int)$hostId)->where('lease_token', $token)
            ->whereIn('state', ['submitting', 'processing'])->update([
                'state' => $state,
                'upstream_order_id' => substr((string)$order['id'], 0, 96),
                'upstream_service_id' => substr((string)$order['service_id'], 0, 96),
                'upstream_task_id' => substr((string)$order['task_id'], 0, 96),
                'lease_token' => '',
                'lease_until' => 0,
                'next_at' => $this->now() + 60,
                'last_code' => substr((string)$code, 0, 48),
                'error_reference' => '',
                'updated_at' => $this->now(),
            ]);
    }

    private function poll($hostId, array $snapshot, array $operation, PurchaseGateway $gateway)
    {
        try {
            $order = $gateway->order((string)$operation['upstream_order_id']);
            if ($order['id'] !== $operation['upstream_order_id']
                || ($order['service_id'] !== '' && $operation['upstream_service_id'] !== ''
                    && $order['service_id'] !== $operation['upstream_service_id'])) {
                $this->hold($hostId, 'manual_review', 'UPSTREAM_ORDER_BINDING_CHANGED', 0);
                return;
            }
            $this->table('operation')->where('host_id', $hostId)->update([
                'polls' => (int)$operation['polls'] + 1,
                'upstream_service_id' => (string)($order['service_id'] ?: $operation['upstream_service_id']),
                'upstream_task_id' => (string)($order['task_id'] ?: $operation['upstream_task_id']),
                'updated_at' => $this->now(),
            ]);
            $operation = $this->table('operation')->where('host_id', $hostId)->find();
            if ($order['status'] === 'failed') {
                $this->failed($hostId, 'UPSTREAM_ORDER_FAILED');
                return;
            }
            if ($order['status'] === 'transferred') {
                $this->hold($hostId, 'manual_review', 'UPSTREAM_ORDER_TRANSFERRED', 0);
                return;
            }
            if ((string)$operation['upstream_task_id'] !== '') {
                $task = $gateway->task((string)$operation['upstream_task_id']);
                if ($task['status'] === 'failed') {
                    if ((string)$operation['upstream_service_id'] === '') {
                        $this->failed($hostId, 'UPSTREAM_PROVISION_FAILED');
                        return;
                    }
                }
            }
            $serviceId = (string)$operation['upstream_service_id'];
            if ($serviceId === '') {
                $this->schedule($hostId, 'UPSTREAM_SERVICE_PENDING', 60);
                return;
            }
            $service = $gateway->service($serviceId);
            if ((string)($service['id'] ?? '') !== $serviceId) {
                $this->hold($hostId, 'manual_review', 'UPSTREAM_SERVICE_CHANGED', 0);
                return;
            }
            if (in_array($service['status'], ['failed', 'terminated'], true)) {
                $this->hold($hostId, 'manual_review', 'UPSTREAM_SERVICE_' . strtoupper($service['status']), 0);
                return;
            }
            if ($service['status'] !== 'active') {
                $this->schedule($hostId, 'UPSTREAM_SERVICE_' . strtoupper($service['status']), 60);
                return;
            }
            if (!$service['expires_at'] || (string)$service['plan_id'] !== (string)$snapshot['plan_id']) {
                $this->hold($hostId, 'manual_review', 'UPSTREAM_SERVICE_CHANGED', 0);
                return;
            }
            $credentials = $gateway->credentials($serviceId);
            if ((string)$credentials['service_id'] !== (string)$serviceId) {
                $this->hold($hostId, 'manual_review', 'UPSTREAM_CREDENTIALS_SERVICE_MISMATCH', 0);
                return;
            }
            $connection = $this->connection($service, $credentials);
            $this->deliver($hostId, $snapshot, $operation, $service, $connection);
        } catch (\Throwable $e) {
            $this->schedule($hostId, 'UPSTREAM_LOOKUP_RETRY', 120);
        }
    }

    private function schedule($hostId, $code, $delay)
    {
        $this->table('operation')->where('host_id', (int)$hostId)
            ->whereIn('state', ['processing', 'uncertain'])
            ->update([
                'state' => 'processing',
                'lease_token' => '',
                'lease_until' => 0,
                'next_at' => $this->now() + (int)$delay,
                'last_code' => substr((string)$code, 0, 48),
                'updated_at' => $this->now(),
            ]);
    }

    private function failed($hostId, $code)
    {
        Db::transaction(function () use ($hostId, $code) {
            $this->table('operation')->where('host_id', (int)$hostId)->update([
                'state' => 'failed_confirmed',
                'lease_token' => '',
                'lease_until' => 0,
                'last_code' => substr((string)$code, 0, 48),
                'updated_at' => $this->now(),
            ]);
            Db::name('host')->where('id', (int)$hostId)->whereIn('status', ['Pending', 'Failed'])
                ->update(['status' => 'Failed', 'update_time' => $this->now()]);
        });
    }

    private function connection(array $service, array $credentials)
    {
        $ip = '';
        foreach ($service['addresses'] as $address) {
            foreach ([$address['host']] as $candidate) {
                if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                    $ip = $candidate;
                    break 2;
                }
            }
            foreach ($address['ips'] as $candidate) {
                if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                    $ip = $candidate;
                    break 2;
                }
            }
        }
        $note = (string)($credentials['delivery_note'] ?? '');
        $parsed = DeliveryCredentials::fromNote($note);
        if ($ip === '' && $parsed['host'] !== '') {
            $ip = $parsed['host'];
        }
        if ($ip === '') {
            throw new \DomainException('上游尚未返回连接 IP');
        }
        $username = $parsed['username'] !== '' ? $parsed['username'] : 'root';
        $port = $parsed['port'] > 0 ? $parsed['port'] : 22;
        $password = $credentials['password'];
        if ($password !== null && (!is_string($password) || strlen($password) > 1024)) {
            throw new \DomainException('上游连接密码格式异常');
        }
        return [
            'ip' => $ip,
            'port' => $port,
            'username' => $username,
            'password' => $password === null ? '' : $password,
        ];
    }

    private function deliver($hostId, array $snapshot, array $operation, array $service, array $connection)
    {
        Db::transaction(function () use ($hostId, $snapshot, $operation, $service, $connection) {
            list($host) = $this->authority($snapshot);
            if (!in_array($host['status'], ['Pending', 'Failed'], true)) {
                $this->hold($hostId, 'manual_review', 'LOCAL_HOST_STATE_CHANGED', 0);
                return;
            }
            $locked = $this->table('operation')->where('host_id', (int)$hostId)->lock(true)->find();
            if (!$locked || $locked['state'] === 'delivered') {
                return;
            }
            if ((string)$locked['upstream_order_id'] !== (string)$operation['upstream_order_id']
                || (string)$locked['upstream_service_id'] !== (string)$operation['upstream_service_id']) {
                return;
            }
            $expiresAt = (int)$service['expires_at'];
            if ($expiresAt <= $this->now()) {
                throw new \DomainException('上游服务到期时间已过');
            }
            $now = $this->now();
            $safeNote = sprintf('SSH 登录：%s@%s:%d', $connection['username'], $connection['ip'], $connection['port']);
            if ((int)configuration('donot_save_client_product_password') === 1) {
                $connection['password'] = '';
            }
            $delivery = [
                'host_id' => (int)$hostId,
                'server_id' => (int)$snapshot['server_id'],
                'upstream_service_id' => (string)$service['id'],
                'ip' => $connection['ip'],
                'port' => (int)$connection['port'],
                'username' => $connection['username'],
                'password_encrypted' => $connection['password'] !== '' && function_exists('aes_password_encode')
                    ? aes_password_encode($connection['password']) : '',
                'addresses' => json_encode($service['addresses'], JSON_UNESCAPED_SLASHES),
                'delivery_note' => $safeNote,
                'activated_at' => $now,
                'expires_at' => $expiresAt,
            ];
            $existing = $this->table('delivery')->where('host_id', (int)$hostId)->find();
            if ($existing) {
                $this->table('delivery')->where('host_id', (int)$hostId)->update($delivery);
            } else {
                $this->table('delivery')->insert($delivery);
            }
            $hostUpdate = [
                'status' => 'Active',
                'active_time' => $now,
                'due_time' => $expiresAt,
                'update_time' => $now,
            ];
            $upstreamServiceIdentifier = preg_replace(
                '/[\x00-\x1F\x7F]/u',
                '',
                trim((string)($service['id'] ?? ''))
            );
            if (is_string($upstreamServiceIdentifier)
                && preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9._-]{0,98}[A-Za-z0-9])?$/D', $upstreamServiceIdentifier)) {
                $hostUpdate['name'] = $upstreamServiceIdentifier;
            }
            Db::name('host')->where('id', (int)$hostId)
                ->whereIn('status', ['Pending', 'Failed'])->update($hostUpdate);
            NativeConnection::write(
                $hostId,
                $connection['ip'],
                $connection['port'],
                $connection['username'],
                $connection['password'],
                $now,
                [
                    'image_icon' => (string)PresetSystem::image()['icon'],
                    'image_name' => (string)PresetSystem::image()['name'],
                    'power_status' => (string)($service['power_state'] ?? '') === 'stopped' ? 'off' : 'on',
                    'area' => trim((string)($snapshot['plan']['location'] ?? '')),
                    'city' => '',
                    'country_id' => 0,
                ]
            );
            $this->table('operation')->where('host_id', (int)$hostId)->update([
                'state' => 'delivered',
                'lease_token' => '',
                'lease_until' => 0,
                'next_at' => $now,
                'last_code' => 'DELIVERED',
                'error_reference' => '',
                'updated_at' => $now,
            ]);
        });
    }

    /** Explicit native administrator action. Automatic cron never calls this method. */
    public function resume($hostId)
    {
        if (!function_exists('get_admin_id') || (int)get_admin_id() < 1) {
            throw new \DomainException('请在后台执行开通操作');
        }
        $hostId = (int)$hostId;
        $snapshot = $this->snapshot($hostId);
        $operation = $this->table('operation')->where('host_id', $hostId)->find();
        if (!$operation) {
            $this->paid((int)$snapshot['order_id']);
            $operation = $this->table('operation')->where('host_id', $hostId)->find();
        }
        if (!$operation) {
            throw new \DomainException('订单付款尚未确认，不能开通');
        }
        if ($operation['state'] === 'delivered') {
            return $operation;
        }
        Db::transaction(function () use ($hostId, $operation, $snapshot) {
            list($host, $item) = $this->authority($snapshot);
            $locked = $this->table('operation')->where('host_id', $hostId)->lock(true)->find();
            if (!$locked || $locked['state'] === 'delivered' || (int)$locked['lease_until'] > $this->now()) {
                return;
            }
            if ($locked['state'] === 'uncertain' && (string)$locked['upstream_order_id'] === '') {
                $this->table('operation')->where('host_id', $hostId)->update([
                    'state' => 'ready',
                    'attempts' => 0,
                    'next_at' => $this->now(),
                    'lease_token' => '',
                    'lease_until' => 0,
                    'last_code' => 'MANUAL_RESUME_SAME_IDEMPOTENCY_KEY',
                    'updated_at' => $this->now(),
                ]);
            } elseif ($locked['state'] === 'failed_confirmed') {
                if (!in_array($host['status'], ['Pending', 'Failed'], true)) {
                    throw new \DomainException('产品状态已变化');
                }
                $this->table('operation')->where('host_id', $hostId)->update([
                    'external_no' => 'l2c-' . bin2hex(random_bytes(16)),
                    'upstream_order_id' => '',
                    'upstream_service_id' => '',
                    'upstream_task_id' => '',
                    'state' => 'ready',
                    'attempts' => 0,
                    'polls' => 0,
                    'next_at' => $this->now(),
                    'lease_token' => '',
                    'lease_until' => 0,
                    'last_code' => 'MANUAL_RETRY_AFTER_CONFIRMED_FAILURE',
                    'error_reference' => '',
                    'updated_at' => $this->now(),
                ]);
                Db::name('host')->where('id', $hostId)->where('status', 'Failed')->update([
                    'status' => 'Pending',
                    'active_time' => 0,
                    'due_time' => 0,
                    'update_time' => $this->now(),
                ]);
            } else {
                $this->table('operation')->where('host_id', $hostId)->update([
                    'next_at' => $this->now(),
                    'lease_until' => 0,
                    'updated_at' => $this->now(),
                ]);
            }
        });
        $this->step($hostId);
        return $this->table('operation')->where('host_id', $hostId)->find();
    }

    /** Safe customer-facing state. Never returns upstream identifiers, cost or raw errors. */
    public function customer($hostId, $clientId)
    {
        $hostId = (int)$hostId;
        $clientId = (int)$clientId;
        if ($hostId < 1 || $clientId < 1) {
            throw new \DomainException('请先登录');
        }
        $host = Db::name('host')->where('id', $hostId)->where('client_id', $clientId)
            ->where('is_delete', 0)->find();
        $snapshot = $this->table('purchase')->where('host_id', $hostId)
            ->where('client_id', $clientId)->find();
        if (!$host || !$snapshot) {
            throw new \DomainException('无权访问该产品');
        }
        $product = Db::name('product')->where('id', (int)$snapshot['product_id'])->find();
        $operation = $this->table('operation')->where('host_id', $hostId)->find();
        $state = $operation ? (string)$operation['state'] : 'waiting_payment';
        $states = [
            'waiting_payment' => '等待付款',
            'ready' => '等待开通',
            'submitting' => '正在开通',
            'processing' => '正在开通',
            'uncertain' => '正在核对开通结果',
            'manual_review' => '等待管理员处理',
            'failed_confirmed' => '开通失败',
            'delivered' => '已开通',
        ];
        $result = [
            'host_id' => $hostId,
            'state' => $state,
            'state_label' => $states[$state] ?? '处理中',
            'product_name' => $product ? (string)$product['name'] : '',
            'host_name' => (string)$host['name'],
            'host_status' => (string)$host['status'],
            'expires_at' => (int)$host['due_time'],
            'credentials_available' => false,
        ];
        if ($state === 'manual_review' || $state === 'uncertain') {
            $result['notice'] = '开通结果正在核对，请勿重复购买；如长时间未完成，请联系管理员。';
        } elseif ($state === 'failed_confirmed') {
            $result['notice'] = '本次开通未完成，请联系管理员核实处理。';
        }
        if ($state !== 'delivered') {
            return $result;
        }
        $delivery = $this->table('delivery')->where('host_id', $hostId)->find();
        if (!$delivery || $host['status'] !== 'Active') {
            throw new \DomainException('交付资料需管理员核实');
        }
        $result['ip'] = (string)$delivery['ip'];
        $result['port'] = (int)$delivery['port'];
        $result['username'] = (string)$delivery['username'];
        $result['delivery_note'] = (string)$delivery['delivery_note'];
        $result['expires_at'] = (int)$host['due_time'];
        $result['credentials_available'] = $this->now() < (int)$host['due_time'];
        if ($result['credentials_available'] && function_exists('aes_password_decode')) {
            $result['password'] = (string)aes_password_decode((string)$delivery['password_encrypted']);
        }
        return $result;
    }

    public function adminStatus($hostId)
    {
        $operation = $this->table('operation')->where('host_id', (int)$hostId)->find();
        if (!$operation) {
            return null;
        }
        return [
            'state' => (string)$operation['state'],
            'attempts' => (int)$operation['attempts'],
            'polls' => (int)$operation['polls'],
            'last_code' => (string)$operation['last_code'],
            'error_reference' => (string)$operation['error_reference'],
            'upstream_order_id' => (string)$operation['upstream_order_id'],
            'upstream_service_id' => (string)$operation['upstream_service_id'],
            'next_at' => (int)$operation['next_at'],
        ];
    }

    private function amount($value)
    {
        if (!is_numeric($value)) {
            throw new \DomainException('订单金额格式异常');
        }
        $formatted = number_format((float)$value, 2, '.', '');
        if (!preg_match('/^-?[0-9]{1,10}\.[0-9]{2}$/D', $formatted)) {
            throw new \DomainException('订单金额超出范围');
        }
        return $formatted;
    }

    private function compare($left, $right)
    {
        $a = $this->amount($left);
        $b = $this->amount($right);
        return $a === $b ? 0 : ($a > $b ? 1 : -1);
    }

    private function add($left, $right)
    {
        return number_format((float)$this->amount($left) + (float)$this->amount($right), 2, '.', '');
    }
}
