<?php
namespace server\landcloud\controller\admin;

use app\event\controller\BaseController;
use server\landcloud\logic\CatalogService;
use server\landcloud\logic\NativeMenuBinding;
use server\landcloud\logic\Schema;
use server\landcloud\logic\Version;
use think\facade\Db;

class CatalogController extends BaseController
{
    private function respond(callable $action)
    {
        if ((int)get_admin_id() !== 1) {
            return json(['status' => 403, 'msg' => '仅超级管理员可管理 LandCloud 商品'], 403);
        }
        try {
            return json(['status' => 200, 'msg' => '操作完成', 'data' => $action()]);
        } catch (\InvalidArgumentException $e) {
            return json(['status' => 400, 'msg' => $e->getMessage()]);
        } catch (\DomainException $e) {
            return json(['status' => 400, 'msg' => $e->getMessage()]);
        } catch (\Throwable $e) {
            error_log('LandCloud catalog admin error: ' . substr(preg_replace('/[\x00-\x1f\x7f]/', ' ', (string)$e->getMessage()), 0, 300));
            return json(['status' => 400, 'msg' => '导入未完成，本次操作已回滚；请检查接口配置和商品分组后重试']);
        }
    }

    private function serverId()
    {
        $id = $this->request->param('server_id');
        if (!is_scalar($id) || !preg_match('/^[1-9][0-9]{0,9}$/D', (string)$id)) {
            throw new \InvalidArgumentException('无效接口 ID');
        }
        return (int)$id;
    }

    public function initializeSchema()
    {
        return $this->respond(function () {
            Schema::install();
            return ['installed' => true];
        });
    }

    public function options()
    {
        return $this->respond(function () {
            return [
                'version' => Version::CURRENT,
                'currency_code' => strtoupper((string)configuration('currency_code')),
                'servers' => Db::name('server')
                    ->where('module', 'landcloud')
                    ->where('status', 1)
                    ->where('upstream_use', 0)
                    ->field('id,name,url')
                    ->order('id', 'asc')
                    ->select()
                    ->toArray(),
                'menus' => NativeMenuBinding::availableMenus(),
            ];
        });
    }

    public function menus()
    {
        return $this->respond(function () {
            return NativeMenuBinding::availableMenus();
        });
    }

    public function groups()
    {
        return $this->respond(function () {
            new CatalogService($this->serverId());
            return Db::name('product_group')
                ->alias('g')
                ->leftJoin('product_group parent', 'parent.id=g.parent_id')
                ->where('g.parent_id', '>', 0)
                ->whereNotIn('g.type', ['domain', 'ssl'])
                ->field('g.id,g.name,g.parent_id,parent.name parent_name')
                ->order('g.id', 'asc')
                ->select()
                ->toArray();
        });
    }

    public function plans()
    {
        return $this->respond(function () {
            return (new CatalogService($this->serverId()))->plans();
        });
    }

    public function import()
    {
        return $this->respond(function () {
            $items = $this->request->param('items');
            if (!is_array($items)) {
                throw new \InvalidArgumentException('请选择要导入的套餐');
            }
            return (new CatalogService($this->serverId()))->import(
                $items,
                $this->request->param('product_group_id'),
                $this->request->param('menu_id', 0)
            );
        });
    }
}
