<?php
namespace server\landcloud\lib;

/** Strict LandCloud API v1 client for catalog import and server fulfilment. */
class LandCloudApiClient
{
    const OFFICIAL_BASE_URL = 'https://www.landcloud.cfd/api/v1';
    const MAX_RESPONSE_BYTES = 4194304;
    const MAX_PLANS = 5000;

    private $baseUrl;
    private $apiKey;
    private $transport;

    public function __construct($baseUrl, $apiKey, callable $transport = null)
    {
        $baseUrl = rtrim(trim((string)$baseUrl), '/');
        if ($baseUrl === 'https://landcloud.cfd' || $baseUrl === 'https://www.landcloud.cfd') {
            $baseUrl .= '/api/v1';
        }
        if ($baseUrl !== self::OFFICIAL_BASE_URL) {
            throw new \InvalidArgumentException('接口地址只允许 https://www.landcloud.cfd/api/v1');
        }
        if (!is_string($apiKey) || strlen($apiKey) < 20 || strlen($apiKey) > 4096
            || preg_match('/[\x00-\x20\x7f]/', $apiKey)) {
            throw new \InvalidArgumentException('请在接口密码中填写有效 LandCloud API Key');
        }
        $this->baseUrl = $baseUrl;
        $this->apiKey = $apiKey;
        $this->transport = $transport ?: [self::class, 'curlTransport'];
    }

    public function __debugInfo()
    {
        return ['baseUrl' => $this->baseUrl, 'credentials' => '[REDACTED]'];
    }

    public function terms()
    {
        $data = $this->get('/terms');
        if (!is_array($data)
            || !isset($data['version'], $data['updated_at'])
            || !is_string($data['version'])
            || $data['version'] === ''
            || strlen($data['version']) > 80
            || !is_string($data['updated_at'])
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $data['updated_at'])) {
            throw new \DomainException('LandCloud 协议响应格式异常');
        }
        $url = isset($data['url']) && is_string($data['url']) ? $data['url'] : '';
        if ($url !== '' && !preg_match('~^https://~i', $url)) {
            $url = '';
        }
        return [
            'version' => $data['version'],
            'url' => $url,
            'updated_at' => $data['updated_at'],
        ];
    }

    public function wallet()
    {
        $data = $this->get('/wallet');
        if (!is_array($data)
            || !isset($data['currency'], $data['balance_cents'])
            || !is_string($data['currency'])
            || !preg_match('/^[A-Z]{3}$/D', $data['currency'])
            || !is_int($data['balance_cents'])
            || $data['balance_cents'] < 0) {
            throw new \DomainException('LandCloud 钱包响应格式异常');
        }
        return [
            'currency' => $data['currency'],
            'balance_cents' => $data['balance_cents'],
        ];
    }

    public function plans()
    {
        $data = $this->get('/plans');
        if (!is_array($data)
            || ($data !== [] && array_keys($data) !== range(0, count($data) - 1))) {
            throw new \DomainException('LandCloud 套餐列表格式异常');
        }
        if (count($data) > self::MAX_PLANS) {
            throw new \DomainException('LandCloud 套餐数量超过安全上限');
        }

        $plans = [];
        foreach ($data as $row) {
            $plans[] = $this->normalizePlan($row);
        }
        return $plans;
    }

    public function createOrder($planId, $quote, $termsVersion, $idempotencyKey, $computePreset = null)
    {
        $planId = $this->identifier($planId, 80, '套餐 ID');
        if (!is_string($quote) || !preg_match('/^[a-f0-9]{64}$/D', $quote)) {
            throw new \DomainException('LandCloud 套餐报价指纹无效');
        }
        $termsVersion = $this->boundedText($termsVersion, 80, 'LandCloud 协议版本');
        $idempotencyKey = $this->idempotencyKey($idempotencyKey);
        $payload = [
            'plan_id' => $planId,
            'quote' => $quote,
            'accepts_terms' => true,
            'terms_version' => $termsVersion,
        ];
        if ($computePreset !== null) {
            $preset = $this->normalizeComputePreset($computePreset, '购买时配置');
            $payload['compute_preset'] = $preset['id'];
            $payload['compute_preset_period_cents'] = $preset['period_cents'];
        }
        $data = $this->request('POST', '/orders', $payload, $idempotencyKey, [202]);
        return $this->normalizeOrder($data);
    }

    public function order($orderId)
    {
        return $this->normalizeOrder($this->get('/orders/' . rawurlencode($this->identifier($orderId, 96, '订单 ID'))));
    }

    public function service($serviceId)
    {
        $data = $this->get('/services/' . rawurlencode($this->identifier($serviceId, 96, '服务 ID')));
        return $this->normalizeService($data);
    }

    public function upgradeQuote($serviceId, $cores, $memoryGb)
    {
        $serviceId = $this->identifier($serviceId, 96, '服务 ID');
        $cores = $this->upgradeTarget($cores, 256, '目标 CPU 核数');
        $memoryGb = $this->upgradeTarget($memoryGb, 4096, '目标内存');
        $data = $this->get(
            '/services/' . rawurlencode($serviceId)
            . '/upgrade-quote?cores=' . $cores . '&memory_gb=' . $memoryGb
        );
        if (!is_array($data)
            || !isset($data['service_id'], $data['from'], $data['to'])
            || !is_string($data['service_id'])
            || $data['service_id'] !== $serviceId
            || !is_array($data['from'])
            || !is_array($data['to'])) {
            throw new \DomainException('LandCloud 配置升级报价响应格式异常');
        }
        foreach (['monthly_delta_cents', 'period_delta_cents', 'remaining_days', 'total_days',
                     'due_cents', 'renewal_price_after_cents'] as $field) {
            if (!isset($data[$field]) || !is_int($data[$field]) || $data[$field] < 0) {
                throw new \DomainException('LandCloud 配置升级报价字段异常');
            }
        }
        if (!isset($data['requires_force_stop']) || !is_bool($data['requires_force_stop'])) {
            throw new \DomainException('LandCloud 配置升级关机要求异常');
        }
        $from = $this->normalizeCompute($data['from'], '升级前配置');
        $to = $this->normalizeCompute($data['to'], '升级后配置');
        if ($from['cores'] === null || $from['memory_gb'] === null
            || $to['cores'] === null || $to['memory_gb'] === null) {
            throw new \DomainException('LandCloud 配置升级报价缺少当前或目标配置');
        }
        return [
            'service_id' => $serviceId,
            'from' => $from,
            'to' => $to,
            'monthly_delta_cents' => $data['monthly_delta_cents'],
            'period_delta_cents' => $data['period_delta_cents'],
            'remaining_days' => $data['remaining_days'],
            'total_days' => $data['total_days'],
            'due_cents' => $data['due_cents'],
            'renewal_price_after_cents' => $data['renewal_price_after_cents'],
            'requires_force_stop' => $data['requires_force_stop'],
        ];
    }

    public function upgradeCompute(
        $serviceId,
        $cores,
        $memoryGb,
        $expectedDueCents,
        $confirmForceStop,
        $idempotencyKey
    ) {
        $serviceId = $this->identifier($serviceId, 96, '服务 ID');
        $cores = $this->upgradeTarget($cores, 256, '目标 CPU 核数');
        $memoryGb = $this->upgradeTarget($memoryGb, 4096, '目标内存');
        if (!is_int($expectedDueCents) || $expectedDueCents < 0) {
            throw new \DomainException('配置升级确认金额异常');
        }
        if (!is_bool($confirmForceStop)) {
            throw new \DomainException('配置升级关机确认异常');
        }
        $data = $this->request(
            'POST',
            '/services/' . rawurlencode($serviceId) . '/compute-upgrades',
            [
                'cores' => $cores,
                'memory_gb' => $memoryGb,
                'expected_due_cents' => $expectedDueCents,
                'confirm_force_stop' => $confirmForceStop,
            ],
            $this->idempotencyKey($idempotencyKey),
            [202]
        );
        if (!is_array($data)
            || !isset($data['request_id'], $data['service'], $data['upgrade'])
            || !array_key_exists('task_id', $data)
            || !is_array($data['service'])
            || !is_array($data['upgrade'])) {
            throw new \DomainException('LandCloud 配置升级响应格式异常');
        }
        $service = $this->normalizeService($data['service']);
        if ($service['id'] !== $serviceId) {
            throw new \DomainException('LandCloud 配置升级服务身份不一致');
        }
        $requestId = $this->identifier($data['request_id'], 96, '配置升级请求 ID');
        $taskId = $data['task_id'] !== null
            ? $this->identifier($data['task_id'], 96, '配置升级任务 ID') : '';
        $upgrade = $data['upgrade'];
        $upgradeStatus = isset($upgrade['status']) && is_string($upgrade['status'])
            ? $upgrade['status'] : '';
        if (!in_array($upgradeStatus, ['pending', 'completed', 'refunded', 'review'], true)) {
            throw new \DomainException('LandCloud 配置升级状态异常');
        }
        foreach (['charged_cents', 'price_after_cents'] as $field) {
            if (!isset($upgrade[$field]) || !is_int($upgrade[$field]) || $upgrade[$field] < 0) {
                throw new \DomainException('LandCloud 配置升级金额字段异常');
            }
        }
        return [
            'request_id' => $requestId,
            'task_id' => $taskId,
            'service' => $service,
            'upgrade' => [
                'id' => $this->identifier($upgrade['id'] ?? '', 96, '配置升级 ID'),
                'status' => $upgradeStatus,
                'charged_cents' => $upgrade['charged_cents'],
                'price_after_cents' => $upgrade['price_after_cents'],
            ],
        ];
    }

    public function renew($serviceId, $idempotencyKey)
    {
        $serviceId = $this->identifier($serviceId, 96, '服务 ID');
        $idempotencyKey = $this->idempotencyKey($idempotencyKey);
        $data = $this->request(
            'POST',
            '/services/' . rawurlencode($serviceId) . '/renewals',
            [],
            $idempotencyKey,
            [200]
        );
        if (!is_array($data)
            || !array_key_exists('request_id', $data)
            || !array_key_exists('service', $data)) {
            throw new \DomainException('LandCloud 续费响应格式异常');
        }
        $requestId = $this->identifier($data['request_id'], 96, '续费请求 ID');
        $taskId = isset($data['task_id']) && $data['task_id'] !== null
            ? $this->identifier($data['task_id'], 96, '任务 ID') : '';
        $service = $this->normalizeService($data['service']);
        if ($service['id'] !== $serviceId) {
            throw new \DomainException('LandCloud 续费服务身份不一致');
        }
        return [
            'request_id' => $requestId,
            'task_id' => $taskId,
            'service' => $service,
        ];
    }

    public function operate($serviceId, $operation, $idempotencyKey)
    {
        $serviceId = $this->identifier($serviceId, 96, '服务 ID');
        if (!in_array($operation, ['start', 'stop', 'restart', 'reset_password', 'reinstall'], true)) {
            throw new \InvalidArgumentException('LandCloud 机器操作不受支持');
        }
        $payload = ['operation' => $operation];
        if ($operation === 'reinstall') {
            $payload['confirm_data_loss'] = true;
        }
        $data = $this->request(
            'POST',
            '/services/' . rawurlencode($serviceId) . '/operations',
            $payload,
            $this->idempotencyKey($idempotencyKey),
            [202]
        );
        return $this->normalizeWriteResult($data, $serviceId, '机器操作');
    }

    public function consoleSession($serviceId, $idempotencyKey)
    {
        $serviceId = $this->identifier($serviceId, 96, '服务 ID');
        $data = $this->request(
            'POST',
            '/services/' . rawurlencode($serviceId) . '/console-sessions',
            [],
            $this->idempotencyKey($idempotencyKey),
            [201]
        );
        if (!is_array($data)
            || !isset($data['launch_url'], $data['expires_at'])
            || !is_string($data['launch_url'])
            || !is_string($data['expires_at'])) {
            throw new \DomainException('LandCloud 控制台响应格式异常');
        }
        $launchUrl = trim($data['launch_url']);
        $parts = parse_url($launchUrl);
        if (!is_array($parts)
            || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
            || !in_array(strtolower((string)($parts['host'] ?? '')), ['www.landcloud.cfd', 'landcloud.cfd'], true)
            || !isset($parts['path'])
            || !preg_match('#^/console/(?:launch|sandbox)(?:/|$)#D', $parts['path'])) {
            throw new \DomainException('LandCloud 控制台地址无效');
        }
        return [
            'launch_url' => $launchUrl,
            'expires_at' => $this->timestamp($data['expires_at'], '控制台过期时间'),
            'single_use' => isset($data['single_use']) && $data['single_use'] === true,
            'id' => isset($data['id']) ? $this->identifier($data['id'], 96, '控制台会话 ID') : '',
        ];
    }

    public function cancellation($serviceId, $enabled, $idempotencyKey)
    {
        return $this->updateSetting($serviceId, 'cancellation', $enabled, $idempotencyKey);
    }

    public function autoRenewal($serviceId, $enabled, $idempotencyKey)
    {
        return $this->updateSetting($serviceId, 'auto-renewal', $enabled, $idempotencyKey);
    }

    private function updateSetting($serviceId, $setting, $enabled, $idempotencyKey)
    {
        $serviceId = $this->identifier($serviceId, 96, '服务 ID');
        if (!is_bool($enabled)) {
            throw new \InvalidArgumentException('LandCloud 服务设置值无效');
        }
        $data = $this->request(
            'PUT',
            '/services/' . rawurlencode($serviceId) . '/' . $setting,
            ['enabled' => $enabled],
            $this->idempotencyKey($idempotencyKey),
            [200]
        );
        return $this->normalizeWriteResult($data, $serviceId, '服务设置');
    }

    private function normalizeWriteResult($data, $serviceId, $label)
    {
        if (!is_array($data)
            || !array_key_exists('request_id', $data)
            || !array_key_exists('service', $data)
            || !is_array($data['service'])) {
            throw new \DomainException('LandCloud ' . $label . '响应格式异常');
        }
        $requestId = $this->identifier($data['request_id'], 96, $label . '请求 ID');
        $taskId = isset($data['task_id']) && $data['task_id'] !== null
            ? $this->identifier($data['task_id'], 96, $label . '任务 ID') : '';
        $service = $this->normalizeService($data['service']);
        if ($service['id'] !== $serviceId) {
            throw new \DomainException('LandCloud ' . $label . '服务身份不一致');
        }
        return [
            'request_id' => $requestId,
            'task_id' => $taskId,
            'service' => $service,
        ];
    }

    private function normalizeService($data)
    {
        if (!is_array($data)) {
            throw new \DomainException('LandCloud 服务响应格式异常');
        }
        $status = isset($data['status']) && is_string($data['status']) ? $data['status'] : '';
        if (!in_array($status, ['delivery', 'active', 'operating', 'grace', 'failed', 'terminated'], true)) {
            throw new \DomainException('LandCloud 服务状态异常');
        }
        $addresses = [];
        if (isset($data['addresses'])) {
            if (!is_array($data['addresses']) || count($data['addresses']) > 64) {
                throw new \DomainException('LandCloud 服务地址列表格式异常');
            }
            foreach ($data['addresses'] as $address) {
                if (!is_array($address) || count($address) > 16) {
                    throw new \DomainException('LandCloud 服务地址格式异常');
                }
                $host = isset($address['host']) && is_string($address['host']) ? $address['host'] : '';
                $ips = [];
                if (isset($address['ips'])) {
                    if (!is_array($address['ips']) || count($address['ips']) > 32) {
                        throw new \DomainException('LandCloud 服务 IP 列表格式异常');
                    }
                    foreach ($address['ips'] as $ip) {
                        if (!is_string($ip) || strlen($ip) > 45) {
                            throw new \DomainException('LandCloud 服务 IP 格式异常');
                        }
                        $ips[] = $ip;
                    }
                }
                $addresses[] = [
                    'host' => substr($host, 0, 255),
                    'ips' => $ips,
                    'state' => isset($address['state']) && is_string($address['state'])
                        ? substr($address['state'], 0, 32) : '',
                    'source' => isset($address['source']) && is_string($address['source'])
                        ? substr($address['source'], 0, 64) : '',
                ];
            }
        }
        $expires = isset($data['expires_at']) && is_string($data['expires_at'])
            ? $this->timestamp($data['expires_at'], '服务到期时间') : null;
        $powerState = isset($data['power_state']) && is_string($data['power_state'])
            ? $data['power_state'] : '';
        if (!in_array($powerState, ['', 'running', 'stopped', 'starting', 'stopping', 'restarting'], true)) {
            $powerState = '';
        }
        $renewalPrice = null;
        if (array_key_exists('renewal_price_cents', $data)) {
            if (!is_int($data['renewal_price_cents']) || $data['renewal_price_cents'] < 0) {
                throw new \DomainException('LandCloud 服务续费价格格式异常');
            }
            $renewalPrice = $data['renewal_price_cents'];
        }
        $billingMonths = null;
        if (array_key_exists('billing_months', $data) && $data['billing_months'] !== null) {
            if (!is_int($data['billing_months']) || $data['billing_months'] < 1) {
                throw new \DomainException('LandCloud 服务计费月数格式异常');
            }
            $billingMonths = $data['billing_months'];
        }
        return [
            'id' => $this->identifier($data['id'] ?? '', 96, '服务 ID'),
            'name' => isset($data['name']) && is_string($data['name']) ? substr($data['name'], 0, 240) : '',
            'plan_id' => isset($data['plan_id']) ? $this->identifier($data['plan_id'], 80, '套餐 ID') : '',
            'status' => $status,
            'power_state' => $powerState,
            'currency' => isset($data['currency']) && is_string($data['currency'])
                && preg_match('/^[A-Z]{3}$/D', $data['currency']) ? $data['currency'] : '',
            'renewal_price_cents' => $renewalPrice,
            'billing_months' => $billingMonths,
            'period_days' => isset($data['period_days']) && is_int($data['period_days'])
                && $data['period_days'] > 0 && $data['period_days'] <= 3660 ? $data['period_days'] : 0,
            'expires_at' => $expires,
            'grace_ends_at' => isset($data['grace_ends_at']) && is_string($data['grace_ends_at'])
                ? $this->timestamp($data['grace_ends_at'], '宽限期结束时间') : null,
            'cancel_at_period_end' => isset($data['cancel_at_period_end']) && $data['cancel_at_period_end'] === true,
            'auto_renew_enabled' => isset($data['auto_renew_enabled']) && $data['auto_renew_enabled'] === true,
            'traffic' => $this->normalizeTrafficSummary(
                array_key_exists('traffic', $data) ? $data['traffic'] : null
            ),
            'compute' => array_key_exists('compute', $data)
                ? $this->normalizeCompute($data['compute'], '服务当前配置') : null,
            'upgrade' => array_key_exists('upgrade', $data)
                ? $this->normalizeUpgradeAvailability($data['upgrade']) : null,
            'addresses' => $addresses,
            'error_reference' => isset($data['error_reference']) && is_string($data['error_reference'])
                ? substr($data['error_reference'], 0, 120) : '',
        ];
    }

    private function normalizeCompute($data, $label)
    {
        if (!is_array($data)) {
            throw new \DomainException('LandCloud ' . $label . '格式异常');
        }
        $cores = array_key_exists('cores', $data) ? $data['cores'] : null;
        $memoryGb = array_key_exists('memory_gb', $data) ? $data['memory_gb'] : null;
        foreach ([$cores, $memoryGb] as $value) {
            if ($value !== null && (!is_int($value) || $value < 1)) {
                throw new \DomainException('LandCloud ' . $label . '字段异常');
            }
        }
        return ['cores' => $cores, 'memory_gb' => $memoryGb];
    }

    private function normalizeUpgradeAvailability($data)
    {
        if (!is_array($data)
            || !isset($data['available'])
            || !is_bool($data['available'])
            || !array_key_exists('reason', $data)
            || ($data['reason'] !== null && !is_string($data['reason']))) {
            throw new \DomainException('LandCloud 服务升级能力格式异常');
        }
        foreach (['max_cores', 'max_memory_gb', 'core_month_cents', 'memory_gb_month_cents'] as $field) {
            if (!isset($data[$field]) || !is_int($data[$field]) || $data[$field] < 0) {
                throw new \DomainException('LandCloud 服务升级能力字段异常');
            }
        }
        return [
            'available' => $data['available'],
            'reason' => $data['reason'] === null ? null : substr($data['reason'], 0, 500),
            'max_cores' => $data['max_cores'],
            'max_memory_gb' => $data['max_memory_gb'],
            'core_month_cents' => $data['core_month_cents'],
            'memory_gb_month_cents' => $data['memory_gb_month_cents'],
        ];
    }

    private function normalizeTrafficSummary($data)
    {
        if ($data === null) {
            return null;
        }
        if (!is_array($data)
            || !isset($data['metered'])
            || !is_bool($data['metered'])
            || !isset($data['quota_gb'])
            || !is_int($data['quota_gb'])
            || $data['quota_gb'] < 0) {
            throw new \DomainException('LandCloud 服务流量汇总格式异常');
        }
        $period = isset($data['period']) && is_string($data['period']) ? $data['period'] : null;
        if ($period !== null && !preg_match('/^\d{4}-(?:0[1-9]|1[0-2])$/D', $period)) {
            throw new \DomainException('LandCloud 服务流量统计月份异常');
        }
        $periodStart = isset($data['period_start']) && is_string($data['period_start'])
            ? $this->rfc3339Timestamp($data['period_start'], '流量统计开始时间') : null;
        $periodEnd = isset($data['period_end']) && is_string($data['period_end'])
            ? $this->rfc3339Timestamp($data['period_end'], '流量统计结束时间') : null;
        $usedBytes = null;
        if (array_key_exists('used_bytes', $data) && $data['used_bytes'] !== null) {
            if (!is_int($data['used_bytes']) || $data['used_bytes'] < 0) {
                throw new \DomainException('LandCloud 服务已用流量格式异常');
            }
            $usedBytes = $data['used_bytes'];
        }
        $quotaBytes = null;
        if (array_key_exists('quota_bytes', $data) && $data['quota_bytes'] !== null) {
            if (!is_int($data['quota_bytes']) || $data['quota_bytes'] < 0) {
                throw new \DomainException('LandCloud 服务流量额度格式异常');
            }
            $quotaBytes = $data['quota_bytes'];
        }
        $overQuota = $this->nullableBoolean($data, 'over_quota', '服务流量超额状态');
        $limited = $this->nullableBoolean($data, 'limited', '服务流量限速状态');
        $limitMbps = null;
        if (array_key_exists('limit_mbps', $data) && $data['limit_mbps'] !== null) {
            if (!is_int($data['limit_mbps']) || $data['limit_mbps'] < 0) {
                throw new \DomainException('LandCloud 服务限速值格式异常');
            }
            $limitMbps = $data['limit_mbps'];
        }
        $updatedAt = isset($data['updated_at']) && is_string($data['updated_at'])
            ? $this->timestamp($data['updated_at'], '流量更新时间') : null;
        return [
            'metered' => $data['metered'],
            'period' => $period,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'used_bytes' => $usedBytes,
            'quota_gb' => $data['quota_gb'],
            'quota_bytes' => $quotaBytes,
            'over_quota' => $overQuota,
            'limited' => $limited,
            'limit_mbps' => $limitMbps,
            'updated_at' => $updatedAt,
        ];
    }

    public function task($taskId)
    {
        $data = $this->get('/tasks/' . rawurlencode($this->identifier($taskId, 96, '任务 ID')));
        if (!is_array($data)) {
            throw new \DomainException('LandCloud 任务响应格式异常');
        }
        $status = isset($data['status']) && is_string($data['status']) ? $data['status'] : '';
        if (!in_array($status, ['pending', 'running', 'completed', 'failed'], true)) {
            throw new \DomainException('LandCloud 任务状态异常');
        }
        return [
            'id' => $this->identifier($data['id'] ?? '', 96, '任务 ID'),
            'service_id' => isset($data['service_id']) && $data['service_id'] !== null
                ? $this->identifier($data['service_id'], 96, '服务 ID') : '',
            'operation' => isset($data['operation']) && is_string($data['operation'])
                ? substr($data['operation'], 0, 80) : '',
            'status' => $status,
            'error_reference' => isset($data['error_reference']) && is_string($data['error_reference'])
                ? substr($data['error_reference'], 0, 120) : '',
        ];
    }

    public function credentials($serviceId)
    {
        $data = $this->get('/services/' . rawurlencode($this->identifier($serviceId, 96, '服务 ID')) . '/credentials');
        if (!is_array($data)) {
            throw new \DomainException('LandCloud 连接凭证响应格式异常');
        }
        $password = null;
        if (array_key_exists('password', $data) && $data['password'] !== null) {
            if (!is_string($data['password']) || strlen($data['password']) > 1024) {
                throw new \DomainException('LandCloud 连接密码格式异常');
            }
            $password = $data['password'];
        }
        $note = null;
        if (array_key_exists('delivery_note', $data) && $data['delivery_note'] !== null) {
            if (!is_string($data['delivery_note']) || strlen($data['delivery_note']) > 4000) {
                throw new \DomainException('LandCloud 交付说明格式异常');
            }
            $note = $data['delivery_note'];
        }
        return [
            'service_id' => $this->identifier($data['service_id'] ?? $serviceId, 96, '服务 ID'),
            'password' => $password,
            'delivery_note' => $note,
        ];
    }

    private function normalizePlan($row)
    {
        if (!is_array($row)) {
            throw new \DomainException('LandCloud 套餐字段格式异常');
        }
        foreach (['id', 'name', 'cpu', 'memory', 'disk', 'bandwidth', 'currency'] as $field) {
            if (!isset($row[$field]) || !is_string($row[$field]) || $row[$field] === '') {
                throw new \DomainException('LandCloud 套餐字段不完整');
            }
        }
        if (!array_key_exists('location', $row)
            || ($row['location'] !== null && (!is_string($row['location']) || $row['location'] === ''))) {
            throw new \DomainException('LandCloud 套餐地区字段异常');
        }
        $location = $row['location'] === null ? '' : $row['location'];
        if (strlen($row['id']) > 80 || strlen($row['name']) > 240
            || strlen($location) > 100 || strlen($row['cpu']) > 100
            || strlen($row['memory']) > 100 || strlen($row['disk']) > 100
            || strlen($row['bandwidth']) > 100
            || !preg_match('/^[A-Z]{3}$/D', $row['currency'])) {
            throw new \DomainException('LandCloud 套餐字段超出安全范围');
        }
        foreach (['initial_price_cents', 'renewal_price_cents', 'period_days', 'available'] as $field) {
            if (!isset($row[$field]) || !is_int($row[$field]) || $row[$field] < 0) {
                throw new \DomainException('LandCloud 套餐金额、周期或库存字段异常');
            }
        }
        if (!array_key_exists('billing_months', $row)
            || ($row['billing_months'] !== null && (!is_int($row['billing_months']) || $row['billing_months'] < 1))) {
            throw new \DomainException('LandCloud 套餐计费月数异常');
        }
        if (!isset($row['purchase_enabled'], $row['availability_unverified'])
            || !is_bool($row['purchase_enabled'])
            || !is_bool($row['availability_unverified'])) {
            throw new \DomainException('LandCloud 套餐购买状态异常');
        }
        $quote = isset($row['quote']) && is_string($row['quote']) ? $row['quote'] : '';
        if ($quote !== '' && !preg_match('/^[a-f0-9]{64}$/D', $quote)) {
            throw new \DomainException('LandCloud 套餐报价指纹异常');
        }
        $traffic = '';
        foreach (['traffic', 'flow'] as $trafficField) {
            if (isset($row[$trafficField]) && $row[$trafficField] !== null) {
                if (!is_string($row[$trafficField]) || strlen($row[$trafficField]) > 100) {
                    throw new \DomainException('LandCloud 套餐流量字段超出安全范围');
                }
                $traffic = trim($row[$trafficField]);
                break;
            }
        }
        $trafficQuotaGb = null;
        if (array_key_exists('traffic_quota_gb', $row)) {
            if (!is_int($row['traffic_quota_gb']) || $row['traffic_quota_gb'] < 0) {
                throw new \DomainException('LandCloud 套餐流量额度字段异常');
            }
            $trafficQuotaGb = $row['traffic_quota_gb'];
            if ($traffic === '') {
                $traffic = $trafficQuotaGb === 0 ? '不限' : $trafficQuotaGb . ' GB';
            }
        }
        $resourceType = isset($row['resource_type']) && is_string($row['resource_type'])
            ? $row['resource_type'] : '';
        if (!in_array($resourceType, ['', 'qemu', 'lxc'], true)) {
            throw new \DomainException('LandCloud 套餐资源配置类型异常');
        }
        $computeUpgradeEnabled = false;
        if (array_key_exists('compute_upgrade_enabled', $row)) {
            if (!is_bool($row['compute_upgrade_enabled'])) {
                throw new \DomainException('LandCloud 套餐配置升级状态异常');
            }
            $computeUpgradeEnabled = $row['compute_upgrade_enabled'];
        }
        $computePresets = [];
        if (array_key_exists('compute_presets', $row)) {
            if (!is_array($row['compute_presets']) || count($row['compute_presets']) > 64) {
                throw new \DomainException('LandCloud 套餐购买配置列表异常');
            }
            $seenPresetIds = [];
            foreach ($row['compute_presets'] as $preset) {
                $preset = $this->normalizeComputePreset($preset, '购买时配置');
                if (isset($seenPresetIds[$preset['id']])) {
                    throw new \DomainException('LandCloud 套餐购买配置重复');
                }
                $seenPresetIds[$preset['id']] = true;
                $computePresets[] = $preset;
            }
        }
        return [
            'id' => $row['id'],
            'name' => $row['name'],
            'location' => $location,
            'cpu' => $row['cpu'],
            'memory' => $row['memory'],
            'disk' => $row['disk'],
            'bandwidth' => $row['bandwidth'],
            'traffic' => $traffic,
            'traffic_quota_gb' => $trafficQuotaGb,
            'currency' => $row['currency'],
            'initial_price_cents' => $row['initial_price_cents'],
            'renewal_price_cents' => $row['renewal_price_cents'],
            'billing_months' => $row['billing_months'],
            'period_days' => $row['period_days'],
            'purchase_enabled' => $row['purchase_enabled'],
            'quote' => $quote,
            'available' => $row['available'],
            'availability_unverified' => $row['availability_unverified'],
            'resource_type' => $resourceType,
            'compute_upgrade_enabled' => $computeUpgradeEnabled,
            'compute_presets' => $computePresets,
        ];
    }

    private function normalizeOrder($data)
    {
        if (!is_array($data)) {
            throw new \DomainException('LandCloud 订单响应格式异常');
        }
        $status = isset($data['status']) && is_string($data['status']) ? $data['status'] : '';
        if (!in_array($status, [
            'delivery',
            'active',
            'operating',
            'grace',
            'failed',
            'terminated',
            'transferred',
        ], true)) {
            throw new \DomainException('LandCloud 订单状态异常');
        }
        if (!isset($data['currency'], $data['amount_cents'], $data['created_at'])
            || !is_string($data['currency']) || !preg_match('/^[A-Z]{3}$/D', $data['currency'])
            || !is_int($data['amount_cents']) || $data['amount_cents'] < 0
            || !is_string($data['created_at'])) {
            throw new \DomainException('LandCloud 订单字段不完整');
        }
        $serviceId = isset($data['service_id']) && $data['service_id'] !== null
            ? $this->identifier($data['service_id'], 96, '服务 ID') : '';
        $taskId = isset($data['task_id']) && $data['task_id'] !== null
            ? $this->identifier($data['task_id'], 96, '任务 ID') : '';
        $computePreset = null;
        if (array_key_exists('compute_preset', $data) && $data['compute_preset'] !== null) {
            $computePreset = $this->normalizeOrderComputePreset($data['compute_preset']);
        }
        return [
            'id' => $this->identifier($data['id'] ?? '', 96, '订单 ID'),
            'currency' => $data['currency'],
            'amount_cents' => $data['amount_cents'],
            'created_at' => $data['created_at'],
            'service_id' => $serviceId,
            'status' => $status,
            'task_id' => $taskId,
            'compute_preset' => $computePreset,
        ];
    }

    private function normalizeComputePreset($data, $label)
    {
        if (!is_array($data)
            || !isset($data['id'], $data['cores'], $data['memory_gb'], $data['period_cents'])
            || !is_int($data['cores']) || $data['cores'] < 1 || $data['cores'] > 256
            || !is_int($data['memory_gb']) || $data['memory_gb'] < 1 || $data['memory_gb'] > 4096
            || !is_int($data['period_cents']) || $data['period_cents'] < 0) {
            throw new \DomainException('LandCloud ' . $label . '字段异常');
        }
        return [
            'id' => $this->identifier($data['id'], 80, $label . ' ID'),
            'cores' => $data['cores'],
            'memory_gb' => $data['memory_gb'],
            'period_cents' => $data['period_cents'],
        ];
    }

    private function normalizeOrderComputePreset($data)
    {
        if (!is_array($data)
            || !isset($data['id'], $data['cores'], $data['memory_gb'], $data['status'])
            || !is_int($data['cores']) || $data['cores'] < 1
            || !is_int($data['memory_gb']) || $data['memory_gb'] < 1
            || !is_string($data['status'])
            || !in_array($data['status'], ['pending', 'requested', 'skipped'], true)
            || !array_key_exists('note', $data)
            || ($data['note'] !== null && !is_string($data['note']))) {
            throw new \DomainException('LandCloud 订单购买配置格式异常');
        }
        return [
            'id' => $this->identifier($data['id'], 80, '订单购买配置 ID'),
            'cores' => $data['cores'],
            'memory_gb' => $data['memory_gb'],
            'status' => $data['status'],
            'note' => $data['note'] === null ? null : substr($data['note'], 0, 500),
        ];
    }

    private function upgradeTarget($value, $maximum, $label)
    {
        if (!is_int($value) || $value < 1 || $value > $maximum) {
            throw new \DomainException($label . '格式异常');
        }
        return $value;
    }

    private function get($path)
    {
        return $this->request('GET', $path);
    }

    private function request($method, $path, $payload = null, $idempotencyKey = '', array $accepted = [200])
    {
        $headers = [
            'Authorization: Bearer ' . $this->apiKey,
            'Accept: application/json',
            'User-Agent: LandCloudReseller/1.0',
        ];
        $body = null;
        if ($method !== 'GET') {
            $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($body)) {
                throw new \DomainException('LandCloud 请求格式异常');
            }
            $headers[] = 'Content-Type: application/json';
            if ($idempotencyKey !== '') {
                $headers[] = 'Idempotency-Key: ' . $this->idempotencyKey($idempotencyKey);
            }
        }
        try {
            $response = $method === 'GET'
                ? call_user_func($this->transport, $this->baseUrl . $path, $headers)
                : call_user_func($this->transport, $this->baseUrl . $path, $headers, $method, $body);
        } catch (\DomainException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new \DomainException('LandCloud 连接失败，请检查服务器出网、证书或代理设置');
        }
        if (!is_array($response)
            || !isset($response['status'], $response['body'])
            || !is_int($response['status'])
            || !is_string($response['body'])) {
            throw new \DomainException('LandCloud 返回了无效响应');
        }
        if (strlen($response['body']) > self::MAX_RESPONSE_BYTES) {
            throw new \DomainException('LandCloud 响应超过安全上限');
        }
        $json = json_decode($response['body'], true, 64, JSON_BIGINT_AS_STRING);
        if (!in_array($response['status'], $accepted, true)) {
            throw new \DomainException(
                $this->httpErrorMessage(
                    $response['status'],
                    $json,
                    $response['body'],
                    isset($response['headers']) && is_array($response['headers'])
                        ? $response['headers'] : []
                ),
                (int)$response['status']
            );
        }
        if (json_last_error() !== JSON_ERROR_NONE
            || !is_array($json)
            || !array_key_exists('data', $json)) {
            throw new \DomainException('LandCloud 业务响应格式异常');
        }
        return $json['data'];
    }

    private function identifier($value, $length, $label)
    {
        if (!is_string($value) || $value === '' || strlen($value) > $length
            || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]*$/D', $value)) {
            throw new \DomainException($label . '格式异常');
        }
        return $value;
    }

    private function boundedText($value, $length, $label)
    {
        if (!is_string($value) || $value === '' || strlen($value) > $length
            || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new \DomainException($label . '格式异常');
        }
        return $value;
    }

    private function idempotencyKey($value)
    {
        if (!is_string($value) || strlen($value) < 16 || strlen($value) > 80
            || !preg_match('/^[\x21-\x7e]+$/D', $value)) {
            throw new \DomainException('LandCloud 幂等键格式异常');
        }
        return $value;
    }

    private function timestamp($value, $label)
    {
        if (!is_string($value)
            || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z$/D', $value)) {
            throw new \DomainException($label . '格式异常');
        }
        try {
            $date = new \DateTimeImmutable($value);
        } catch (\Throwable $e) {
            throw new \DomainException($label . '格式异常');
        }
        $unix = $date->getTimestamp();
        if ($unix < 1) {
            throw new \DomainException($label . '格式异常');
        }
        return $unix;
    }

    private function rfc3339Timestamp($value, $label)
    {
        if (!is_string($value)
            || !preg_match(
                '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D',
                $value
            )) {
            throw new \DomainException($label . '格式异常');
        }
        try {
            $date = new \DateTimeImmutable($value);
        } catch (\Throwable $e) {
            throw new \DomainException($label . '格式异常');
        }
        $unix = $date->getTimestamp();
        if ($unix < 1) {
            throw new \DomainException($label . '格式异常');
        }
        return $unix;
    }

    private function nullableBoolean(array $data, $field, $label)
    {
        if (!array_key_exists($field, $data) || $data[$field] === null) {
            return null;
        }
        if (!is_bool($data[$field])) {
            throw new \DomainException('LandCloud ' . $label . '格式异常');
        }
        return $data[$field];
    }

    private function httpErrorMessage($status, $json, $body, array $headers = [])
    {
        $code = is_array($json) && isset($json['error']['code']) && is_string($json['error']['code'])
            ? $json['error']['code']
            : '';
        $reason = is_array($json) && isset($json['error']['reason']) && is_string($json['error']['reason'])
            ? $json['error']['reason']
            : '';
        $labels = [
            400 => '请求格式错误',
            401 => 'API Key 缺失、无效、过期或已撤销',
            403 => '渠道权限、邮箱验证或 API Scope 不满足',
            404 => '接口不存在',
            405 => '请求方法不允许',
            409 => '请求状态冲突',
            410 => '临时凭证已过期',
            415 => '请求内容类型错误',
            422 => '请求参数、余额或购买资格不满足',
            429 => '请求过于频繁，请稍后重试',
            500 => '服务端异常',
            503 => '服务暂不可用',
        ];
        $reasonLabels = [
            'unknown_field' => '请求包含不支持的字段',
            'invalid_body' => '请求内容格式错误',
            'invalid_field_type' => '请求字段类型错误',
            'invalid_idempotency_key' => '幂等键格式错误',
            'invalid_month' => '月份参数无效',
            'confirmation_required' => '需要确认后才能继续',
            'terms_not_accepted' => '未接受服务条款',
            'terms_version_changed' => '服务条款已更新，请重新确认',
            'preset_amount_required' => '选择配置预设时必须提供对应价格',
            'preset_amount_unexpected' => '未选择配置预设时不能提供预设价格',
            'quote_changed' => '套餐价格或配置已变化，请重新查询',
            'plan_unavailable' => '套餐当前不可购买',
            'purchasing_paused' => '当前暂停销售',
            'sold_out' => '商品已售罄',
            'inventory_unverified' => '库存暂时无法确认，请稍后重试',
            'request_in_progress' => '相同请求正在处理中，请勿重复提交',
            'preset_invalid' => '配置预设无效',
            'preset_amount_mismatch' => '配置预设价格不匹配，请重新查询',
            'preset_capacity_unavailable' => '所选配置当前容量不足',
            'insufficient_balance' => '账户余额不足，请联系管理员',
            'service_delivering' => '服务正在交付，请稍后重试',
            'service_busy' => '服务正在处理其他操作，请稍后重试',
            'invalid_service_state' => '当前服务状态不允许此操作',
            'service_not_running' => '服务未运行，无法执行该操作',
            'manual_review_required' => '操作需要人工审核',
            'reinstall_cooldown' => '重装操作仍在冷却期，请稍后重试',
            'operation_rate_limited' => '操作过于频繁，请稍后重试',
            'renewal_unavailable' => '当前服务暂不可续费',
            'state_changed' => '服务状态已变化，请刷新后重试',
            'request_changed' => '请求内容已变化，请重新确认',
            'upgrade_unavailable' => '当前服务不支持升级',
            'upgrade_at_maximum' => '当前配置已达到可升级上限',
            'upgrade_target_invalid' => '升级目标配置无效',
            'upgrade_amount_changed' => '升级价格已变化，请重新报价',
            'force_stop_required' => '升级前需要确认强制关机',
            'node_capacity_unavailable' => '当前节点容量不足',
            'upstream_read_failed' => '服务数据读取失败，请稍后重试',
            'console_unavailable' => '控制台暂不可用',
            'capability_unsupported' => '当前能力不受支持',
            'resource_type_mismatch' => '资源配置类型不匹配',
            'rate_limited' => '请求过于频繁，请稍后重试',
        ];
        $message = isset($reasonLabels[$reason])
            ? $reasonLabels[$reason]
            : (isset($labels[$status]) ? $labels[$status] : '请求失败');
        $reasonToken = preg_replace('/[^a-z0-9_\-]/i', '', substr($reason, 0, 80));
        $codeToken = preg_replace('/[^a-z0-9_\-]/i', '', substr($code, 0, 80));
        if ($reasonToken !== '') {
            $message .= '（' . $reasonToken . '）';
        } elseif ($codeToken !== '') {
            $message .= '（' . $codeToken . '）';
        }
        $retryAfter = $this->retryAfterSeconds($headers);
        if ($retryAfter !== null) {
            $message .= '；请在 ' . $retryAfter . ' 秒后重试';
        }
        if ($status === 403 && stripos($body, '<html') !== false) {
            $message .= '；可能被 Cloudflare 拦截，请核对 User-Agent 和出网环境';
        }
        return $message;
    }

    private function retryAfterSeconds(array $headers)
    {
        $value = '';
        foreach ($headers as $name => $headerValue) {
            if (is_int($name)) {
                if (!is_string($headerValue) || strpos($headerValue, ':') === false) {
                    continue;
                }
                list($headerName, $headerValue) = explode(':', $headerValue, 2);
            } else {
                $headerName = $name;
            }
            if (strtolower(trim((string)$headerName)) !== 'retry-after' || !is_string($headerValue)) {
                continue;
            }
            $value = trim($headerValue);
        }
        if ($value === '') {
            return null;
        }
        if (preg_match('/^\d{1,6}$/D', $value)) {
            $seconds = (int)$value;
            return $seconds > 0 ? $seconds : null;
        }
        try {
            $date = new \DateTimeImmutable($value);
            $seconds = $date->getTimestamp() - time();
            return $seconds > 0 ? $seconds : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public static function curlTransport($url, array $headers, $method = 'GET', $requestBody = null)
    {
        return self::curlRequest($method, $url, $headers, $requestBody);
    }

    public static function curlGet($url, array $headers)
    {
        return self::curlRequest('GET', $url, $headers);
    }

    public static function curlPost($url, array $headers, $body)
    {
        return self::curlRequest('POST', $url, $headers, $body);
    }

    private static function curlRequest($method, $url, array $headers, $requestBody = null)
    {
        if (!function_exists('curl_init')) {
            throw new \DomainException('PHP cURL 扩展不可用');
        }
        $handle = curl_init();
        $responseBody = '';
        $responseHeaders = [];
        try {
            $options = [
                CURLOPT_URL => $url,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$responseBody) {
                    if (strlen($responseBody) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                        return 0;
                    }
                    $responseBody .= $chunk;
                    return strlen($chunk);
                },
                CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$responseHeaders) {
                    $length = strlen($line);
                    $header = trim($line);
                    if ($header === '' || strpos($header, ':') === false) {
                        return $length;
                    }
                    list($name, $value) = explode(':', $header, 2);
                    $name = strtolower(trim($name));
                    if ($name !== '') {
                        $responseHeaders[$name] = trim($value);
                    }
                    return $length;
                },
            ];
            if ($requestBody !== null) {
                $options[CURLOPT_POSTFIELDS] = $requestBody;
            }
            $options = array_replace($options, self::outboundProxyOptions());
            curl_setopt_array($handle, $options);
            if (curl_exec($handle) === false) {
                if (curl_errno($handle) === CURLE_OPERATION_TIMEDOUT) {
                    throw new \DomainException('LandCloud 连接超时，请检查服务器出网或代理设置');
                }
                throw new \DomainException('LandCloud 连接失败，请检查网络、证书和接口设置');
            }
            return [
                'status' => (int)curl_getinfo($handle, CURLINFO_HTTP_CODE),
                'body' => $responseBody,
                'headers' => $responseHeaders,
            ];
        } finally {
            curl_close($handle);
        }
    }

    public static function outboundProxyOptions()
    {
        $proxy = getenv('LANDCLOUD_HTTP_PROXY');
        if ($proxy === false || $proxy === '') {
            return [];
        }
        $parts = parse_url($proxy);
        $valid = is_array($parts)
            && in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)
            && !empty($parts['host'])
            && !isset($parts['user'])
            && !isset($parts['pass'])
            && !isset($parts['query'])
            && !isset($parts['fragment'])
            && (!isset($parts['path']) || $parts['path'] === '' || $parts['path'] === '/')
            && (!isset($parts['port']) || ((int)$parts['port'] >= 1 && (int)$parts['port'] <= 65535));
        if (!$valid) {
            throw new \DomainException('LandCloud 网络代理配置无效');
        }
        return [
            CURLOPT_PROXY => $proxy,
            CURLOPT_PROXYTYPE => CURLPROXY_HTTP,
        ];
    }
}
