<?php
namespace server\landcloud\logic;

use think\facade\Db;

class Schema
{
    private static $requiredColumns = [
        'module_landcloud_product' => [
            'id', 'server_id', 'plan_id', 'product_id', 'plan_snapshot', 'currency',
            'upstream_initial_price_cents', 'upstream_renewal_price_cents', 'billing_months',
            'period_days', 'imported_at', 'updated_at',
        ],
        'module_landcloud_purchase' => [
            'host_id', 'order_id', 'item_id', 'product_id', 'client_id', 'server_id',
            'plan_id', 'plan_snapshot', 'currency', 'period_days', 'unit_price',
            'upstream_initial_price_cents', 'create_time',
        ],
        'module_landcloud_operation' => [
            'host_id', 'item_id', 'external_no', 'upstream_order_id', 'upstream_service_id',
            'upstream_task_id', 'state', 'attempts', 'polls', 'next_at', 'lease_token',
            'lease_until', 'last_code', 'error_reference', 'created_at', 'submitted_at',
            'updated_at',
        ],
        'module_landcloud_delivery' => [
            'host_id', 'server_id', 'upstream_service_id', 'ip', 'port', 'username',
            'password_encrypted', 'addresses', 'delivery_note', 'activated_at', 'expires_at',
        ],
        'module_landcloud_renewal' => [
            'id', 'host_id', 'client_id', 'order_id', 'item_id', 'native_renew_id',
            'request_key', 'upstream_service_id', 'upstream_request_id', 'upstream_task_id',
            'payload', 'before_expiry', 'expected_expiry', 'state', 'attempts', 'polls',
            'submitted_at', 'lease_token', 'lease_until', 'next_at', 'last_code',
            'error_reference', 'created_at', 'updated_at',
        ],
        'module_landcloud_control' => [
            'host_id', 'service_id', 'operation', 'request_id', 'task_id', 'state',
            'last_code', 'next_at', 'updated_at',
        ],
        'module_landcloud_upgrade' => [
            'id', 'host_id', 'client_id', 'product_id', 'server_id', 'order_id',
            'native_upgrade_id', 'service_id', 'configoption_id', 'configoption_sub_id',
            'preset_id', 'quote_hash', 'quote_payload', 'pricing_payload', 'from_cores',
            'from_memory_gb', 'to_cores', 'to_memory_gb', 'monthly_delta_cents',
            'period_delta_cents', 'upstream_due_cents', 'remaining_days', 'total_days',
            'renewal_price_after_cents', 'requires_force_stop', 'customer_due',
            'customer_renew_price', 'before_first_payment_amount', 'before_renew_amount',
            'before_base_price', 'before_base_renew_amount', 'request_key',
            'upstream_request_id', 'upstream_task_id', 'state', 'attempts', 'polls',
            'next_at', 'lease_token', 'lease_until', 'last_code', 'error_reference',
            'created_at', 'submitted_at', 'updated_at',
        ],
        'module_landcloud_product_menu' => [
            'product_id', 'menu_id', 'created_at', 'updated_at',
        ],
        'module_landcloud_stock_sync' => [
            'id', 'state', 'last_started_at', 'last_finished_at', 'last_success_at',
            'run_count', 'server_count', 'product_count', 'updated_count', 'failed_count',
            'message', 'created_at', 'updated_at',
        ],
    ];

    private static function prefix()
    {
        $prefix = Db::connect()->getConfig('prefix');
        if (!is_string($prefix) || !preg_match('/^[A-Za-z0-9_]*$/D', $prefix)) {
            throw new \RuntimeException('不支持的数据库表前缀');
        }
        return $prefix;
    }

    public static function install()
    {
        $prefix = self::prefix();
        $statements = ["CREATE TABLE IF NOT EXISTS `{$prefix}module_landcloud_product` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `server_id` INT UNSIGNED NOT NULL,
            `plan_id` VARCHAR(80) NOT NULL,
            `product_id` INT UNSIGNED NOT NULL,
            `plan_snapshot` MEDIUMTEXT NOT NULL,
            `currency` CHAR(3) NOT NULL,
            `upstream_initial_price_cents` BIGINT UNSIGNED NOT NULL,
            `upstream_renewal_price_cents` BIGINT UNSIGNED NOT NULL,
            `billing_months` INT UNSIGNED NOT NULL DEFAULT 0,
            `period_days` INT UNSIGNED NOT NULL DEFAULT 0,
            `imported_at` INT UNSIGNED NOT NULL,
            `updated_at` INT UNSIGNED NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `server_plan` (`server_id`,`plan_id`),
            UNIQUE KEY `product_id` (`product_id`),
            KEY `server_id` (`server_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `{$prefix}module_landcloud_purchase` (
                `host_id` INT UNSIGNED NOT NULL,
                `order_id` INT UNSIGNED NOT NULL,
                `item_id` INT UNSIGNED NOT NULL DEFAULT 0,
                `product_id` INT UNSIGNED NOT NULL,
                `client_id` INT UNSIGNED NOT NULL,
                `server_id` INT UNSIGNED NOT NULL,
                `plan_id` VARCHAR(80) NOT NULL,
                `plan_snapshot` MEDIUMTEXT NOT NULL,
                `currency` CHAR(3) NOT NULL,
                `period_days` INT UNSIGNED NOT NULL,
                `unit_price` DECIMAL(12,2) NOT NULL,
                `upstream_initial_price_cents` BIGINT UNSIGNED NOT NULL,
                `create_time` INT UNSIGNED NOT NULL,
                PRIMARY KEY (`host_id`),
                KEY `order_id` (`order_id`),
                KEY `client_id` (`client_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `{$prefix}module_landcloud_operation` (
                `host_id` INT UNSIGNED NOT NULL,
                `item_id` INT UNSIGNED NOT NULL,
                `external_no` VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `upstream_order_id` VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
                `upstream_service_id` VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
                `upstream_task_id` VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
                `state` VARCHAR(24) NOT NULL,
                `attempts` INT UNSIGNED NOT NULL DEFAULT 0,
                `polls` INT UNSIGNED NOT NULL DEFAULT 0,
                `next_at` INT UNSIGNED NOT NULL,
                `lease_token` CHAR(32) NOT NULL DEFAULT '',
                `lease_until` INT UNSIGNED NOT NULL DEFAULT 0,
                `last_code` VARCHAR(48) NOT NULL DEFAULT '',
                `error_reference` VARCHAR(120) NOT NULL DEFAULT '',
                `created_at` INT UNSIGNED NOT NULL,
                `submitted_at` INT UNSIGNED NOT NULL DEFAULT 0,
                `updated_at` INT UNSIGNED NOT NULL,
                PRIMARY KEY (`host_id`),
                UNIQUE KEY `item_id` (`item_id`),
                UNIQUE KEY `external_no` (`external_no`),
                KEY `due_state` (`state`,`next_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `{$prefix}module_landcloud_delivery` (
                `host_id` INT UNSIGNED NOT NULL,
                `server_id` INT UNSIGNED NOT NULL,
                `upstream_service_id` VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `ip` VARCHAR(45) NOT NULL,
                `port` INT UNSIGNED NOT NULL,
                `username` VARCHAR(255) NOT NULL,
                `password_encrypted` TEXT NOT NULL,
                `addresses` TEXT NOT NULL,
                `delivery_note` TEXT NOT NULL,
                `activated_at` INT UNSIGNED NOT NULL,
                `expires_at` INT UNSIGNED NOT NULL,
                PRIMARY KEY (`host_id`),
                UNIQUE KEY `upstream_service_id` (`upstream_service_id`),
                KEY `server_id` (`server_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `{$prefix}module_landcloud_renewal` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `host_id` INT UNSIGNED NOT NULL,
                `client_id` INT UNSIGNED NOT NULL,
                `order_id` INT UNSIGNED NOT NULL,
                `item_id` INT UNSIGNED NOT NULL,
                `native_renew_id` INT UNSIGNED NOT NULL DEFAULT 0,
                `request_key` VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `upstream_service_id` VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `upstream_request_id` VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
                `upstream_task_id` VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
                `payload` TEXT NOT NULL,
                `before_expiry` INT UNSIGNED NOT NULL,
                `expected_expiry` INT UNSIGNED NOT NULL DEFAULT 0,
                `state` VARCHAR(24) NOT NULL DEFAULT 'awaiting_native',
                `attempts` INT UNSIGNED NOT NULL DEFAULT 0,
                `polls` INT UNSIGNED NOT NULL DEFAULT 0,
                `submitted_at` INT UNSIGNED NOT NULL DEFAULT 0,
                `lease_token` CHAR(32) NOT NULL DEFAULT '',
                `lease_until` INT UNSIGNED NOT NULL DEFAULT 0,
                `next_at` INT UNSIGNED NOT NULL DEFAULT 0,
                `last_code` VARCHAR(48) NOT NULL DEFAULT '',
                `error_reference` VARCHAR(120) NOT NULL DEFAULT '',
                `created_at` INT UNSIGNED NOT NULL,
                `updated_at` INT UNSIGNED NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `item_id` (`item_id`),
                UNIQUE KEY `request_key` (`request_key`),
                KEY `order_id` (`order_id`),
                KEY `host_state` (`host_id`,`state`),
                KEY `due_state` (`state`,`next_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `{$prefix}module_landcloud_control` (
                `host_id` INT UNSIGNED NOT NULL,
                `service_id` VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `operation` VARCHAR(32) NOT NULL,
                `request_id` VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
                `task_id` VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
                `state` VARCHAR(24) NOT NULL,
                `last_code` VARCHAR(48) NOT NULL DEFAULT '',
                `next_at` INT UNSIGNED NOT NULL DEFAULT 0,
                `updated_at` INT UNSIGNED NOT NULL,
                PRIMARY KEY (`host_id`),
                KEY `service_id` (`service_id`),
                KEY `due_state` (`state`,`next_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `{$prefix}module_landcloud_upgrade` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `host_id` INT UNSIGNED NOT NULL,
                `client_id` INT UNSIGNED NOT NULL,
                `product_id` INT UNSIGNED NOT NULL,
                `server_id` INT UNSIGNED NOT NULL,
                `order_id` INT UNSIGNED NOT NULL,
                `native_upgrade_id` INT UNSIGNED NOT NULL,
                `service_id` VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `configoption_id` INT UNSIGNED NOT NULL,
                `configoption_sub_id` INT UNSIGNED NOT NULL,
                `preset_id` VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `quote_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `quote_payload` TEXT NOT NULL,
                `pricing_payload` TEXT NOT NULL,
                `from_cores` INT UNSIGNED NOT NULL,
                `from_memory_gb` INT UNSIGNED NOT NULL,
                `to_cores` INT UNSIGNED NOT NULL,
                `to_memory_gb` INT UNSIGNED NOT NULL,
                `monthly_delta_cents` BIGINT UNSIGNED NOT NULL,
                `period_delta_cents` BIGINT UNSIGNED NOT NULL,
                `upstream_due_cents` BIGINT UNSIGNED NOT NULL,
                `remaining_days` INT UNSIGNED NOT NULL,
                `total_days` INT UNSIGNED NOT NULL,
                `renewal_price_after_cents` BIGINT UNSIGNED NOT NULL,
                `requires_force_stop` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
                `customer_due` DECIMAL(12,2) NOT NULL,
                `customer_renew_price` DECIMAL(12,4) NOT NULL,
                `before_first_payment_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                `before_renew_amount` DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
                `before_base_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                `before_base_renew_amount` DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
                `request_key` VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `upstream_request_id` VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
                `upstream_task_id` VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
                `state` VARCHAR(24) NOT NULL,
                `attempts` INT UNSIGNED NOT NULL DEFAULT 0,
                `polls` INT UNSIGNED NOT NULL DEFAULT 0,
                `next_at` INT UNSIGNED NOT NULL DEFAULT 0,
                `lease_token` CHAR(32) NOT NULL DEFAULT '',
                `lease_until` INT UNSIGNED NOT NULL DEFAULT 0,
                `last_code` VARCHAR(48) NOT NULL DEFAULT '',
                `error_reference` VARCHAR(120) NOT NULL DEFAULT '',
                `created_at` INT UNSIGNED NOT NULL,
                `submitted_at` INT UNSIGNED NOT NULL DEFAULT 0,
                `updated_at` INT UNSIGNED NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `order_id` (`order_id`),
                UNIQUE KEY `request_key` (`request_key`),
                KEY `host_state` (`host_id`,`state`),
                KEY `due_state` (`state`,`next_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            self::productMenuSql(),
            self::stockSyncSql()];
        foreach ($statements as $sql) {
            Db::execute($sql);
        }
        NativeProductFactory::backfillPresetSystems();
        NativeProductFactory::backfillComputePresetOptions();
        NativeMenuBinding::repair();
    }

    /**
     * Verify the complete module-owned schema after migration.
     *
     * Plugin versions may only be registered after this check succeeds. The
     * prefix is validated above and all table names come from this class, so
     * they cannot be influenced by request input.
     */
    public static function assertReady()
    {
        $prefix = self::prefix();
        foreach (self::$requiredColumns as $table => $expectedColumns) {
            $rows = Db::query('SHOW COLUMNS FROM `' . $prefix . $table . '`');
            if (!is_array($rows)) {
                throw new \RuntimeException('模块数据结构校验失败');
            }
            $actualColumns = [];
            foreach ($rows as $row) {
                if (is_object($row) && method_exists($row, 'toArray')) {
                    $row = $row->toArray();
                }
                if (is_array($row) && isset($row['Field'])) {
                    $actualColumns[(string)$row['Field']] = true;
                }
            }
            foreach ($expectedColumns as $column) {
                if (!isset($actualColumns[$column])) {
                    throw new \RuntimeException('模块数据结构不完整：' . $table . '.' . $column);
                }
            }
        }
    }

    public static function installStockSyncTable()
    {
        Db::execute(self::stockSyncSql());
    }

    public static function installProductMenuTable()
    {
        Db::execute(self::productMenuSql());
    }

    private static function productMenuSql()
    {
        $prefix = self::prefix();
        return "CREATE TABLE IF NOT EXISTS `{$prefix}module_landcloud_product_menu` (
            `product_id` INT UNSIGNED NOT NULL,
            `menu_id` INT UNSIGNED NOT NULL,
            `created_at` INT UNSIGNED NOT NULL,
            `updated_at` INT UNSIGNED NOT NULL,
            PRIMARY KEY (`product_id`),
            KEY `menu_id` (`menu_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    }

    private static function stockSyncSql()
    {
        $prefix = self::prefix();
        return "CREATE TABLE IF NOT EXISTS `{$prefix}module_landcloud_stock_sync` (
            `id` TINYINT UNSIGNED NOT NULL,
            `state` VARCHAR(24) NOT NULL DEFAULT 'never',
            `last_started_at` INT UNSIGNED NOT NULL DEFAULT 0,
            `last_finished_at` INT UNSIGNED NOT NULL DEFAULT 0,
            `last_success_at` INT UNSIGNED NOT NULL DEFAULT 0,
            `run_count` INT UNSIGNED NOT NULL DEFAULT 0,
            `server_count` INT UNSIGNED NOT NULL DEFAULT 0,
            `product_count` INT UNSIGNED NOT NULL DEFAULT 0,
            `updated_count` INT UNSIGNED NOT NULL DEFAULT 0,
            `failed_count` INT UNSIGNED NOT NULL DEFAULT 0,
            `message` VARCHAR(500) NOT NULL DEFAULT '',
            `created_at` INT UNSIGNED NOT NULL DEFAULT 0,
            `updated_at` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    }
}
