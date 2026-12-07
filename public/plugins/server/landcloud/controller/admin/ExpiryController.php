<?php
namespace server\landcloud\controller\admin;

use app\event\controller\BaseController;
use server\landcloud\logic\ExpiryMonitor;

class ExpiryController extends BaseController
{
    private function reply(callable $action)
    {
        if ((int)get_admin_id() !== 1) {
            return json(['status' => 403, 'msg' => '仅超级管理员可核对到期时间'], 403, [
                'Cache-Control' => 'no-store',
            ]);
        }
        try {
            return json([
                'status' => 200,
                'msg' => '读取成功',
                'data' => $action(),
            ], 200, ['Cache-Control' => 'no-store']);
        } catch (\InvalidArgumentException $e) {
            return json(['status' => 400, 'msg' => $e->getMessage()], 200, [
                'Cache-Control' => 'no-store',
            ]);
        } catch (\DomainException $e) {
            return json(['status' => 400, 'msg' => $e->getMessage()], 200, [
                'Cache-Control' => 'no-store',
            ]);
        } catch (\Throwable $e) {
            error_log('LandCloud expiry monitor error: '
                . substr(preg_replace('/[\x00-\x1f\x7f]/', ' ', (string)$e->getMessage()), 0, 300));
            return json([
                'status' => 400,
                'msg' => '核对未完成；请检查接口配置和本地产品绑定。本次没有修改到期时间。',
            ], 200, ['Cache-Control' => 'no-store']);
        }
    }

    private function id($name, $allowZero = false)
    {
        $value = $this->request->param($name, 0);
        $pattern = $allowZero ? '/^(0|[1-9][0-9]{0,9})$/D' : '/^[1-9][0-9]{0,9}$/D';
        if (!is_scalar($value) || !preg_match($pattern, (string)$value) || (int)$value > 2147483647) {
            throw new \InvalidArgumentException('无效产品编号');
        }
        return (int)$value;
    }

    public function inventory()
    {
        return $this->reply(function () {
            return (new ExpiryMonitor())->inventory(
                $this->id('after', true),
                $this->id('until', true)
            );
        });
    }

    public function check()
    {
        return $this->reply(function () {
            return (new ExpiryMonitor())->check($this->id('host_id'));
        });
    }
}
