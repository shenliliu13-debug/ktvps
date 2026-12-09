<?php
namespace server\landcloud\logic;

use think\facade\Cache;
use think\facade\Db;

/** Adapts LandCloud service operations to IDCsmart's native server-detail contract. */
final class ControlService
{
    private $clientFactory;

    public function __construct(callable $clientFactory = null)
    {
        $this->clientFactory = $clientFactory ?: function ($serverId) {
            return ServerProvider::clientFromId((int)$serverId);
        };
    }

    public function detail($hostId, $clientId)
    {
        $context = $this->context($hostId, $clientId, true);
        $provisioned = !empty($context['operation'])
            && $context['operation']['state'] === 'delivered'
            && (string)$context['service_id'] !== '';
        $service = [];
        if ($provisioned) {
            $service = $this->service($context, 10);
            $this->syncHost($context, $service);
        }
        $plan = $context['plan'];
        $selectionPlan = $plan;
        $catalogPlan = json_decode((string)($context['mapping']['plan_snapshot'] ?? ''), true);
        if (is_array($catalogPlan)) {
            $plan = UpgradeRules::mergePlanUpgradeCapabilities($plan, $catalogPlan);
        }
        // Old purchases have no compute-preset host snapshot. Repair it before
        // rendering the native detail contract so the upgrade dialog can show
        // the current selection and calculate a non-zero price.
        ComputePresetConfig::ensureHostSelection(
            (int)$context['host']['id'],
            (int)$context['product']['id'],
            $selectionPlan
        );
        $delivery = $context['delivery'];
        $hostName = trim((string)($context['product']['name'] ?? ''));
        if ($hostName === '') {
            $hostName = (string)$context['host']['name'];
        }
        $password = $delivery
            ? (function_exists('aes_password_decode')
                ? (string)aes_password_decode((string)$delivery['password_encrypted']) : '')
            : '';
        $addresses = $provisioned && isset($service['addresses']) && is_array($service['addresses'])
            ? $service['addresses']
            : [];
        $ips = [];
        foreach ($addresses as $address) {
            foreach ($address['ips'] as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP)) {
                    $ips[] = $ip;
                }
            }
        }
        if (!$ips && $delivery && filter_var($delivery['ip'], FILTER_VALIDATE_IP)) {
            $ips[] = $delivery['ip'];
        }
        $location = trim((string)($plan['location'] ?? ''));
        $bw = $this->bandwidthValue($plan['bandwidth'] ?? '');
        $image = $this->systemImage();
        $cpu = (string)($plan['cpu'] ?? '');
        $memory = (string)($plan['memory'] ?? '');
        if (isset($service['compute']) && is_array($service['compute'])) {
            if (isset($service['compute']['cores']) && is_int($service['compute']['cores'])) {
                $cpu = $service['compute']['cores'] . ' 核';
            }
            if (isset($service['compute']['memory_gb']) && is_int($service['compute']['memory_gb'])) {
                $memory = $service['compute']['memory_gb'] . ' GB';
            }
        }
        $currentCores = isset($service['compute']['cores']) && is_int($service['compute']['cores'])
            ? $service['compute']['cores'] : $this->leadingInteger($cpu);
        $currentMemoryGb = isset($service['compute']['memory_gb'])
            && is_int($service['compute']['memory_gb'])
            ? $service['compute']['memory_gb'] : $this->leadingInteger($memory);
        $upgradeOptions = $provisioned && $currentCores > 0 && $currentMemoryGb > 0
            ? ComputePresetConfig::upgradePackageOptions(
                (int)$context['product']['id'],
                $plan,
                $currentCores,
                $currentMemoryGb
            )
            : [];
        $hasUpgradeOptions = $upgradeOptions !== [];
        return [
            'order_id' => (int)$context['host']['order_id'],
            'domain' => $hostName,
            'domainstatus' => (string)$context['host']['status'],
            'ip' => $ips ? $ips[0] : '',
            'additional_ip' => implode(';', array_slice($ips, 1)),
            'dedicatedip' => $ips ? $ips[0] : '',
            'assignedips' => implode(';', array_slice($ips, 1)),
            'power_status' => $provisioned ? $this->powerStatus($service) : 'pending',
            'model_config' => [
                'id' => 1,
                'name' => (string)($plan['name'] ?? ''),
                'cpu' => $cpu,
                'cpu_param' => '',
                'memory' => $memory,
                'disk' => (string)($plan['disk'] ?? ''),
                'gpu' => '',
                'optional_memory' => $upgradeOptions,
                'optional_disk' => [],
                'optional_gpu' => [],
                'leave_memory' => $hasUpgradeOptions ? 1 : 0,
                'mem_max_num' => $hasUpgradeOptions ? 1 : 0,
                'mem_max' => $hasUpgradeOptions ? 1 : 0,
                'max_memory_num' => $hasUpgradeOptions ? 1 : 0,
                'max_disk_num' => 0,
                'max_gpu_num' => 0,
            ],
            'line' => [
                'id' => 1,
                'name' => $location !== '' ? $location : '默认线路',
                'bill_type' => 'bw',
                'sync_firewall_rule' => 0,
            ],
            'bw' => $bw,
            'bw_show' => (string)($plan['bandwidth'] ?? ''),
            'ip_num' => (string)max(0, count($ips)),
            'peak_defence' => '',
            'username' => $delivery ? (string)$delivery['username'] : '',
            'password' => $password,
            'port' => $delivery ? (int)$delivery['port'] : 0,
            'data_center' => [
                'id' => 1,
                'city' => '',
                'area' => $location,
                'country' => $location !== '' ? $location : '其他',
                'country_name' => $location !== '' ? $location : '其他',
                'iso' => $this->countryIso($location),
            ],
            'image' => $image,
            'config' => [
                'reinstall_sms_verify' => 0,
                'reset_password_sms_verify' => 0,
                // KT controls the instance through the provider API, so let the
                // native detail page render its resource and flow sections.
                'manual_resource' => 0,
                'manual_resource_control_mode' => '',
                'custom_rand_password_rule' => 0,
                'default_password_length' => 12,
            ],
            'custom_show' => [],
            'optional_memory' => (object)[],
            'optional_disk' => (object)[],
            'optional_gpu' => (object)[],
        ];
    }

    /** Pull the upstream service into native IDCsmart host and delivery fields. */
    public function adminSync($hostId)
    {
        $hostId = (int)$hostId;
        $host = Db::name('host')->where('id', (int)$hostId)->where('is_delete', 0)->find();
        if (!$host) {
            throw new \DomainException('产品实例不存在');
        }
        $product = Db::name('product')->where('id', (int)$host['product_id'])->find();
        $mapping = NativePurchaseBinding::resolve($host, $product);
        if (!$mapping) {
            throw new \DomainException('该产品不是可绑定的 KT 产品');
        }
        $operation = Db::name('module_landcloud_operation')->where('host_id', $hostId)->find();
        $delivery = Db::name('module_landcloud_delivery')->where('host_id', $hostId)->find();
        $existingServiceId = $operation ? trim((string)$operation['upstream_service_id']) : '';
        if ($existingServiceId === '' && $delivery) {
            $existingServiceId = trim((string)$delivery['upstream_service_id']);
        }
        $entered = $this->nativeServiceIdentifier($host['name'] ?? '');
        if ($entered === '') {
            throw new \DomainException('请先在产品标示中填写上游服务编号');
        }
        if (!$this->isUpstreamServiceId($entered)) {
            throw new \DomainException('产品标示不是有效的上游服务编号');
        }
        if ($existingServiceId !== '' && $entered !== $existingServiceId) {
            $renewal = Db::name('module_landcloud_renewal')->where('host_id', $hostId)
                ->where('state', '<>', 'delivered')->find();
            if ($renewal) {
                throw new \DomainException('存在未完成的续费任务，不能更换上游服务绑定');
            }
            if ($operation && in_array($operation['state'], ['submitting', 'processing', 'uncertain'], true)) {
                throw new \DomainException('产品正在开通或核对中，不能更换上游服务绑定');
            }
        }

        $client = call_user_func($this->clientFactory, (int)$mapping['server_id']);
        $service = $client->service($entered);
        if ((string)($service['id'] ?? '') !== $entered) {
            throw new \DomainException('上游返回的服务编号与填写值不一致');
        }
        if ((string)($service['plan_id'] ?? '') !== (string)$mapping['plan_id']) {
            throw new \DomainException('该上游服务的套餐与当前商品不匹配');
        }
        if (in_array($service['status'], ['failed', 'terminated'], true)) {
            throw new \DomainException('该上游服务已失败或终止，不能绑定');
        }
        $newBinding = $entered !== $existingServiceId;
        if ($newBinding && (string)$service['status'] !== 'active') {
            throw new \DomainException('该上游服务尚未开通完成，不能绑定');
        }
        if ((int)($service['expires_at'] ?? 0) < 1) {
            throw new \DomainException('该上游服务缺少有效期');
        }
        $this->assertServiceAvailable($hostId, $entered);
        if ($newBinding) {
            $credentials = $client->credentials($entered);
            if ((string)($credentials['service_id'] ?? '') !== $entered) {
                throw new \DomainException('上游连接资料与服务编号不一致');
            }
            $connection = $this->connection($service, $credentials);
            $this->bindManual(
                $host,
                $product,
                $mapping,
                $service,
                $connection
            );
        }
        // A legacy paid renewal may still be waiting because the native add-on
        // completed after this module's order_paid listener. Pulling information
        // is an explicit admin action, so use it to repair and advance that task
        // before refreshing read-only fields.
        RenewalRuntime::reconcileHost((int)$hostId);
        $this->cacheService($hostId, $service, 10);
        $context = $this->context((int)$hostId, (int)$host['client_id']);
        $this->refreshCredentials($context, $service);
        $detail = $this->detail((int)$hostId, (int)$host['client_id']);
        $additional = trim((string)$detail['additional_ip']);
        return [
            'dedicate_ip' => (string)$detail['ip'],
            'assign_ip' => $additional,
            'ip_num' => (int)$detail['ip_num'],
            'power_status' => (string)$detail['power_status'],
            'image_icon' => (string)$detail['image']['icon'],
            'image_name' => (string)$detail['image']['name'],
            'username' => (string)$detail['username'],
            'password' => (string)$detail['password'],
            'port' => (int)$detail['port'],
            'area' => (string)($detail['data_center']['area'] ?? ''),
            'city' => (string)($detail['data_center']['city'] ?? ''),
            'country_id' => 0,
            'base_info' => '',
        ];
    }

    private function bindManual(array $host, array $product, array $mapping, array $service, array $connection)
    {
        $hostId = (int)$host['id'];
        $serviceId = (string)$service['id'];
        $now = time();
        $plan = json_decode((string)$mapping['plan_snapshot'], true);
        if (!is_array($plan) || (string)($plan['id'] ?? '') !== (string)$mapping['plan_id']) {
            throw new \DomainException('商品对应的上游套餐快照无效');
        }
        $periodDays = (int)$mapping['period_days'];
        if ($periodDays < 1) {
            $periodDays = (int)$mapping['billing_months'] * 30;
        }
        $itemId = (int)Db::name('order_item')->where('host_id', $hostId)->value('id');
        $expiresAt = (int)$service['expires_at'];
        $addresses = json_encode($service['addresses'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $safeNote = sprintf('SSH 登录：%s@%s:%d', $connection['username'], $connection['ip'], $connection['port']);
        $passwordEncrypted = '';
        if ($connection['password'] !== '' && function_exists('aes_password_encode')) {
            $passwordEncrypted = (string)aes_password_encode($connection['password']);
        }

        Db::transaction(function () use (
            $hostId,
            $host,
            $product,
            $mapping,
            $plan,
            $service,
            $serviceId,
            $periodDays,
            $itemId,
            $expiresAt,
            $addresses,
            $safeNote,
            $passwordEncrypted,
            $connection,
            $now
        ) {
            $locked = Db::name('host')->where('id', $hostId)->lock(true)->find();
            if (!$locked || (int)$locked['product_id'] !== (int)$product['id']) {
                throw new \DomainException('产品实例在绑定过程中发生变化');
            }
            $this->assertServiceAvailable($hostId, $serviceId, true);

            $purchase = Db::name('module_landcloud_purchase')->where('host_id', $hostId)->lock(true)->find();
            if (!$purchase) {
                Db::name('module_landcloud_purchase')->insert([
                    'host_id' => $hostId,
                    'order_id' => (int)$host['order_id'],
                    'item_id' => $itemId,
                    'product_id' => (int)$product['id'],
                    'client_id' => (int)$host['client_id'],
                    'server_id' => (int)$mapping['server_id'],
                    'plan_id' => (string)$mapping['plan_id'],
                    'plan_snapshot' => (string)$mapping['plan_snapshot'],
                    'currency' => strtoupper((string)$mapping['currency']),
                    'period_days' => $periodDays,
                    'unit_price' => $this->money($host['first_payment_amount'] ?? 0),
                    'upstream_initial_price_cents' => (int)$mapping['upstream_initial_price_cents'],
                    'create_time' => $now,
                ]);
            }

            $operation = Db::name('module_landcloud_operation')->where('host_id', $hostId)->lock(true)->find();
            if ($operation) {
                Db::name('module_landcloud_operation')->where('host_id', $hostId)->update([
                    'upstream_order_id' => '',
                    'upstream_service_id' => $serviceId,
                    'upstream_task_id' => '',
                    'state' => 'delivered',
                    'attempts' => 0,
                    'polls' => 0,
                    'next_at' => $now,
                    'lease_token' => '',
                    'lease_until' => 0,
                    'last_code' => 'MANUAL_BOUND',
                    'error_reference' => '',
                    'submitted_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                if ($itemId < 1) {
                    $itemId = $this->manualItemId($hostId);
                }
                Db::name('module_landcloud_operation')->insert([
                    'host_id' => $hostId,
                    'item_id' => $itemId,
                    'external_no' => 'manual-' . bin2hex(random_bytes(16)),
                    'upstream_order_id' => '',
                    'upstream_service_id' => $serviceId,
                    'upstream_task_id' => '',
                    'state' => 'delivered',
                    'attempts' => 0,
                    'polls' => 0,
                    'next_at' => $now,
                    'lease_token' => '',
                    'lease_until' => 0,
                    'last_code' => 'MANUAL_BOUND',
                    'error_reference' => '',
                    'created_at' => $now,
                    'submitted_at' => $now,
                    'updated_at' => $now,
                ]);
            }
            Db::name('module_landcloud_control')->where('host_id', $hostId)->delete();

            $delivery = [
                'server_id' => (int)$mapping['server_id'],
                'upstream_service_id' => $serviceId,
                'ip' => (string)$connection['ip'],
                'port' => (int)$connection['port'],
                'username' => (string)$connection['username'],
                'password_encrypted' => $passwordEncrypted,
                'addresses' => (string)$addresses,
                'delivery_note' => $safeNote,
                'activated_at' => (int)($host['active_time'] ?: $now),
                'expires_at' => $expiresAt,
            ];
            if (Db::name('module_landcloud_delivery')->where('host_id', $hostId)->find()) {
                Db::name('module_landcloud_delivery')->where('host_id', $hostId)->update($delivery);
            } else {
                Db::name('module_landcloud_delivery')->insert(array_merge($delivery, [
                    'host_id' => $hostId,
                ]));
            }

            $hostUpdate = [
                'name' => $serviceId,
                'update_time' => $now,
            ];
            if ($expiresAt > 0) {
                $hostUpdate['due_time'] = $expiresAt;
            }
            if (in_array($service['status'], ['active', 'grace'], true)
                && in_array($locked['status'], ['Pending', 'Failed'], true)) {
                $hostUpdate['status'] = 'Active';
                $hostUpdate['active_time'] = (int)($locked['active_time'] ?: $now);
            }
            Db::name('host')->where('id', $hostId)->update($hostUpdate);
        });

        NativeConnection::write(
            $hostId,
            (string)$connection['ip'],
            (int)$connection['port'],
            (string)$connection['username'],
            (string)$connection['password'],
            $now
        );
    }

    private function assertServiceAvailable($hostId, $serviceId, $locked = false)
    {
        foreach (['operation', 'delivery'] as $table) {
            $query = Db::name('module_landcloud_' . $table)
                ->where('upstream_service_id', (string)$serviceId)
                ->where('host_id', '<>', (int)$hostId);
            if ($locked) {
                $query->lock(true);
            }
            if ($query->find()) {
                throw new \DomainException('该上游服务编号已经绑定其他产品');
            }
        }
    }

    private function manualItemId($hostId)
    {
        $itemId = 1000000000 + (int)$hostId;
        while (Db::name('module_landcloud_operation')->where('item_id', $itemId)->find()) {
            $itemId++;
        }
        return $itemId;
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
        $parsed = DeliveryCredentials::fromNote((string)($credentials['delivery_note'] ?? ''));
        if ($ip === '' && $parsed['host'] !== '') {
            $ip = $parsed['host'];
        }
        if ($ip === '') {
            throw new \DomainException('上游尚未返回连接 IP');
        }
        $username = $parsed['username'] !== '' ? $parsed['username'] : 'root';
        $port = $parsed['port'] > 0 ? $parsed['port'] : 22;
        $password = $credentials['password'];
        return [
            'ip' => $ip,
            'username' => $username,
            'port' => $port,
            'password' => $password === null ? '' : (string)$password,
        ];
    }

    private function money($value)
    {
        return is_numeric($value) && (float)$value >= 0
            ? number_format((float)$value, 2, '.', '')
            : '0.00';
    }

    public function part($hostId, $clientId)
    {
        $detail = $this->detail($hostId, $clientId);
        return [
            'data_center' => $detail['data_center'],
            'ip' => $detail['ip'],
            'power_status' => $detail['power_status'],
            'image' => [
                'id' => $detail['image']['id'],
                'name' => $detail['image']['name'],
                'image_group_name' => $detail['image']['image_group_name'],
                'icon' => $detail['image']['icon'],
            ],
        ];
    }

    public function status($hostId, $clientId)
    {
        $context = $this->context($hostId, $clientId, true);
        if (empty($context['operation']) || $context['operation']['state'] !== 'delivered'
            || (string)$context['service_id'] === '') {
            return [
                'status' => 'pending',
                'desc' => $this->pendingStatusText($context['operation']),
            ];
        }
        $this->pollControl($context);
        $service = $this->service($context, 2);
        $this->syncHost($context, $service);
        $status = $this->powerStatus($service);
        $labels = [
            'pending' => '开通中',
            'on' => '运行中',
            'off' => '已关机',
            'operating' => '操作中',
            'fault' => '异常',
        ];
        return [
            'status' => $status,
            'desc' => !empty($service['_degraded']) ? '状态同步中' : $labels[$status],
        ];
    }

    public function remoteInfo($hostId, $clientId)
    {
        $context = $this->context($hostId, $clientId, true);
        $delivery = $context['delivery'];
        $ip = $delivery ? (string)$delivery['ip'] : '';
        return [
            'username' => $delivery ? (string)$delivery['username'] : '',
            'password' => $delivery && function_exists('aes_password_decode')
                ? (string)aes_password_decode((string)$delivery['password_encrypted']) : '',
            'port' => $delivery ? (int)$delivery['port'] : 0,
            'ip_num' => $ip !== '' ? 1 : 0,
            'rescue' => 0,
        ];
    }

    public function operate($hostId, $operation, $clientId)
    {
        $context = $this->context($hostId, $clientId);
        if (empty($context['delivery']) || $context['host']['status'] !== 'Active') {
            throw new \DomainException('实例尚未完成开通，暂不能执行该操作');
        }
        $result = $context['client']->operate(
            $context['service_id'],
            $operation,
            $this->idempotencyKey('op-' . $operation)
        );
        $this->saveControl($context['host']['id'], $context['service_id'], $operation, $result);
        $this->cacheService($context['host']['id'], $result['service'], 2);
        return $result;
    }

    public function console($hostId, $clientId)
    {
        $context = $this->context($hostId, $clientId);
        if (empty($context['delivery']) || $context['host']['status'] !== 'Active') {
            throw new \DomainException('实例尚未完成开通，暂不能打开控制台');
        }
        $session = $context['client']->consoleSession(
            $context['service_id'],
            $this->idempotencyKey('console')
        );
        if ($session['expires_at'] <= time()) {
            throw new \DomainException('控制台链接已过期，请返回产品页重新打开');
        }
        $token = bin2hex(random_bytes(24));
        Cache::set('landcloud_console_' . $token, $session['launch_url'], max(30, $session['expires_at'] - time()));
        return [
            'url' => '/console/v1/landcloud/vnc/' . $token,
            'expires_at' => $session['expires_at'],
        ];
    }

    public function consoleTarget($token)
    {
        if (!is_string($token) || !preg_match('/^[a-f0-9]{48}$/D', $token)) {
            return '';
        }
        $url = Cache::get('landcloud_console_' . $token);
        if (!is_string($url)) {
            return '';
        }
        Cache::delete('landcloud_console_' . $token);
        return $url;
    }

    public function images($productId, $clientId)
    {
        $productId = (int)$productId;
        $mapping = Db::name('module_landcloud_product')->where('product_id', $productId)->find();
        if (!$mapping || $clientId < 1) {
            throw new \DomainException('商品不属于当前用户');
        }
        $image = $this->systemImage();
        return [[
            'id' => PresetSystem::ID,
            'name' => PresetSystem::NAME,
            'icon' => PresetSystem::ICON,
            'image' => [[
                'id' => $image['id'],
                'name' => $image['name'],
                'image_group_id' => 1,
                'image_group_name' => $image['image_group_name'],
                'icon' => $image['icon'],
                'price' => 0,
            ]],
        ]];
    }

    public function imageCheck($hostId, $clientId, $imageId)
    {
        $this->context($hostId, $clientId);
        if ((int)$imageId !== PresetSystem::ID) {
            throw new \DomainException('未知的系统镜像');
        }
        return ['price' => 0, 'discount' => 0];
    }

    public function autoRenewStatus($hostId, $clientId)
    {
        $this->context($hostId, $clientId, true);
        try {
            $status = (int)Db::name('addon_idcsmart_renew_auto')
                ->where('host_id', (int)$hostId)
                ->value('status');
        } catch (\Throwable $e) {
            throw new \DomainException('原生自动续费功能不可用，请检查续费插件');
        }
        return [
            'status' => $status === 1 ? 1 : 0,
            'cancel_at_period_end' => 0,
            'known' => true,
        ];
    }

    public function autoRenew($hostId, $enabled, $clientId)
    {
        $context = $this->context($hostId, $clientId);
        // IDCsmart remains the billing authority. Keep the supplier-side
        // auto-renew disabled so the same period cannot be renewed twice.
        $result = $context['client']->autoRenewal(
            $context['service_id'],
            false,
            $this->idempotencyKey('auto-renew')
        );
        $this->cacheService($context['host']['id'], $result['service'], 2);
        try {
            Db::transaction(function () use ($hostId, $enabled) {
                $table = Db::name('addon_idcsmart_renew_auto');
                $table->where('host_id', (int)$hostId)->delete();
                $table->insert([
                    'host_id' => (int)$hostId,
                    'status' => (bool)$enabled ? 1 : 0,
                ]);
            });
        } catch (\Throwable $e) {
            throw new \DomainException('原生自动续费设置失败，请稍后重试');
        }
        return $result;
    }

    public function cancellation($hostId, $enabled, $clientId)
    {
        $context = $this->context($hostId, $clientId);
        $result = $context['client']->cancellation(
            $context['service_id'],
            (bool)$enabled,
            $this->idempotencyKey('cancellation')
        );
        $this->cacheService($context['host']['id'], $result['service'], 2);
        return $result;
    }

    public function ipList($hostId, $clientId)
    {
        $detail = $this->detail($hostId, $clientId);
        $list = [];
        if ($detail['ip'] !== '') {
            $list[] = [
                'ip' => $detail['ip'],
                'subnet_mask' => '',
                'gateway' => '',
            ];
        }
        return ['list' => $list, 'count' => count($list)];
    }

    public function emptyChart()
    {
        return ['list' => [], 'unit' => 'Mbps'];
    }

    public function emptyFlow()
    {
        return TrafficFlow::unavailable();
    }

    public function flow($hostId, $clientId)
    {
        $context = $this->context($hostId, $clientId, true);
        if (empty($context['operation'])
            || $context['operation']['state'] !== 'delivered'
            || (string)$context['service_id'] === '') {
            return TrafficFlow::unavailable();
        }
        try {
            $service = $this->service($context, 10);
            return TrafficFlow::fromSummary($service['traffic'] ?? null);
        } catch (\Throwable $e) {
            return TrafficFlow::unavailable();
        }
    }

    private function context($hostId, $clientId, $allowIncomplete = false)
    {
        $hostId = (int)$hostId;
        $clientId = (int)$clientId;
        if ($hostId < 1 || $clientId < 1) {
            throw new \DomainException('请先登录');
        }
        $host = Db::name('host')->where('id', $hostId)
            ->where('client_id', $clientId)->where('is_delete', 0)->find();
        if (!$host) {
            throw new \DomainException('无权访问该产品');
        }
        $product = Db::name('product')->where('id', (int)$host['product_id'])->find();
        $mapping = NativePurchaseBinding::resolve($host, $product);
        if (!$mapping) {
            throw new \DomainException('该产品暂不支持此操作');
        }
        $purchase = Db::name('module_landcloud_purchase')->where('host_id', $hostId)
            ->where('client_id', $clientId)->find();
        $operation = Db::name('module_landcloud_operation')->where('host_id', $hostId)->find();
        $delivery = Db::name('module_landcloud_delivery')->where('host_id', $hostId)->find();
        if (!$allowIncomplete
            && (!$purchase || !$operation || $operation['state'] !== 'delivered')) {
            throw new \DomainException('实例尚未完成开通');
        }
        $plan = $purchase
            ? json_decode((string)$purchase['plan_snapshot'], true)
            : null;
        if (!is_array($plan)) {
            $plan = json_decode((string)($mapping['plan_snapshot'] ?? ''), true);
        }
        if (!is_array($plan)) {
            throw new \DomainException('产品配置异常，请联系管理员');
        }
        return [
            'host' => $host,
            'product' => $product,
            'mapping' => $mapping,
            'purchase' => $purchase,
            'operation' => $operation,
            'delivery' => $delivery,
            'plan' => $plan,
            'service_id' => $operation ? (string)$operation['upstream_service_id'] : '',
            'client' => call_user_func($this->clientFactory, (int)$mapping['server_id']),
        ];
    }

    private function pendingStatusText($operation)
    {
        $state = is_array($operation) ? (string)($operation['state'] ?? '') : '';
        $code = is_array($operation) ? (string)($operation['last_code'] ?? '') : '';
        if ($state === 'uncertain' || $code === 'SUBMIT_UNCONFIRMED') {
            return '开通结果核对中';
        }
        if (in_array($state, ['ready', 'submitting', 'processing'], true)) {
            return '开通处理中';
        }
        if ($state === 'failed_confirmed') {
            return '开通失败';
        }
        return '等待开通';
    }

    private function service(array $context, $ttl)
    {
        $key = 'landcloud_service_' . (int)$context['host']['id'];
        $service = Cache::get($key);
        if (is_array($service) && (int)($service['_cache_expires'] ?? 0) > time()) {
            return $service;
        }
        try {
            $service = $context['client']->service($context['service_id']);
        } catch (\Throwable $e) {
            $service = $this->degradedService($context);
            if ($service === null) {
                throw $e;
            }
        }
        $this->cacheService((int)$context['host']['id'], $service, $ttl);
        return $service;
    }

    private function degradedService(array $context)
    {
        $delivery = $context['delivery'];
        if (!$delivery) {
            return null;
        }
        $ip = filter_var((string)$delivery['ip'], FILTER_VALIDATE_IP)
            ? (string)$delivery['ip']
            : '';
        $periodDays = max(0, (int)($context['purchase']['period_days'] ?? 0));
        return [
            'id' => (string)$context['service_id'],
            'name' => (string)($context['plan']['name'] ?? ''),
            'plan_id' => (string)($context['purchase']['plan_id'] ?? ''),
            'status' => 'active',
            'power_state' => '',
            'currency' => (string)($context['plan']['currency'] ?? ''),
            'period_days' => $periodDays,
            'expires_at' => (int)$delivery['expires_at'] > 0
                ? (int)$delivery['expires_at'] : null,
            'grace_ends_at' => null,
            'cancel_at_period_end' => false,
            'auto_renew_enabled' => false,
            'addresses' => $ip !== ''
                ? [['host' => '', 'ips' => [$ip], 'state' => '', 'source' => 'local']]
                : [],
            'error_reference' => '',
            '_degraded' => true,
        ];
    }

    private function cacheService($hostId, array $service, $ttl)
    {
        $service['_cache_expires'] = time() + max(1, (int)$ttl);
        Cache::set('landcloud_service_' . (int)$hostId, $service, max(1, (int)$ttl));
    }

    private function syncHost(array $context, array $service)
    {
        $updates = [];
        $renewalPending = Db::name('module_landcloud_renewal')
            ->where('host_id', (int)$context['host']['id'])
            ->where('state', '<>', 'delivered')
            ->find();
        $hostName = empty($service['_degraded'])
            ? $this->nativeServiceIdentifier($service['id'] ?? '')
            : '';
        if ($hostName !== '' && trim((string)$context['host']['name']) === '') {
            $updates['name'] = $hostName;
        }
        if (!$renewalPending
            && in_array($service['status'], ['active', 'grace'], true)
            && (int)$service['expires_at'] > 0) {
            $updates['due_time'] = (int)$service['expires_at'];
        }
        if ($context['host']['status'] === 'Pending' && $service['status'] === 'active') {
            $updates['status'] = 'Active';
        }
        if (!$renewalPending && $context['delivery'] && (int)$service['expires_at'] > 0) {
            Db::name('module_landcloud_delivery')->where('host_id', (int)$context['host']['id'])
                ->update(['expires_at' => (int)$service['expires_at']]);
        }
        if ($updates) {
            $updates['update_time'] = time();
            Db::name('host')->where('id', (int)$context['host']['id'])->update($updates);
        }
    }

    private function nativeServiceIdentifier($value)
    {
        $value = preg_replace('/[\x00-\x1F\x7F]/u', '', trim((string)$value));
        if (!is_string($value) || !preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9._-]{0,98}[A-Za-z0-9])?$/D', $value)) {
            return '';
        }
        return $value;
    }

    private function isUpstreamServiceId($value)
    {
        return is_string($value)
            && preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD', $value) === 1;
    }

    private function saveControl($hostId, $serviceId, $operation, array $result)
    {
        $now = time();
        $row = [
            'host_id' => (int)$hostId,
            'service_id' => (string)$serviceId,
            'operation' => (string)$operation,
            'request_id' => (string)$result['request_id'],
            'task_id' => (string)$result['task_id'],
            'state' => $result['task_id'] === '' ? 'completed' : 'pending',
            'last_code' => $result['task_id'] === '' ? 'SUBMITTED' : 'TASK_PENDING',
            'next_at' => $now + 3,
            'updated_at' => $now,
        ];
        $existing = Db::name('module_landcloud_control')->where('host_id', (int)$hostId)->find();
        if ($existing) {
            Db::name('module_landcloud_control')->where('host_id', (int)$hostId)->update($row);
        } else {
            Db::name('module_landcloud_control')->insert($row);
        }
    }

    private function pollControl(array $context)
    {
        $row = Db::name('module_landcloud_control')->where('host_id', (int)$context['host']['id'])->find();
        if (!$row || !in_array($row['state'], ['pending', 'running'], true)
            || (int)$row['next_at'] > time() || $row['task_id'] === '') {
            return;
        }
        $task = $context['client']->task((string)$row['task_id']);
        if ($task['service_id'] !== '' && $task['service_id'] !== $context['service_id']) {
            throw new \DomainException('操作状态异常，请稍后重试');
        }
        $state = $task['status'] === 'completed' ? 'completed'
            : ($task['status'] === 'failed' ? 'failed' : 'running');
        Db::name('module_landcloud_control')->where('host_id', (int)$context['host']['id'])->update([
            'state' => $state,
            'last_code' => $state === 'completed' ? 'TASK_COMPLETED'
                : ($state === 'failed' ? 'TASK_FAILED' : 'TASK_RUNNING'),
            'next_at' => time() + 3,
            'updated_at' => time(),
        ]);
        if ($state === 'completed'
            && in_array($row['operation'], ['reset_password', 'reinstall'], true)
            && $context['delivery']) {
            try {
                $this->refreshCredentials($context, $this->service($context, 2));
            } catch (\Throwable $e) {
                // The task is already complete; keep status polling available if
                // the new credentials need a short additional propagation delay.
            }
        }
    }

    private function refreshCredentials(array $context, array $service = null)
    {
        if ($service === null) {
            $service = $this->service($context, 2);
        }
        if ((string)($service['status'] ?? '') !== 'active') {
            return false;
        }
        $credentials = $context['client']->credentials($context['service_id']);
        $password = (string)($credentials['password'] ?? '');
        $delivery = $context['delivery'];
        if (!$delivery) {
            throw new \DomainException('交付资料需管理员核实');
        }

        $parsed = DeliveryCredentials::fromNote($credentials['delivery_note'] ?? '');
        $ip = $parsed['host'] !== '' ? $parsed['host'] : (string)$delivery['ip'];
        $username = $parsed['username'] !== '' ? $parsed['username'] : (string)$delivery['username'];
        $port = $parsed['port'] > 0 ? $parsed['port'] : (int)$delivery['port'];
        if (!filter_var($ip, FILTER_VALIDATE_IP) || $port < 1 || $port > 65535) {
            throw new \DomainException('交付资料需管理员核实');
        }

        $now = time();
        $update = [
            'ip' => $ip,
            'username' => $username,
            'port' => $port,
            'delivery_note' => sprintf('SSH 登录：%s@%s:%d', $username, $ip, $port),
        ];
        if ($password !== '') {
            if (!function_exists('aes_password_encode')) {
                throw new \RuntimeException('原生凭证加密组件不可用');
            }
            $update['password_encrypted'] = aes_password_encode($password);
        }
        Db::name('module_landcloud_delivery')->where('host_id', (int)$context['host']['id'])
            ->update($update);

        if (function_exists('aes_password_encode') && function_exists('aes_password_decode')) {
            $nativePassword = $password;
            if ($nativePassword === '') {
                $nativePassword = (string)aes_password_decode((string)$delivery['password_encrypted']);
            }
            NativeConnection::write(
                (int)$context['host']['id'],
                $ip,
                $port,
                $username,
                $nativePassword,
                $now,
                [
                    'image_icon' => (string)$this->systemImage()['icon'],
                    'image_name' => (string)$this->systemImage()['name'],
                    'power_status' => $this->powerStatus($service),
                    'area' => trim((string)($context['plan']['location'] ?? '')),
                    'city' => '',
                    'country_id' => 0,
                ]
            );
        } else {
            Db::name('host_addition')->where('host_id', (int)$context['host']['id'])
                ->update(['port' => $port, 'update_time' => $now]);
        }
        return true;
    }

    private function powerStatus(array $service)
    {
        if (!empty($service['_degraded'])) {
            return 'operating';
        }
        if ($service['status'] === 'delivery') {
            return 'pending';
        }
        if (in_array($service['status'], ['operating'], true)
            || in_array($service['power_state'], ['starting', 'stopping', 'restarting'], true)) {
            return 'operating';
        }
        if ($service['status'] === 'failed' || $service['status'] === 'terminated') {
            return 'fault';
        }
        return $service['power_state'] === 'stopped' ? 'off' : 'on';
    }

    private function bandwidthValue($bandwidth)
    {
        if (preg_match('/([0-9]+(?:\.[0-9]+)?)/', (string)$bandwidth, $match)) {
            return $match[1];
        }
        return (string)$bandwidth;
    }

    private function leadingInteger($value)
    {
        if (!is_string($value)
            || !preg_match('/(\d+)/', $value, $matches)
            || (int)$matches[1] < 1) {
            return 0;
        }
        return (int)$matches[1];
    }

    private function countryIso($location)
    {
        $location = strtoupper(trim((string)$location));
        $known = [
            'TEST' => 'CN',
            'CHINA' => 'CN',
            '中国' => 'CN',
            'UNITED STATES' => 'US',
            'USA' => 'US',
            'US' => 'US',
            'JAPAN' => 'JP',
            'JP' => 'JP',
            'HONG KONG' => 'HK',
            'HONGKONG' => 'HK',
            'HK' => 'HK',
            'SINGAPORE' => 'SG',
            'SG' => 'SG',
            'GERMANY' => 'DE',
            'DE' => 'DE',
            'UNITED KINGDOM' => 'GB',
            'GB' => 'GB',
        ];
        if (isset($known[$location])) {
            return $known[$location];
        }
        return preg_match('/^[A-Z]{2}$/D', $location) ? $location : 'CN';
    }

    private function systemImage()
    {
        return PresetSystem::image();
    }

    private function idempotencyKey($prefix)
    {
        return substr('lc-' . $prefix . '-' . bin2hex(random_bytes(20)), 0, 80);
    }
}
