<?php
namespace server\landcloud\logic;

use app\common\model\HostAdditionModel;
use app\common\model\HostIpModel;
use think\facade\Db;

/** Supplies native IDCsmart admin fields without changing IDCsmart core files. */
final class AdminHostView
{
    public static function fields($hostId)
    {
        $context = self::context($hostId);
        if (!$context) {
            return [];
        }

        $plan = $context['plan'];
        $addition = $context['addition'];
        $ip = $context['ip'];
        $image = PresetSystem::image();
        $location = trim((string)($plan['location'] ?? ''));
        $computePreset = is_array($plan['_landcloud_compute_preset'] ?? null)
            && isset($plan['_landcloud_compute_preset']['cores'], $plan['_landcloud_compute_preset']['memory_gb'])
            ? $plan['_landcloud_compute_preset'] : null;
        $cpu = $computePreset
            ? (int)$computePreset['cores'] . ' 核'
            : (string)($plan['cpu'] ?? '');
        $memory = $computePreset
            ? (int)$computePreset['memory_gb'] . ' GB'
            : (string)($plan['memory'] ?? '');
        $traffic = trim((string)($plan['traffic'] ?? ''));
        if ($traffic === '' && isset($plan['traffic_quota_gb']) && is_int($plan['traffic_quota_gb'])) {
            $traffic = $plan['traffic_quota_gb'] === 0 ? '不限' : $plan['traffic_quota_gb'] . ' GB';
        }

        $sections = [[
            'name' => '基础配置',
            'field' => [
                self::field('数据中心', 'data_center', $location !== '' ? $location : '其他', true),
                self::field('实例用户名', 'username', $addition ? (string)$addition['username'] : ''),
                self::field('实例密码', 'password', $addition ? (string)$addition['password'] : ''),
            ],
        ], [
            'name' => '机型规格',
            'field' => [
                self::field('型号', 'model_config_name', (string)($plan['name'] ?? ''), true),
                self::field('处理器', 'model_config_cpu', $cpu, true),
                self::field('内存', 'model_config_memory', $memory, true),
                self::field('硬盘', 'model_config_disk', (string)($plan['disk'] ?? ''), true),
                self::field('操作系统', 'image', $image['name'], true),
            ],
        ], [
            'name' => '网络配置',
            'field' => [
                self::field('线路', 'line', $location !== '' ? $location : '默认线路', true),
                self::field('带宽', 'bw', (string)($plan['bandwidth'] ?? ''), true),
                self::field('流量', 'flow', $traffic, true),
                self::field('IP数量', 'ip_num', (string)(int)($ip['ip_num'] ?? 0), true),
                self::field('IP地址', 'ip', (string)($ip['dedicate_ip'] ?? '')),
                self::field('附加IP', 'additional_ip', (string)($ip['assign_ip'] ?? '')),
                self::field('端口', 'port', (string)(int)($addition['port'] ?? 22), true),
            ],
        ]];
        $upgrade = self::upgradeFields((int)$hostId);
        if ($upgrade !== null) {
            $sections[] = $upgrade;
        }
        return $sections;
    }

    public static function save($hostId, array $input)
    {
        $context = self::context($hostId);
        if (!$context) {
            throw new \InvalidArgumentException('产品实例不存在');
        }

        $addition = [];
        if (array_key_exists('username', $input)) {
            $username = trim((string)$input['username']);
            if (strlen($username) > 255 || preg_match('/[\x00-\x1f\x7f]/', $username)) {
                throw new \InvalidArgumentException('实例用户名格式无效');
            }
            $addition['username'] = $username;
        }
        if (array_key_exists('password', $input)) {
            $password = (string)$input['password'];
            if (strlen($password) > 1024 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $password)) {
                throw new \InvalidArgumentException('实例密码格式无效');
            }
            $addition['password'] = $password;
        }
        if ($addition) {
            (new HostAdditionModel())->hostAdditionSave($hostId, $addition);
        }

        if (array_key_exists('ip', $input) || array_key_exists('additional_ip', $input)) {
            $primary = trim((string)($input['ip'] ?? ($context['ip']['dedicate_ip'] ?? '')));
            $additional = trim((string)($input['additional_ip'] ?? ($context['ip']['assign_ip'] ?? '')));
            if ($primary !== '' && !filter_var($primary, FILTER_VALIDATE_IP)) {
                throw new \InvalidArgumentException('IP 地址格式无效');
            }
            $additionalIps = array_values(array_filter(array_map('trim', explode(',', $additional))));
            foreach ($additionalIps as $address) {
                if (!filter_var($address, FILTER_VALIDATE_IP)) {
                    throw new \InvalidArgumentException('附加 IP 地址格式无效');
                }
            }
            (new HostIpModel())->hostIpSave([
                'host_id' => $hostId,
                'dedicate_ip' => $primary,
                'assign_ip' => implode(',', $additionalIps),
                'ip_num' => ($primary !== '' ? 1 : 0) + count($additionalIps),
            ]);
        }
    }

    private static function context($hostId)
    {
        $hostId = (int)$hostId;
        if ($hostId < 1) {
            return null;
        }
        $host = Db::name('host')->where('id', $hostId)->where('is_delete', 0)->find();
        if (!$host) {
            return null;
        }
        $purchase = Db::name('module_landcloud_purchase')->where('host_id', $hostId)->find();
        if (!$purchase) {
            return null;
        }
        $plan = json_decode((string)$purchase['plan_snapshot'], true);
        if (!is_array($plan)) {
            $plan = [];
        }
        $addition = HostAdditionModel::where('host_id', $hostId)->find();
        $ip = (new HostIpModel())->getHostIp(['host_id' => $hostId]);
        return [
            'host' => $host,
            'purchase' => $purchase,
            'plan' => $plan,
            'addition' => $addition,
            'ip' => is_array($ip) ? $ip : [],
        ];
    }

    private static function field($name, $key, $value, $disabled = false)
    {
        return [
            'name' => $name,
            'key' => $key,
            'value' => $value,
            'disable' => (bool)$disabled,
        ];
    }

    private static function upgradeFields($hostId)
    {
        $rows = UpgradeRuntime::adminStatus($hostId);
        if (!$rows) {
            return null;
        }
        $row = $rows[0];
        $labels = [
            'quoted' => '待付款',
            'ready' => '待提交',
            'submitting' => '提交中',
            'processing' => '升级处理中',
            'uncertain' => '等待核对',
            'delivered' => '已完成',
            'failed_confirmed' => '失败',
            'manual_review' => '待人工核实',
        ];
        $state = (string)($row['state'] ?? '');
        $fields = [
            self::field(
                '目标配置',
                'landcloud_upgrade_target',
                (int)($row['to_cores'] ?? 0) . ' 核 / '
                    . (int)($row['to_memory_gb'] ?? 0) . ' GB',
                true
            ),
            self::field(
                '处理状态',
                'landcloud_upgrade_state',
                $labels[$state] ?? '待核实',
                true
            ),
        ];
        if ($state === 'manual_review') {
            $fields[] = self::field(
                '处理提示',
                'landcloud_upgrade_notice',
                UpgradeRules::adminFailureNotice($row['last_code'] ?? ''),
                true
            );
        }
        return [
            'name' => '配置升级',
            'field' => $fields,
        ];
    }
}
