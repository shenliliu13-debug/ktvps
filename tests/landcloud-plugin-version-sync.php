<?php
declare(strict_types=1);

namespace {
    require __DIR__ . '/../public/plugins/server/landcloud/logic/Version.php';
}

namespace think\facade {
    final class Db
    {
        public static $pluginRows = [];
        public static $schemaColumns = [];
        public static $executeCount = 0;
        public static $updates = 0;
        public static $cache = [];
        public static $touchedTables = [];
        public static $failExecuteAt = 0;
        public static $failNextUpdate = false;
        public static $commitAppliedThenThrows = false;
        public static $omitColumn = '';
        public static $transactionActive = false;
        private static $snapshot = [];

        public static function reset(array $pluginRows)
        {
            self::$pluginRows = array_values($pluginRows);
            self::$executeCount = 0;
            self::$updates = 0;
            self::$cache = [];
            self::$touchedTables = [];
            self::$failExecuteAt = 0;
            self::$failNextUpdate = false;
            self::$commitAppliedThenThrows = false;
            self::$omitColumn = '';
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
            self::$executeCount++;
            self::$cache[] = $sql;
            if (self::$failExecuteAt > 0 && self::$executeCount === self::$failExecuteAt) {
                throw new \RuntimeException('simulated schema failure');
            }
            return 0;
        }

        public static function query($sql)
        {
            if (!preg_match('/SHOW COLUMNS FROM `idcsmart_([A-Za-z0-9_]+)`/D', (string)$sql, $match)
                || !isset(self::$schemaColumns[$match[1]])) {
                throw new \RuntimeException('unexpected query');
            }
            $rows = [];
            foreach (self::$schemaColumns[$match[1]] as $column) {
                if (self::$omitColumn === $match[1] . '.' . $column) {
                    continue;
                }
                $rows[] = ['Field' => $column];
            }
            return $rows;
        }

        public static function name($table)
        {
            return new FakeQuery($table);
        }

        public static function startTrans()
        {
            if (self::$transactionActive) {
                return;
            }
            self::$snapshot = self::$pluginRows;
            self::$transactionActive = true;
        }

        public static function commit()
        {
            self::$transactionActive = false;
            self::$snapshot = [];
            if (self::$commitAppliedThenThrows) {
                self::$commitAppliedThenThrows = false;
                throw new \RuntimeException('simulated commit uncertainty');
            }
        }

        public static function rollback()
        {
            if (self::$transactionActive) {
                self::$pluginRows = self::$snapshot;
            }
            self::$transactionActive = false;
            self::$snapshot = [];
        }

        public static function applyUpdate($wheres, $data)
        {
            if (self::$failNextUpdate) {
                self::$failNextUpdate = false;
                throw new \RuntimeException('simulated database write failure');
            }
            $affected = 0;
            foreach (self::$pluginRows as $index => $row) {
                $matches = true;
                foreach ($wheres as $field => $value) {
                    if ((string)($row[$field] ?? '') !== (string)$value) {
                        $matches = false;
                        break;
                    }
                }
                if (!$matches) {
                    continue;
                }
                self::$pluginRows[$index] = array_merge($row, $data);
                $affected++;
            }
            self::$updates += $affected;
            return $affected;
        }
    }

    final class FakeQuery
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
            if ($this->table !== 'plugin') {
                throw new \RuntimeException('unexpected select table');
            }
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
            Db::$touchedTables[] = $this->table;
            if ($this->table !== 'plugin') {
                throw new \RuntimeException('unexpected update table');
            }
            return Db::applyUpdate($this->wheres, $data);
        }
    }
}

namespace app\common\logic {
    final class CacheLogic
    {
        public static $calls = 0;
        public static $failNext = false;

        public static function clearPluginCache()
        {
            if (self::$failNext) {
                self::$failNext = false;
                throw new \RuntimeException('simulated cache failure');
            }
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
    use server\landcloud\logic\UpdateService;
    use think\facade\Db;

    require __DIR__ . '/../public/plugins/server/landcloud/logic/Schema.php';
    require __DIR__ . '/../public/plugins/server/landcloud/logic/PluginVersionSync.php';
    require __DIR__ . '/../public/plugins/server/landcloud/logic/UpdateService.php';

    function checkVersionSync($condition, $message)
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }

    function copyVersionTree($from, $to)
    {
        if (!is_dir($to) && !mkdir($to, 0750, true)) {
            throw new \RuntimeException('cannot create test directory');
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            $target = $to . DIRECTORY_SEPARATOR . $iterator->getSubPathName();
            if ($item->isDir()) {
                if (!is_dir($target)) {
                    mkdir($target, 0750, true);
                }
            } elseif (!copy($item->getPathname(), $target)) {
                throw new \RuntimeException('cannot copy test file');
            }
        }
    }

    function removeVersionTree($path)
    {
        if (is_link($path) || is_file($path)) {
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

    function buildVersionPackage($repo, $zipPath)
    {
        @unlink($zipPath);
        $zip = new ZipArchive();
        checkVersionSync($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, 'zip create failed');
        foreach ([
            'public/plugins/server/landcloud',
            'public/plugins/addon/landcloud_manager',
        ] as $relative) {
            $source = $repo . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $item) {
                if (!$item->isFile()) {
                    continue;
                }
                $relativeFile = $relative . '/'
                    . str_replace(DIRECTORY_SEPARATOR, '/', $iterator->getSubPathName());
                $zip->addFile($item->getPathname(), $relativeFile);
            }
        }
        checkVersionSync($zip->close(), 'zip close failed');
    }

    function versionRows($server = '0.6.0', $addon = '0.6.0')
    {
        return [
            ['id' => 11, 'name' => 'Landcloud', 'module' => 'server', 'version' => $server],
            ['id' => 12, 'name' => 'LandcloudManager', 'module' => 'addon', 'version' => $addon],
            ['id' => 99, 'name' => 'UnrelatedPlugin', 'module' => 'server', 'version' => '9.9.9'],
        ];
    }

    function versionFile($root, $relative)
    {
        return rtrim((string)$root, '/\\') . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }

    function resetVersionFiles($root, $value = '0.6.0')
    {
        foreach ([
            'public/plugins/server/landcloud_version.txt',
            'public/plugins/addon/landcloud_manager_version.txt',
        ] as $relative) {
            $path = versionFile($root, $relative);
            if (is_dir($path)) {
                removeVersionTree($path);
            }
            @unlink($path);
            file_put_contents($path, $value);
        }
    }

    function resetVersionSite($root, $repo)
    {
        foreach ([
            'public/plugins/server/landcloud',
            'public/plugins/addon/landcloud_manager',
        ] as $relative) {
            $live = versionFile($root, $relative);
            removeVersionTree($live);
            copyVersionTree(versionFile($repo, $relative), $live);
        }
        file_put_contents(versionFile($root, 'public/plugins/server/landcloud/legacy-marker.txt'), 'legacy');
        file_put_contents(versionFile($root, 'public/plugins/addon/landcloud_manager/legacy-marker.txt'), 'legacy');
        resetVersionFiles($root);
    }

    function pluginVersion(array $rows, $name, $module)
    {
        foreach ($rows as $row) {
            if ($row['name'] === $name && $row['module'] === $module) {
                return $row['version'];
            }
        }
        return null;
    }

    function assertVersionTargets($root, $expected)
    {
        $rows = Db::$pluginRows;
        checkVersionSync(pluginVersion($rows, 'Landcloud', 'server') === $expected, 'server plugin version mismatch');
        checkVersionSync(pluginVersion($rows, 'LandcloudManager', 'addon') === $expected, 'addon plugin version mismatch');
        checkVersionSync(pluginVersion($rows, 'UnrelatedPlugin', 'server') === '9.9.9', 'unrelated plugin changed');
        checkVersionSync(
            file_get_contents(versionFile($root, 'public/plugins/server/landcloud_version.txt')) === $expected,
            'server version file mismatch'
        );
        checkVersionSync(
            file_get_contents(versionFile($root, 'public/plugins/addon/landcloud_manager_version.txt')) === $expected,
            'addon version file mismatch'
        );
    }

    function assertLegacyRollback($root)
    {
        checkVersionSync(
            is_file(versionFile($root, 'public/plugins/server/landcloud/legacy-marker.txt')),
            'server module directory was not rolled back'
        );
        checkVersionSync(
            is_file(versionFile($root, 'public/plugins/addon/landcloud_manager/legacy-marker.txt')),
            'addon module directory was not rolled back'
        );
        assertVersionTargets($root, '0.6.0');
    }

    $repo = dirname(__DIR__);
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ktvps-version-sync-' . bin2hex(random_bytes(5))
        . DIRECTORY_SEPARATOR;
    mkdir($root, 0750, true);
    define('IDCSMART_ROOT', $root);

    $reflection = new ReflectionClass(Schema::class);
    $columns = $reflection->getProperty('requiredColumns');
    $columns->setAccessible(true);
    Db::$schemaColumns = $columns->getValue();
    $zip = $root . 'landcloud-0.8.7-test.zip';
    buildVersionPackage($repo, $zip);

    // Historical database registration self-heals once and is then read-only.
    Db::reset(versionRows());
    CacheLogic::$calls = 0;
    CacheLogic::$failNext = false;
    resetVersionSite($root, $repo);
    $healed = PluginVersionSync::repairIfNeeded($root);
    checkVersionSync($healed['changed'] === true, 'historical registration did not heal');
    assertVersionTargets($root, '0.8.7');
    checkVersionSync(Db::$updates === 2, 'historical heal did not update exactly two rows');
    checkVersionSync(Db::$executeCount >= 9, 'schema migration did not run before registration');
    checkVersionSync(array_values(array_unique(Db::$touchedTables)) === ['plugin'], 'heal touched a non-plugin table');
    Db::$updates = 0;
    Db::$executeCount = 0;
    CacheLogic::$calls = 0;
    $steady = PluginVersionSync::repairIfNeeded($root);
    checkVersionSync($steady['changed'] === false, 'steady state was reported as changed');
    checkVersionSync(Db::$updates === 0 && Db::$executeCount === 0 && CacheLogic::$calls === 0, 'steady request wrote data');

    // ZIP installation and same-version overwrite use the common installer.
    Db::reset(versionRows());
    CacheLogic::$calls = 0;
    resetVersionSite($root, $repo);
    $first = UpdateService::installUploadedPackage($zip, 'landcloud-0.8.7.zip');
    checkVersionSync($first['version'] === '0.8.7', 'ZIP install version mismatch');
    assertVersionTargets($root, '0.8.7');
    checkVersionSync(!is_file(versionFile($root, 'public/plugins/server/landcloud/legacy-marker.txt')), 'new files not installed');
    $firstUpdates = Db::$updates;
    $second = UpdateService::installUploadedPackage($zip, 'landcloud-0.8.7.zip');
    checkVersionSync($second['same_version'] === true, 'same-version ZIP was not accepted');
    checkVersionSync(Db::$updates === $firstUpdates, 'same-version overwrite wrote plugin versions again');
    assertVersionTargets($root, '0.8.7');

    // Database write failure rolls back module files and leaves both rows old.
    Db::reset(versionRows());
    resetVersionSite($root, $repo);
    Db::$failNextUpdate = true;
    $failed = false;
    try {
        UpdateService::installUploadedPackage($zip, 'landcloud-0.8.7.zip');
    } catch (Throwable $e) {
        $failed = true;
    }
    checkVersionSync($failed, 'database write failure was not reported');
    assertLegacyRollback($root);

    // Cache failure after rows/files were written must compensate both.
    Db::reset(versionRows());
    resetVersionSite($root, $repo);
    CacheLogic::$failNext = true;
    $failed = false;
    try {
        UpdateService::installUploadedPackage($zip, 'landcloud-0.8.7.zip');
    } catch (Throwable $e) {
        $failed = true;
    }
    checkVersionSync($failed, 'cache failure was not reported');
    assertLegacyRollback($root);

    // A commit response lost after MySQL applied it is compensated explicitly.
    Db::reset(versionRows());
    resetVersionSite($root, $repo);
    Db::$commitAppliedThenThrows = true;
    $failed = false;
    try {
        UpdateService::installUploadedPackage($zip, 'landcloud-0.8.7.zip');
    } catch (Throwable $e) {
        $failed = true;
    }
    checkVersionSync($failed, 'commit uncertainty was not reported');
    assertLegacyRollback($root);

    // Schema execution failure and schema verification failure never register.
    foreach (['execute', 'verify'] as $failure) {
        Db::reset(versionRows());
        resetVersionSite($root, $repo);
        if ($failure === 'execute') {
            Db::$failExecuteAt = 4;
        } else {
            Db::$omitColumn = 'module_landcloud_upgrade.lease_until';
        }
        $failed = false;
        try {
            UpdateService::installUploadedPackage($zip, 'landcloud-0.8.7.zip');
        } catch (Throwable $e) {
            $failed = true;
        }
        checkVersionSync($failed, 'schema failure was not reported');
        assertLegacyRollback($root);
    }

    // Exact matching rejects missing or duplicate registrations without updating.
    foreach (['missing', 'duplicate'] as $failure) {
        $rows = versionRows();
        if ($failure === 'missing') {
            unset($rows[1]);
        } else {
            $rows[] = ['id' => 13, 'name' => 'LandcloudManager', 'module' => 'addon', 'version' => '0.6.0'];
        }
        Db::reset(array_values($rows));
        resetVersionSite($root, $repo);
        $failed = false;
        try {
            UpdateService::installUploadedPackage($zip, 'landcloud-0.8.7.zip');
        } catch (Throwable $e) {
            $failed = true;
        }
        checkVersionSync($failed, 'invalid plugin registry was accepted');
        checkVersionSync(is_file(versionFile($root, 'public/plugins/server/landcloud/legacy-marker.txt')), 'invalid registry did not roll back files');
        checkVersionSync(pluginVersion(Db::$pluginRows, 'Landcloud', 'server') === '0.6.0', 'server row changed on invalid registry');
    }

    // A newer database version is never downgraded.
    Db::reset(versionRows('0.9.0', '0.6.0'));
    resetVersionSite($root, $repo);
    $failed = false;
    try {
        UpdateService::installUploadedPackage($zip, 'landcloud-0.8.7.zip');
    } catch (Throwable $e) {
        $failed = true;
    }
    checkVersionSync($failed, 'newer database version was downgraded');
    checkVersionSync(pluginVersion(Db::$pluginRows, 'Landcloud', 'server') === '0.9.0', 'newer server row changed');
    checkVersionSync(is_file(versionFile($root, 'public/plugins/server/landcloud/legacy-marker.txt')), 'downgrade did not roll back files');

    // Invalid native version-file target fails before any row is registered.
    Db::reset(versionRows());
    resetVersionSite($root, $repo);
    $blocked = versionFile($root, 'public/plugins/addon/landcloud_manager_version.txt');
    unlink($blocked);
    mkdir($blocked);
    $failed = false;
    try {
        UpdateService::installUploadedPackage($zip, 'landcloud-0.8.7.zip');
    } catch (Throwable $e) {
        $failed = true;
    }
    checkVersionSync($failed, 'invalid version-file path was accepted');
    checkVersionSync(is_file(versionFile($root, 'public/plugins/server/landcloud/legacy-marker.txt')), 'version-file failure did not roll back modules');
    checkVersionSync(pluginVersion(Db::$pluginRows, 'Landcloud', 'server') === '0.6.0', 'version-file failure updated database');

    removeVersionTree($root);
    echo "LandCloud plugin version sync tests passed\n";
}
