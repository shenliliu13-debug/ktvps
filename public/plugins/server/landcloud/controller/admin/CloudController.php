<?php
namespace server\landcloud\controller\admin;

use app\event\controller\BaseController;
use server\landcloud\logic\ControlService;
use think\facade\Db;

/** Admin-side adapter for the native IDCsmart instance-operation area. */
class CloudController extends BaseController
{
    public function status()
    {
        return $this->run(function (ControlService $service, $hostId, $clientId) {
            return $service->status($hostId, $clientId);
        });
    }

    public function remoteInfo()
    {
        return $this->run(function (ControlService $service, $hostId, $clientId) {
            return $service->remoteInfo($hostId, $clientId);
        });
    }

    public function on()
    {
        return $this->operate('start', '开机任务已提交');
    }

    public function off()
    {
        return $this->operate('stop', '关机任务已提交');
    }

    public function reboot()
    {
        return $this->operate('restart', '重启任务已提交');
    }

    public function resetPassword()
    {
        return $this->operate('reset_password', '密码重置任务已提交');
    }

    public function reinstall()
    {
        return $this->operate('reinstall', '重装任务已提交，数据将被清除');
    }

    public function vnc()
    {
        return $this->run(function (ControlService $service, $hostId, $clientId) {
            return $service->console($hostId, $clientId);
        });
    }

    private function operate($operation, $message)
    {
        return $this->run(function (ControlService $service, $hostId, $clientId) use ($operation) {
            $service->operate($hostId, $operation, $clientId);
            return [];
        }, $message);
    }

    private function run(callable $callback, $message = '请求成功')
    {
        try {
            $hostId = (int)$this->request->param('id', 0);
            $host = Db::name('host')->where('id', $hostId)->where('is_delete', 0)->find();
            if (!$host) {
                return json(['status' => 400, 'msg' => '产品实例不存在']);
            }
            $data = $callback(new ControlService(), $hostId, (int)$host['client_id']);
            return json(['status' => 200, 'msg' => $message, 'data' => $data]);
        } catch (\DomainException $e) {
            return json(['status' => 400, 'msg' => $this->safeMessage($e)]);
        } catch (\Throwable $e) {
            error_log('LandCloud admin control error: '
                . substr(preg_replace('/[\x00-\x1f\x7f]/', ' ', (string)$e->getMessage()), 0, 300));
            return json(['status' => 400, 'msg' => '操作未完成，请稍后重试']);
        }
    }

    private function safeMessage(\Throwable $e)
    {
        $message = trim(preg_replace('/[\x00-\x1f\x7f]/', ' ', (string)$e->getMessage()));
        $safe = [
            '产品实例不存在',
            '实例尚未完成开通，暂不能执行该操作',
            '实例尚未完成开通，暂不能打开控制台',
            '控制台链接已过期，请返回产品页重新打开',
            '控制台链接已失效，请返回产品页重新打开',
            '操作状态异常，请稍后重试',
            '交付资料需管理员核实',
        ];
        return in_array($message, $safe, true) ? $message : '操作未完成，请稍后重试';
    }
}
