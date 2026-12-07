<?php
namespace server\landcloud\logic;

use app\common\model\ServerModel;
use server\landcloud\lib\LandCloudApiClient;

class ServerProvider
{
    public static function clientFromId($serverId)
    {
        $server = ServerModel::find((int)$serverId);
        if (!$server) {
            throw new \InvalidArgumentException('LandCloud 接口不存在');
        }
        return self::clientFromServer($server->toArray(), false);
    }

    public static function clientFromServer(array $server, $passwordIsDecrypted = false)
    {
        if (($server['module'] ?? '') !== 'landcloud') {
            throw new \InvalidArgumentException('请选择 LandCloud 服务模块');
        }
        if ((int)($server['status'] ?? 0) !== 1) {
            throw new \InvalidArgumentException('LandCloud 接口未启用');
        }
        if ((int)($server['upstream_use'] ?? 0) !== 0) {
            throw new \InvalidArgumentException('LandCloud 接口不能设置为上下游专用');
        }
        $password = (string)($server['password'] ?? '');
        if (!$passwordIsDecrypted) {
            $password = aes_password_decode($password);
        }
        return new LandCloudApiClient((string)($server['url'] ?? ''), $password);
    }
}
