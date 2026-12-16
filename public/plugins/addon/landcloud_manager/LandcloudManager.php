<?php
namespace addon\landcloud_manager;

use app\common\lib\Plugin;

/** Admin navigation and native product importer for the KT supplier module. */
class LandcloudManager extends Plugin
{
    public $noNav = true;
    public $info = [
        'name' => 'LandcloudManager',
        'title' => 'KT产品对接',
        'description' => '导入供应商套餐为 IDCsmart 原生商品，并管理采购、交付、续费和到期核对。',
        'author' => 'Local integration',
        'version' => '0.8.7',
    ];

    public function install()
    {
        if (!is_file(WEB_ROOT . 'plugins/server/landcloud/Landcloud.php')) {
            throw new \DomainException('请先部署 KT 供应商服务模块。');
        }
        \server\landcloud\logic\Schema::install();
        return true;
    }

    public function uninstall()
    {
        return true;
    }

    public function upgrade()
    {
        \server\landcloud\logic\Schema::install();
        \server\landcloud\logic\Schema::assertReady();
        return true;
    }
}
