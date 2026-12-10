<?php
namespace server\landcloud\logic;

use app\common\model\ProductModel;
use server\landcloud\lib\PlanNamer;
use server\idcsmart_common\model\IdcsmartCommonProductConfigoptionModel;
use server\idcsmart_common\model\IdcsmartCommonProductConfigoptionSubModel;
use server\idcsmart_common\model\IdcsmartCommonProductModel;
use think\facade\Db;

/** Creates the IDCsmart native product used directly by the KT importer. */
final class NativeProductFactory
{
    public static function commonServerId($required = true)
    {
        $id = (int)Db::name('server')
            ->where('module', 'idcsmart_common')
            ->where('status', 1)
            ->where('upstream_use', 0)
            ->order('id', 'asc')
            ->value('id');
        if ($id < 1 && $required) {
            throw new \DomainException('请先在接口管理中启用通用商品接口');
        }
        return $id;
    }

    public static function create(array $data)
    {
        $productId = 0;
        try {
            $commonServerId = self::commonServerId();
            $name = PlanNamer::validateClientName($data['name'] ?? '');
            $groupId = (int)($data['product_group_id'] ?? 0);
            $salePrice = PlanNamer::salePrice($data['sale_price'] ?? '');
            $cycle = trim((string)($data['cycle'] ?? ''));
            $cycleUnit = (string)($data['cycle_unit'] ?? '');
            $cycleTime = (int)($data['cycle_time'] ?? 0);
            $description = trim((string)($data['description'] ?? ''));
            if ($groupId < 1 || $cycle === '' || !in_array($cycleUnit, ['day', 'month'], true)
                || $cycleTime < 1) {
                throw new \DomainException('原生商品分组或计费周期无效');
            }

            $model = new ProductModel();
            $created = self::success($model->createProduct([
                'name' => $name,
                'product_group_id' => $groupId,
            ]), '创建商品失败');
            $productId = (int)$created['data']['product_id'];
            $now = time();
            Db::name('product')->where('id', $productId)->update([
                'type' => 'server',
                'rel_id' => $commonServerId,
                'description' => $description,
                'hidden' => (int)($data['hidden'] ?? 0),
                'stock_control' => 0,
                'qty' => max(0, (int)($data['available'] ?? 0)),
                'auto_setup' => 0,
                'natural_month_prepaid' => 0,
                'sync_stock' => 0,
                'pay_type' => 'recurring_prepayment',
                'price' => $salePrice,
                'cycle' => $cycle,
                'update_time' => $now,
            ]);

            $common = new IdcsmartCommonProductModel();
            self::success($common->createProduct([
                'product_id' => $productId,
                'server_id' => 0,
                'allow_qty' => 1,
                'auto_support' => 0,
                'order_page_description' => '',
            ]), '创建通用商品配置失败');

            $spec = is_array($data['spec'] ?? null) ? $data['spec'] : [];
            foreach (array_merge(ProductConfig::EDITABLE_FIELDS, ProductConfig::FIXED_FIELDS) as $key) {
                $value = trim((string)($spec[$key] ?? ''));
                if ($value === '') {
                    continue;
                }
                if (preg_match('~[<>]|land\s*cloud|https?:|www\.~i', $value)) {
                    throw new \DomainException('规格含有不适合客户页面的文本');
                }
                self::createSpecOption($productId, $key, $value);
            }

            self::success($common->createCustomCycle([
                'product_id' => $productId,
                'name' => $cycle,
                'cycle_unit' => $cycleUnit,
                'cycle_time' => $cycleTime,
                'amount' => $salePrice,
            ]), '创建商品计费周期失败');
            self::ensureCycleRatio($common, $productId);
            ComputePresetConfig::ensure(
                $productId,
                is_array($data['plan'] ?? null) ? $data['plan'] : [],
                $salePrice
            );
            $common->updateProductMinPrice($productId);
            $model->setPriceCycle($productId, $salePrice, $cycle);

            return $productId;
        } catch (\Throwable $e) {
            if ($productId > 0) {
                // Commerce models may use nested transactions; this is best-effort cleanup only.
                try {
                    Db::name('product')->where('id', $productId)->delete();
                } catch (\Throwable $ignored) {
                }
            }
            throw $e;
        }
    }

    public static function ensurePresetSystem($productId)
    {
        $productId = (int)$productId;
        if ($productId < 1) {
            throw new \InvalidArgumentException('原生商品 ID 无效');
        }
        $option = Db::name('module_idcsmart_common_product_configoption')
            ->where('product_id', $productId)
            ->where('option_name', ProductConfig::FIELDS['os'])
            ->find();
        if (!$option) {
            self::createSpecOption($productId, 'os', PresetSystem::NAME);
            return true;
        }
        $optionId = (int)$option['id'];
        $changed = false;
        if ((string)$option['option_type'] !== 'os') {
            Db::name('module_idcsmart_common_product_configoption')
                ->where('id', $optionId)
                ->update(['option_type' => 'os']);
            $changed = true;
        }
        $subs = Db::name('module_idcsmart_common_product_configoption_sub')
            ->where('product_configoption_id', $optionId)
            ->column('option_name', 'id');
        if (!$subs) {
            self::createSpecValue($optionId, self::systemOptionValue(PresetSystem::NAME));
            return true;
        }
        foreach ($subs as $subId => $value) {
            $normalized = self::systemOptionValue((string)$value);
            if ($normalized !== (string)$value) {
                Db::name('module_idcsmart_common_product_configoption_sub')
                    ->where('id', (int)$subId)
                    ->update(['option_name' => $normalized]);
                $changed = true;
            }
        }
        return $changed;
    }

    public static function backfillPresetSystems()
    {
        $productIds = array_values(array_unique(array_filter(
            array_map('intval', (array)Db::name('module_landcloud_product')->column('product_id')),
            function ($productId) {
                return $productId > 0;
            }
        )));
        if (!$productIds) {
            return 0;
        }
        $existing = array_fill_keys(
            array_map('intval', (array)Db::name('product')->whereIn('id', $productIds)->column('id')),
            true
        );
        $updated = 0;
        foreach ($productIds as $productId) {
            // Product deletion does not always remove the module mapping. Never
            // let a stale mapping prevent the whole module from initializing.
            if (!isset($existing[(int)$productId])) {
                continue;
            }
            try {
                if (self::ensurePresetSystem((int)$productId)) {
                    $updated++;
                }
            } catch (\Throwable $e) {
                throw new \RuntimeException(
                    '商品 #' . (int)$productId . ' 的操作系统配置回填失败',
                    0,
                    $e
                );
            }
        }
        return $updated;
    }

    public static function backfillComputePresetOptions()
    {
        $rows = Db::name('module_landcloud_product')
            ->field('product_id,plan_snapshot')
            ->select()
            ->toArray();
        $updated = 0;
        foreach ($rows as $row) {
            $plan = json_decode((string)$row['plan_snapshot'], true);
            $product = Db::name('product')
                ->where('id', (int)$row['product_id'])
                ->field('id,price')
                ->find();
            if (!is_array($plan) || !$product) {
                continue;
            }
            try {
                if (ComputePresetConfig::ensure(
                    (int)$product['id'],
                    $plan,
                    $product['price']
                )) {
                    $updated++;
                }
            } catch (\Throwable $e) {
                throw new \RuntimeException(
                    '商品 #' . (int)$product['id'] . ' 的购买配置回填失败',
                    0,
                    $e
                );
            }
        }
        return $updated;
    }

    private static function createSpecOption($productId, $key, $value)
    {
        $option = self::success((new IdcsmartCommonProductConfigoptionModel())->createConfigoption([
            'product_id' => (int)$productId,
            'option_name' => ProductConfig::FIELDS[$key],
            'option_type' => $key === 'os' ? 'os' : 'select',
        ]), '创建商品配置项失败');
        self::createSpecValue(
            (int)$option['data']['id'],
            $key === 'os' ? self::systemOptionValue($value) : $value
        );
    }

    private static function createSpecValue($optionId, $value)
    {
        self::success((new IdcsmartCommonProductConfigoptionSubModel())->createConfigoptionSub([
            'configoption_id' => (int)$optionId,
            'option_name' => (string)$value,
        ]), '创建商品配置值失败');
    }

    private static function systemOptionValue($version)
    {
        $version = trim((string)$version);
        if (strpos($version, '^') !== false) {
            return $version;
        }
        return PresetSystem::OPTION_GROUP . '^' . $version;
    }

    private static function ensureCycleRatio(IdcsmartCommonProductModel $common, $productId)
    {
        $cycles = $common->indexRatio((int)$productId);
        if (count($cycles) === 1 && $cycles[0]['ratio'] === '') {
            self::success($common->saveRatio([
                'product_id' => (int)$productId,
                'ratio' => [$cycles[0]['id'] => 1],
            ]), '创建周期比例失败');
        }
    }

    private static function success($result, $fallback)
    {
        if ((int)($result['status'] ?? 0) !== 200) {
            throw new \DomainException($fallback . '：' . ($result['msg'] ?? '未知原因'));
        }
        return $result;
    }
}
