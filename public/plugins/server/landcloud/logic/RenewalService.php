<?php
namespace server\landcloud\logic;

use server\landcloud\lib\RenewalGateway;
use think\facade\Db;

/**
 * One durable operation per paid native renewal item.
 *
 * Native IDCsmart billing remains authoritative for the customer charge. This
 * service only mirrors that paid intent to LandCloud and never creates a bill.
 */
class RenewalService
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

    private function table()
    {
        return Db::name('module_landcloud_renewal');
    }

    public function durationPrice($hostId)
    {
        $hostId = (int)$hostId;
        $host = Db::name('host')->where('id', $hostId)->find();
        if (!$host) {
            throw new \DomainException('产品实例不存在');
        }
        list($host, $purchase, $delivery, $operation, $mapping, $plan) =
            $this->context($hostId, (int)$host['client_id'], false);
        $this->assertNoUnfinishedRenewal($hostId);
        $product = Db::name('product')->where('id', (int)$purchase['product_id'])->find();
        if (!$product) {
            throw new \DomainException('商品不存在');
        }
        $price = $this->amount($host['renew_amount'] ?? 0);
        if ($this->compare($price, '0.00') <= 0) {
            $price = $this->amount($product['price'] ?? null);
        }
        if ($this->compare($price, '0.00') <= 0) {
            throw new \DomainException('商品续费价格无效');
        }
        $periodDays = $this->periodDays($mapping);
        if ((int)$host['billing_cycle_time'] !== $periodDays * 86400) {
            throw new \DomainException('商品计费周期与原购买记录不一致');
        }
        $siteCurrency = strtoupper((string)configuration('currency_code'));
        if ($siteCurrency === '' || strtoupper((string)$mapping['currency']) !== $siteCurrency) {
            throw new \DomainException('网站币种与上游套餐不一致');
        }
        $cycle = trim((string)$host['billing_cycle_name']);
        if ($cycle === '') {
            $cycle = trim((string)$product['cycle']);
        }
        if ($cycle === '') {
            throw new \DomainException('商品续费周期名称缺失');
        }
        return [
            'billing_cycle' => $cycle,
            'duration' => $periodDays * 86400,
            'price' => $price,
            'base_price' => $price,
            'renew_amount' => $price,
            'force_price' => true,
        ];
    }

    /** Validate the unpaid native renewal without contacting upstream. */
    public function beforePay($orderId)
    {
        $orderId = (int)$orderId;
        $order = Db::name('order')->where('id', $orderId)->find();
        if (!$order || $order['status'] !== 'Unpaid') {
            throw new \DomainException('续费账单状态已变化');
        }
        $items = $this->landcloudRenewalItems($orderId);
        if (!$items) {
            return 0;
        }
        $siteCurrency = strtoupper((string)configuration('currency_code'));
        $sum = '0.00';
        foreach (Db::name('order_item')->where('order_id', $orderId)->select()->toArray() as $item) {
            $sum = $this->add($sum, $item['amount'] ?? 0);
        }
        if ($this->compare($sum, $order['amount']) !== 0) {
            throw new \DomainException('续费账单总额异常');
        }
        foreach ($items as $item) {
            list($host, $purchase, $delivery, $operation, $mapping, $plan) =
                $this->context((int)$item['host_id'], (int)$item['client_id'], false);
            if ((int)$order['client_id'] !== (int)$item['client_id']
                || (int)$item['product_id'] !== (int)$purchase['product_id']
                || (int)$host['order_id'] !== (int)$purchase['order_id']) {
                throw new \DomainException('续费产品归属异常');
            }
            $native = $this->nativeRenewal((int)$item['rel_id'], (int)$host['id']);
            if (!$native || !in_array($native['status'], ['Pending', 'Completed'], true)) {
                throw new \DomainException('原生续费记录不存在');
            }
            $periodDays = $this->periodDays($mapping);
            if ((int)$native['new_billing_cycle_time'] !== $periodDays * 86400) {
                throw new \DomainException('原生续费周期与上游套餐不一致');
            }
            if (strtoupper((string)$mapping['currency']) !== $siteCurrency) {
                throw new \DomainException('网站币种与上游套餐不一致');
            }
            if ($this->compare($item['amount'] ?? null, '0.00') <= 0) {
                throw new \DomainException('续费金额无效');
            }
            $this->assertNoUnfinishedRenewal((int)$host['id']);
        }
        return count($items);
    }

    /**
     * Persist every paid renewal item before any upstream request. This hook is
     * intentionally idempotent and safe when IDCsmart replays order_paid.
     */
    public function paid($orderId)
    {
        $orderId = (int)$orderId;
        $order = Db::name('order')->where('id', $orderId)->find();
        if (!$order || $order['status'] !== 'Paid') {
            return 0;
        }
        $items = $this->landcloudRenewalItems($orderId);
        foreach ($items as $item) {
            $this->seedPaidItem($orderId, $item);
        }
        return count($items);
    }

    /**
     * Finish local native-renewal adoption and perform one bounded upstream
     * step for each paid item in an order.
     */
    public function reconcileOrder($orderId, $allowNetwork)
    {
        $ids = $this->table()->where('order_id', (int)$orderId)
            ->whereIn('state', [
                'awaiting_native',
                'manual_review',
                'ready',
                'submitting',
                'processing',
                'uncertain',
            ])
            ->order('id', 'asc')->column('id');
        return $this->reconcileRows($ids, $allowNetwork);
    }

    public function reconcileHost($hostId, $allowNetwork)
    {
        $ids = $this->table()->where('host_id', (int)$hostId)
            ->whereIn('state', [
                'awaiting_native',
                'manual_review',
                'failed_confirmed',
                'ready',
                'submitting',
                'processing',
                'uncertain',
            ])
            ->order('id', 'asc')->column('id');
        return $this->reconcileRows($ids, $allowNetwork);
    }

    private function reconcileRows(array $ids, $allowNetwork)
    {
        $handled = 0;
        foreach ($ids as $id) {
            try {
                $row = $this->row((int)$id);
                if ($this->canSynchronizeNative($row)) {
                    $row = $this->synchronizeNative((int)$id);
                } elseif ($allowNetwork && $this->canReconcileCalendarMonth($row)) {
                    $this->reconcileCalendarMonth((int)$id);
                    $row = $this->row((int)$id);
                } elseif ($allowNetwork && $row['state'] === 'failed_confirmed') {
                    $this->reconcileConfirmedFailure((int)$id);
                    $row = $this->row((int)$id);
                }
                if ($allowNetwork
                    && in_array($row['state'], ['ready', 'submitting', 'processing', 'uncertain'], true)) {
                    $this->step((int)$id);
                }
                $handled++;
            } catch (\Throwable $e) {
                error_log('LandCloud renewal reconciliation will retry.');
            }
        }
        return $handled;
    }

    /**
     * A downstream-paid renewal can be rejected by the supplier because its
     * wallet is empty. An administrator may later renew the supplier service
     * manually. Pulling the host then closes the local task from read-only
     * supplier evidence without submitting another renewal.
     */
    private function reconcileConfirmedFailure($id)
    {
        $row = $this->row((int)$id);
        if ($row['state'] !== 'failed_confirmed') {
            return;
        }
        $snapshot = $this->payload($row);
        try {
            $service = $this->gateway($snapshot)->service((string)$snapshot['upstream_service_id']);
            $decision = RenewalRules::classifyService($snapshot, $service);
        } catch (\Throwable $e) {
            return;
        }
        if ($decision['state'] === 'delivered') {
            $this->completeFromReadOnly((int)$id, $decision['confirmed_expiry']);
        }
    }

    private function canReconcileCalendarMonth(array $row)
    {
        return $row['state'] === 'manual_review'
            && (string)$row['last_code'] === 'UPSTREAM_EXPIRY_CHANGED'
            && (int)$row['expected_expiry'] > 0
            && (int)$row['attempts'] > 0
            && (int)$row['submitted_at'] > 0;
    }

    private function reconcileCalendarMonth($id)
    {
        $row = $this->row((int)$id);
        $snapshot = $this->payload($row);
        try {
            $decision = RenewalRules::classifyService(
                $snapshot,
                $this->gateway($snapshot)->service((string)$snapshot['upstream_service_id'])
            );
        } catch (\Throwable $e) {
            return;
        }
        if ($decision['state'] === 'delivered') {
            $this->completeFromReadOnly((int)$id, $decision['confirmed_expiry']);
        }
    }

    public function adoptNative($hostId, $orderId = 0)
    {
        $hostId = (int)$hostId;
        $orderId = (int)$orderId;
        $query = $this->renewalItems()
            ->join('order o', 'o.id=i.order_id')
            ->where('i.host_id', $hostId)
            ->where('o.status', 'Paid');
        if ($orderId > 0) {
            $query->where('i.order_id', $orderId);
        }
        $item = $query->order('i.id', 'desc')->find();
        if (!$item) {
            throw new \DomainException('未找到已付款的原生续费订单');
        }
        $id = $this->seedPaidItem((int)$item['order_id'], $item);
        $this->synchronizeNative($id);
        return $this->row($id);
    }

    private function seedPaidItem($orderId, array $item)
    {
        $existing = $this->table()->where('item_id', (int)$item['id'])->find();
        if ($existing) {
            return (int)$existing['id'];
        }
        return Db::transaction(function () use ($orderId, $item) {
            $order = Db::name('order')->where('id', (int)$orderId)->lock(true)->find();
            $host = Db::name('host')->where('id', (int)$item['host_id'])->lock(true)->find();
            $existing = $this->table()->where('item_id', (int)$item['id'])->lock(true)->find();
            if ($existing) {
                return (int)$existing['id'];
            }
            if (!$order || $order['status'] !== 'Paid'
                || !$host || (int)$order['client_id'] !== (int)$item['client_id']
                || (int)$host['client_id'] !== (int)$item['client_id']) {
                throw new \DomainException('续费账单或产品归属异常');
            }
            list($host, $purchase, $delivery, $operation, $mapping, $plan) =
                $this->context((int)$item['host_id'], (int)$item['client_id'], true);
            $native = $this->nativeRenewal((int)$item['rel_id'], (int)$host['id']);
            $periodDays = $this->periodDays($mapping);
            if ((int)$item['product_id'] !== (int)$purchase['product_id']
                || !$native
                || (int)$native['new_billing_cycle_time'] !== $periodDays * 86400
                || $this->compare($item['amount'] ?? null, '0.00') <= 0) {
                throw new \DomainException('原生续费记录、周期或金额异常');
            }
            $expected = 0;
            $state = 'awaiting_native';
            $code = 'PAYMENT_CONFIRMED';
            if ($native['status'] === 'Completed') {
                $expected = (int)$host['due_time'];
                if ($expected > (int)$delivery['expires_at']
                    && $expected - (int)$delivery['expires_at'] === $periodDays * 86400) {
                    $state = 'ready';
                    $code = 'NATIVE_RENEWAL_COMPLETED';
                }
            }
            $other = $this->table()->where('host_id', (int)$host['id'])
                ->where('item_id', '<>', (int)$item['id'])
                ->where('state', '<>', 'delivered')->lock(true)->find();
            if ($other) {
                $state = 'manual_review';
                $code = 'DUPLICATE_PAID_RENEWAL';
            }
            $now = $this->now();
            $snapshot = [
                'host_id' => (int)$host['id'],
                'client_id' => (int)$host['client_id'],
                'order_id' => (int)$orderId,
                'item_id' => (int)$item['id'],
                'native_renew_id' => (int)$native['id'],
                'product_id' => (int)$purchase['product_id'],
                'server_id' => (int)$purchase['server_id'],
                'plan_id' => (string)$mapping['plan_id'],
                'currency' => strtoupper((string)$mapping['currency']),
                'period_days' => $periodDays,
                'price' => $this->amount($item['amount']),
                'upstream_service_id' => (string)$delivery['upstream_service_id'],
                'before_expiry' => (int)$delivery['expires_at'],
                'expected_expiry' => $expected,
            ];
            return (int)$this->table()->insertGetId([
                'host_id' => (int)$host['id'],
                'client_id' => (int)$host['client_id'],
                'order_id' => (int)$orderId,
                'item_id' => (int)$item['id'],
                'native_renew_id' => (int)$native['id'],
                'request_key' => 'l2r-' . bin2hex(random_bytes(16)),
                'upstream_service_id' => (string)$delivery['upstream_service_id'],
                'payload' => json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'before_expiry' => (int)$delivery['expires_at'],
                'expected_expiry' => $expected,
                'state' => $state,
                'attempts' => 0,
                'polls' => 0,
                'submitted_at' => 0,
                'lease_token' => '',
                'lease_until' => 0,
                'next_at' => $now,
                'last_code' => $code,
                'error_reference' => '',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });
    }

    /** Fill the expected expiry after IDCsmart's native renewal callback. */
    public function synchronizeNative($id)
    {
        $id = (int)$id;
        $row = $this->row($id);
        if (!$this->canSynchronizeNative($row)) {
            return $row;
        }
        return Db::transaction(function () use ($id) {
            $row = $this->table()->where('id', $id)->lock(true)->find();
            if (!$row || !$this->canSynchronizeNative($row)) {
                return $row ?: $this->row($id);
            }
            $snapshot = $this->payload($row);
            $native = $this->nativeRenewal((int)$row['native_renew_id'], (int)$row['host_id']);
            if (!$native || $native['status'] !== 'Completed') {
                return $row;
            }
            list($host, $purchase, $delivery, $operation, $mapping, $plan) =
                $this->context((int)$row['host_id'], (int)$row['client_id'], true, true);
            $periodDays = $this->periodDays($mapping);
            $before = (int)$delivery['expires_at'];
            $expected = (int)$host['due_time'];
            if ((int)$native['new_billing_cycle_time'] !== $periodDays * 86400) {
                $this->mark($id, 'manual_review', 'NATIVE_EXPIRY_CONFLICT');
                return $this->row($id);
            }
            if ($expected <= $before || $expected - $before !== $periodDays * 86400) {
                $expected = $this->restoreNativeExpiry($row, $before, $periodDays);
                if ($expected < 1) {
                    $this->mark($id, 'manual_review', 'NATIVE_EXPIRY_CONFLICT');
                    return $this->row($id);
                }
            }
            $other = $this->table()->where('host_id', (int)$row['host_id'])
                ->where('id', '<>', $id)->where('state', '<>', 'delivered')->lock(true)->find();
            if ($other) {
                $this->mark($id, 'manual_review', 'DUPLICATE_PAID_RENEWAL');
                return $this->row($id);
            }
            $snapshot['expected_expiry'] = $expected;
            $this->table()->where('id', $id)->whereIn('state', ['awaiting_native', 'manual_review'])->update([
                'expected_expiry' => $expected,
                'payload' => json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'state' => 'ready',
                'next_at' => $this->now(),
                'last_code' => 'NATIVE_RENEWAL_COMPLETED',
                'updated_at' => $this->now(),
            ]);
            return $this->row($id);
        });
    }

    /**
     * Only adopt manual-review rows created by the old pull regression. A real
     * upstream conflict remains unchanged and still requires an administrator.
     */
    private function canSynchronizeNative(array $row)
    {
        if ($row['state'] === 'awaiting_native') {
            return true;
        }
        return $row['state'] === 'manual_review'
            && (string)$row['last_code'] === 'NATIVE_EXPIRY_CONFLICT'
            && (int)$row['expected_expiry'] === 0
            && (int)$row['attempts'] === 0
            && (int)$row['submitted_at'] === 0;
    }

    /**
     * Recover due_time if a legacy upstream pull moved it backwards. The paid
     * native renewal and original delivery expiry are both immutable evidence.
     */
    private function restoreNativeExpiry(array $row, $before, $periodDays)
    {
        $order = Db::name('order')->where('id', (int)$row['order_id'])->find();
        $paidAt = (int)($order['pay_time'] ?? 0);
        if ($paidAt < 1) {
            return 0;
        }
        $expected = $before > $paidAt
            ? $before + $periodDays * 86400
            : $paidAt + $periodDays * 86400;
        if ($expected <= $before
            || ($before > $paidAt && $expected - $before !== $periodDays * 86400)) {
            return 0;
        }
        Db::name('host')->where('id', (int)$row['host_id'])->update([
            'due_time' => $expected,
            'update_time' => $this->now(),
        ]);
        return $expected;
    }

    public function step($id, $force = false)
    {
        $id = (int)$id;
        $row = $this->table()->where('id', $id)->find();
        if (!$row || !in_array($row['state'], ['ready', 'submitting', 'processing', 'uncertain'], true)
            || (int)$row['lease_until'] > $this->now()
            || (!$force && (int)$row['next_at'] > $this->now())) {
            return;
        }
        $snapshot = $this->payload($row);
        try {
            $gateway = $this->gateway($snapshot);
        } catch (\Throwable $e) {
            $this->mark($id, $row['state'], 'SOURCE_UNAVAILABLE', $this->now() + 300);
            return;
        }

        if ($row['state'] === 'submitting') {
            $this->mark($id, 'uncertain', 'SUBMIT_LEASE_EXPIRED', $this->now() + 300);
            return;
        }

        if ($row['state'] === 'ready') {
            try {
                $service = $gateway->service((string)$snapshot['upstream_service_id']);
                $decision = RenewalRules::preflight($snapshot, $service);
            } catch (\Throwable $e) {
                $this->mark($id, 'ready', 'UPSTREAM_READ_PENDING', $this->now() + 300);
                return;
            }
            if ($decision['state'] === 'delivered') {
                $this->completeFromReadOnly($id, $decision['confirmed_expiry']);
                return;
            }
            if (in_array($decision['state'], ['manual_review', 'failed_confirmed'], true)) {
                $this->mark($id, $decision['state'], $decision['code']);
                return;
            }
            if ($decision['state'] !== 'submit') {
                $this->mark($id, 'ready', $decision['code'], $this->now() + 60);
                return;
            }
            $token = bin2hex(random_bytes(16));
            $claimed = Db::transaction(function () use ($id, $token) {
                $row = $this->table()->where('id', $id)->lock(true)->find();
                if (!$row || $row['state'] !== 'ready' || (int)$row['attempts'] !== 0
                    || (int)$row['lease_until'] > $this->now()) {
                    return false;
                }
                $this->authority($row, true);
                return $this->table()->where('id', $id)->where('state', 'ready')
                    ->where('attempts', 0)->update([
                        'state' => 'submitting',
                        'attempts' => 1,
                        'submitted_at' => $this->now(),
                        'lease_token' => $token,
                        'lease_until' => $this->now() + 180,
                        'next_at' => $this->now() + 180,
                        'last_code' => 'SUBMITTING',
                        'updated_at' => $this->now(),
                    ]) === 1;
            });
            if (!$claimed) {
                return;
            }
            try {
                $accepted = $gateway->renew(
                    (string)$snapshot['upstream_service_id'],
                    (string)$row['request_key']
                );
                if ((string)$accepted['service']['id'] !== (string)$snapshot['upstream_service_id']
                    || (string)$accepted['service']['plan_id'] !== (string)$snapshot['plan_id']) {
                    $this->finishToken($id, $token, 'manual_review', 'RENEWAL_RESPONSE_CONFLICT');
                    return;
                }
                $decision = RenewalRules::classifyService($snapshot, $accepted['service']);
                $acceptedIds = [
                    'upstream_request_id' => (string)$accepted['request_id'],
                    'upstream_task_id' => (string)$accepted['task_id'],
                    'next_at' => $this->now() + 30,
                ];
                if ($decision['state'] === 'delivered') {
                    $this->finishToken($id, $token, 'processing', 'RENEWAL_ACCEPTED', $acceptedIds);
                    $this->completeFromReadOnly($id, $decision['confirmed_expiry']);
                    return;
                }
                if (in_array($decision['state'], ['failed_confirmed', 'manual_review'], true)) {
                    $this->finishToken(
                        $id,
                        $token,
                        $decision['state'],
                        $decision['code'],
                        $acceptedIds
                    );
                    return;
                }
                $this->finishToken($id, $token, 'processing', 'RENEWAL_ACCEPTED', $acceptedIds);
            } catch (\Throwable $e) {
                if (RenewalRules::confirmedRejection($e)) {
                    $this->finishToken($id, $token, 'failed_confirmed', 'UPSTREAM_REJECTED');
                } else {
                    $this->finishToken($id, $token, 'uncertain', 'SUBMIT_UNCONFIRMED', [
                        'next_at' => $this->now() + 60,
                    ]);
                }
            }
            return;
        }

        $token = bin2hex(random_bytes(16));
        $claimed = $this->table()->where('id', $id)
            ->whereIn('state', ['processing', 'uncertain'])
            ->where('lease_until', '<=', $this->now())
            ->update([
                'lease_token' => $token,
                'lease_until' => $this->now() + 180,
                'updated_at' => $this->now(),
            ]) === 1;
        if (!$claimed) {
            return;
        }
        $this->poll($id, $token, $gateway);
    }

    private function poll($id, $token, RenewalGateway $gateway)
    {
        $row = $this->table()->where('id', $id)->where('lease_token', $token)->find();
        if (!$row) {
            return;
        }
        $snapshot = $this->payload($row);
        try {
            $taskFailed = false;
            if ((string)$row['upstream_task_id'] !== '') {
                $task = $gateway->task((string)$row['upstream_task_id']);
                if ((string)$task['id'] !== (string)$row['upstream_task_id']
                    || ((string)$task['service_id'] !== ''
                        && (string)$task['service_id'] !== (string)$snapshot['upstream_service_id'])) {
                    $this->finishToken($id, $token, 'manual_review', 'TASK_IDENTITY_CONFLICT');
                    return;
                }
                $taskFailed = $task['status'] === 'failed';
            }
            // The final service read is authoritative even when a task says completed.
            $service = $gateway->service((string)$snapshot['upstream_service_id']);
            $decision = RenewalRules::classifyService($snapshot, $service);
            if ($taskFailed && $decision['state'] !== 'delivered') {
                $this->finishToken($id, $token, 'failed_confirmed', 'UPSTREAM_TASK_FAILED', [
                    'polls' => (int)$row['polls'] + 1,
                    'error_reference' => (string)($task['error_reference'] ?? ''),
                ]);
                return;
            }
            if ($decision['state'] === 'delivered') {
                $this->completeFromReadOnly($id, $decision['confirmed_expiry']);
                return;
            }
            if (in_array($decision['state'], ['failed_confirmed', 'manual_review'], true)) {
                $this->finishToken($id, $token, $decision['state'], $decision['code']);
                return;
            }
            $polls = (int)$row['polls'] + 1;
            if ($polls >= 48 || $this->now() - (int)$row['submitted_at'] >= 86400) {
                $this->finishToken($id, $token, 'manual_review', 'RECONCILIATION_LIMIT', ['polls' => $polls]);
                return;
            }
            $this->finishToken($id, $token, $row['state'], $decision['code'], [
                'polls' => $polls,
                'next_at' => $this->now() + min(1800, 60 * (2 ** min($polls, 5))),
            ]);
        } catch (\Throwable $e) {
            $this->finishToken($id, $token, $row['state'], 'UPSTREAM_LOOKUP_RETRY', [
                'next_at' => $this->now() + 180,
            ]);
        }
    }

    private function completeFromReadOnly($id, $confirmedExpiry)
    {
        Db::transaction(function () use ($id, $confirmedExpiry) {
            $row = $this->table()->where('id', $id)->lock(true)->find();
            if (!$row || $row['state'] === 'delivered') {
                return;
            }
            $snapshot = $this->payload($row);
            $this->authority($row, true);
            $expected = (int)$snapshot['expected_expiry'];
            if ((int)$confirmedExpiry < $expected
                || (int)$confirmedExpiry - $expected > RenewalRules::MAX_CALENDAR_MONTH_EXTRA) {
                $this->mark($id, 'manual_review', 'FINAL_EXPIRY_CONFLICT');
                return;
            }
            $delivery = Db::name('module_landcloud_delivery')->where('host_id', (int)$row['host_id'])->lock(true)->find();
            if (!$delivery
                || (string)$delivery['upstream_service_id'] !== (string)$snapshot['upstream_service_id']
                || abs((int)$delivery['expires_at'] - (int)$snapshot['before_expiry']) > RenewalRules::EXPIRY_TOLERANCE) {
                $this->mark($id, 'manual_review', 'LOCAL_DELIVERY_CHANGED');
                return;
            }
            $confirmedExpiry = (int)$confirmedExpiry;
            Db::name('module_landcloud_delivery')->where('host_id', (int)$row['host_id'])
                ->update(['expires_at' => $confirmedExpiry]);
            // Native IDCsmart owns the paid period. Align the final local expiry
            // with the confirmed upstream value when calendar-month billing adds
            // at most one day beyond the advertised 30-day period.
            Db::name('host')->where('id', (int)$row['host_id'])->update([
                'due_time' => $confirmedExpiry,
                'update_time' => $this->now(),
            ]);
            $this->table()->where('id', $id)->update([
                'state' => 'delivered',
                'lease_token' => '',
                'lease_until' => 0,
                'next_at' => $this->now(),
                'last_code' => 'RENEWED',
                'error_reference' => '',
                'updated_at' => $this->now(),
            ]);
        });
    }

    public function tick()
    {
        $adopted = $this->adoptRecentPaidRenewals($this->now() - 7 * 86400);
        $awaiting = $this->table()->whereIn('state', ['awaiting_native', 'manual_review'])
            ->where(function ($query) {
                $query->where('state', 'awaiting_native')->whereOr(function ($legacy) {
                    $legacy->where('state', 'manual_review')
                        ->where('last_code', 'NATIVE_EXPIRY_CONFLICT')
                        ->where('expected_expiry', 0)
                        ->where('attempts', 0)
                        ->where('submitted_at', 0);
                });
            })
            ->order('id')->limit(20)->column('id');
        foreach ($awaiting as $id) {
            try {
                $this->synchronizeNative((int)$id);
            } catch (\Throwable $e) {
                error_log('LandCloud renewal is waiting for the native IDCsmart callback.');
            }
        }
        $ids = $this->table()->whereIn('state', ['ready', 'submitting', 'processing', 'uncertain'])
            ->where('next_at', '<=', $this->now())
            ->where('lease_until', '<=', $this->now())
            ->order('next_at', 'asc')->limit(10)->column('id');
        $started = microtime(true);
        foreach ($ids as $id) {
            if (microtime(true) - $started > 40) {
                break;
            }
            try {
                $this->step((int)$id);
            } catch (\Throwable $e) {
                $this->mark((int)$id, 'uncertain', 'LOCAL_RETRY_REQUIRED', $this->now() + 300);
            }
        }
        return $adopted + count($awaiting) + count($ids);
    }

    /**
     * Native IDCsmart auto-renewal can mark the local renewal paid without
     * emitting the regular order_paid hook. Adopt only recent paid renewal
     * items that have no durable module task yet, so an out-of-band historical
     * renewal is never submitted again.
     */
    private function adoptRecentPaidRenewals($since)
    {
        try {
            $items = $this->renewalItems()
                ->join('order o', 'o.id=i.order_id')
                ->join('addon_idcsmart_renew r', 'r.id=i.rel_id')
                ->leftJoin('module_landcloud_renewal m', 'm.item_id=i.id')
                ->where('o.status', 'Paid')
                ->where('o.pay_time', '>=', (int)$since)
                ->where('r.status', 'Completed')
                ->whereNull('m.id')
                ->order('i.id', 'asc')
                ->field('i.*')
                ->select()->toArray();
        } catch (\Throwable $e) {
            return 0;
        }
        $count = 0;
        foreach ($items as $item) {
            try {
                $this->seedPaidItem((int)$item['order_id'], $item);
                $count++;
            } catch (\Throwable $e) {
                error_log('LandCloud paid auto-renewal requires local reconciliation.');
            }
        }
        return $count;
    }

    public function latest($id)
    {
        return $this->publicRow($this->row((int)$id));
    }

    public function adminStatus($hostId)
    {
        $rows = $this->table()->where('host_id', (int)$hostId)->order('id', 'desc')
            ->field('id,state,attempts,polls,last_code,error_reference,upstream_request_id,upstream_task_id,before_expiry,expected_expiry,next_at,updated_at')
            ->limit(5)->select()->toArray();
        return array_map([$this, 'publicRow'], $rows);
    }

    private function context($hostId, $clientId, $allowNativeExtension, $lock = false)
    {
        if ($hostId < 1 || $clientId < 1) {
            throw new \DomainException('请登录并选择本人的产品');
        }
        $host = Db::name('host')->where('id', $hostId)->where('client_id', $clientId)->lock($lock)->find();
        $purchase = Db::name('module_landcloud_purchase')->where('host_id', $hostId)->find();
        $delivery = Db::name('module_landcloud_delivery')->where('host_id', $hostId)->find();
        $operation = Db::name('module_landcloud_operation')->where('host_id', $hostId)->find();
        if (!$host || !$purchase || !$delivery || !$operation
            || (int)$host['is_delete'] !== 0 || (int)$host['is_sub'] !== 0 || (int)$host['is_ontrial'] !== 0
            || !in_array($host['status'], ['Active', 'Suspended'], true)
            || $host['billing_cycle'] !== 'recurring_prepayment'
            || (int)$host['product_id'] !== (int)$purchase['product_id']
            || (int)$host['order_id'] !== (int)$purchase['order_id']
            || (int)$delivery['server_id'] !== (int)$purchase['server_id']
            || (string)$delivery['upstream_service_id'] === ''
            || (string)$operation['upstream_service_id'] !== (string)$delivery['upstream_service_id']
            || $operation['state'] !== 'delivered'
            || (!$allowNativeExtension && (int)$host['due_time'] !== (int)$delivery['expires_at'])) {
            throw new \DomainException('产品归属、交付状态或到期时间需核实');
        }
        $original = Db::name('order')->where('id', (int)$purchase['order_id'])->find();
        if (!$original || $original['status'] !== 'Paid'
            || $this->compare($original['refund_amount'], '0.00') !== 0
            || (int)$original['is_refund'] !== 0 || (int)$original['is_recycle'] !== 0
            || (int)$original['client_id'] !== $clientId) {
            throw new \DomainException('原购买账单需核实');
        }
        $product = Db::name('product')->where('id', (int)$purchase['product_id'])->find();
        $mapping = NativePurchaseBinding::resolve($host, $product);
        $server = Db::name('server')->where('id', (int)$purchase['server_id'])->find();
        if (!$product || $product['type'] !== 'server'
            || (int)$product['auto_setup'] !== 0 || (int)$product['natural_month_prepaid'] !== 0
            || !$mapping || (int)$mapping['server_id'] !== (int)$purchase['server_id']
            || $mapping['plan_id'] !== $purchase['plan_id'] || !$server || $server['module'] !== 'landcloud'
            || (int)$server['status'] !== 1 || (int)$server['upstream_use'] !== 0) {
            throw new \DomainException('商品或上游接口已停用或被更换');
        }
        $plan = json_decode((string)$purchase['plan_snapshot'], true);
        if (!is_array($plan) || (string)($plan['id'] ?? '') !== (string)$mapping['plan_id']
            || strtoupper((string)($plan['currency'] ?? '')) !== strtoupper((string)$mapping['currency'])) {
            throw new \DomainException('原购买套餐快照无效');
        }
        return [$host, $purchase, $delivery, $operation, $mapping, $plan];
    }

    private function authority(array $row, $paid)
    {
        $snapshot = $this->payload($row);
        $order = Db::name('order')->where('id', (int)$row['order_id'])->lock(true)->find();
        $item = Db::name('order_item')->where('id', (int)$row['item_id'])->lock(true)->find();
        $native = $this->nativeRenewal((int)$row['native_renew_id'], (int)$row['host_id']);
        if (!$order || !$item || !$native
            || $order['status'] !== ($paid ? 'Paid' : 'Unpaid')
            || $this->compare($order['refund_amount'], '0.00') !== 0
            || (int)$order['is_refund'] !== 0 || (int)$order['is_recycle'] !== 0
            || ($paid && $this->compare($order['amount_unpaid'], '0.00') !== 0)
            || $item['type'] !== 'renew'
            || (int)$item['host_id'] !== (int)$row['host_id']
            || (int)$item['client_id'] !== (int)$row['client_id']
            || (int)$item['rel_id'] !== (int)$row['native_renew_id']
            || $native['status'] !== 'Completed') {
            throw new \DomainException('续费账单、子项或原生续费记录需核实');
        }
        $sum = '0.00';
        foreach (Db::name('order_item')->where('order_id', (int)$row['order_id'])->lock(true)->select()->toArray() as $line) {
            $sum = $this->add($sum, $line['amount'] ?? 0);
        }
        if ($this->compare($sum, $order['amount']) !== 0
            || $this->compare($item['amount'] ?? null, $snapshot['price'] ?? null) !== 0) {
            throw new \DomainException('续费账单金额已变化');
        }
        list($host, $purchase, $delivery, $operation, $mapping, $plan) =
            $this->context((int)$row['host_id'], (int)$row['client_id'], true, true);
        $periodDays = $this->periodDays($mapping);
        if ((string)$delivery['upstream_service_id'] !== (string)$snapshot['upstream_service_id']
            || (string)$mapping['plan_id'] !== (string)$snapshot['plan_id']
            || (int)$delivery['expires_at'] !== (int)$snapshot['before_expiry']
            || (int)$host['due_time'] !== (int)$snapshot['expected_expiry']
            || (int)$native['new_billing_cycle_time'] !== $periodDays * 86400) {
            throw new \DomainException('续费实例、套餐或有效期已变化');
        }
        return $snapshot;
    }

    private function gateway(array $snapshot)
    {
        $gateway = call_user_func($this->gatewayFactory, (int)$snapshot['server_id']);
        if (!$gateway instanceof RenewalGateway) {
            throw new \DomainException('续费网关不可用');
        }
        return $gateway;
    }

    private function landcloudRenewalItems($orderId)
    {
        try {
            return $this->renewalItems()->where('i.order_id', (int)$orderId)->select()->toArray();
        } catch (\Throwable $e) {
            // IDCsmart can discover the hook files before the first KT interface is installed.
            if (strpos($e->getMessage(), '1146') === false
                || strpos($e->getMessage(), 'module_landcloud_purchase') === false) {
                throw $e;
            }
            return Db::name('order_item')->alias('i')->join('host h', 'h.id=i.host_id')
                ->join('server s', 's.id=h.server_id')->where('s.module', 'landcloud')
                ->where('i.type', 'renew')->where('i.order_id', (int)$orderId)->field('i.*')->select()->toArray();
        }
    }

    private function renewalItems()
    {
        return Db::name('order_item')->alias('i')
            ->join('host h', 'h.id=i.host_id')
            ->leftJoin('server s', 's.id=h.server_id')
            ->leftJoin('module_landcloud_purchase k', 'k.host_id=h.id')
            ->where('i.type', 'renew')
            ->where(function ($query) {
                $query->where('s.module', 'landcloud')->whereOr('k.host_id', '>', 0);
            })
            ->field('i.*');
    }

    private function nativeRenewal($id, $hostId)
    {
        return Db::name('addon_idcsmart_renew')->where('id', (int)$id)
            ->where('host_id', (int)$hostId)->find();
    }

    private function assertNoUnfinishedRenewal($hostId)
    {
        $row = $this->table()->where('host_id', (int)$hostId)
            ->where('state', '<>', 'delivered')->find();
        if ($row) {
            throw new \DomainException('该产品已有未完成或待核实的续费，请先处理原续费');
        }
    }

    private function payload(array $row)
    {
        $snapshot = json_decode((string)$row['payload'], true);
        if (!is_array($snapshot)
            || (int)($snapshot['host_id'] ?? 0) !== (int)$row['host_id']
            || (string)($snapshot['upstream_service_id'] ?? '') !== (string)$row['upstream_service_id']
            || (int)($snapshot['before_expiry'] ?? 0) !== (int)$row['before_expiry']) {
            throw new \DomainException('续费任务快照无效');
        }
        return $snapshot;
    }

    private function row($id)
    {
        $row = $this->table()->where('id', (int)$id)->find();
        if (!$row) {
            throw new \DomainException('续费任务不存在');
        }
        return $row;
    }

    private function finishToken($id, $token, $state, $code, array $extra = [])
    {
        $data = array_merge([
            'state' => $state,
            'lease_token' => '',
            'lease_until' => 0,
            'last_code' => substr((string)$code, 0, 48),
            'updated_at' => $this->now(),
        ], $extra);
        return $this->table()->where('id', (int)$id)->where('lease_token', $token)
            ->update($data) === 1;
    }

    private function mark($id, $state, $code, $nextAt = null)
    {
        $data = [
            'state' => $state,
            'lease_token' => '',
            'lease_until' => 0,
            'last_code' => substr((string)$code, 0, 48),
            'updated_at' => $this->now(),
        ];
        if ($nextAt !== null) {
            $data['next_at'] = (int)$nextAt;
        }
        $this->table()->where('id', (int)$id)->update($data);
    }

    private function publicRow(array $row)
    {
        return [
            'id' => (int)$row['id'],
            'host_id' => (int)$row['host_id'],
            'order_id' => (int)$row['order_id'],
            'state' => (string)$row['state'],
            'attempts' => (int)$row['attempts'],
            'polls' => (int)$row['polls'],
            'last_code' => (string)$row['last_code'],
            'error_reference' => (string)($row['error_reference'] ?? ''),
            'upstream_request_id' => (string)($row['upstream_request_id'] ?? ''),
            'upstream_task_id' => (string)($row['upstream_task_id'] ?? ''),
            'before_expiry' => (int)$row['before_expiry'],
            'expected_expiry' => (int)$row['expected_expiry'],
            'next_at' => (int)$row['next_at'],
            'updated_at' => (int)$row['updated_at'],
        ];
    }

    private function periodDays(array $mapping)
    {
        $days = (int)$mapping['period_days'];
        if ($days < 1) {
            $days = (int)$mapping['billing_months'] * 30;
        }
        if ($days < 1 || $days > 3660) {
            throw new \DomainException('上游续费周期无效');
        }
        return $days;
    }

    private function amount($value)
    {
        if (!is_numeric($value)) {
            throw new \DomainException('续费金额格式异常');
        }
        $formatted = number_format((float)$value, 2, '.', '');
        if (!preg_match('/^-?[0-9]{1,10}\.[0-9]{2}$/D', $formatted)) {
            throw new \DomainException('续费金额超出范围');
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
