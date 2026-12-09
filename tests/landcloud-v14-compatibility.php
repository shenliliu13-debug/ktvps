<?php
declare(strict_types=1);

namespace think\facade {
    final class Cache
    {
        public static function get($key)
        {
            return null;
        }

        public static function set($key, $value, $ttl = null)
        {
            return true;
        }
    }

    final class Db
    {
        public static function name($name)
        {
            throw new \RuntimeException('Database access was not expected in this test');
        }
    }
}

namespace {
    use server\landcloud\lib\LandCloudApiClient;
    use server\landcloud\logic\ControlService;
    use server\landcloud\logic\TrafficFlow;

    require __DIR__ . '/../public/plugins/server/landcloud/lib/LandCloudApiClient.php';
    require __DIR__ . '/../public/plugins/server/landcloud/logic/ControlService.php';
    require __DIR__ . '/../public/plugins/server/landcloud/logic/TrafficFlow.php';

    function check($condition, $message)
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }

    $apiKey = str_repeat('a', 64);
    $statuses = ['delivery', 'active', 'operating', 'grace', 'failed', 'terminated', 'transferred'];
    foreach ($statuses as $status) {
        $client = new LandCloudApiClient(
            LandCloudApiClient::OFFICIAL_BASE_URL,
            $apiKey,
            function ($url, $headers) use ($status) {
                return [
                    'status' => 200,
                    'body' => json_encode([
                        'data' => [
                            'id' => 'order-test-1',
                            'currency' => 'CNY',
                            'amount_cents' => 100,
                            'created_at' => '2026-12-08T00:00:00.000000Z',
                            'service_id' => null,
                            'status' => $status,
                            'task_id' => null,
                        ],
                    ]),
                    'headers' => [],
                ];
            }
        );
        $order = $client->order('order-test-1');
        check($order['status'] === $status, 'Order status was not accepted: ' . $status);
    }

    $errorClient = new LandCloudApiClient(
        LandCloudApiClient::OFFICIAL_BASE_URL,
        $apiKey,
        function ($url, $headers) {
            return [
                'status' => 422,
                'body' => json_encode([
                    'error' => [
                        'code' => 'validation_failed',
                        'message' => 'server message must not be trusted',
                        'reason' => 'insufficient_balance',
                        'request_id' => 'request-test-1',
                    ],
                ]),
                'headers' => [],
            ];
        }
    );
    try {
        $errorClient->order('order-test-1');
        throw new \RuntimeException('Expected a 422 error');
    } catch (\DomainException $exception) {
        check($exception->getCode() === 422, 'HTTP status was not preserved');
        check(strpos($exception->getMessage(), '账户余额不足，请联系管理员') !== false, 'Error reason was not localized');
        check(strpos($exception->getMessage(), 'insufficient_balance') !== false, 'Error reason token was not preserved');
        check(strpos($exception->getMessage(), 'server message') === false, 'Untrusted error message was exposed');
    }

    $rateLimitClient = new LandCloudApiClient(
        LandCloudApiClient::OFFICIAL_BASE_URL,
        $apiKey,
        function ($url, $headers) {
            return [
                'status' => 429,
                'body' => json_encode([
                    'error' => [
                        'code' => 'rate_limited',
                        'reason' => null,
                        'request_id' => 'request-test-2',
                    ],
                ]),
                'headers' => ['retry-after' => '37'],
            ];
        }
    );
    try {
        $rateLimitClient->order('order-test-1');
        throw new \RuntimeException('Expected a 429 error');
    } catch (\DomainException $exception) {
        check(strpos($exception->getMessage(), '请在 37 秒后重试') !== false, 'Retry-After was not parsed');
    }

    $credentialCalls = 0;
    $gateway = new class($credentialCalls) {
        public $calls = 0;

        public function __construct(&$calls)
        {
            $this->calls =& $calls;
        }

        public function credentials($serviceId)
        {
            $this->calls++;
            throw new \RuntimeException('Credentials must not be requested for grace services');
        }
    };
    $control = new ControlService(function () use ($gateway) {
        return $gateway;
    });
    $refresh = new \ReflectionMethod(ControlService::class, 'refreshCredentials');
    $refresh->setAccessible(true);
    $refreshed = $refresh->invoke(
        $control,
        [
            'client' => $gateway,
            'service_id' => 'service-test-1',
            'host' => ['id' => 1],
            'delivery' => [
                'ip' => '203.0.113.10',
                'username' => 'root',
                'port' => 22,
                'password_encrypted' => '',
            ],
        ],
        ['status' => 'grace']
    );
    check($refreshed === false, 'Grace service unexpectedly refreshed credentials');
    check($credentialCalls === 0, 'Credentials endpoint was called for a grace service');

    $trafficClient = new LandCloudApiClient(
        LandCloudApiClient::OFFICIAL_BASE_URL,
        $apiKey,
        function ($url, $headers) {
            return [
                'status' => 200,
                'body' => json_encode([
                    'data' => [
                        'id' => 'service-test-1',
                        'name' => 'server-1',
                        'plan_id' => 'plan-1',
                        'status' => 'active',
                        'power_state' => 'running',
                        'currency' => 'CNY',
                        'period_days' => 30,
                        'expires_at' => '2027-01-07T02:02:00.000000Z',
                        'traffic' => [
                            'metered' => true,
                            'period' => '2026-12',
                            'period_start' => '2026-12-01T00:00:00+08:00',
                            'period_end' => '2027-01-01T00:00:00+08:00',
                            'used_bytes' => 123456789,
                            'quota_gb' => 1000,
                            'quota_bytes' => 1000000000000,
                            'over_quota' => false,
                            'limited' => false,
                            'limit_mbps' => 5,
                            'updated_at' => '2026-12-07T06:00:00.000000Z',
                        ],
                        'addresses' => [],
                    ],
                ]),
                'headers' => [],
            ];
        }
    );
    $service = $trafficClient->service('service-test-1');
    $flow = TrafficFlow::fromSummary($service['traffic']);
    check($flow['total'] === '1000GB', 'Traffic quota was not converted from bytes');
    check($flow['used'] === '0.12GB', 'Used traffic was not converted from bytes');
    check($flow['leave'] === '999.88GB', 'Remaining traffic was not calculated');
    check($flow['reset_flow_date'] === '2027-01-01', 'Traffic reset date was not converted to UTC+8');
    check($flow['limit_mbps'] === 5, 'Traffic speed limit was not preserved');

    $unmetered = TrafficFlow::fromSummary([
        'metered' => false,
        'quota_gb' => 0,
        'quota_bytes' => 0,
    ]);
    check($unmetered['total'] === '不限', 'Unmetered traffic must be shown as unlimited');
    check($unmetered['leave'] === '不限', 'Unmetered remaining traffic must be shown as unlimited');
    check($unmetered['total_num'] === 0, 'Unmetered traffic must not trigger a numeric quota');

    $unavailable = TrafficFlow::unavailable();
    check($unavailable['total'] === '--', 'Unavailable traffic must not be shown as unlimited or zero');

    $planClient = new LandCloudApiClient(
        LandCloudApiClient::OFFICIAL_BASE_URL,
        $apiKey,
        function ($url, $headers) {
            return [
                'status' => 200,
                'body' => json_encode([
                    'data' => [[
                        'id' => 'plan-1',
                        'name' => 'Plan 1',
                        'location' => null,
                        'cpu' => '1 core',
                        'memory' => '1 GB',
                        'disk' => '20 GB',
                        'bandwidth' => '20 Mbps',
                        'currency' => 'CNY',
                        'initial_price_cents' => 2500,
                        'renewal_price_cents' => 2700,
                        'billing_months' => 1,
                        'period_days' => 30,
                        'purchase_enabled' => true,
                        'quote' => str_repeat('b', 64),
                        'available' => 2,
                        'availability_unverified' => false,
                        'resource_type' => 'qemu',
                        'traffic_quota_gb' => 1000,
                        'compute_upgrade_enabled' => true,
                        'compute_presets' => [[
                            'id' => '2c4g',
                            'cores' => 2,
                            'memory_gb' => 4,
                            'period_cents' => 7000,
                        ]],
                    ]],
                ]),
                'headers' => [],
            ];
        }
    );
    $plans = $planClient->plans();
    check($plans[0]['location'] === '', 'Nullable plan location was not normalized');
    check($plans[0]['traffic'] === '1000 GB', 'Plan traffic quota was not converted');
    check($plans[0]['resource_type'] === 'qemu', 'Plan resource type was not preserved');
    check($plans[0]['compute_upgrade_enabled'] === true, 'Plan upgrade capability was not preserved');
    check($plans[0]['compute_presets'][0]['id'] === '2c4g', 'Plan compute preset was not preserved');

    $orderBody = '';
    $orderClient = new LandCloudApiClient(
        LandCloudApiClient::OFFICIAL_BASE_URL,
        $apiKey,
        function ($url, $headers, $method = 'GET', $body = null) use (&$orderBody) {
            $orderBody = (string)$body;
            return [
                'status' => 202,
                'body' => json_encode([
                    'data' => [
                        'id' => 'order-test-2',
                        'currency' => 'CNY',
                        'amount_cents' => 9500,
                        'created_at' => '2026-12-08T00:00:00.000000Z',
                        'service_id' => 'service-test-2',
                        'status' => 'delivery',
                        'task_id' => 'task-test-2',
                        'compute_preset' => [
                            'id' => '2c4g',
                            'cores' => 2,
                            'memory_gb' => 4,
                            'status' => 'requested',
                            'note' => null,
                        ],
                    ],
                ]),
                'headers' => [],
            ];
        }
    );
    $order = $orderClient->createOrder(
        'plan-1',
        str_repeat('c', 64),
        '2026-10-10-v4',
        'order-v14-test-0001',
        [
            'id' => '2c4g',
            'cores' => 2,
            'memory_gb' => 4,
            'period_cents' => 7000,
        ]
    );
    $orderPayload = json_decode($orderBody, true);
    check($orderPayload['compute_preset'] === '2c4g', 'Compute preset was not submitted');
    check($orderPayload['compute_preset_period_cents'] === 7000, 'Compute preset price was not submitted');
    check($order['compute_preset']['status'] === 'requested', 'Order compute preset was not normalized');

    $serviceClient = new LandCloudApiClient(
        LandCloudApiClient::OFFICIAL_BASE_URL,
        $apiKey,
        function ($url, $headers) {
            return [
                'status' => 200,
                'body' => json_encode([
                    'data' => [
                        'id' => 'service-test-3',
                        'name' => 'server-3',
                        'plan_id' => 'plan-1',
                        'status' => 'active',
                        'power_state' => 'running',
                        'currency' => 'CNY',
                        'renewal_price_cents' => 9700,
                        'billing_months' => 1,
                        'period_days' => 30,
                        'expires_at' => '2027-01-07T02:02:00.000000Z',
                        'grace_ends_at' => null,
                        'cancel_at_period_end' => false,
                        'auto_renew_enabled' => false,
                        'error_reference' => null,
                        'addresses' => [],
                        'compute' => ['cores' => 2, 'memory_gb' => 4],
                        'upgrade' => [
                            'available' => true,
                            'reason' => null,
                            'max_cores' => 4,
                            'max_memory_gb' => 8,
                            'core_month_cents' => 1000,
                            'memory_gb_month_cents' => 2000,
                        ],
                        'traffic' => [
                            'metered' => true,
                            'period' => '2026-12',
                            'period_start' => '2026-12-01T00:00:00+08:00',
                            'period_end' => '2027-01-01T00:00:00+08:00',
                            'used_bytes' => 0,
                            'quota_gb' => 1000,
                            'quota_bytes' => 1000000000000,
                            'over_quota' => false,
                            'limited' => false,
                            'limit_mbps' => null,
                            'updated_at' => null,
                        ],
                    ],
                ]),
                'headers' => [],
            ];
        }
    );
    $service = $serviceClient->service('service-test-3');
    check($service['compute']['cores'] === 2, 'Service current CPU was not normalized');
    check($service['upgrade']['max_memory_gb'] === 8, 'Service upgrade limits were not normalized');
    check($service['renewal_price_cents'] === 9700, 'Service renewal price was not normalized');

    $upgradeQuoteClient = new LandCloudApiClient(
        LandCloudApiClient::OFFICIAL_BASE_URL,
        $apiKey,
        function ($url, $headers) {
            check(strpos($url, '/upgrade-quote?cores=4&memory_gb=8') !== false, 'Upgrade quote query was invalid');
            return [
                'status' => 200,
                'body' => json_encode([
                    'data' => [
                        'service_id' => 'service-test-3',
                        'from' => ['cores' => 2, 'memory_gb' => 4],
                        'to' => ['cores' => 4, 'memory_gb' => 8],
                        'monthly_delta_cents' => 12000,
                        'period_delta_cents' => 12000,
                        'remaining_days' => 10,
                        'total_days' => 30,
                        'due_cents' => 4000,
                        'renewal_price_after_cents' => 21700,
                        'requires_force_stop' => true,
                    ],
                ]),
                'headers' => [],
            ];
        }
    );
    $quote = $upgradeQuoteClient->upgradeQuote('service-test-3', 4, 8);
    check($quote['due_cents'] === 4000, 'Upgrade quote due amount was not normalized');
    check($quote['requires_force_stop'] === true, 'Upgrade quote force stop flag was not preserved');

    $upgradeBody = '';
    $upgradeClient = new LandCloudApiClient(
        LandCloudApiClient::OFFICIAL_BASE_URL,
        $apiKey,
        function ($url, $headers, $method = 'GET', $body = null) use (&$upgradeBody) {
            $upgradeBody = (string)$body;
            return [
                'status' => 202,
                'body' => json_encode([
                    'data' => [
                        'request_id' => 'upgrade-request-1',
                        'service' => [
                            'id' => 'service-test-3',
                            'status' => 'operating',
                            'currency' => 'CNY',
                            'period_days' => 30,
                            'compute' => ['cores' => 2, 'memory_gb' => 4],
                            'upgrade' => [
                                'available' => false,
                                'reason' => '任务执行中',
                                'max_cores' => 4,
                                'max_memory_gb' => 8,
                                'core_month_cents' => 1000,
                                'memory_gb_month_cents' => 2000,
                            ],
                            'traffic' => null,
                            'addresses' => [],
                        ],
                        'task_id' => 'upgrade-task-1',
                        'upgrade' => [
                            'id' => 'upgrade-request-1',
                            'status' => 'pending',
                            'charged_cents' => 4000,
                            'price_after_cents' => 21700,
                        ],
                    ],
                ]),
                'headers' => [],
            ];
        }
    );
    $upgrade = $upgradeClient->upgradeCompute(
        'service-test-3',
        4,
        8,
        4000,
        true,
        'upgrade-v14-test-0001'
    );
    $upgradePayload = json_decode($upgradeBody, true);
    check($upgradePayload['expected_due_cents'] === 4000, 'Upgrade expected amount was not submitted');
    check($upgradePayload['confirm_force_stop'] === true, 'Upgrade force stop confirmation was not submitted');
    check($upgrade['upgrade']['status'] === 'pending', 'Upgrade mutation was not normalized');

    $nativeConnectionSource = file_get_contents(
        __DIR__ . '/../public/plugins/server/landcloud/logic/NativeConnection.php'
    );
    foreach (['image_icon', 'image_name', 'power_status', 'area'] as $nativeField) {
        check(
            strpos($nativeConnectionSource, $nativeField) !== false,
            'Native connection metadata was not persisted: ' . $nativeField
        );
    }
    $adapterSource = file_get_contents(
        __DIR__ . '/../public/plugins/server/landcloud/template/clientarea/native-adapter.js'
    );
    check(
        strpos($adapterSource, 'refreshNativeCredentials') !== false,
        'Native credentials were not refreshed after the server adapter loads'
    );

    echo "LandCloud v1.4 compatibility tests passed\n";
}
