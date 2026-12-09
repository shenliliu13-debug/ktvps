<?php
namespace server\landcloud\logic;

use think\facade\Db;

/** Writes only verified connection fields to IDCsmart's native product tables. */
final class NativeConnection
{
    public static function write($hostId, $ip, $port, $username, $password, $now = null, array $native = [])
    {
        $hostId = (int)$hostId;
        $port = (int)$port;
        if ($hostId < 1 || !filter_var($ip, FILTER_VALIDATE_IP) || $port < 1 || $port > 65535) {
            throw new \InvalidArgumentException('连接资料格式无效');
        }
        foreach (['username' => $username, 'password' => $password] as $label => $value) {
            if (!is_string($value) || strlen($value) > 1024 || !preg_match('//u', $value)
                || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)) {
                throw new \InvalidArgumentException($label === 'username' ? '连接账号格式无效' : '连接密码格式无效');
            }
        }
        if (!function_exists('aes_password_encode')) {
            throw new \RuntimeException('原生凭证加密组件不可用');
        }
        $now = $now === null ? time() : (int)$now;
        $hostIp = ['dedicate_ip' => $ip, 'assign_ip' => '', 'ip_num' => 1, 'update_time' => $now];
        if (Db::name('host_ip')->where('host_id', $hostId)->find()) {
            Db::name('host_ip')->where('host_id', $hostId)->update($hostIp);
        } else {
            Db::name('host_ip')->insert(array_merge($hostIp, ['host_id' => $hostId, 'create_time' => $now]));
        }
        $addition = [
            'username' => $username,
            'password' => $password === '' ? '' : aes_password_encode($password),
            'port' => $port,
            'update_time' => $now,
        ];
        foreach (['image_icon', 'image_name', 'power_status', 'area', 'city', 'country_id'] as $field) {
            if (array_key_exists($field, $native)) {
                $addition[$field] = $native[$field];
            }
        }
        if (Db::name('host_addition')->where('host_id', $hostId)->find()) {
            Db::name('host_addition')->where('host_id', $hostId)->update($addition);
        } else {
            Db::name('host_addition')->insert(array_merge($addition, ['host_id' => $hostId, 'create_time' => $now]));
        }
    }
}
