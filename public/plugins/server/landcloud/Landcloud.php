<?php
namespace server\landcloud;

use server\landcloud\logic\ReadOnlyProbe;
use server\landcloud\logic\RenewalRuntime;
use server\landcloud\logic\ServerProvider;
use server\landcloud\logic\Schema;
use server\landcloud\logic\PurchaseRuntime;
use server\landcloud\logic\AdminHostView;
use server\landcloud\logic\ControlService;
use server\landcloud\logic\UpgradeRuntime;
use server\landcloud\logic\Version;
use think\facade\View;

/**
 * LandCloud server adapter.
 *
 * Imports upstream plans into native IDCsmart products and fulfils paid orders
 * through a durable LandCloud purchase worker.
 */
class Landcloud
{
    public function metaData()
    {
        return [
            'display_name' => 'KT 供应商',
            'version' => Version::CURRENT,
        ];
    }

    public function afterCreateFirstServer()
    {
        Schema::install();
        return true;
    }

    public function afterDeleteLastServer()
    {
        // Keep imported product mappings when the last interface is removed.
        return true;
    }

    public function upgrade($version = '')
    {
        Schema::install();
        Schema::assertReady();
        return true;
    }

    public function testConnect($params)
    {
        try {
            $server = $params['server'] ?? [];
            // IDCsmart passes a ServerModel here, while the standalone probe uses arrays.
            if (is_object($server) && method_exists($server, 'toArray')) {
                $server = $server->toArray();
            }
            if (!is_array($server)) {
                throw new \InvalidArgumentException('接口参数格式异常');
            }
            // IDCsmart decrypts the password before module testConnect.
            $client = ServerProvider::clientFromServer($server, true);
            $result = ReadOnlyProbe::run($client);
            return [
                'status' => 200,
                'msg' => sprintf(
                    '接口连接成功：读取到 %d 个套餐；商品导入与付款后自动开通已启用',
                    $result['plan_count'],
                ),
                'data' => [
                    'plan_count' => $result['plan_count'],
                ],
            ];
        } catch (\DomainException $e) {
            return ['status' => 400, 'msg' => $e->getMessage()];
        } catch (\Throwable $e) {
            return ['status' => 400, 'msg' => '接口连接验证失败，请核对接口配置和网络环境'];
        }
    }

    public function createAccount($params)
    {
        $host = $params['host'] ?? $params;
        $hostId = is_object($host) && isset($host->id)
            ? (int)$host->id
            : (int)($host['id'] ?? 0);
        if ($hostId < 1) {
            return ['status' => 400, 'msg' => '产品实例不存在'];
        }
        try {
            $operation = PurchaseRuntime::manualOpen($hostId);
            $state = is_array($operation) ? (string)($operation['state'] ?? '') : '';
            if ($state === 'delivered') {
                return ['status' => 200, 'msg' => '实例已开通，连接资料已同步'];
            }
            if ($state === 'failed_confirmed') {
                return ['status' => 400, 'msg' => '开通失败，请联系管理员处理'];
            }
            if ($state === 'manual_review') {
                return ['status' => 400, 'msg' => '开通结果需要人工核实，未重复下单'];
            }
            if ($state === 'uncertain') {
                return ['status' => 400, 'msg' => '上次提交结果尚未确认，未重复下单；请稍后核对'];
            }
            return ['status' => 400, 'msg' => '正在开通，请稍后刷新'];
        } catch (\Throwable $e) {
            return [
                'status' => 400,
                'msg' => '暂不能开通，请联系管理员处理',
            ];
        }
    }

    public function suspendAccount($params)
    {
        return $this->writeDisabled('暂停');
    }

    public function unsuspendAccount($params)
    {
        return $this->writeDisabled('恢复');
    }

    public function terminateAccount($params)
    {
        return $this->writeDisabled('删除');
    }

    public function renew($params)
    {
        $host = $params['host'] ?? $params;
        $hostId = is_object($host) && isset($host->id)
            ? (int)$host->id
            : (int)($host['id'] ?? 0);
        if ($hostId < 1) {
            return ['status' => 400, 'msg' => '产品实例不存在'];
        }
        try {
            $task = RenewalRuntime::nativeRenew($hostId);
            if (($task['state'] ?? '') === 'delivered') {
                return ['status' => 200, 'msg' => '续费已确认，到期时间已同步'];
            }
            if (($task['state'] ?? '') === 'failed_confirmed') {
                return ['status' => 400, 'msg' => '续费异常，请联系管理员处理'];
            }
            if (($task['state'] ?? '') === 'manual_review') {
                return ['status' => 400, 'msg' => '续费待核实，请联系管理员处理'];
            }
            return ['status' => 200, 'msg' => '续费已到账，正在处理并自动核对'];
        } catch (\Throwable $e) {
            return [
                'status' => 400,
                'msg' => '续费处理未完成，请联系管理员核实',
            ];
        }
    }

    public function changePackage($params)
    {
        $host = $params['host'] ?? [];
        $hostId = is_object($host) && isset($host->id)
            ? (int)$host->id
            : (int)($host['id'] ?? 0);
        $orderId = (int)($params['order_id'] ?? 0);
        if ($hostId < 1 || $orderId < 1) {
            return ['status' => 400, 'msg' => '升级订单或产品实例不存在'];
        }
        try {
            $upgrade = UpgradeRuntime::changePackage($hostId, $orderId);
            if (($upgrade['state'] ?? '') === 'delivered') {
                return ['status' => 200, 'msg' => '配置升级已完成'];
            }
            if (($upgrade['state'] ?? '') === 'manual_review') {
                return ['status' => 400, 'msg' => '配置升级待管理员核实'];
            }
            if (($upgrade['state'] ?? '') === 'failed_confirmed') {
                return ['status' => 400, 'msg' => '配置升级失败，请联系管理员处理'];
            }
            return ['status' => 200, 'msg' => '配置升级已提交，正在自动核对'];
        } catch (\Throwable $e) {
            return ['status' => 400, 'msg' => '配置升级未完成，请联系管理员处理'];
        }
    }

    public function changeProduct($params)
    {
        return $this->writeDisabled('产品变更');
    }

    public function durationPrice($params)
    {
        try {
            $host = $params['host'] ?? [];
            $hostId = is_object($host) && isset($host->id)
                ? (int)$host->id
                : (int)($host['id'] ?? 0);
            if ($hostId < 1) {
                throw new \DomainException('产品实例不存在');
            }
            return [
                'status' => 200,
                'msg' => '续费周期价格读取成功',
                'data' => [RenewalRuntime::durationPrice($hostId)],
            ];
        } catch (\Throwable $e) {
            $message = trim(preg_replace('/[\x00-\x1f\x7f]/', ' ', (string)$e->getMessage()));
            if ($message !== '' && (strpos($message, '不一致') !== false || strpos($message, '套餐') !== false)) {
                $message = '套餐不一致';
            } else {
                $message = '续费信息读取失败，请稍后重试或联系管理员';
            }
            return [
                'status' => 400,
                'msg' => $message,
            ];
        }
    }

    public function clientArea($params = [])
    {
        $view = (new \server\mf_dcim\MfDcim())->clientArea();
        $template = WEB_ROOT . 'plugins/server/mf_dcim/' . (string)($view['template'] ?? '');
        if (!is_file($template)) {
            return '<div class="template"><p>服务器原生详情模板不可用，请联系管理员。</p></div>';
        }

        $pluginModel = new \app\admin\model\PluginModel();
        View::assign([
            'addons' => $pluginModel->plugins('addon')['list'],
            'system_version' => configuration('system_version'),
        ]);
        $html = View::fetch($template);
        $adapterFile = WEB_ROOT . 'plugins/server/landcloud/template/clientarea/native-adapter.js';
        $adapterVersion = Version::CURRENT . '-' . (string)@filemtime($adapterFile);
        $layoutCssFile = WEB_ROOT . 'plugins/server/landcloud/template/clientarea/native-upgrade-layout.css';
        $layoutCssVersion = Version::CURRENT . '-' . (string)@filemtime($layoutCssFile);
        $layoutCss = '<link rel="stylesheet" href="/plugins/server/landcloud/template/clientarea/native-upgrade-layout.css'
            . '?v=' . rawurlencode($layoutCssVersion) . '">';
        $adapter = '<script src="/plugins/server/landcloud/template/clientarea/native-adapter.js'
            . '?v=' . rawurlencode($adapterVersion) . '"></script>';
        $html = preg_replace(
            '/(<script\s+src="[^"]*\/js\/dcimDetail\.js"[^>]*><\/script>)/i',
            '$1' . $layoutCss . $adapter,
            $html,
            1
        );
        return is_string($html) ? $html : '';
    }

    public function adminArea($params = [])
    {
        // Product identity, order and instance numbers are rendered by IDCsmart itself.
        return '';
    }

    /** Native admin product-detail configuration fields. */
    public function adminField($params = [])
    {
        return AdminHostView::fields($this->hostId($params));
    }

    /** Native admin save for editable connection fields. */
    public function hostUpdate($params = [])
    {
        try {
            AdminHostView::save(
                $this->hostId($params),
                (array)($params['module_admin_field'] ?? [])
            );
            return ['status' => 200, 'msg' => '配置信息已保存'];
        } catch (\InvalidArgumentException $e) {
            return ['status' => 400, 'msg' => $e->getMessage()];
        } catch (\Throwable $e) {
            return ['status' => 400, 'msg' => '配置信息保存失败，请稍后重试'];
        }
    }

    /** Native "pull information" action. */
    public function syncAccount($params = [])
    {
        try {
            $data = (new ControlService())->adminSync($this->hostId($params));
            return ['status' => 200, 'msg' => '实例信息已同步', 'data' => $data];
        } catch (\DomainException $e) {
            return ['status' => 400, 'msg' => $e->getMessage()];
        } catch (\Throwable $e) {
            return ['status' => 400, 'msg' => '实例信息同步失败，请稍后重试'];
        }
    }

    /** Native admin instance-operation area. */
    public function adminAreaModuleOperate($params = [])
    {
        return ['template' => 'template/admin/module_operate.html'];
    }

    public function afterSettle($params)
    {
        PurchaseRuntime::created((int)($params['host_id'] ?? 0));
        return ['status' => 200, 'msg' => '已保存付款前采购快照'];
    }

    private function writeDisabled($operation)
    {
        return [
            'status' => 400,
            'msg' => $operation . '尚未开放，请联系本站管理员',
        ];
    }

    private function hostId($params)
    {
        $host = $params['host'] ?? $params;
        if (is_object($host) && method_exists($host, 'toArray')) {
            $host = $host->toArray();
        }
        return (int)(is_array($host) ? ($host['id'] ?? 0) : 0);
    }
}
