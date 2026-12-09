<?php
namespace server\landcloud\controller\home;

use server\landcloud\logic\UpgradeRuntime;

/** Native product-detail upgrade adapter. */
class UpgradeController
{
    public function quote()
    {
        return $this->run(function ($hostId, $clientId) {
            return UpgradeRuntime::preview($hostId, $clientId, request()->param());
        });
    }

    public function order()
    {
        return $this->run(function ($hostId, $clientId) {
            return UpgradeRuntime::createNativeOrder($hostId, $clientId, request()->param());
        }, true);
    }

    private function run(callable $callback, $nativeResult = false)
    {
        try {
            $clientId = (int)get_client_id();
            $hostId = (int)request()->param('id', 0);
            $result = $callback($hostId, $clientId);
            if ($nativeResult) {
                return json($result);
            }
            return json([
                'status' => 200,
                'msg' => '升级报价读取成功',
                'data' => $result,
            ]);
        } catch (\Throwable $e) {
            return json([
                'status' => 400,
                'msg' => $this->message($e),
            ]);
        }
    }

    private function message(\Throwable $e)
    {
        $message = trim(preg_replace('/[\x00-\x1f\x7f]/', ' ', (string)$e->getMessage()));
        $safe = [
            '请登录并选择本人的产品',
            '产品归属、交付状态或商品配置需核实',
            '该商品暂不支持配置升级',
            '商品购买配置尚未开放升级',
            '请选择要升级的配置',
            '所选购买配置不存在或已下架',
            '所选购买配置已下架，请重新选择',
            '仅支持提升 CPU 或内存配置',
            '该产品已有待处理的配置升级',
            '升级报价与所选配置不一致',
            '升级配置已下架，请重新选择',
            '升级报价与原生订单归属不一致',
            '原生升级订单归属异常',
            '升级报价在付款后发生变化，未向上游提交',
        ];
        return in_array($message, $safe, true)
            ? $message
            : '升级报价或订单创建未完成，请稍后重试';
    }
}
