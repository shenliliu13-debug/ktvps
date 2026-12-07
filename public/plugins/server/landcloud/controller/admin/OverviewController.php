<?php
namespace server\landcloud\controller\admin;

use app\event\controller\BaseController;
use server\landcloud\logic\ReadOnlyProbe;
use server\landcloud\logic\ServerProvider;
use server\landcloud\logic\Version;
use think\facade\Db;

class OverviewController extends BaseController
{
    public function overview()
    {
        if (!$this->isSuperAdmin()) {
            return json(['status' => 403, 'msg' => '仅超级管理员可查看 LandCloud 管理页面'], 403);
        }
        $servers = Db::name('server')
            ->where('module', 'landcloud')
            ->where('status', 1)
            ->where('upstream_use', 0)
            ->field('id,name,url,status,update_time')
            ->order('id', 'asc')
            ->select()
            ->toArray();
        return json([
            'status' => 200,
            'msg' => '读取成功',
            'data' => [
                'step' => 1,
                'write_enabled' => false,
                'version' => Version::CURRENT,
                'servers' => $servers,
            ],
        ]);
    }

    public function probe($serverId)
    {
        if (!$this->isSuperAdmin()) {
            return json(['status' => 403, 'msg' => '仅超级管理员可执行 LandCloud 连接测试'], 403);
        }
        try {
            $client = ServerProvider::clientFromId((int)$serverId);
            $result = ReadOnlyProbe::run($client);
            return json([
                'status' => 200,
                'msg' => 'LandCloud 只读连接成功',
                'data' => $result,
            ]);
        } catch (\InvalidArgumentException $e) {
            return json(['status' => 400, 'msg' => $e->getMessage()]);
        } catch (\DomainException $e) {
            return json(['status' => 400, 'msg' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return json(['status' => 400, 'msg' => 'LandCloud 只读连接失败，请核对接口配置']);
        }
    }

    private function isSuperAdmin()
    {
        return (int)get_admin_id() === 1;
    }
}
