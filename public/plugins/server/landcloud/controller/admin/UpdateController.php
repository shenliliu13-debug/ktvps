<?php
namespace server\landcloud\controller\admin;

use app\event\controller\BaseController;
use server\landcloud\logic\UpdateService;

class UpdateController extends BaseController
{
    private function respond(callable $action)
    {
        if ((int)get_admin_id() !== 1) {
            return json(['status' => 403, 'msg' => '仅超级管理员可更新 KT 模块'], 403);
        }
        try {
            return json(['status' => 200, 'msg' => '操作完成', 'data' => $action()]);
        } catch (\DomainException $e) {
            return json(['status' => 400, 'msg' => $e->getMessage()]);
        } catch (\Throwable $e) {
            error_log('LandCloud updater error: ' . substr(
                preg_replace('/[\x00-\x1f\x7f]/', ' ', (string)$e->getMessage()),
                0,
                300
            ));
            return json(['status' => 400, 'msg' => '更新未完成，当前模块已回滚或保持不变']);
        }
    }

    public function version()
    {
        return $this->respond(function () {
            $maintenance = UpdateService::maintenance();
            return [
                'version' => UpdateService::currentVersion(),
                'maintenance' => $maintenance,
            ];
        });
    }

    public function check()
    {
        return $this->respond(function () {
            $force = (string)$this->request->param('force', '0') === '1';
            return UpdateService::check($force);
        });
    }

    public function apply()
    {
        return $this->respond(function () {
            return UpdateService::apply();
        });
    }

    public function upload()
    {
        return $this->respond(function () {
            $file = $this->request->file('package');
            if (!$file || is_array($file)) {
                throw new \DomainException('请选择 ZIP 安装包');
            }
            if (method_exists($file, 'isValid') && !$file->isValid()) {
                throw new \DomainException('安装包上传失败，请检查文件大小和 PHP 上传限制');
            }
            $name = method_exists($file, 'getOriginalName') ? $file->getOriginalName() : '';
            return UpdateService::installUploadedPackage($file->getPathname(), $name);
        });
    }
}
