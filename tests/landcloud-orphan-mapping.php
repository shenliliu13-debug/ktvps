<?php
declare(strict_types=1);

namespace think\facade {
    final class Db
    {
        public static $rows = [];

        public static function name($table)
        {
            return new class($table) {
                private $table;
                private $whereIn = [];

                public function __construct($table)
                {
                    $this->table = $table;
                }

                public function whereIn($field, array $values)
                {
                    $this->whereIn[$field] = array_map('intval', $values);
                    return $this;
                }

                public function column($field)
                {
                    $rows = Db::$rows[$this->table] ?? [];
                    if (isset($this->whereIn['id'])) {
                        $rows = array_values(array_filter($rows, function ($row) {
                            return in_array((int)$row['id'], $this->whereIn['id'], true);
                        }));
                    }
                    return array_map(function ($row) use ($field) {
                        return $row[$field] ?? null;
                    }, $rows);
                }
            };
        }
    }
}

namespace {
    use server\landcloud\logic\NativeProductFactory;

    require __DIR__ . '/../public/plugins/server/landcloud/logic/NativeProductFactory.php';

    function check($condition, $message)
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }

    \think\facade\Db::$rows = [
        'module_landcloud_product' => [
            ['product_id' => 107],
            ['product_id' => 107],
            ['product_id' => 0],
            ['product_id' => 108],
        ],
        'product' => [
            ['id' => 200],
        ],
    ];

    check(
        NativeProductFactory::backfillPresetSystems() === 0,
        'Orphan product mappings must be skipped without blocking module initialization'
    );

    echo "LandCloud orphan mapping tests passed\n";
}
