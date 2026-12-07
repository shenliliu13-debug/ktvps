<?php
namespace server\landcloud;

use server\landcloud\logic\ReadOnlyProbe;
use server\landcloud\logic\RenewalRuntime;
use server\landcloud\logic\ServerProvider;
use server\landcloud\logic\Schema;
use server\landcloud\logic\PurchaseRuntime;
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
                throw new \InvalidArgumentException('LandCloud 接口参数格式异常');
            }
            // IDCsmart decrypts the password before module testConnect.
            $client = ServerProvider::clientFromServer($server, true);
            $result = ReadOnlyProbe::run($client);
            return [
                'status' => 200,
                'msg' => sprintf(
                    'LandCloud 连接成功：读取到 %d 个套餐；商品导入与付款后自动开通已启用',
                    $result['plan_count'],
                ),
                'data' => [
                    'plan_count' => $result['plan_count'],
                ],
            ];
        } catch (\DomainException $e) {
            return ['status' => 400, 'msg' => $e->getMessage()];
        } catch (\Throwable $e) {
            return ['status' => 400, 'msg' => 'LandCloud 连接验证失败，请核对接口地址、API Key 和服务器出网'];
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
                return ['status' => 400, 'msg' => '上游明确返回开通失败；请在后台核实后重新开通'];
            }
            if ($state === 'manual_review') {
                return ['status' => 400, 'msg' => '开通结果需要人工核实，未重复下单'];
            }
            if ($state === 'uncertain') {
                return ['status' => 400, 'msg' => '上次提交结果尚未确认，未重复下单；请稍后核对'];
            }
            return ['status' => 400, 'msg' => '上游正在开通，请稍后刷新或再次点击开通'];
        } catch (\Throwable $e) {
            $message = trim(preg_replace('/[\x00-\x1f\x7f]/', ' ', (string)$e->getMessage()));
            return [
                'status' => 400,
                'msg' => $message !== '' ? substr($message, 0, 240) : '订单尚未付款或采购快照不完整，暂不能开通',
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
                return ['status' => 200, 'msg' => '上游续费已确认，到期时间已同步'];
            }
            return ['status' => 200, 'msg' => '原生续费已到账，上游续费正在处理并自动核对'];
        } catch (\Throwable $e) {
            $message = trim(preg_replace('/[\x00-\x1f\x7f]/', ' ', (string)$e->getMessage()));
            return [
                'status' => 400,
                'msg' => $message !== '' ? substr($message, 0, 240) : '原生续费已到账，但上游续费任务创建失败，请管理员核实',
            ];
        }
    }

    public function changePackage($params)
    {
        return $this->writeDisabled('套餐变更');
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
            return [
                'status' => 400,
                'msg' => $message !== '' ? substr($message, 0, 240) : '续费周期价格读取失败',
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
        $adapter = '<script src="/plugins/server/landcloud/template/clientarea/native-adapter.js'
            . '?v=' . rawurlencode(Version::CURRENT) . '"></script>';
        $html = preg_replace(
            '/(<script\s+src="[^"]*\/api\/dcim\.js"[^>]*><\/script>)/i',
            '$1' . $adapter,
            $html,
            1
        );
        return is_string($html) ? $html : '';
    }

    public function adminArea($params = [])
    {
        $host = $params['host'] ?? [];
        if (is_object($host) && method_exists($host, 'toArray')) {
            $host = $host->toArray();
        }
        $hostId = (int)(is_array($host) ? ($host['id'] ?? 0) : 0);
        try {
            $status = PurchaseRuntime::adminStatus($hostId);
        } catch (\Throwable $e) {
            return '';
        }
        if (!$status) {
            return '';
        }
        $escape = function ($value) {
            return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        };
        $html = '<div style="padding:12px;background:#f7f9fc;border-radius:8px">'
            . '<strong>LandCloud 采购状态</strong><br>'
            . '状态：' . $escape($status['state']) . '<br>'
            . '最近结果：' . $escape($status['last_code']) . '<br>'
            . '上游订单：' . $escape($status['upstream_order_id'] !== '' ? $status['upstream_order_id'] : '尚未返回') . '<br>'
            . '上游实例：' . $escape($status['upstream_service_id'] !== '' ? $status['upstream_service_id'] : '尚未返回');
        $renewals = RenewalRuntime::adminStatus($hostId);
        if ($renewals) {
            $latest = $renewals[0];
            $html .= '<hr>续费状态：' . $escape($latest['state'])
                . '<br>续费结果：' . $escape($latest['last_code']);
        }
        return $html . '</div>';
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
}
