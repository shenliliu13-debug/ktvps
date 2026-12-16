<?php
namespace server\landcloud\logic;

use think\facade\Db;

/**
 * Keeps the native plugin registry and the files installed by the module's
 * self-updater consistent.
 *
 * IDCsmart's native PluginModel normally performs this work after a module's
 * upgrade callback. The bundled GitHub/ZIP updater replaces files itself, so
 * it must invoke the same registration steps explicitly.
 */
final class PluginVersionSync
{
    const TARGETS = [
        ['name' => 'Landcloud', 'module' => 'server'],
        ['name' => 'LandcloudManager', 'module' => 'addon'],
    ];

    const VERSION_FILES = [
        'public/plugins/server/landcloud_version.txt',
        'public/plugins/addon/landcloud_manager_version.txt',
    ];

    /**
     * Cheap request-time self-heal. When both database rows and native version
     * files already match the installed source, this only reads two indexed
     * rows and does not run migrations, clear caches or write anything.
     */
    public static function repairIfNeeded($root = null)
    {
        $root = self::root($root);
        $target = Version::CURRENT;
        self::assertVersion($target);
        $rows = self::lockedRows(false);
        $versions = self::versionsFromRows($rows);
        $files = self::readVersionFiles($root);
        $rowsReady = true;
        $filesReady = true;
        foreach (self::TARGETS as $index => $targetPlugin) {
            if ($versions[$index] !== $target) {
                $rowsReady = false;
            }
            if ($files[$index]['content'] !== $target) {
                $filesReady = false;
            }
        }
        if ($rowsReady && $filesReady) {
            return ['changed' => false, 'version' => $target];
        }
        return self::synchronize($target, $root);
    }

    /**
     * Run structural migration, verify it, then atomically register both
     * plugins and their native version files.
     */
    public static function synchronize($target = null, $root = null)
    {
        $target = $target === null ? Version::CURRENT : (string)$target;
        self::assertVersion($target);
        $root = self::root($root);

        Schema::install();
        Schema::assertReady();

        $fileSnapshots = self::snapshotVersionFiles($root);
        $started = false;
        $filesTouched = false;
        $changed = [];
        try {
            Db::startTrans();
            $started = true;
            $rows = self::lockedRows(true);
            $versions = self::versionsFromRows($rows);
            foreach (self::TARGETS as $index => $targetPlugin) {
                if (version_compare($versions[$index], $target, '>')) {
                    throw new \RuntimeException('数据库插件版本高于当前安装包，已拒绝降级');
                }
            }

            foreach (self::TARGETS as $index => $targetPlugin) {
                if ($versions[$index] === $target) {
                    continue;
                }
                $affected = Db::name('plugin')
                    ->where('name', $targetPlugin['name'])
                    ->where('module', $targetPlugin['module'])
                    ->where('version', $versions[$index])
                    ->update(['version' => $target]);
                if ((int)$affected !== 1) {
                    throw new \RuntimeException('插件版本登记失败');
                }
                $changed[] = [
                    'name' => $targetPlugin['name'],
                    'module' => $targetPlugin['module'],
                    'from' => $versions[$index],
                    'to' => $target,
                ];
            }

            $filesTouched = true;
            self::writeVersionFiles($root, $target);
            self::clearPluginCache();
            Db::commit();
            $started = false;

            return [
                'changed' => count($changed) > 0,
                'version' => $target,
                'updated' => $changed,
            ];
        } catch (\Throwable $e) {
            $rollbackError = null;
            if ($started) {
                try {
                    Db::rollback();
                } catch (\Throwable $rollbackException) {
                    $rollbackError = $rollbackException;
                }
            }

            // A commit error can be reported after MySQL has committed. Compensate
            // by restoring only rows that still contain the version written here.
            if (count($changed) > 0) {
                try {
                    self::restorePluginRows($changed);
                } catch (\Throwable $restoreException) {
                    if ($rollbackError === null) {
                        $rollbackError = $restoreException;
                    }
                }
            }
            if ($filesTouched) {
                try {
                    self::restoreVersionFiles($fileSnapshots);
                } catch (\Throwable $restoreException) {
                    if ($rollbackError === null) {
                        $rollbackError = $restoreException;
                    }
                }
            }
            try {
                self::clearPluginCache();
            } catch (\Throwable $cacheException) {
                if ($rollbackError === null) {
                    $rollbackError = $cacheException;
                }
            }
            if ($rollbackError !== null) {
                throw new \RuntimeException('插件版本同步回滚失败', 0, $e);
            }
            throw $e;
        }
    }

    private static function lockedRows($lock)
    {
        $result = [];
        foreach (self::TARGETS as $target) {
            $query = Db::name('plugin')
                ->where('name', $target['name'])
                ->where('module', $target['module']);
            if ($lock) {
                $query->lock(true);
            }
            $rows = $query->select();
            if (is_object($rows) && method_exists($rows, 'toArray')) {
                $rows = $rows->toArray();
            }
            if (!is_array($rows) || count($rows) !== 1) {
                throw new \RuntimeException('插件登记记录不唯一：' . $target['module'] . '/' . $target['name']);
            }
            $row = $rows[0];
            if (is_object($row) && method_exists($row, 'toArray')) {
                $row = $row->toArray();
            }
            if (!is_array($row) || !isset($row['version'])) {
                throw new \RuntimeException('插件登记记录无效');
            }
            $result[] = $row;
        }
        return $result;
    }

    private static function versionsFromRows(array $rows)
    {
        $versions = [];
        foreach ($rows as $row) {
            $version = trim((string)($row['version'] ?? ''));
            if ($version === '') {
                throw new \RuntimeException('插件数据库版本为空');
            }
            $versions[] = $version;
        }
        return $versions;
    }

    private static function restorePluginRows(array $changed)
    {
        Db::startTrans();
        try {
            foreach ($changed as $row) {
                Db::name('plugin')
                    ->where('name', $row['name'])
                    ->where('module', $row['module'])
                    ->where('version', $row['to'])
                    ->update(['version' => $row['from']]);
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }

    private static function snapshotVersionFiles($root)
    {
        $snapshots = [];
        foreach (self::VERSION_FILES as $relative) {
            $path = self::path($root, $relative);
            if (file_exists($path) && !is_file($path)) {
                throw new \RuntimeException('原生版本文件路径无效');
            }
            $exists = is_file($path);
            $content = $exists ? @file_get_contents($path) : false;
            if ($exists && !is_string($content)) {
                throw new \RuntimeException('无法读取原生版本文件');
            }
            $snapshots[] = [
                'path' => $path,
                'exists' => $exists,
                'content' => $exists ? $content : null,
            ];
        }
        return $snapshots;
    }

    private static function readVersionFiles($root)
    {
        $files = [];
        foreach (self::VERSION_FILES as $relative) {
            $path = self::path($root, $relative);
            $content = is_file($path) ? @file_get_contents($path) : false;
            $files[] = [
                'path' => $path,
                'content' => is_string($content) ? $content : null,
            ];
        }
        return $files;
    }

    private static function writeVersionFiles($root, $version)
    {
        foreach (self::VERSION_FILES as $relative) {
            $path = self::path($root, $relative);
            $existing = is_file($path) ? @file_get_contents($path) : false;
            if ($existing === $version) {
                continue;
            }
            if (file_exists($path) && !is_file($path)) {
                throw new \RuntimeException('原生版本文件路径无效');
            }
            $temp = $path . '.tmp.' . bin2hex(random_bytes(4));
            $written = @file_put_contents($temp, $version, LOCK_EX);
            if ($written !== strlen($version)) {
                @unlink($temp);
                throw new \RuntimeException('原生版本文件写入失败');
            }
            $mode = is_file($path) ? (@fileperms($path) & 0777) : 0644;
            @chmod($temp, $mode ?: 0644);
            if (!@rename($temp, $path)) {
                if (is_file($path)) {
                    @unlink($path);
                }
                if (!@rename($temp, $path)) {
                    @unlink($temp);
                    throw new \RuntimeException('原生版本文件替换失败');
                }
            }
        }
    }

    private static function restoreVersionFiles(array $snapshots)
    {
        foreach ($snapshots as $snapshot) {
            if (!$snapshot['exists']) {
                if (is_file($snapshot['path'])) {
                    @unlink($snapshot['path']);
                }
                continue;
            }
            if (is_file($snapshot['path'])
                && @file_get_contents($snapshot['path']) === $snapshot['content']) {
                continue;
            }
            if (file_exists($snapshot['path']) && !is_file($snapshot['path'])) {
                throw new \RuntimeException('原生版本文件无法恢复');
            }
            $temp = $snapshot['path'] . '.rollback.' . bin2hex(random_bytes(4));
            if (@file_put_contents($temp, $snapshot['content'], LOCK_EX)
                !== strlen((string)$snapshot['content'])) {
                @unlink($temp);
                throw new \RuntimeException('原生版本文件恢复失败');
            }
            if (!@rename($temp, $snapshot['path'])) {
                if (is_file($snapshot['path'])) {
                    @unlink($snapshot['path']);
                }
                if (!@rename($temp, $snapshot['path'])) {
                    @unlink($temp);
                    throw new \RuntimeException('原生版本文件恢复失败');
                }
            }
        }
    }

    private static function clearPluginCache()
    {
        $class = '\\app\\common\\logic\\CacheLogic';
        if (!class_exists($class) || !method_exists($class, 'clearPluginCache')) {
            throw new \RuntimeException('插件缓存服务不可用');
        }
        $result = call_user_func([$class, 'clearPluginCache']);
        if (is_array($result) && isset($result['status']) && (int)$result['status'] !== 200) {
            throw new \RuntimeException('插件缓存刷新失败');
        }
    }

    private static function assertVersion($version)
    {
        if (!is_string($version)
            || !preg_match('/^[0-9]+\.[0-9]+\.[0-9]+(?:[-+][A-Za-z0-9.-]+)?$/D', $version)) {
            throw new \RuntimeException('插件版本格式无效');
        }
    }

    private static function root($root)
    {
        if ($root === null) {
            $root = defined('IDCSMART_ROOT')
                ? IDCSMART_ROOT
                : dirname(__DIR__, 5) . DIRECTORY_SEPARATOR;
        }
        $root = rtrim((string)$root, '/\\') . DIRECTORY_SEPARATOR;
        if (!is_dir($root)) {
            throw new \RuntimeException('站点根目录无效');
        }
        return $root;
    }

    private static function path($root, $relative)
    {
        return $root . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }
}
