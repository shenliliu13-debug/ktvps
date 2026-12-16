<?php
namespace server\landcloud\logic;

/**
 * Public GitHub release updater for the KT supplier module.
 *
 * Checks the latest GitHub Release first and falls back to the latest version
 * tag. A tag package is read from release/landcloud-X.Y.Z.zip in the repository.
 * Installing always validates the package structure and version, backs up both
 * module directories, and restores them if the installation fails.
 */
class UpdateService
{
    const DEFAULT_REPO = 'shenliliu13-debug/ktvps';
    const MAX_PACKAGE = 52428800;
    const MAX_EXTRACTED = 268435456;
    const MAX_ENTRIES = 10000;
    const LOCK_NAME = 'landcloud-update.lock';
    const BACKUP_KEEP = 3;
    const TEMP_MAX_AGE = 604800;
    const CACHE_TTL = 300;
    const MODULE_PATHS = ['public/plugins/server/landcloud', 'public/plugins/addon/landcloud_manager'];
    const PACKAGE_PREFIXES = ['public/plugins/server/landcloud/', 'public/plugins/addon/landcloud_manager/'];

    public static function currentVersion()
    {
        return Version::CURRENT;
    }

    public static function maintenance()
    {
        $root = self::root();
        $runtime = $root . 'runtime' . DIRECTORY_SEPARATOR . 'landcloud-update' . DIRECTORY_SEPARATOR;
        if (!is_dir($runtime)) {
            return ['temporary_removed' => 0, 'backups_removed' => 0];
        }
        $lock = @fopen($runtime . self::LOCK_NAME, 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            return null;
        }
        try {
            return [
                'temporary_removed' => self::cleanupTemporary($runtime, self::TEMP_MAX_AGE),
                'backups_removed' => self::pruneBackups($runtime, self::BACKUP_KEEP),
            ];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public static function repo()
    {
        $repo = getenv('LANDCLOUD_UPDATE_GITHUB_REPO');
        if (!is_string($repo)
            || !preg_match('/^[A-Za-z0-9_.-]{1,39}\/[A-Za-z0-9_.-]{1,100}$/D', $repo)) {
            $repo = self::DEFAULT_REPO;
        }
        return $repo;
    }

    public static function check($force = false)
    {
        $root = self::root();
        $runtime = self::runtime($root);
        self::cleanupTemporary($runtime, self::TEMP_MAX_AGE);
        $cachePath = $runtime . 'check-cache.json';
        $cached = self::readCache($cachePath);
        if (!$force && $cached !== null
            && (int)($cached['checked_at'] ?? 0) >= time() - self::CACHE_TTL
            && (string)($cached['repo'] ?? '') === self::repo()) {
            $cached['cached'] = true;
            return $cached;
        }

        try {
            $result = self::fetchLatest();
            $result['checked_at'] = time();
            self::writeCache($cachePath, $result);
            $result['cached'] = false;
            return $result;
        } catch (\Throwable $e) {
            if ($cached !== null && (string)($cached['repo'] ?? '') === self::repo()) {
                $cached['cached'] = true;
                $cached['stale'] = true;
                $cached['warning'] = $e->getMessage();
                return $cached;
            }
            throw $e;
        }
    }

    public static function apply()
    {
        $info = self::check(true);
        if (empty($info['upgrade'])) {
            throw new \DomainException('当前已是最新版本');
        }
        $root = self::root();
        $runtime = self::runtime($root);
        $lock = self::lock($runtime);
        $zip = $runtime . 'package-' . $info['version'] . '.zip';
        try {
            self::cleanupTemporary($runtime, self::TEMP_MAX_AGE);
            $body = self::download($info['download_url']);
            if (!is_string($body) || $body === '') {
                throw new \DomainException('GitHub 更新下载失败');
            }
            if (strlen($body) > self::MAX_PACKAGE) {
                throw new \DomainException('安装包不能超过 50 MB');
            }
            $digest = (string)($info['digest'] ?? '');
            if ($digest !== '' && hash('sha256', $body) !== $digest) {
                throw new \DomainException('更新包 SHA256 校验失败');
            }
            if (file_put_contents($zip, $body, LOCK_EX) === false) {
                throw new \DomainException('更新包保存失败');
            }
            $package = self::inspectPackage($zip);
            if ($package['version'] !== $info['version']) {
                throw new \DomainException('安装包版本与 GitHub 最新版本不一致');
            }
            $result = self::installPackageLocked($zip, $package, $root, $runtime);
            @unlink($runtime . 'check-cache.json');
            return $result;
        } finally {
            @unlink($zip);
            self::unlock($lock);
        }
    }

    public static function installUploadedPackage($zipPath, $originalName = '')
    {
        $name = basename(str_replace('\\', '/', (string)$originalName));
        if (!preg_match('/\.zip$/iD', $name)) {
            throw new \DomainException('请选择 .zip 安装包');
        }
        if (!is_string($zipPath) || !is_file($zipPath)) {
            throw new \DomainException('未接收到安装包');
        }
        $size = @filesize($zipPath);
        if ($size === false || $size < 1) {
            throw new \DomainException('安装包为空');
        }
        if ($size > self::MAX_PACKAGE) {
            throw new \DomainException('安装包不能超过 50 MB');
        }
        $root = self::root();
        $runtime = self::runtime($root);
        $lock = self::lock($runtime);
        try {
            self::cleanupTemporary($runtime, self::TEMP_MAX_AGE);
            $package = self::inspectPackage($zipPath);
            $result = self::installPackageLocked($zipPath, $package, $root, $runtime);
            @unlink($runtime . 'check-cache.json');
            return $result;
        } finally {
            self::unlock($lock);
        }
    }

    private static function fetchLatest()
    {
        $repo = self::repo();
        $release = self::githubJson(
            'https://api.github.com/repos/' . $repo . '/releases/latest',
            true
        );
        if (is_array($release) && is_string($release['tag_name'] ?? null)) {
            $tag = (string)$release['tag_name'];
            $version = self::normalizeVersion($tag);
            if ($version !== null) {
                $package = 'landcloud-' . $version . '.zip';
                $asset = null;
                foreach ((array)($release['assets'] ?? []) as $candidate) {
                    if (is_array($candidate)
                        && (string)($candidate['name'] ?? '') === $package
                        && is_string($candidate['browser_download_url'] ?? null)) {
                        $asset = $candidate;
                        break;
                    }
                }
                $download = $asset !== null
                    ? self::releaseAssetUrl($asset, $repo, $tag, $package)
                    : self::rawPackageUrl($repo, $tag, $package);
                $digest = (string)($asset['digest'] ?? '');
                if (!preg_match('/^sha256:[a-f0-9]{64}$/D', $digest)) {
                    $digest = '';
                }
                return [
                    'repo' => $repo,
                    'current' => self::currentVersion(),
                    'version' => $version,
                    'upgrade' => version_compare($version, self::currentVersion(), '>'),
                    'source' => $asset !== null ? 'release' : 'tag',
                    'tag' => $tag,
                    'name' => $package,
                    'digest' => $digest === '' ? '' : substr($digest, 7),
                    'download_url' => $download,
                    'published_at' => (string)($release['published_at'] ?? ''),
                ];
            }
        }

        $tags = self::githubJson(
            'https://api.github.com/repos/' . $repo . '/tags?per_page=100',
            false
        );
        if (!is_array($tags)) {
            throw new \DomainException('GitHub 标签清单无效');
        }
        $latest = null;
        $latestVersion = null;
        foreach ($tags as $candidate) {
            if (!is_array($candidate) || !is_string($candidate['name'] ?? null)) {
                continue;
            }
            $version = self::normalizeVersion((string)$candidate['name']);
            if ($version === null) {
                continue;
            }
            if ($latestVersion === null || version_compare($version, $latestVersion, '>')) {
                $latest = (string)$candidate['name'];
                $latestVersion = $version;
            }
        }
        if ($latest === null || $latestVersion === null) {
            throw new \DomainException('GitHub 仓库没有可用的版本标签');
        }
        $package = 'landcloud-' . $latestVersion . '.zip';
        return [
            'repo' => $repo,
            'current' => self::currentVersion(),
            'version' => $latestVersion,
            'upgrade' => version_compare($latestVersion, self::currentVersion(), '>'),
            'source' => 'tag',
            'tag' => $latest,
            'name' => $package,
            'digest' => '',
            'download_url' => self::rawPackageUrl($repo, $latest, $package),
            'published_at' => '',
        ];
    }

    private static function normalizeVersion($tag)
    {
        $version = ltrim((string)$tag, 'vV');
        return preg_match('/^[0-9]+\.[0-9]+\.[0-9]+(?:[-+][A-Za-z0-9.-]+)?$/D', $version)
            ? $version
            : null;
    }

    private static function releaseAssetUrl($asset, $repo, $tag, $package)
    {
        $url = (string)($asset['browser_download_url'] ?? '');
        $prefix = 'https://github.com/' . $repo . '/releases/download/';
        if (strpos($url, $prefix) !== 0 || substr($url, -strlen('/' . $package)) !== '/' . $package) {
            throw new \DomainException('GitHub Release 下载地址无效');
        }
        return $url;
    }

    private static function rawPackageUrl($repo, $tag, $package)
    {
        return 'https://raw.githubusercontent.com/' . $repo . '/'
            . rawurlencode((string)$tag) . '/release/' . rawurlencode((string)$package);
    }

    private static function githubJson($url, $allowNotFound)
    {
        if (!preg_match(
            '#^https://api\.github\.com/repos/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+(?:/releases/latest|/tags\?per_page=100)$#D',
            $url
        )) {
            throw new \DomainException('GitHub 更新地址无效');
        }
        $ch = curl_init($url);
        $headers = [
            'Accept: application/vnd.github+json',
            'User-Agent: KT-IDCsmart-Updater/1.0',
        ];
        $token = getenv('LANDCLOUD_UPDATE_GITHUB_TOKEN');
        if (is_string($token) && $token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        try {
            curl_setopt_array($ch, [
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT => 30,
            ]);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($allowNotFound && $code === 404) {
                return null;
            }
            if (!is_string($body)) {
                $error = (int)curl_errno($ch);
                if ($error === CURLE_OPERATION_TIMEDOUT) {
                    throw new \DomainException('连接 GitHub 超时，请稍后重试');
                }
                if (in_array($error, [CURLE_COULDNT_CONNECT, CURLE_COULDNT_RESOLVE_HOST, CURLE_SSL_CONNECT_ERROR], true)) {
                    throw new \DomainException('服务器暂时无法连接 GitHub，请检查网络或 DNS');
                }
                throw new \DomainException('GitHub 更新查询失败');
            }
            if ($code !== 200) {
                if ($code === 403) {
                    throw new \DomainException('GitHub 接口请求受限，请稍后再试或配置服务器环境变量 LANDCLOUD_UPDATE_GITHUB_TOKEN');
                }
                throw new \DomainException('GitHub 更新查询失败（HTTP ' . $code . '）');
            }
            if (strlen($body) > 1048576) {
                throw new \DomainException('GitHub 更新清单过大');
            }
            $json = json_decode($body, true);
            if (!is_array($json)) {
                throw new \DomainException('GitHub 更新清单格式无效');
            }
            return $json;
        } finally {
            curl_close($ch);
        }
    }

    private static function download($url)
    {
        $parts = parse_url((string)$url);
        $host = strtolower((string)($parts['host'] ?? ''));
        if (($parts['scheme'] ?? '') !== 'https'
            || !in_array($host, ['github.com', 'raw.githubusercontent.com'], true)) {
            throw new \DomainException('GitHub 安装包下载地址无效');
        }
        $ch = curl_init((string)$url);
        try {
            curl_setopt_array($ch, [
                CURLOPT_HTTPHEADER => ['Accept: application/octet-stream', 'User-Agent: KT-IDCsmart-Updater/1.0'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_MAXFILESIZE => self::MAX_PACKAGE,
            ]);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $effective = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
            $effectiveHost = strtolower((string)(parse_url($effective, PHP_URL_HOST) ?: ''));
            if (!in_array($effectiveHost, [
                'github.com',
                'raw.githubusercontent.com',
                'objects.githubusercontent.com',
                'release-assets.githubusercontent.com',
            ], true)) {
                throw new \DomainException('GitHub 安装包重定向地址无效');
            }
            if (!is_string($body)) {
                if ((int)curl_errno($ch) === CURLE_OPERATION_TIMEDOUT) {
                    throw new \DomainException('下载 GitHub 安装包超时，请稍后重试');
                }
                throw new \DomainException('GitHub 安装包下载失败');
            }
            if ($code !== 200) {
                throw new \DomainException('GitHub 安装包下载失败（HTTP ' . $code . '）');
            }
            if (strlen($body) > self::MAX_PACKAGE) {
                throw new \DomainException('安装包不能超过 50 MB');
            }
            return $body;
        } finally {
            curl_close($ch);
        }
    }

    private static function readCache($path)
    {
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    }

    private static function writeCache($path, $data)
    {
        $tmp = $path . '.tmp';
        $json = json_encode($data, JSON_UNESCAPED_SLASHES);
        if (!is_string($json) || file_put_contents($tmp, $json, LOCK_EX) === false) {
            return;
        }
        @rename($tmp, $path);
    }

    private static function root()
    {
        return defined('IDCSMART_ROOT')
            ? rtrim((string)IDCSMART_ROOT, '/\\') . DIRECTORY_SEPARATOR
            : dirname(__DIR__, 5) . DIRECTORY_SEPARATOR;
    }

    private static function runtime($root)
    {
        $runtime = $root . 'runtime' . DIRECTORY_SEPARATOR . 'landcloud-update' . DIRECTORY_SEPARATOR;
        if (!is_dir($runtime) && !mkdir($runtime, 0750, true)) {
            throw new \DomainException('无法创建更新暂存目录');
        }
        return $runtime;
    }

    private static function lock($runtime)
    {
        $lock = fopen($runtime . self::LOCK_NAME, 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new \DomainException('已有升级任务正在执行，请稍后再试');
        }
        return $lock;
    }

    private static function unlock($lock)
    {
        if (is_resource($lock)) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function installPackageLocked($zipPath, $package, $root, $runtime)
    {
        $stage = $runtime . 'stage-' . $package['version'] . '-' . bin2hex(random_bytes(4));
        // A suffix keeps two successful installs in the same second from
        // sharing a backup directory (important for repeated ZIP installs).
        $backup = $runtime . 'backup-' . date('YmdHis') . '-' . bin2hex(random_bytes(3));
        $backupReady = false;
        try {
            if (!mkdir($stage, 0750, true)) {
                throw new \DomainException('无法创建升级暂存目录');
            }
            self::extractPackage($zipPath, $stage);
            self::validateStagedPackage($stage, $package['version']);
            if (!mkdir($backup, 0750, true)) {
                throw new \DomainException('无法创建升级备份');
            }
            foreach (self::MODULE_PATHS as $relative) {
                $from = $root . str_replace('/', DIRECTORY_SEPARATOR, $relative);
                $to = $backup . DIRECTORY_SEPARATOR . basename($relative);
                if (!is_dir($from)) {
                    throw new \DomainException('当前模块目录不完整，请先重新安装模块');
                }
                self::copyTree($from, $to);
            }
            $backupReady = true;
            foreach (self::MODULE_PATHS as $relative) {
                $new = $stage . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
                $live = $root . str_replace('/', DIRECTORY_SEPARATOR, $relative);
                if (!is_dir($new)) {
                    throw new \DomainException('安装包缺少必要目录');
                }
                if (is_dir($live)) {
                    self::removeTree($live);
                }
                self::copyTree($new, $live);
            }
            self::registerInstalledVersion($root, $package['version']);
            self::invalidateCaches($root);
            self::pruneBackups($runtime, self::BACKUP_KEEP);
            return [
                'version' => $package['version'],
                'previous' => $package['current'],
                'same_version' => $package['version'] === $package['current'],
                'backup' => str_replace($root, '', $backup),
                'backup_retention' => self::BACKUP_KEEP,
            ];
        } catch (\Throwable $e) {
            if ($backupReady) {
                foreach (self::MODULE_PATHS as $relative) {
                    $live = $root . str_replace('/', DIRECTORY_SEPARATOR, $relative);
                    $saved = $backup . DIRECTORY_SEPARATOR . basename($relative);
                    if (is_dir($live)) {
                        self::removeTree($live);
                    }
                    if (is_dir($saved)) {
                        self::copyTree($saved, $live);
                    }
                }
                self::invalidateCaches($root);
            }
            throw $e;
        } finally {
            self::removeTree($stage);
        }
    }

    /**
     * Load the newly installed class explicitly. The old updater is already
     * loaded in this PHP request and therefore cannot pick up its replacement
     * automatically. An explicit require lets v0.8.5 (or another old updater)
     * register the new version during the same upgrade request.
     */
    private static function registerInstalledVersion($root, $version)
    {
        $file = $root . 'public' . DIRECTORY_SEPARATOR . 'plugins'
            . DIRECTORY_SEPARATOR . 'server' . DIRECTORY_SEPARATOR . 'landcloud'
            . DIRECTORY_SEPARATOR . 'logic' . DIRECTORY_SEPARATOR . 'PluginVersionSync.php';
        if (!is_file($file)) {
            throw new \DomainException('安装包缺少插件版本同步组件');
        }
        $class = '\\server\\landcloud\\logic\\PluginVersionSync';
        if (!class_exists($class, false)) {
            require_once $file;
        }
        if (!class_exists($class, false) || !method_exists($class, 'synchronize')) {
            throw new \DomainException('插件版本同步组件加载失败');
        }
        try {
            call_user_func([$class, 'synchronize'], $version, $root);
        } catch (\Throwable $e) {
            throw new \DomainException('模块升级登记未完成，当前模块已回滚', 0, $e);
        }
    }

    private static function inspectPackage($zipPath)
    {
        if (!class_exists('\ZipArchive')) {
            throw new \DomainException('服务器 PHP 缺少 ZipArchive 扩展，无法校验安装包');
        }
        $za = new \ZipArchive();
        $flags = defined('ZipArchive::CHECKCONS') ? \ZipArchive::CHECKCONS : 0;
        if ($za->open($zipPath, $flags) !== true) {
            throw new \DomainException('安装包不是有效 ZIP');
        }
        $seen = [];
        $total = 0;
        $serverCode = null;
        $managerCode = null;
        try {
            if ($za->numFiles < 1 || $za->numFiles > self::MAX_ENTRIES) {
                throw new \DomainException('安装包文件数量异常');
            }
            for ($i = 0; $i < $za->numFiles; $i++) {
                $name = $za->getNameIndex($i);
                self::assertPackagePath($name);
                if (substr($name, -1) === '/') {
                    continue;
                }
                if (isset($seen[$name])) {
                    throw new \DomainException('安装包包含重复文件');
                }
                $seen[$name] = true;
                self::assertRegularZipEntry($za, $i);
                $stat = $za->statIndex($i);
                if (!is_array($stat) || !isset($stat['size']) || $stat['size'] < 0) {
                    throw new \DomainException('安装包文件信息无效');
                }
                $total += (int)$stat['size'];
                if ($stat['size'] > self::MAX_EXTRACTED || $total > self::MAX_EXTRACTED) {
                    throw new \DomainException('安装包解压后体积超过限制');
                }
                if ($name === 'public/plugins/server/landcloud/logic/Version.php') {
                    $serverCode = $za->getFromIndex($i);
                }
                if ($name === 'public/plugins/addon/landcloud_manager/LandcloudManager.php') {
                    $managerCode = $za->getFromIndex($i);
                }
            }
            foreach ([
                'public/plugins/server/landcloud/Landcloud.php',
                'public/plugins/server/landcloud/route.php',
                'public/plugins/server/landcloud/logic/Version.php',
                'public/plugins/addon/landcloud_manager/LandcloudManager.php',
                'public/plugins/addon/landcloud_manager/template/admin/index.html',
            ] as $required) {
                if (!isset($seen[$required])) {
                    throw new \DomainException('安装包结构不完整，缺少 ' . $required);
                }
            }
            $serverVersion = self::serverPackageVersion($serverCode);
            $managerVersion = self::managerPackageVersion($managerCode);
            if ($serverVersion !== $managerVersion) {
                throw new \DomainException('两个模块目录的版本号不一致');
            }
            $current = self::currentVersion();
            if (version_compare($serverVersion, $current, '<')) {
                throw new \DomainException('安装包版本低于当前版本，不能降级');
            }
            return ['version' => $serverVersion, 'current' => $current];
        } finally {
            $za->close();
        }
    }

    private static function assertPackagePath($name)
    {
        if (!is_string($name) || $name === '' || strlen($name) > 240
            || strpos($name, '\\') !== false || $name[0] === '/'
            || preg_match('/[\x00-\x1f\x7f]/', $name)) {
            throw new \DomainException('安装包包含非法路径');
        }
        $aliases = false;
        foreach (self::PACKAGE_PREFIXES as $prefix) {
            if (strpos($name, $prefix) === 0) {
                $aliases = true;
                break;
            }
        }
        if (!$aliases) {
            throw new \DomainException('安装包只能包含两个 KT 模块目录');
        }
        $segments = explode('/', rtrim($name, '/'));
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || $segment[0] === '.') {
                throw new \DomainException('安装包包含非法路径');
            }
        }
        if (preg_match('#(?:^|/)(?:\.git|runtime|__MACOSX)(?:/|$)#i', $name)) {
            throw new \DomainException('安装包包含非法文件');
        }
    }

    private static function assertRegularZipEntry($za, $index)
    {
        $opsys = 0;
        $attributes = 0;
        if (!$za->getExternalAttributesIndex($index, $opsys, $attributes)) {
            return;
        }
        $unix = defined('ZipArchive::OPSYS_UNIX') ? \ZipArchive::OPSYS_UNIX : 3;
        $mode = ($attributes >> 16) & 0170000;
        if ($opsys === $unix && $mode === 0120000) {
            throw new \DomainException('安装包不能包含符号链接');
        }
    }

    private static function serverPackageVersion($code)
    {
        if (!is_string($code)
            || !preg_match('/CURRENT\s*=\s*[\'"]([0-9]+\.[0-9]+\.[0-9]+(?:[-+][A-Za-z0-9.-]+)?)[\'"]/', $code, $match)) {
            throw new \DomainException('无法读取安装包服务端版本');
        }
        return $match[1];
    }

    private static function managerPackageVersion($code)
    {
        if (!is_string($code)
            || !preg_match('/[\'"]version[\'"]\s*=>\s*[\'"]([0-9]+\.[0-9]+\.[0-9]+(?:[-+][A-Za-z0-9.-]+)?)[\'"]/', $code, $match)) {
            throw new \DomainException('无法读取安装包后台版本');
        }
        return $match[1];
    }

    private static function extractPackage($zipPath, $stage)
    {
        $za = new \ZipArchive();
        $flags = defined('ZipArchive::CHECKCONS') ? \ZipArchive::CHECKCONS : 0;
        if ($za->open($zipPath, $flags) !== true) {
            throw new \DomainException('安装包不是有效 ZIP');
        }
        try {
            $root = realpath($stage);
            if ($root === false) {
                throw new \DomainException('无法准备安装目录');
            }
            for ($i = 0; $i < $za->numFiles; $i++) {
                $name = $za->getNameIndex($i);
                self::assertPackagePath($name);
                if (substr($name, -1) === '/') {
                    continue;
                }
                self::assertRegularZipEntry($za, $i);
                $target = $stage . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $name);
                $parent = dirname($target);
                if (!is_dir($parent) && !mkdir($parent, 0750, true)) {
                    throw new \DomainException('无法准备安装目录');
                }
                $realParent = realpath($parent);
                if ($realParent === false || strpos($realParent, $root . DIRECTORY_SEPARATOR) !== 0) {
                    throw new \DomainException('安装包路径越界');
                }
                $data = $za->getFromIndex($i);
                if ($data === false || file_put_contents($target, $data, LOCK_EX) === false) {
                    throw new \DomainException('安装包解压失败');
                }
            }
        } finally {
            $za->close();
        }
    }

    private static function validateStagedPackage($stage, $expectedVersion)
    {
        foreach (self::MODULE_PATHS as $relative) {
            if (!is_dir($stage . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative))) {
                throw new \DomainException('安装包缺少必要目录');
            }
        }
        $server = $stage . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'plugins'
            . DIRECTORY_SEPARATOR . 'server' . DIRECTORY_SEPARATOR . 'landcloud'
            . DIRECTORY_SEPARATOR . 'logic' . DIRECTORY_SEPARATOR . 'Version.php';
        $manager = $stage . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'plugins'
            . DIRECTORY_SEPARATOR . 'addon' . DIRECTORY_SEPARATOR . 'landcloud_manager'
            . DIRECTORY_SEPARATOR . 'LandcloudManager.php';
        if (self::serverPackageVersion((string)@file_get_contents($server)) !== $expectedVersion
            || self::managerPackageVersion((string)@file_get_contents($manager)) !== $expectedVersion) {
            throw new \DomainException('安装包版本校验失败');
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($stage, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $item) {
            if ($item->isLink()) {
                throw new \DomainException('安装包不能包含符号链接');
            }
            if (!$item->isFile() || strtolower($item->getExtension()) !== 'php') {
                continue;
            }
            $code = file_get_contents($item->getPathname());
            try {
                token_get_all($code, TOKEN_PARSE);
            } catch (\Throwable $e) {
                throw new \DomainException('PHP 文件语法检查失败：' . $item->getFilename());
            }
        }
    }

    private static function invalidateCaches($root)
    {
        $temp = $root . 'runtime' . DIRECTORY_SEPARATOR . 'temp';
        if (is_dir($temp)) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($temp, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $item) {
                if ($item->isFile() && strtolower($item->getExtension()) === 'php') {
                    @unlink($item->getPathname());
                }
            }
        }
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }

    private static function pruneBackups($runtime, $keep = self::BACKUP_KEEP)
    {
        $entries = @scandir($runtime);
        if (!is_array($entries)) {
            return 0;
        }
        $backups = [];
        foreach ($entries as $entry) {
            $name = (string)$entry;
            if (!preg_match('/^backup-(?:[0-9]{14}|[0-9]{14}-[a-f0-9]{6})$/D', $name)) {
                continue;
            }
            $path = $runtime . DIRECTORY_SEPARATOR . $name;
            if (is_link($path) || !is_dir($path) || !self::isCompleteBackup($path)) {
                continue;
            }
            $backups[] = $name;
        }
        rsort($backups, SORT_STRING);
        $remove = array_slice($backups, (int)$keep);
        $removed = 0;
        foreach ($remove as $name) {
            self::removeTree($runtime . DIRECTORY_SEPARATOR . $name);
            $removed++;
        }
        return $removed;
    }

    private static function cleanupTemporary($runtime, $maxAge = self::TEMP_MAX_AGE, $now = null)
    {
        $entries = @scandir($runtime);
        if (!is_array($entries)) {
            return 0;
        }
        $now = $now === null ? time() : (int)$now;
        $cutoff = $now - (int)$maxAge;
        $removed = 0;
        $version = '[0-9]+\.[0-9]+\.[0-9]+(?:[-+][A-Za-z0-9.-]+)?';
        foreach ($entries as $entry) {
            $name = (string)$entry;
            $isStage = preg_match('/^stage-' . $version . '-[a-f0-9]{8}$/D', $name) === 1;
            $isPackage = preg_match('/^package-' . $version . '\.zip$/D', $name) === 1;
            $isBackup = preg_match('/^backup-(?:[0-9]{14}|[0-9]{14}-[a-f0-9]{6})$/D', $name) === 1;
            if (!$isStage && !$isPackage && !$isBackup) {
                continue;
            }
            $path = $runtime . DIRECTORY_SEPARATOR . $name;
            if (is_link($path)
                || (($isStage || $isBackup) && !is_dir($path))
                || ($isPackage && !is_file($path))) {
                continue;
            }
            if ($isBackup && self::isCompleteBackup($path)) {
                continue;
            }
            $mtime = @filemtime($path);
            if ($mtime === false || (int)$mtime >= $cutoff) {
                continue;
            }
            if ($isStage || $isBackup) {
                self::removeTree($path);
            } else {
                @unlink($path);
            }
            $removed++;
        }
        return $removed;
    }

    private static function isCompleteBackup($path)
    {
        foreach (['landcloud', 'landcloud_manager'] as $name) {
            $child = $path . DIRECTORY_SEPARATOR . $name;
            if (is_link($child) || !is_dir($child)) {
                return false;
            }
        }
        return true;
    }

    private static function copyTree($from, $to)
    {
        if (!is_dir($from)) {
            throw new \DomainException('升级源目录不存在');
        }
        if (!is_dir($to) && !mkdir($to, 0750, true)) {
            throw new \DomainException('无法创建升级目录');
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            if ($item->isLink()) {
                throw new \DomainException('模块目录不能包含符号链接');
            }
            $dest = $to . DIRECTORY_SEPARATOR . $iterator->getSubPathName();
            if ($item->isDir()) {
                if (!is_dir($dest) && !mkdir($dest, 0750, true)) {
                    throw new \DomainException('无法创建升级目录');
                }
            } elseif (!copy($item->getPathname(), $dest)) {
                throw new \DomainException('升级文件复制失败');
            }
        }
    }

    private static function removeTree($path)
    {
        if (is_link($path) || !is_dir($path)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            if ($item->isLink()) {
                @unlink($item->getPathname());
            } elseif ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($path);
    }
}
