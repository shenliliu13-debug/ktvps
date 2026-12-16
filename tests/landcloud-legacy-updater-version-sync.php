<?php
declare(strict_types=1);

namespace server\landcloud\logic {
    final class Version
    {
        public const CURRENT = '0.8.5';
    }
}

namespace think\facade {
    final class Db
    {
        public static $pluginRows = [];
        public static $schemaColumns = [];
        public static $updates = 0;
        public static $transactionActive = false;
        private static $snapshot = [];

        public static function reset(array $rows)
        {
            self::$pluginRows = $rows;
            self::$updates = 0;
            self::$transactionActive = false;
            self::$snapshot = [];
        }

        public static function connect()
        {
            return new class {
                public function getConfig($key)
                {
                    return $key === 'prefix' ? 'idcsmart_' : null;
                }
            };
        }

        public static function execute($sql)
        {
            return 0;
        }

        public static function query($sql)
        {
            if (!preg_match('/SHOW COLUMNS FROM `idcsmart_([A-Za-z0-9_]+)`/D', (string)$sql, $match)) {
                throw new \RuntimeException('unexpected query');
            }
            $rows = [];
            foreach (self::$schemaColumns[$match[1]] as $column) {
                $rows[] = ['Field' => $column];
            }
            return $rows;
        }

        public static function name($table)
        {
            return new LegacyQuery($table);
        }

        public static function startTrans()
        {
            if (!self::$transactionActive) {
                self::$snapshot = self::$pluginRows;
                self::$transactionActive = true;
            }
        }

        public static function commit()
        {
            self::$transactionActive = false;
            self::$snapshot = [];
        }

        public static function rollback()
        {
            if (self::$transactionActive) {
                self::$pluginRows = self::$snapshot;
            }
            self::$transactionActive = false;
        }

        public static function applyUpdate($wheres, $data)
        {
            $affected = 0;
            foreach (self::$pluginRows as $index => $row) {
                foreach ($wheres as $field => $value) {
                    if ((string)($row[$field] ?? '') !== (string)$value) {
                        continue 2;
                    }
                }
                self::$pluginRows[$index] = array_merge($row, $data);
                $affected++;
            }
            self::$updates += $affected;
            return $affected;
        }
    }

    final class LegacyQuery
    {
        private $table;
        private $wheres = [];

        public function __construct($table)
        {
            $this->table = $table;
        }

        public function where($field, $value)
        {
            $this->wheres[$field] = $value;
            return $this;
        }

        public function lock($lock)
        {
            return $this;
        }

        public function select()
        {
            $rows = [];
            foreach (Db::$pluginRows as $row) {
                foreach ($this->wheres as $field => $value) {
                    if ((string)($row[$field] ?? '') !== (string)$value) {
                        continue 2;
                    }
                }
                $rows[] = $row;
            }
            return $rows;
        }

        public function update($data)
        {
            if ($this->table !== 'plugin') {
                throw new \RuntimeException('unexpected update');
            }
            return Db::applyUpdate($this->wheres, $data);
        }
    }
}

namespace app\common\logic {
    final class CacheLogic
    {
        public static $calls = 0;

        public static function clearPluginCache()
        {
            self::$calls++;
            return ['status' => 200];
        }
    }
}

namespace server\landcloud\logic {
    final class NativeProductFactory
    {
        public static function backfillPresetSystems()
        {
            return 0;
        }

        public static function backfillComputePresetOptions()
        {
            return 0;
        }
    }

    final class NativeMenuBinding
    {
        public static function repair()
        {
            return 0;
        }
    }
}

namespace {
    use app\common\logic\CacheLogic;
    use server\landcloud\logic\PluginVersionSync;
    use server\landcloud\logic\Schema;
    use think\facade\Db;

    function legacyCheck($condition, $message)
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }

    function legacyRemoveTree($path)
    {
        if (is_file($path) || is_link($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($path);
    }

    function legacyBuildPackage($repo, $zipPath)
    {
        @unlink($zipPath);
        $zip = new ZipArchive();
        legacyCheck($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, 'zip create failed');
        foreach ([
            'public/plugins/server/landcloud',
            'public/plugins/addon/landcloud_manager',
        ] as $relative) {
            $source = $repo . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $item) {
                if ($item->isFile()) {
                    $zip->addFile(
                        $item->getPathname(),
                        $relative . '/' . str_replace(DIRECTORY_SEPARATOR, '/', $iterator->getSubPathName())
                    );
                }
            }
        }
        legacyCheck($zip->close(), 'zip close failed');
    }

    $repo = dirname(__DIR__);
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ktvps-legacy-upgrade-' . bin2hex(random_bytes(5))
        . DIRECTORY_SEPARATOR;
    mkdir($root, 0750, true);
    define('IDCSMART_ROOT', $root);

    $archive = $root . 'v0.8.5.zip';
    $command = 'git -C ' . escapeshellarg($repo)
        . ' archive --format=zip --output=' . escapeshellarg($archive)
        . ' v0.8.5 public/plugins/server/landcloud public/plugins/addon/landcloud_manager';
    exec($command, $output, $code);
    legacyCheck($code === 0 && is_file($archive), 'cannot create v0.8.5 fixture');
    $fixtureZip = new ZipArchive();
    legacyCheck($fixtureZip->open($archive) === true, 'cannot open v0.8.5 fixture');
    $fixtureZip->extractTo($root);
    $fixtureZip->close();

    foreach ([
        'public/plugins/server/landcloud_version.txt',
        'public/plugins/addon/landcloud_manager_version.txt',
    ] as $relative) {
        file_put_contents(
            rtrim($root, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative),
            '0.6.0'
        );
    }

    Db::reset([
        ['id' => 11, 'name' => 'Landcloud', 'module' => 'server', 'version' => '0.6.0'],
        ['id' => 12, 'name' => 'LandcloudManager', 'module' => 'addon', 'version' => '0.6.0'],
        ['id' => 99, 'name' => 'UnrelatedPlugin', 'module' => 'server', 'version' => '9.9.9'],
    ]);

    // Load the real v0.8.5 updater from the tag. It replaces files but has no
    // knowledge of native plugin version registration.
    $oldUpdater = $root . 'public' . DIRECTORY_SEPARATOR . 'plugins'
        . DIRECTORY_SEPARATOR . 'server' . DIRECTORY_SEPARATOR . 'landcloud'
        . DIRECTORY_SEPARATOR . 'logic' . DIRECTORY_SEPARATOR . 'UpdateService.php';
    require $oldUpdater;
    $package = $root . 'landcloud-0.8.7.zip';
    legacyBuildPackage($repo, $package);
    $result = \server\landcloud\logic\UpdateService::installUploadedPackage($package, 'landcloud-0.8.7.zip');
    legacyCheck($result['version'] === '0.8.7', 'legacy updater did not install v0.8.7 files');

    $serverVersion = '0.6.0';
    $addonVersion = '0.6.0';
    foreach (Db::$pluginRows as $row) {
        if ($row['name'] === 'Landcloud' && $row['module'] === 'server') {
            $serverVersion = $row['version'];
        }
        if ($row['name'] === 'LandcloudManager' && $row['module'] === 'addon') {
            $addonVersion = $row['version'];
        }
    }
    legacyCheck($serverVersion === '0.6.0' && $addonVersion === '0.6.0', 'v0.8.5 fixture did not reproduce stale registration');

    // The first request that loads the newly installed code self-heals both
    // historical rows and the native version marker files.
    require $root . 'public' . DIRECTORY_SEPARATOR . 'plugins' . DIRECTORY_SEPARATOR
        . 'server' . DIRECTORY_SEPARATOR . 'landcloud' . DIRECTORY_SEPARATOR
        . 'logic' . DIRECTORY_SEPARATOR . 'Schema.php';
    require $root . 'public' . DIRECTORY_SEPARATOR . 'plugins' . DIRECTORY_SEPARATOR
        . 'server' . DIRECTORY_SEPARATOR . 'landcloud' . DIRECTORY_SEPARATOR
        . 'logic' . DIRECTORY_SEPARATOR . 'PluginVersionSync.php';
    $reflection = new ReflectionClass(Schema::class);
    $columns = $reflection->getProperty('requiredColumns');
    $columns->setAccessible(true);
    Db::$schemaColumns = $columns->getValue();

    PluginVersionSync::synchronize('0.8.7', $root);
    foreach (Db::$pluginRows as $row) {
        if ($row['name'] === 'Landcloud' || $row['name'] === 'LandcloudManager') {
            legacyCheck($row['version'] === '0.8.7', 'historical row was not repaired');
        }
        if ($row['name'] === 'UnrelatedPlugin') {
            legacyCheck($row['version'] === '9.9.9', 'unrelated plugin changed');
        }
    }
    legacyCheck(
        file_get_contents($root . 'public' . DIRECTORY_SEPARATOR . 'plugins' . DIRECTORY_SEPARATOR . 'server'
            . DIRECTORY_SEPARATOR . 'landcloud_version.txt') === '0.8.7',
        'server native version file was not repaired'
    );
    legacyCheck(
        file_get_contents($root . 'public' . DIRECTORY_SEPARATOR . 'plugins' . DIRECTORY_SEPARATOR . 'addon'
            . DIRECTORY_SEPARATOR . 'landcloud_manager_version.txt') === '0.8.7',
        'addon native version file was not repaired'
    );
    legacyCheck(CacheLogic::$calls >= 1, 'plugin cache was not refreshed');

    legacyRemoveTree($root);
    echo "LandCloud v0.8.5 updater compatibility tests passed\n";
}
