<?php
namespace server\landcloud\logic;

use server\landcloud\lib\PlanNamer;
use think\facade\Db;

class CatalogService
{
    private $serverId;
    private $client;

    public function __construct($serverId, $client = null)
    {
        $this->serverId = (int)$serverId;
        if ($this->serverId < 1) {
            throw new \InvalidArgumentException('无效接口 ID');
        }
        $this->client = $client ?: ServerProvider::clientFromId($this->serverId);
    }

    public function plans()
    {
        $plans = $this->client->plans();
        $nativeServerId = NativeProductFactory::commonServerId(false);
        $mapping = [];
        $rows = Db::name('module_landcloud_product')
            ->where('server_id', $this->serverId)
            ->field('plan_id,product_id')
            ->select()
            ->toArray();
        foreach ($rows as $row) {
            $product = Db::name('product')
                ->where('id', (int)$row['product_id'])
                ->field('id,name,price,cycle,type,rel_id')
                ->find();
            if (!$product || $product['type'] !== 'server'
                || (int)$product['rel_id'] !== $nativeServerId) {
                continue;
            }
            $mapping[$row['plan_id']] = $product;
        }

        $siteCurrency = strtoupper((string)configuration('currency_code'));
        $result = [];
        foreach ($plans as $plan) {
            $planCurrency = strtoupper((string)($plan['currency'] ?? ''));
            $blocked = '';
            if ($planCurrency !== $siteCurrency) {
                $blocked = '上游币种 ' . $planCurrency . ' 与站点币种 ' . ($siteCurrency ?: '未设置') . ' 不一致';
            } elseif (!$plan['purchase_enabled']) {
                $blocked = '上游已停止销售';
            }
            $existing = $mapping[$plan['id']] ?? null;
            $result[] = [
                'id' => $plan['id'],
                'upstream_name' => $plan['name'],
                'location' => $plan['location'],
                'cpu' => $plan['cpu'],
                'memory' => $plan['memory'],
                'disk' => $plan['disk'],
                'bandwidth' => $plan['bandwidth'],
                'traffic' => (string)($plan['traffic'] ?? ''),
                'resource_type' => (string)($plan['resource_type'] ?? ''),
                'currency' => $planCurrency,
                'initial_price' => PlanNamer::cents($plan['initial_price_cents']),
                'renewal_price' => PlanNamer::cents($plan['renewal_price_cents']),
                'period' => PlanNamer::periodLabel($plan),
                'available' => (int)$plan['available'],
                'purchase_enabled' => (bool)$plan['purchase_enabled'],
                'availability_unverified' => (bool)$plan['availability_unverified'],
                'compute_upgrade_enabled' => (bool)($plan['compute_upgrade_enabled'] ?? false),
                'compute_preset_count' => is_array($plan['compute_presets'] ?? null)
                    ? count($plan['compute_presets']) : 0,
                'can_import' => $existing !== null || $blocked === '',
                'blocked_reason' => $existing !== null ? '' : $blocked,
                'default_name' => PlanNamer::defaultName($plan),
                'existing_product_id' => $existing ? (int)$existing['id'] : 0,
                'existing_product_name' => $existing ? (string)$existing['name'] : '',
                'existing_product_price' => $existing ? number_format((float)$existing['price'], 2, '.', '') : '',
                'existing_product_cycle' => $existing ? (string)$existing['cycle'] : '',
            ];
        }
        return [
            'plans' => $result,
            'currency' => $siteCurrency,
            'checked_at' => time(),
        ];
    }

    public function import(array $items, $productGroupId, $menuId = 0)
    {
        $productGroupId = (int)$productGroupId;
        $menuId = is_scalar($menuId) ? (int)$menuId : -1;
        if ($menuId < 0) {
            throw new \InvalidArgumentException('请选择会员中心菜单');
        }
        $group = Db::name('product_group')
            ->where('id', $productGroupId)
            ->where('parent_id', '>', 0)
            ->find();
        if (!$group || in_array($group['type'] ?? '', ['domain', 'ssl'], true)) {
            throw new \InvalidArgumentException('请选择普通二级商品分组');
        }
        if (!$items || count($items) > 100) {
            throw new \InvalidArgumentException('每批请选择 1 到 100 个套餐');
        }

        $upstreamPlans = [];
        foreach ($this->client->plans() as $plan) {
            $upstreamPlans[$plan['id']] = $plan;
        }
        $siteCurrency = strtoupper((string)configuration('currency_code'));
        $selected = [];
        $seen = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new \InvalidArgumentException('导入项格式无效');
            }
            $planId = isset($item['plan_id']) && is_scalar($item['plan_id'])
                ? trim((string)$item['plan_id'])
                : '';
            if ($planId === '' || strlen($planId) > 80 || isset($seen[$planId]) || !isset($upstreamPlans[$planId])) {
                throw new \InvalidArgumentException('所选套餐已变化，请重新查询');
            }
            $seen[$planId] = true;
            $plan = $upstreamPlans[$planId];
            if (strtoupper((string)$plan['currency']) !== $siteCurrency) {
                throw new \DomainException('上游币种与站点币种不一致，未导入');
            }
            $defaultName = PlanNamer::defaultName($plan);
            $name = PlanNamer::validateClientName(isset($item['name']) ? $item['name'] : $defaultName);
            $selected[] = [
                'plan' => $plan,
                'name' => $name,
                'sale_price' => PlanNamer::salePrice($item['sale_price'] ?? ''),
                'pricing' => self::pricingInput($item),
            ];
        }

        return Db::transaction(function () use ($selected, $productGroupId, $menuId) {
            $results = [];
            $productIdsToAssign = [];
            $nativeServerId = NativeProductFactory::commonServerId();
            foreach ($selected as $entry) {
                $plan = $entry['plan'];
                $mapping = Db::name('module_landcloud_product')
                    ->where('server_id', $this->serverId)
                    ->where('plan_id', $plan['id'])
                    ->lock(true)
                    ->find();
                $nativeConfig = ProductConfig::fromPlan($plan);
                $description = ProductConfig::summary($nativeConfig);
                if ($mapping) {
                    $product = Db::name('product')->where('id', (int)$mapping['product_id'])->find();
                    if ($product) {
                        if ($product['type'] !== 'server'
                            || (int)$product['rel_id'] !== $nativeServerId) {
                            throw new \DomainException('已有映射对应的商品不再是通用原生商品，请删除旧映射后重新导入');
                        }
                        $productIdsToAssign[] = (int)$product['id'];
                        NativeProductFactory::ensurePresetSystem((int)$product['id']);
                        $oldPlan = json_decode((string)$mapping['plan_snapshot'], true);
                        $storedPlan = ComputePresetConfig::withPricingMetadata(
                            $plan,
                            $product['price'],
                            self::existingPricing($plan, $product['price'], $oldPlan)
                        );
                        ComputePresetConfig::ensure(
                            (int)$product['id'],
                            $storedPlan,
                            $product['price']
                        );
                        Db::name('module_landcloud_product')
                            ->where('id', (int)$mapping['id'])
                            ->update([
                                'plan_snapshot' => json_encode(
                                    $storedPlan,
                                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                                ),
                                'currency' => $plan['currency'],
                                'upstream_initial_price_cents' => (int)$plan['initial_price_cents'],
                                'upstream_renewal_price_cents' => (int)$plan['renewal_price_cents'],
                                'billing_months' => (int)($plan['billing_months'] ?? 0),
                                'period_days' => (int)($plan['period_days'] ?? 0),
                                'updated_at' => time(),
                            ]);
                        if (trim((string)$product['description']) === '' && $description !== '') {
                            Db::name('product')->where('id', (int)$product['id'])->update([
                                'description' => $description,
                                'update_time' => time(),
                            ]);
                        }
                        $results[] = [
                            'action' => 'existing',
                            'plan_id' => $plan['id'],
                            'product_id' => (int)$product['id'],
                            'product_name' => (string)$product['name'],
                        ];
                        continue;
                    }
                    Db::name('module_landcloud_product')
                        ->where('id', (int)$mapping['id'])
                        ->delete();
                }
                if (!$plan['purchase_enabled']) {
                    throw new \DomainException('套餐“' . $plan['name'] . '”已停止销售，未导入');
                }

                $salePrice = (float)$entry['sale_price'];
                $storedPlan = ComputePresetConfig::withPricingMetadata(
                    $plan,
                    $salePrice,
                    $entry['pricing']
                );
                $cycle = PlanNamer::cycle($plan);
                $periodDays = (int)($plan['period_days'] ?? 0);
                $billingMonths = (int)($plan['billing_months'] ?? 0);
                $productId = NativeProductFactory::create([
                    'name' => $entry['name'],
                    'product_group_id' => $productGroupId,
                    'sale_price' => $salePrice,
                    'available' => (int)$plan['available'],
                    'cycle' => $cycle,
                    'cycle_unit' => $periodDays > 0 ? 'day' : 'month',
                    'cycle_time' => $periodDays > 0 ? $periodDays : $billingMonths,
                    'description' => $description,
                    'spec' => $nativeConfig,
                    'hidden' => 0,
                    'plan' => $storedPlan,
                ]);
                $now = time();
                Db::name('module_landcloud_product')->insert([
                    'server_id' => $this->serverId,
                    'plan_id' => $plan['id'],
                    'product_id' => $productId,
                    'plan_snapshot' => json_encode(
                        $storedPlan,
                        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                    ),
                    'currency' => $plan['currency'],
                    'upstream_initial_price_cents' => (int)$plan['initial_price_cents'],
                    'upstream_renewal_price_cents' => (int)$plan['renewal_price_cents'],
                    'billing_months' => (int)($plan['billing_months'] ?? 0),
                    'period_days' => (int)$plan['period_days'],
                    'imported_at' => $now,
                    'updated_at' => $now,
                ]);
                $productIdsToAssign[] = (int)$productId;
                $results[] = [
                    'action' => 'created',
                    'plan_id' => $plan['id'],
                    'product_id' => $productId,
                    'product_name' => $entry['name'],
                ];
            }
            $menuBinding = NativeMenuBinding::assignMany($productIdsToAssign, $menuId);
            return [
                'items' => $results,
                'created_count' => count(array_filter($results, function ($row) {
                    return $row['action'] === 'created';
                })),
                'existing_count' => count(array_filter($results, function ($row) {
                    return $row['action'] === 'existing';
                })),
                'menu' => $menuBinding['menu'],
            ];
        });
    }

    private static function pricingInput(array $item)
    {
        $mode = isset($item['pricing_mode']) && is_string($item['pricing_mode'])
            ? strtolower(trim($item['pricing_mode'])) : '';
        if ($mode === '') {
            return [];
        }
        if (!in_array($mode, ['fixed', 'percent'], true)
            || !isset($item['pricing_value'])
            || !is_numeric($item['pricing_value'])) {
            throw new \InvalidArgumentException('计价规则格式无效');
        }
        return [
            'mode' => $mode,
            'value' => (float)$item['pricing_value'],
        ];
    }

    private static function existingPricing(array $plan, $salePrice, $oldPlan)
    {
        $pricing = is_array($oldPlan)
            ? ComputePresetConfig::pricingFromPlan($oldPlan) : [];
        if (!$pricing) {
            return [];
        }
        try {
            ComputePresetConfig::normalizePricing($plan, $salePrice, $pricing);
            return $pricing;
        } catch (\DomainException $e) {
            return [];
        }
    }

}
