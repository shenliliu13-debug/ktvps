<?php
namespace server\landcloud\logic;

use think\facade\Db;

class StockSyncPresenter
{
    public static function status()
    {
        try {
            $table = self::tableName();
            $exists = (bool)Db::query(
                'SELECT 1 FROM information_schema.tables '
                . 'WHERE table_schema=DATABASE() AND table_name=?',
                [$table]
            );
            if (!$exists) {
                return self::payload(null, false);
            }
            return self::payload(StockSync::statusRow(), true);
        } catch (\Throwable $e) {
            return self::payload(null, false);
        }
    }

    public static function payload($row, $initialized, $now = null)
    {
        $now = $now === null ? time() : (int)$now;
        $state = is_array($row) ? (string)($row['state'] ?? 'never') : 'never';
        $lastStarted = (int)($row['last_started_at'] ?? 0);
        $lastFinished = (int)($row['last_finished_at'] ?? 0);
        $lastSuccess = (int)($row['last_success_at'] ?? 0);
        $stale = $state === 'running'
            && StockSyncRules::runningIsStale($lastStarted, $now);
        $overdue = $state !== 'running' && $lastFinished > 0
            && $now - $lastFinished > StockSyncRules::INTERVAL_SECONDS * 3;
        $labels = [
            'never' => '尚未同步',
            'running' => '正在同步',
            'success' => '正常',
            'partial' => '异常·部分完成',
            'failed' => '异常',
        ];
        $finalState = $stale ? 'stale' : ($overdue ? 'overdue' : $state);
        $stateLabel = $stale
            ? '异常·任务中断'
            : ($overdue ? '异常·同步超期' : ($labels[$state] ?? '状态未知'));
        $message = (string)($row['message'] ?? '');
        if (!$initialized) {
            $message = '尚未初始化库存同步状态；可点击“立即同步库存”完成首次同步。';
        } elseif ($message === '') {
            $message = $state === 'never'
                ? '尚未同步；请确认 IDCsmart 原生 think cron 正常执行，或手动同步库存。'
                : '最近一次库存同步没有返回说明';
        }
        if ($overdue) {
            $message = '距离上次库存同步已超过 45 分钟，请检查 IDCsmart 原生 think cron。' . $message;
        }

        $root = rtrim(str_replace('\\', '/', (string)(defined('IDCSMART_ROOT') ? IDCSMART_ROOT : '')), '/');
        $command = $root !== ''
            ? 'php ' . $root . '/think cron'
            : 'php /网站根目录/think cron';
        return [
            'initialized' => (bool)$initialized,
            'state' => $finalState,
            'state_label' => $stateLabel,
            'healthy' => $state === 'success' && !$stale && !$overdue,
            'last_started_at' => $lastStarted,
            'last_finished_at' => $lastFinished,
            'last_success_at' => $lastSuccess,
            'run_count' => (int)($row['run_count'] ?? 0),
            'server_count' => (int)($row['server_count'] ?? 0),
            'scanned_product_count' => (int)($row['product_count'] ?? 0),
            'updated_count' => (int)($row['updated_count'] ?? 0),
            'failed_count' => (int)($row['failed_count'] ?? 0),
            'message' => $message,
            'schedule_label' => '跟随 IDCsmart 原生 think cron，模块每 15 分钟最多同步一次',
            'interval_seconds' => StockSyncRules::INTERVAL_SECONDS,
            'next_schedule_at' => $lastFinished > 0
                ? $lastFinished + StockSyncRules::INTERVAL_SECONDS
                : 0,
            'command' => $command,
        ];
    }

    private static function tableName()
    {
        $prefix = Db::connect()->getConfig('prefix');
        if (!is_string($prefix) || !preg_match('/^[A-Za-z0-9_]*$/D', $prefix)) {
            throw new \RuntimeException('不支持的数据库表前缀');
        }
        return $prefix . 'module_landcloud_stock_sync';
    }
}
