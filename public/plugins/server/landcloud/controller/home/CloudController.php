<?php
namespace server\landcloud\controller\home;

use server\landcloud\logic\ControlService;

/** Native IDCsmart server-detail contract backed by LandCloud services. */
class CloudController
{
    public function detail()
    {
        return $this->run(function (ControlService $service, $hostId, $clientId) {
            return $service->detail($hostId, $clientId);
        });
    }

    public function part()
    {
        return $this->run(function (ControlService $service, $hostId, $clientId) {
            return $service->part($hostId, $clientId);
        });
    }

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
        return $this->operate(
            'reset_password',
            '密码重置任务已提交，完成后请刷新页面读取新密码'
        );
    }

    public function reinstall()
    {
        return $this->operate(
            'reinstall',
            '已提交 Debian 13 重装任务，数据将被清除'
        );
    }

    public function vnc()
    {
        return $this->run(function (ControlService $service, $hostId, $clientId) {
            return $service->console($hostId, $clientId);
        });
    }

    public function console()
    {
        $url = (new ControlService())->consoleTarget((string)request()->param('token', ''));
        if ($url === '') {
            return json(['status' => 410, 'msg' => '控制台链接已失效，请返回产品页重新打开'], 410);
        }
        return redirect($url, 302);
    }

    public function image()
    {
        $productId = (int)request()->param('id', 0);
        return $this->runProduct(function (ControlService $service, $clientId) use ($productId) {
            return ['list' => $service->images($productId, $clientId)];
        });
    }

    public function checkImage()
    {
        $imageId = (int)request()->param('image_id', 0);
        return $this->run(function (ControlService $service, $hostId, $clientId) use ($imageId) {
            return $service->imageCheck($hostId, $clientId, $imageId);
        });
    }

    public function ipList()
    {
        return $this->run(function (ControlService $service, $hostId, $clientId) {
            return $service->ipList($hostId, $clientId);
        });
    }

    public function chart()
    {
        return $this->success((new ControlService())->emptyChart());
    }

    public function flow()
    {
        return $this->run(function (ControlService $service, $hostId, $clientId) {
            return $service->flow($hostId, $clientId);
        });
    }

    public function log()
    {
        return $this->success(['list' => [], 'count' => 0]);
    }

    public function autoRenewStatus()
    {
        return $this->run(function (ControlService $service, $hostId, $clientId) {
            return $service->autoRenewStatus($hostId, $clientId);
        });
    }

    public function autoRenew()
    {
        return $this->run(function (ControlService $service, $hostId, $clientId) {
            $service->autoRenew($hostId, (bool)request()->param('status', 0), $clientId);
            return [];
        });
    }

    public function cancellation()
    {
        return $this->run(function (ControlService $service, $hostId, $clientId) {
            $service->cancellation($hostId, (bool)request()->param('enabled', 0), $clientId);
            return [];
        });
    }

    private function operate($operation, $message)
    {
        return $this->run(function (ControlService $service, $hostId, $clientId) use ($operation, $message) {
            $service->operate($hostId, $operation, $clientId);
            return ['message' => $message];
        }, $message);
    }

    private function run(callable $callback, $message = '请求成功')
    {
        try {
            $clientId = (int)get_client_id();
            $hostId = (int)request()->param('id', 0);
            $data = $callback(new ControlService(), $hostId, $clientId);
            return $this->success($data, $message);
        } catch (\Throwable $e) {
            return json(['status' => 400, 'msg' => $this->message($e)]);
        }
    }

    private function runProduct(callable $callback)
    {
        try {
            $clientId = (int)get_client_id();
            return $this->success($callback(new ControlService(), $clientId));
        } catch (\Throwable $e) {
            return json(['status' => 400, 'msg' => $this->message($e)]);
        }
    }

    private function success($data, $message = '请求成功')
    {
        return json([
            'status' => 200,
            'msg' => $message,
            'data' => $data,
        ]);
    }

    private function message(\Throwable $e)
    {
        $message = trim(preg_replace('/[\x00-\x1f\x7f]/', ' ', (string)$e->getMessage()));
        $safeMessages = [
            '请先登录',
            '无权访问该产品',
            '实例尚未完成开通，暂不能执行该操作',
            '实例尚未完成开通，暂不能打开控制台',
            '控制台链接已过期，请返回产品页重新打开',
            '控制台链接已失效，请返回产品页重新打开',
            '未知的系统镜像',
            '产品配置异常，请联系管理员',
            '该产品暂不支持此操作',
            '操作状态异常，请稍后重试',
            '交付资料需管理员核实',
        ];
        foreach ($safeMessages as $safeMessage) {
            if ($message === $safeMessage) {
                return $safeMessage;
            }
        }
        return '操作未完成，请稍后重试或联系管理员';
    }
}
