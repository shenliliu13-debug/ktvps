<?php
namespace server\landcloud\controller\admin;

use app\event\controller\BaseController;
use server\landcloud\logic\StockSync;
use server\landcloud\logic\StockSyncPresenter;

class StockSyncController extends BaseController
{
    public function status()
    {
        if ((int)get_admin_id() !== 1) {
            return json(['status' => 403, 'msg' => '仅超级管理员可查看库存同步状态'], 403);
        }
        return json([
            'status' => 200,
            'msg' => '状态读取成功',
            'data' => StockSyncPresenter::status(),
        ]);
    }

    public function run()
    {
        if ((int)get_admin_id() !== 1) {
            return json(['status' => 403, 'msg' => '仅超级管理员可执行库存同步'], 403);
        }
        try {
            $result = StockSync::manual();
            return json([
                'status' => 200,
                'msg' => (string)($result['message'] ?? '库存同步完成'),
                'data' => StockSyncPresenter::status(),
            ]);
        } catch (\DomainException $e) {
            return json(['status' => 400, 'msg' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return json(['status' => 400, 'msg' => '库存同步未完成，原有库存已保留']);
        }
    }
}
