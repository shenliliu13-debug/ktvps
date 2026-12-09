<?php
namespace server\landcloud\logic;

use server\landcloud\lib\UpgradeGateway;
use think\facade\Cache;
use think\facade\Db;

/**
 * Native IDCsmart upgrade billing with a durable post-payment upstream worker.
 */
class UpgradeService
{
    const LEASE_SECONDS = 120;
    const QUOTE_RETRY_SECONDS = 120;
    const POLL_SECONDS = 30;
    const MAX_POLLS = 288;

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
        return Db::name('module_landcloud_upgrade');
    }

    public function preview($hostId, $clientId, array $input)
    {
        $context = $this->context((int)$hostId, (int)$clientId);
        $configoption = ComputePresetConfig::nativeUpgradeConfigoption(
            (int)$context['product']['id'],
            $input
        );
        $target = ComputePresetConfig::resolveUpgradeInput(
            (int)$context['product']['id'],
            $configoption,
            $context['plan']
        );
        $current = ComputePresetConfig::resolveSelection(
            (int)$context['host']['id'],
            (int)$context['product']['id'],
            $context['plan']
        );
        if ($current !== null && (string)$current['id'] === (string)$target['preset']['id']) {
            return [
                'price' => '0.00',
                'renew_price' => '0.00',
                'cores' => (int)$target['preset']['cores'],
                'memory_gb' => (int)$target['preset']['memory_gb'],
                'remaining_days' => 0,
                'requires_force_stop' => false,
                'no_change' => true,
            ];
        }
        $prepared = $this->quote($context, $target);
        return [
            'price' => UpgradeRules::amount($prepared['customer_due_cents']),
            'renew_price' => UpgradeRules::amount($prepared['customer_renew_cents']),
            'cores' => (int)$prepared['quote']['to']['cores'],
            'memory_gb' => (int)$prepared['quote']['to']['memory_gb'],
            'remaining_days' => (int)$prepared['quote']['remaining_days'],
            'requires_force_stop' => !empty($prepared['quote']['requires_force_stop']),
        ];
    }

    /**
     * Prepare a quote for the module wrapper which then invokes IDCsmart's
     * native upgradeConfig() method. No local or upstream write is made here.
     */
    public function prepareNativeOrder($hostId, $clientId, array $input)
    {
        $context = $this->context((int)$hostId, (int)$clientId);
        $this->assertNoOpenUpgrade((int)$hostId, 0);
        $configoption = ComputePresetConfig::nativeUpgradeConfigoption(
            (int)$context['product']['id'],
            $input
        );
        $target = ComputePresetConfig::resolveUpgradeInput(
            (int)$context['product']['id'],
            $configoption,
            $context['plan']
        );
        return $this->quote($context, $target);
    }

    /**
     * Capture and reconcile the native upgrade order created by IDCsmart core.
     * A prepared quote is used when the module wrapper initiated the request;
     * direct native calls still get a server-side fallback quote.
     */
    public function captureOrder($orderId, array $prepared = null)
    {
        $orderId = (int)$orderId;
        if ($orderId < 1) {
            return 0;
        }
        $order = Db::name('order')->where('id', $orderId)->find();
        if (!$order || $order['type'] !== 'upgrade'
            || !in_array($order['status'], ['Unpaid', 'Paid'], true)) {
            return 0;
        }
        $native = Db::name('upgrade')->where('order_id', $orderId)
            ->where('type', 'config_option')->find();
        if (!$native) {
            return 0;
        }
        if ($this->table()->where('order_id', $orderId)->find()) {
            return 0;
        }

        $hostId = (int)$native['host_id'];
        $clientId = (int)$order['client_id'];
        if ($prepared === null) {
            $data = json_decode((string)$native['data'], true);
            $configoption = is_array($data) && isset($data['configoption']) && is_array($data['configoption'])
                ? $data['configoption'] : [];
            $context = $this->context($hostId, $clientId);
            $target = ComputePresetConfig::resolveUpgradeInput(
                (int)$context['product']['id'],
                ComputePresetConfig::nativeUpgradeConfigoption(
                    (int)$context['product']['id'],
                    ['configoption' => $configoption]
                ),
                $context['plan']
            );
            $prepared = $this->quote($context, $target);
        }
        if ((int)$prepared['context']['host']['id'] !== $hostId
            || (int)$prepared['context']['host']['client_id'] !== $clientId) {
            throw new \DomainException('升级报价与原生订单归属不一致');
        }
        $this->assertNoOpenUpgrade($hostId, $orderId);

        return Db::transaction(function () use ($orderId, $hostId, $clientId, $prepared) {
            $order = Db::name('order')->where('id', $orderId)->lock(true)->find();
            $native = Db::name('upgrade')->where('order_id', $orderId)
                ->where('type', 'config_option')->lock(true)->find();
            $host = Db::name('host')->where('id', $hostId)->lock(true)->find();
            $item = Db::name('order_item')->where('order_id', $orderId)
                ->where('type', 'upgrade')->lock(true)->find();
            if (!$order || !in_array($order['status'], ['Unpaid', 'Paid'], true)
                || !$native || !$host || !$item
                || (int)$order['client_id'] !== $clientId
                || (int)$native['host_id'] !== $hostId
                || (int)$native['client_id'] !== $clientId
                || (int)$item['host_id'] !== $hostId
                || (int)$item['rel_id'] !== (int)$native['id']) {
                throw new \DomainException('原生升级订单归属异常');
            }
            if ($this->table()->where('order_id', $orderId)->find()) {
                return 0;
            }

            $due = UpgradeRules::amount($prepared['customer_due_cents']);
            $renew = UpgradeRules::renewalAmount($prepared['customer_renew_cents']);
            $beforeRenew = $this->decimal($host['renew_amount'] ?? 0, 4);
            $beforeBaseRenew = $this->decimal($host['base_renew_amount'] ?? 0, 4);
            $beforeBase = $this->decimal($host['base_price'] ?? 0, 2);
            $delta = $this->subtract($prepared['customer_renew_cents'] / 100, (float)$beforeRenew);
            $afterBase = max(0, (float)$beforeBase + $delta);

            Db::name('order_item')->where('id', (int)$item['id'])->update([
                'amount' => $due,
                'update_time' => $this->now(),
            ]);
            $lines = Db::name('order_item')->where('order_id', $orderId)->select()->toArray();
            $totalCents = 0;
            foreach ($lines as $line) {
                $totalCents += $this->cents($line['amount'] ?? 0);
            }
            $total = UpgradeRules::amount($totalCents);
            Db::name('order')->where('id', $orderId)->update([
                'amount' => $total,
                'amount_unpaid' => $order['status'] === 'Unpaid' ? $total : '0.00',
                'update_time' => $this->now(),
            ]);
            Db::name('upgrade')->where('id', (int)$native['id'])->update([
                'amount' => $due,
                'renew_price' => $renew,
                'base_renew_price' => $renew,
                'base_price' => number_format($afterBase, 2, '.', ''),
                'update_time' => $this->now(),
            ]);

            $quote = $prepared['quote'];
            $this->table()->insert([
                'host_id' => $hostId,
                'client_id' => $clientId,
                'product_id' => (int)$prepared['context']['product']['id'],
                'server_id' => (int)$prepared['context']['mapping']['server_id'],
                'order_id' => $orderId,
                'native_upgrade_id' => (int)$native['id'],
                'service_id' => (string)$prepared['context']['service_id'],
                'configoption_id' => (int)$prepared['target']['option_id'],
                'configoption_sub_id' => (int)$prepared['target']['sub_id'],
                'preset_id' => (string)$prepared['target']['preset']['id'],
                'quote_hash' => UpgradeRules::fingerprint($quote),
                'quote_payload' => json_encode($quote, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'pricing_payload' => json_encode($prepared['pricing'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'from_cores' => (int)$quote['from']['cores'],
                'from_memory_gb' => (int)$quote['from']['memory_gb'],
                'to_cores' => (int)$quote['to']['cores'],
                'to_memory_gb' => (int)$quote['to']['memory_gb'],
                'monthly_delta_cents' => (int)$quote['monthly_delta_cents'],
                'period_delta_cents' => (int)$quote['period_delta_cents'],
                'upstream_due_cents' => (int)$quote['due_cents'],
                'remaining_days' => (int)$quote['remaining_days'],
                'total_days' => (int)$quote['total_days'],
                'renewal_price_after_cents' => (int)$quote['renewal_price_after_cents'],
                'requires_force_stop' => !empty($quote['requires_force_stop']) ? 1 : 0,
                'customer_due' => $due,
                'customer_renew_price' => $renew,
                'before_first_payment_amount' => $this->decimal($host['first_payment_amount'] ?? 0, 2),
                'before_renew_amount' => $beforeRenew,
                'before_base_price' => $beforeBase,
                'before_base_renew_amount' => $beforeBaseRenew,
                'request_key' => 'lc-upgrade-' . bin2hex(random_bytes(20)),
                'upstream_request_id' => '',
                'upstream_task_id' => '',
                'state' => 'quoted',
                'attempts' => 0,
                'polls' => 0,
                'next_at' => 0,
                'lease_token' => '',
                'lease_until' => 0,
                'last_code' => 'QUOTE_CAPTURED',
                'error_reference' => '',
                'created_at' => $this->now(),
                'submitted_at' => 0,
                'updated_at' => $this->now(),
            ]);
            return 1;
        });
    }

    public function beforePay($orderId)
    {
        $order = Db::name('order')->where('id', (int)$orderId)->find();
        if (!$order || $order['type'] !== 'upgrade') {
            return null;
        }
        try {
            $row = $this->table()->where('order_id', (int)$orderId)->find();
        } catch (\Throwable $e) {
            if ($this->isLandcloudUpgradeOrder((int)$orderId)) {
                throw new \DomainException('升级订单缺少报价快照，请重新发起升级');
            }
            return null;
        }
        if (!$row) {
            if ($this->isLandcloudUpgradeOrder((int)$orderId)) {
                throw new \DomainException('升级订单缺少报价快照，请重新发起升级');
            }
            return null;
        }
        if ($row['state'] !== 'quoted') {
            throw new \DomainException('升级账单状态已变化，请刷新后重试');
        }
        $this->authority($row, true);
        $fresh = $this->freshQuoteForRow($row);
        if (!$this->matchesFrozen($row, $fresh)) {
            throw new \DomainException('升级价格已变化，请重新发起升级');
        }
        return ['status' => 200, 'msg' => '升级报价已核对'];
    }

    public function paid($orderId)
    {
        $row = $this->table()->where('order_id', (int)$orderId)->find();
        if (!$row) {
            return 0;
        }
        $this->authority($row, false);
        if ($row['state'] === 'quoted') {
            $this->table()->where('id', (int)$row['id'])->where('state', 'quoted')->update([
                'state' => 'ready',
                'next_at' => $this->now(),
                'last_code' => 'PAYMENT_CONFIRMED',
                'updated_at' => $this->now(),
            ]);
        }
        return 1;
    }

    public function changePackage($hostId, $orderId)
    {
        $row = $this->table()->where('host_id', (int)$hostId)
            ->where('order_id', (int)$orderId)->find();
        if (!$row) {
            throw new \DomainException('缺少升级付款快照，已停止提交');
        }
        if ($row['state'] === 'quoted') {
            $this->paid((int)$orderId);
            $row = $this->table()->where('id', (int)$row['id'])->find();
        }
        return $this->latest((int)$row['id']);
    }

    public function step($id)
    {
        $id = (int)$id;
        $row = $this->table()->where('id', $id)->find();
        if (!$row || in_array($row['state'], ['delivered', 'failed_confirmed', 'manual_review'], true)) {
            return $row;
        }
        if ((int)$row['next_at'] > $this->now() || (int)$row['lease_until'] > $this->now()) {
            return $row;
        }
        $token = $this->acquire($id);
        if ($token === '') {
            return $this->table()->where('id', $id)->find();
        }
        $row = $this->table()->where('id', $id)->find();
        try {
            // IDCsmart marks the native upgrade record Completed as soon as the
            // module accepts the paid task. Keep it Pending until the upstream
            // service actually reaches the requested CPU/memory target.
            $this->markNativePending($row);
            if (in_array($row['state'], ['ready', 'submitting'], true)
                && (string)$row['upstream_task_id'] === '') {
                return $this->submit($row, $token);
            }
            return $this->poll($row, $token);
        } catch (\Throwable $e) {
            $this->release($id, $token, [
                'next_at' => $this->now() + self::QUOTE_RETRY_SECONDS,
                'last_code' => 'RETRY_AFTER_SAFE_ERROR',
                'error_reference' => substr($this->reference($e), 0, 120),
                'updated_at' => $this->now(),
            ]);
            error_log('LandCloud upgrade worker will retry from durable state.');
            return $this->table()->where('id', $id)->find();
        }
    }

    public function tick()
    {
        $ids = $this->table()
            ->whereIn('state', ['ready', 'submitting', 'processing', 'uncertain'])
            ->where('next_at', '<=', $this->now())
            ->where('lease_until', '<=', $this->now())
            ->order('next_at', 'asc')
            ->limit(20)
            ->column('id');
        foreach ($ids as $id) {
            $this->step((int)$id);
        }
        return count($ids);
    }

    public function latest($id)
    {
        $row = $this->table()->where('id', (int)$id)->find();
        if (!$row) {
            return [];
        }
        return $this->publicRow($row);
    }

    public function adminStatus($hostId)
    {
        $rows = $this->table()->where('host_id', (int)$hostId)
            ->order('id', 'desc')->limit(5)->select()->toArray();
        return array_map([$this, 'publicRow'], $rows);
    }

    private function markNativePending(array $row)
    {
        Db::name('upgrade')->where('id', (int)$row['native_upgrade_id'])
            ->where('status', '<>', 'Pending')
            ->update([
                'status' => 'Pending',
                'update_time' => $this->now(),
            ]);
    }

    private function submit(array $row, $token)
    {
        $fresh = $this->freshQuoteForRow($row);
        if (!$this->matchesFrozen($row, $fresh)) {
            $this->markReview(
                (int)$row['id'],
                $token,
                'UPSTREAM_QUOTE_CHANGED',
                '升级报价在付款后发生变化，未向上游提交'
            );
            return $this->table()->where('id', (int)$row['id'])->find();
        }
        $gateway = $this->gateway((int)$row['server_id']);
        try {
            $accepted = $gateway->upgrade(
                (string)$row['service_id'],
                (int)$row['to_cores'],
                (int)$row['to_memory_gb'],
                (int)$row['upstream_due_cents'],
                !empty($row['requires_force_stop']),
                (string)$row['request_key']
            );
        } catch (\Throwable $e) {
            error_log(
                'LandCloud upgrade submission failed: '
                . get_class($e)
                . ' code=' . (int)$e->getCode()
                . ' message=' . str_replace(["\r", "\n"], ' ', $e->getMessage())
            );
            if (UpgradeRules::submissionFailureRequiresReview($e->getCode())) {
                $this->markReview(
                    (int)$row['id'],
                    $token,
                    'UPSTREAM_REJECTED_HTTP_' . (int)$e->getCode(),
                    '服务升级未受理，请人工核实'
                );
                return $this->table()->where('id', (int)$row['id'])->find();
            }
            $this->release((int)$row['id'], $token, [
                'state' => 'submitting',
                'next_at' => $this->now() + self::QUOTE_RETRY_SECONDS,
                'last_code' => 'SUBMISSION_RESULT_UNKNOWN',
                'error_reference' => substr($this->reference($e), 0, 120),
                'updated_at' => $this->now(),
            ]);
            error_log('LandCloud upgrade submission is uncertain and will use the same idempotency key.');
            return $this->table()->where('id', (int)$row['id'])->find();
        }

        $acceptedResult = UpgradeRules::acceptedResult(
            $accepted,
            (int)$row['upstream_due_cents'],
            (int)$row['renewal_price_after_cents']
        );
        if ($acceptedResult['state'] === 'manual_review') {
            $this->markReview(
                (int)$row['id'],
                $token,
                $acceptedResult['code'],
                '升级受理金额或状态需要人工核实'
            );
            return $this->table()->where('id', (int)$row['id'])->find();
        }
        if ($acceptedResult['state'] === 'failed_confirmed') {
            $this->markFailed(
                (int)$row['id'],
                $token,
                $acceptedResult['code'],
                '升级未生效，费用已退回'
            );
            return $this->table()->where('id', (int)$row['id'])->find();
        }
        $this->table()->where('id', (int)$row['id'])->update([
            'state' => 'processing',
            'upstream_request_id' => (string)($accepted['request_id'] ?? ''),
            'upstream_task_id' => (string)($accepted['task_id'] ?? ''),
            'submitted_at' => $this->now(),
            'next_at' => $this->now(),
            'lease_token' => '',
            'lease_until' => 0,
            'last_code' => $acceptedResult['code'],
            'error_reference' => '',
            'updated_at' => $this->now(),
        ]);
        return $this->poll($this->table()->where('id', (int)$row['id'])->find(), '');
    }

    private function poll(array $row, $token)
    {
        if ($token === '' && (int)$row['lease_until'] <= $this->now()) {
            $token = $this->acquire((int)$row['id']);
            if ($token === '') {
                return $this->table()->where('id', (int)$row['id'])->find();
            }
            $row = $this->table()->where('id', (int)$row['id'])->find();
        }
        $gateway = $this->gateway((int)$row['server_id']);
        $taskStatus = '';
        if ((string)$row['upstream_task_id'] !== '') {
            try {
                $task = $gateway->task((string)$row['upstream_task_id']);
            } catch (\Throwable $e) {
                // The task endpoint is only auxiliary. If it is temporarily
                // unavailable, the service resource is still authoritative:
                // poll it below and only complete when its CPU/memory actually
                // match the paid target.
                $task = null;
                error_log('LandCloud upgrade task lookup deferred; checking service configuration.');
            }
            if (!is_array($task)) {
                $task = [];
            }
            if ((string)($task['service_id'] ?? '') !== ''
                && (string)$task['service_id'] !== (string)$row['service_id']) {
                $this->markReview(
                    (int)$row['id'],
                    $token,
                    'TASK_SERVICE_MISMATCH',
                    '升级任务归属异常，未继续自动处理'
                );
                return $this->table()->where('id', (int)$row['id'])->find();
            }
            $taskStatus = (string)($task['status'] ?? '');
            if ($taskStatus === 'failed') {
                $this->markFailed(
                    (int)$row['id'],
                    $token,
                    'UPSTREAM_TASK_FAILED',
                    '升级任务执行失败'
                );
                return $this->table()->where('id', (int)$row['id'])->find();
            }
        }

        $service = $gateway->service((string)$row['service_id']);
        $compute = is_array($service['compute'] ?? null) ? $service['compute'] : [];
        $matches = (int)($compute['cores'] ?? 0) === (int)$row['to_cores']
            && (int)($compute['memory_gb'] ?? 0) === (int)$row['to_memory_gb'];
        if ($matches && ($taskStatus === '' || $taskStatus === 'completed')) {
            $this->applyCompleted($row, $token);
            return $this->table()->where('id', (int)$row['id'])->find();
        }
        if ($taskStatus === 'completed' && !$matches) {
            $this->markReview(
                (int)$row['id'],
                $token,
                'TASK_COMPLETED_CONFIG_MISMATCH',
                '升级任务已完成但配置未达到目标，请人工核实'
            );
            return $this->table()->where('id', (int)$row['id'])->find();
        }
        if ((int)$row['polls'] >= self::MAX_POLLS) {
            $this->markReview(
                (int)$row['id'],
                $token,
                'UPSTREAM_POLL_TIMEOUT',
                '升级任务长时间未确认，请人工核实'
            );
            return $this->table()->where('id', (int)$row['id'])->find();
        }

        $this->release((int)$row['id'], $token, [
            'state' => 'processing',
            'polls' => (int)$row['polls'] + 1,
            'next_at' => $this->now() + self::POLL_SECONDS,
            'last_code' => 'UPSTREAM_PROCESSING',
            'error_reference' => '',
            'updated_at' => $this->now(),
        ]);
        return $this->table()->where('id', (int)$row['id'])->find();
    }

    private function applyCompleted(array $row, $token)
    {
        $now = $this->now();
        Db::transaction(function () use ($row, $token, $now) {
            $locked = $this->table()->where('id', (int)$row['id'])->lock(true)->find();
            if (!$locked || $locked['state'] === 'delivered') {
                return;
            }
            if ($token !== '' && (string)$locked['lease_token'] !== (string)$token) {
                throw new \DomainException('升级任务租约已失效');
            }
            $purchase = Db::name('module_landcloud_purchase')->where('host_id', (int)$row['host_id'])
                ->lock(true)->find();
            if (!$purchase) {
                throw new \DomainException('原采购快照不存在');
            }
            $plan = json_decode((string)$purchase['plan_snapshot'], true);
            if (!is_array($plan)) {
                throw new \DomainException('原采购快照无效');
            }
            $preset = ComputePresetConfig::findPreset($plan, (string)$row['preset_id']);
            $plan['cpu'] = (int)$row['to_cores'] . ' 核';
            $plan['memory'] = (int)$row['to_memory_gb'] . ' GB';
            $plan['renewal_price_cents'] = (int)$row['renewal_price_after_cents'];
            if ($preset !== null) {
                $plan['_landcloud_compute_preset'] = $preset;
            } else {
                $plan['_landcloud_compute_preset'] = [
                    'id' => (string)$row['preset_id'],
                    'cores' => (int)$row['to_cores'],
                    'memory_gb' => (int)$row['to_memory_gb'],
                    'period_cents' => (int)$row['period_delta_cents'],
                ];
            }
            Db::name('module_landcloud_purchase')->where('host_id', (int)$row['host_id'])->update([
                'plan_snapshot' => json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
            Db::name('module_idcsmart_common_host_configoption')
                ->where('host_id', (int)$row['host_id'])
                ->where('configoption_id', (int)$row['configoption_id'])
                ->delete();
            Db::name('module_idcsmart_common_host_configoption')->insert([
                'host_id' => (int)$row['host_id'],
                'configoption_id' => (int)$row['configoption_id'],
                'configoption_sub_id' => (int)$row['configoption_sub_id'],
                'qty' => 0,
                'repeat' => 0,
                'cascade_item_id' => 0,
            ]);
            $delta = (float)$row['customer_renew_price'] - (float)$row['before_renew_amount'];
            $basePrice = max(0, (float)$row['before_base_price'] + $delta);
            Db::name('host')->where('id', (int)$row['host_id'])->update([
                'first_payment_amount' => $row['before_first_payment_amount'],
                'renew_amount' => $row['customer_renew_price'],
                'base_renew_amount' => $row['customer_renew_price'],
                'base_price' => number_format($basePrice, 2, '.', ''),
                'update_time' => $now,
            ]);
            Db::name('upgrade')->where('id', (int)$row['native_upgrade_id'])->update([
                'status' => 'Completed',
                'renew_price' => $row['customer_renew_price'],
                'base_renew_price' => $row['customer_renew_price'],
                'base_price' => number_format($basePrice, 2, '.', ''),
                'update_time' => $now,
            ]);
            $this->table()->where('id', (int)$row['id'])->update([
                'state' => 'delivered',
                'next_at' => 0,
                'lease_token' => '',
                'lease_until' => 0,
                'last_code' => 'UPGRADE_DELIVERED',
                'error_reference' => '',
                'updated_at' => $now,
            ]);
        });
        try {
            Cache::delete('landcloud_service_' . (int)$row['host_id']);
        } catch (\Throwable $e) {
        }
    }

    private function freshQuoteForRow(array $row)
    {
        $context = $this->context((int)$row['host_id'], (int)$row['client_id']);
        $preset = ComputePresetConfig::findPreset($context['plan'], (string)$row['preset_id']);
        if (!$preset) {
            throw new \DomainException('升级配置已下架，请重新选择');
        }
        $target = [
            'option_id' => (int)$row['configoption_id'],
            'sub_id' => (int)$row['configoption_sub_id'],
            'preset' => $preset,
        ];
        return $this->quote($context, $target);
    }

    private function quote(array $context, array $target)
    {
        if (empty($context['plan']['compute_upgrade_enabled'])) {
            throw new \DomainException('该商品暂不支持配置升级');
        }
        $preset = $target['preset'];
        $gateway = $this->gateway((int)$context['mapping']['server_id']);
        $quote = $gateway->quote(
            (string)$context['service_id'],
            (int)$preset['cores'],
            (int)$preset['memory_gb']
        );
        $current = ComputePresetConfig::resolveSelection(
            (int)$context['host']['id'],
            (int)$context['product']['id'],
            $context['plan']
        );
        if ((string)$quote['service_id'] !== (string)$context['service_id']
            || (int)$quote['to']['cores'] !== (int)$preset['cores']
            || (int)$quote['to']['memory_gb'] !== (int)$preset['memory_gb']) {
            throw new \DomainException('升级报价与所选配置不一致');
        }
        UpgradeRules::assertQuoteOrigin($quote, $context['plan'], $current);
        UpgradeRules::assertUpgradeTarget($quote);
        $pricing = $this->pricing($context['plan'], $context['product']['price']);
        $customerDue = UpgradeRules::customerDueCents(
            (int)$quote['due_cents'],
            (int)$quote['remaining_days'],
            (int)$quote['total_days'],
            $context['plan'],
            $context['product']['price'],
            $pricing
        );
        $customerRenew = UpgradeRules::customerRenewalCents(
            (int)$quote['renewal_price_after_cents'],
            $context['plan'],
            $context['product']['price'],
            $pricing
        );
        return [
            'context' => $context,
            'target' => $target,
            'quote' => $quote,
            'pricing' => $pricing,
            'customer_due_cents' => $customerDue,
            'customer_renew_cents' => $customerRenew,
        ];
    }

    private function pricing(array $plan, $salePrice)
    {
        $stored = ComputePresetConfig::pricingFromPlan($plan);
        if ($stored) {
            try {
                return ComputePresetConfig::normalizePricing($plan, $salePrice, $stored);
            } catch (\DomainException $e) {
                // Product prices can be edited after import. Derive the current
                // rule from the current native base price in that case.
            }
        }
        return ComputePresetConfig::normalizePricing($plan, $salePrice);
    }

    private function context($hostId, $clientId)
    {
        if ($hostId < 1 || $clientId < 1) {
            throw new \DomainException('请登录并选择本人的产品');
        }
        $host = Db::name('host')->where('id', $hostId)
            ->where('client_id', $clientId)->where('is_delete', 0)->find();
        $product = $host ? Db::name('product')->where('id', (int)$host['product_id'])->find() : null;
        $mapping = $host && $product ? NativePurchaseBinding::resolve($host, $product) : null;
        $purchase = Db::name('module_landcloud_purchase')->where('host_id', $hostId)->find();
        $delivery = Db::name('module_landcloud_delivery')->where('host_id', $hostId)->find();
        $operation = Db::name('module_landcloud_operation')->where('host_id', $hostId)->find();
        if (!$host || !$product || !$mapping || !$purchase || !$delivery || !$operation
            || (int)$host['is_sub'] !== 0 || (int)$host['is_ontrial'] !== 0
            || $host['status'] !== 'Active'
            || $host['billing_cycle'] !== 'recurring_prepayment'
            || (int)$host['product_id'] !== (int)$purchase['product_id']
            || (int)$host['client_id'] !== (int)$purchase['client_id']
            || (int)$mapping['server_id'] !== (int)$purchase['server_id']
            || (string)$mapping['plan_id'] !== (string)$purchase['plan_id']
            || (int)$delivery['server_id'] !== (int)$purchase['server_id']
            || (string)$delivery['upstream_service_id'] === ''
            || (string)$operation['upstream_service_id'] !== (string)$delivery['upstream_service_id']
            || $operation['state'] !== 'delivered') {
            throw new \DomainException('产品归属、交付状态或商品配置需核实');
        }
        $plan = json_decode((string)$purchase['plan_snapshot'], true);
        if (!is_array($plan) || (string)($plan['id'] ?? '') !== (string)$mapping['plan_id']) {
            throw new \DomainException('原采购套餐快照无效');
        }
        $catalogPlan = json_decode((string)($mapping['plan_snapshot'] ?? ''), true);
        if (is_array($catalogPlan)) {
            $plan = UpgradeRules::mergePlanUpgradeCapabilities($plan, $catalogPlan);
        }
        return [
            'host' => $host,
            'product' => $product,
            'mapping' => $mapping,
            'purchase' => $purchase,
            'delivery' => $delivery,
            'operation' => $operation,
            'plan' => $plan,
            'service_id' => (string)$delivery['upstream_service_id'],
        ];
    }

    private function isLandcloudUpgradeOrder($orderId)
    {
        $order = Db::name('order')->where('id', (int)$orderId)->find();
        if (!$order || $order['type'] !== 'upgrade') {
            return false;
        }
        $native = Db::name('upgrade')->where('order_id', (int)$orderId)
            ->where('type', 'config_option')->find();
        if (!$native) {
            return false;
        }
        $host = Db::name('host')->where('id', (int)$native['host_id'])->find();
        $product = $host ? Db::name('product')->where('id', (int)$host['product_id'])->find() : null;
        return $host && $product && NativePurchaseBinding::resolve($host, $product) !== null;
    }

    private function authority(array $row, $beforePayment)
    {
        $order = Db::name('order')->where('id', (int)$row['order_id'])->find();
        $native = Db::name('upgrade')->where('id', (int)$row['native_upgrade_id'])->find();
        $item = Db::name('order_item')->where('order_id', (int)$row['order_id'])
            ->where('type', 'upgrade')->find();
        $expected = $beforePayment ? 'Unpaid' : 'Paid';
        if (!$order || $order['status'] !== $expected || !$native || !$item
            || (int)$order['client_id'] !== (int)$row['client_id']
            || (int)$native['host_id'] !== (int)$row['host_id']
            || (int)$native['order_id'] !== (int)$row['order_id']
            || (int)$item['host_id'] !== (int)$row['host_id']
            || (int)$item['rel_id'] !== (int)$row['native_upgrade_id']
            || $this->decimal($item['amount'] ?? 0, 2) !== (string)$row['customer_due']
            || $this->decimal($native['amount'] ?? 0, 2) !== (string)$row['customer_due']) {
            throw new \DomainException('升级账单、子项或原生记录需核实');
        }
        $sum = 0;
        foreach (Db::name('order_item')->where('order_id', (int)$row['order_id'])->select()->toArray() as $line) {
            $sum += $this->cents($line['amount'] ?? 0);
        }
        if ($sum !== $this->cents($order['amount'] ?? 0)) {
            throw new \DomainException('升级订单总额已变化');
        }
        $this->context((int)$row['host_id'], (int)$row['client_id']);
        return true;
    }

    private function assertNoOpenUpgrade($hostId, $orderId)
    {
        $query = $this->table()->where('host_id', (int)$hostId)
            ->whereNotIn('state', ['delivered', 'failed_confirmed']);
        if ($orderId > 0) {
            $query->where('order_id', '<>', (int)$orderId);
        }
        if ($query->find()) {
            throw new \DomainException('该产品已有待处理的配置升级');
        }
    }

    private function acquire($id)
    {
        $token = bin2hex(random_bytes(16));
        $now = $this->now();
        $updated = $this->table()->where('id', (int)$id)
            ->whereIn('state', ['ready', 'submitting', 'processing', 'uncertain'])
            ->where('lease_until', '<=', $now)
            ->where('next_at', '<=', $now)
            ->update([
                'lease_token' => $token,
                'lease_until' => $now + self::LEASE_SECONDS,
                'attempts' => Db::raw('attempts+1'),
                'updated_at' => $now,
            ]);
        return $updated ? $token : '';
    }

    private function release($id, $token, array $data)
    {
        if ($token === '') {
            return;
        }
        $data['lease_token'] = '';
        $data['lease_until'] = 0;
        $this->table()->where('id', (int)$id)->where('lease_token', (string)$token)->update($data);
    }

    private function markReview($id, $token, $code, $reference)
    {
        $row = $this->table()->where('id', (int)$id)->find();
        if (!$row || ($token !== '' && (string)$row['lease_token'] !== (string)$token)) {
            return;
        }
        $this->restoreBefore($row);
        $data = [
            'state' => 'manual_review',
            'next_at' => 0,
            'lease_token' => '',
            'lease_until' => 0,
            'last_code' => $code,
            'error_reference' => substr($reference, 0, 120),
            'updated_at' => $this->now(),
        ];
        $query = $this->table()->where('id', (int)$id);
        if ($token !== '') {
            $query->where('lease_token', (string)$token);
        }
        $query->update($data);
    }

    private function markFailed($id, $token, $code, $reference)
    {
        $row = $this->table()->where('id', (int)$id)->find();
        if (!$row || ($token !== '' && (string)$row['lease_token'] !== (string)$token)) {
            return;
        }
        $this->restoreBefore($row);
        $data = [
            'state' => 'failed_confirmed',
            'next_at' => 0,
            'lease_token' => '',
            'lease_until' => 0,
            'last_code' => $code,
            'error_reference' => substr($reference, 0, 120),
            'updated_at' => $this->now(),
        ];
        $query = $this->table()->where('id', (int)$id);
        if ($token !== '') {
            $query->where('lease_token', (string)$token);
        }
        $query->update($data);
    }

    private function restoreBefore(array $row)
    {
        // Native upgrade order creation may update the host renewal snapshot
        // before the upstream worker runs. Restore it only if it still equals
        // this attempt's target, so a concurrent administrator price edit wins.
        $delta = (float)$row['customer_renew_price'] - (float)$row['before_renew_amount'];
        $attemptBasePrice = number_format(
            max(0, (float)$row['before_base_price'] + $delta),
            2,
            '.',
            ''
        );
        Db::name('host')->where('id', (int)$row['host_id'])
            ->where('renew_amount', (string)$row['customer_renew_price'])
            ->where('base_renew_amount', (string)$row['customer_renew_price'])
            ->where('base_price', $attemptBasePrice)
            ->update([
                'renew_amount' => $row['before_renew_amount'],
                'base_renew_amount' => $row['before_base_renew_amount'],
                'base_price' => $row['before_base_price'],
                'update_time' => $this->now(),
            ]);
        Db::name('upgrade')->where('id', (int)$row['native_upgrade_id'])
            ->update([
                'status' => 'Pending',
                'renew_price' => $row['before_renew_amount'],
                'base_renew_price' => $row['before_base_renew_amount'],
                'base_price' => $row['before_base_price'],
                'update_time' => $this->now(),
            ]);
    }

    private function gateway($serverId)
    {
        $gateway = call_user_func($this->gatewayFactory, (int)$serverId);
        if (!$gateway instanceof UpgradeGateway) {
            throw new \DomainException('升级网关不可用');
        }
        return $gateway;
    }

    private function quotePayload(array $row)
    {
        $quote = json_decode((string)$row['quote_payload'], true);
        if (!is_array($quote)) {
            throw new \DomainException('升级报价快照无效');
        }
        return $quote;
    }

    private function matchesFrozen(array $row, array $fresh)
    {
        return UpgradeRules::sameQuote($this->quotePayload($row), $fresh['quote'])
            && $this->cents($row['customer_due']) === (int)$fresh['customer_due_cents']
            && $this->cents($row['customer_renew_price']) === (int)$fresh['customer_renew_cents'];
    }

    private function publicRow(array $row)
    {
        return [
            'id' => (int)$row['id'],
            'host_id' => (int)$row['host_id'],
            'order_id' => (int)$row['order_id'],
            'state' => (string)$row['state'],
            'from_cores' => (int)$row['from_cores'],
            'from_memory_gb' => (int)$row['from_memory_gb'],
            'to_cores' => (int)$row['to_cores'],
            'to_memory_gb' => (int)$row['to_memory_gb'],
            'customer_due' => (string)$row['customer_due'],
            'attempts' => (int)$row['attempts'],
            'polls' => (int)$row['polls'],
            'last_code' => (string)$row['last_code'],
            'error_reference' => (string)$row['error_reference'],
            'next_at' => (int)$row['next_at'],
            'updated_at' => (int)$row['updated_at'],
        ];
    }

    private function cents($amount)
    {
        return (int)round((float)$amount * 100);
    }

    private function decimal($amount, $scale)
    {
        return number_format((float)$amount, (int)$scale, '.', '');
    }

    private function subtract($left, $right)
    {
        return round((float)$left - (float)$right, 4);
    }

    private function reference(\Throwable $e)
    {
        return hash('sha256', get_class($e) . '|' . $e->getMessage() . '|' . $e->getLine());
    }
}
