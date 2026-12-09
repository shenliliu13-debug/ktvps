<?php
namespace server\landcloud\logic;

use server\landcloud\lib\PlanNamer;
use server\idcsmart_common\model\IdcsmartCommonProductConfigoptionModel;
use server\idcsmart_common\model\IdcsmartCommonProductConfigoptionSubModel;
use think\facade\Db;

/**
 * Maps upstream purchase-time compute presets to one native IDCsmart select option.
 *
 * The native option remains the source of truth for the cart and host snapshot.
 * Upstream values are only used to validate that local selection at purchase time.
 */
final class ComputePresetConfig
{
    const OPTION_PARAM = 'compute_preset';
    const OPTION_NAME = '购买配置';
    const BASE_PRESET_ID = 'base';

    public static function ensure($productId, array $plan, $salePrice, array $pricing = [])
    {
        $productId = (int)$productId;
        if ($productId < 1) {
            throw new \InvalidArgumentException('原生商品 ID 无效');
        }
        $presets = self::presets($plan);
        $option = Db::name('module_idcsmart_common_product_configoption')
            ->where('product_id', $productId)
            ->where('option_param', self::OPTION_PARAM)
            ->find();
        if (!$presets) {
            if ($option && (int)$option['hidden'] === 0) {
                Db::name('module_idcsmart_common_product_configoption')
                    ->where('id', (int)$option['id'])
                    ->update(['hidden' => 1]);
                return true;
            }
            return false;
        }

        $usingMetadata = !$pricing;
        $pricing = $pricing ?: self::pricingFromPlan($plan);
        try {
            $pricing = self::normalizePricing($plan, $salePrice, $pricing);
        } catch (\DomainException $e) {
            if (!$usingMetadata) {
                throw $e;
            }
            $pricing = self::normalizePricing($plan, $salePrice);
        }
        $changed = false;
        $upgrade = !empty($plan['compute_upgrade_enabled']) ? 1 : 0;
        if (!$option) {
            $result = (new IdcsmartCommonProductConfigoptionModel())->createConfigoption([
                'product_id' => $productId,
                'option_name' => self::OPTION_NAME,
                'option_type' => 'select',
                'option_param' => self::OPTION_PARAM,
                'hidden' => 0,
                'is_show' => 1,
                'upgrade' => $upgrade,
            ]);
            self::success($result, '创建购买配置项失败');
            $option = Db::name('module_idcsmart_common_product_configoption')
                ->where('id', (int)$result['data']['id'])
                ->find();
            if ((int)($option['upgrade'] ?? 0) !== $upgrade) {
                Db::name('module_idcsmart_common_product_configoption')
                    ->where('id', (int)$option['id'])
                    ->update(['upgrade' => $upgrade]);
                $option['upgrade'] = $upgrade;
            }
            $changed = true;
        } else {
            $update = [];
            if ((string)$option['option_name'] !== self::OPTION_NAME) {
                $update['option_name'] = self::OPTION_NAME;
            }
            if ((string)$option['option_type'] !== 'select') {
                $update['option_type'] = 'select';
            }
            if ((int)$option['hidden'] !== 0) {
                $update['hidden'] = 0;
            }
            if ((int)($option['is_show'] ?? 1) !== 1) {
                $update['is_show'] = 1;
            }
            if ((int)($option['upgrade'] ?? 0) !== $upgrade) {
                $update['upgrade'] = $upgrade;
            }
            if ($update) {
                Db::name('module_idcsmart_common_product_configoption')
                    ->where('id', (int)$option['id'])
                    ->update($update);
                $changed = true;
            }
        }

        $optionId = (int)$option['id'];
        $cycleId = (int)Db::name('module_idcsmart_common_custom_cycle')
            ->where('product_id', $productId)
            ->where('status', 1)
            ->order('id', 'asc')
            ->value('id');
        if ($cycleId < 1) {
            throw new \DomainException('购买配置缺少原生计费周期');
        }
        if (self::ensureDisplaySpecValues($productId, $plan, $cycleId)) {
            $changed = true;
        }

        $expected = [[
            'id' => self::BASE_PRESET_ID,
            'label' => self::baseLabel($plan),
            'amount' => '0.00',
        ]];
        foreach ($presets as $preset) {
            $expected[] = [
                'id' => (string)$preset['id'],
                'label' => self::presetLabel($preset),
                'amount' => self::priceAmount($preset['period_cents'], $plan, $salePrice, $pricing),
            ];
        }

        $subs = Db::name('module_idcsmart_common_product_configoption_sub')
            ->where('product_configoption_id', $optionId)
            ->order('id', 'asc')
            ->select()
            ->toArray();
        $byParam = [];
        foreach ($subs as $sub) {
            $param = (string)$sub['option_param'];
            if ($param === '') {
                if ((int)$sub['hidden'] === 0) {
                    Db::name('module_idcsmart_common_product_configoption_sub')
                        ->where('id', (int)$sub['id'])
                        ->update(['hidden' => 1]);
                    $changed = true;
                }
                continue;
            }
            if (isset($byParam[$param])) {
                if ((int)$sub['hidden'] === 0) {
                    Db::name('module_idcsmart_common_product_configoption_sub')
                        ->where('id', (int)$sub['id'])
                        ->update(['hidden' => 1]);
                    $changed = true;
                }
                continue;
            }
            $byParam[$param] = $sub;
        }

        $available = [];
        foreach ($expected as $item) {
            $available[$item['id']] = true;
            $sub = $byParam[$item['id']] ?? null;
            if (!$sub) {
                $result = (new IdcsmartCommonProductConfigoptionSubModel())->createConfigoptionSub([
                    'configoption_id' => $optionId,
                    'option_name' => $item['label'],
                    'option_param' => $item['id'],
                    'hidden' => 0,
                    'custom_cycle' => [$cycleId => $item['amount']],
                ]);
                self::success($result, '创建购买配置选项失败');
                $subId = (int)Db::name('module_idcsmart_common_product_configoption_sub')
                    ->where('product_configoption_id', $optionId)
                    ->where('option_param', $item['id'])
                    ->value('id');
                self::writeCyclePrice($subId, $cycleId, $item['amount']);
                $changed = true;
                continue;
            }

            $subUpdate = [];
            if ((string)$sub['option_name'] !== $item['label']) {
                $subUpdate['option_name'] = $item['label'];
            }
            if ((int)$sub['hidden'] !== 0) {
                $subUpdate['hidden'] = 0;
            }
            if ($subUpdate) {
                Db::name('module_idcsmart_common_product_configoption_sub')
                    ->where('id', (int)$sub['id'])
                    ->update($subUpdate);
                $changed = true;
            }
            $existingAmount = Db::name('module_idcsmart_common_custom_cycle_pricing')
                ->where('custom_cycle_id', $cycleId)
                ->where('rel_id', (int)$sub['id'])
                ->where('type', 'configoption')
                ->value('amount');
            if ($existingAmount === null) {
                self::writeCyclePrice((int)$sub['id'], $cycleId, $item['amount']);
                $changed = true;
            } elseif ($item['id'] === self::BASE_PRESET_ID
                && self::compareAmount($existingAmount, '0.00') !== 0) {
                self::writeCyclePrice((int)$sub['id'], $cycleId, '0.00');
                $changed = true;
            }
        }

        foreach ($byParam as $param => $sub) {
            if (!isset($available[$param]) && (int)$sub['hidden'] === 0) {
                Db::name('module_idcsmart_common_product_configoption_sub')
                    ->where('id', (int)$sub['id'])
                    ->update(['hidden' => 1]);
                $changed = true;
            }
        }

        if (self::backfillHostSelections($productId)) {
            $changed = true;
        }

        return $changed;
    }

    /**
     * Customer-safe labels used by the cart adapter. The purchase preset stays
     * the only submitted configuration; CPU and memory are display-only and
     * must never allow a customer to construct an unsupported combination.
     */
    public static function displayMappings(array $plan)
    {
        $baseCpu = self::displayCpu($plan['cpu'] ?? '');
        $baseMemory = self::displayMemory($plan['memory'] ?? '');
        if ($baseCpu === '' || $baseMemory === '') {
            return [];
        }
        $mappings = [[
            'label' => self::baseLabel($plan),
            'cpu' => $baseCpu,
            'memory' => $baseMemory,
        ]];
        foreach (self::presets($plan) as $preset) {
            $mappings[] = [
                'label' => self::presetLabel($preset),
                'cpu' => max(0, (int)$preset['cores']) . ' 核',
                'memory' => max(0, (int)$preset['memory_gb']) . ' GB',
            ];
        }
        return $mappings;
    }

    /**
     * Older purchases were created before compute presets existed. Their
     * product options can be backfilled, but the native host snapshot also
     * needs one selected sub-option before IDCsmart can open the upgrade page.
     */
    public static function backfillHostSelections($productId)
    {
        $productId = (int)$productId;
        if ($productId < 1) {
            return 0;
        }
        $option = Db::name('module_idcsmart_common_product_configoption')
            ->where('product_id', $productId)
            ->where('option_param', self::OPTION_PARAM)
            ->find();
        if (!$option || (int)$option['hidden'] !== 0) {
            return 0;
        }
        $purchases = Db::name('module_landcloud_purchase')
            ->where('product_id', $productId)
            ->field('host_id,plan_snapshot')
            ->select()
            ->toArray();
        $inserted = 0;
        foreach ($purchases as $purchase) {
            $hostId = (int)$purchase['host_id'];
            if ($hostId < 1) {
                continue;
            }
            $plan = json_decode((string)$purchase['plan_snapshot'], true);
            if (!is_array($plan)) {
                continue;
            }
            if (self::ensureHostSelection($hostId, $productId, $plan)) {
                $inserted++;
            }
        }
        return $inserted;
    }

    /**
     * Repair legacy hosts one at a time before their detail page is rendered.
     *
     * Older purchases predate the compute-preset option and therefore have no
     * host_configoption row for it. Without that row the native detail page
     * cannot establish a baseline and silently omits the computed upgrade
     * selector (or prices it as zero). Only insert a missing row; never
     * overwrite a selection that already exists.
     */
    public static function ensureHostSelection($hostId, $productId, array $plan)
    {
        $hostId = (int)$hostId;
        $productId = (int)$productId;
        if ($hostId < 1 || $productId < 1) {
            return false;
        }
        $option = Db::name('module_idcsmart_common_product_configoption')
            ->where('product_id', $productId)
            ->where('option_param', self::OPTION_PARAM)
            ->where('hidden', 0)
            ->find();
        if (!$option) {
            return false;
        }
        $optionId = (int)$option['id'];
        $existing = Db::name('module_idcsmart_common_host_configoption')
            ->where('host_id', $hostId)
            ->where('configoption_id', $optionId)
            ->find();
        if ($existing) {
            return false;
        }
        $selectionId = self::selectionIdForPlan($plan);
        if ($selectionId === null) {
            return false;
        }
        $subId = (int)Db::name('module_idcsmart_common_product_configoption_sub')
            ->where('product_configoption_id', $optionId)
            ->where('option_param', (string)$selectionId)
            ->where('hidden', 0)
            ->value('id');
        if ($subId < 1) {
            return false;
        }
        Db::name('module_idcsmart_common_host_configoption')->insert([
            'host_id' => $hostId,
            'configoption_id' => $optionId,
            'configoption_sub_id' => $subId,
            'qty' => 0,
            'repeat' => 0,
            'cascade_item_id' => 0,
        ]);
        return true;
    }

    /**
     * Presets exposed by the mf_dcim resource-upgrade dialog. Only strictly
     * larger CPU/memory combinations are returned so the dialog cannot issue
     * an unsupported downgrade.
     */
    public static function upgradePackageOptions(
        $productId,
        array $plan,
        $currentCores,
        $currentMemoryGb
    ) {
        $presets = self::availableUpgradePresets($plan, $currentCores, $currentMemoryGb);
        if (!$presets) {
            return [];
        }
        $option = Db::name('module_idcsmart_common_product_configoption')
            ->where('product_id', (int)$productId)
            ->where('option_param', self::OPTION_PARAM)
            ->where('hidden', 0)
            ->find();
        if (!$option) {
            return [];
        }
        $subIds = Db::name('module_idcsmart_common_product_configoption_sub')
            ->where('product_configoption_id', (int)$option['id'])
            ->where('hidden', 0)
            ->column('id', 'option_param');
        $items = [];
        foreach ($presets as $preset) {
            $subId = (int)($subIds[(string)$preset['id']] ?? 0);
            if ($subId < 1) {
                continue;
            }
            $items[] = [
                'id' => $subId,
                'value' => self::upgradePresetLabel($preset),
                'checked' => false,
                'other_config' => [
                    'memory' => 1,
                    'memory_slot' => 1,
                ],
            ];
        }
        return $items;
    }

    public static function availableUpgradePresets(array $plan, $currentCores, $currentMemoryGb)
    {
        if (empty($plan['compute_upgrade_enabled'])) {
            return [];
        }
        $currentCores = max(0, (int)$currentCores);
        $currentMemoryGb = max(0, (int)$currentMemoryGb);
        $available = [];
        foreach (self::presets($plan) as $preset) {
            $cores = (int)$preset['cores'];
            $memoryGb = (int)$preset['memory_gb'];
            if ($cores < $currentCores || $memoryGb < $currentMemoryGb
                || ($cores === $currentCores && $memoryGb === $currentMemoryGb)) {
                continue;
            }
            $available[] = $preset;
        }
        return $available;
    }

    /**
     * mf_dcim submits its optional resources as a map of native sub-option ID
     * to quantity. A compute preset replaces both CPU and memory together, so
     * exactly one preset must be selected with a quantity of one.
     */
    public static function optionalMemoryPresetId(array $optionalMemory)
    {
        $selected = [];
        foreach ($optionalMemory as $id => $quantity) {
            $subId = (int)$id;
            if ((string)$subId !== (string)$id || $subId < 1
                || !is_numeric($quantity) || (float)$quantity !== 1.0) {
                throw new \DomainException('购买配置提交格式异常');
            }
            $selected[] = $subId;
        }
        if (count($selected) !== 1) {
            throw new \DomainException('请选择一个购买配置');
        }
        return $selected[0];
    }

    /**
     * Convert the mf_dcim dialog payload into the native common-upgrade map.
     * The returned sub-option is verified against the product's own option.
     */
    public static function nativeUpgradeConfigoption($productId, array $input)
    {
        $configoption = isset($input['configoption']) && is_array($input['configoption'])
            ? $input['configoption'] : [];
        if ($configoption) {
            return $configoption;
        }
        if (!isset($input['optional_memory']) || !is_array($input['optional_memory'])) {
            throw new \DomainException('请选择要升级的配置');
        }
        $subId = self::optionalMemoryPresetId($input['optional_memory']);

        $option = Db::name('module_idcsmart_common_product_configoption')
            ->where('product_id', (int)$productId)
            ->where('option_param', self::OPTION_PARAM)
            ->where('hidden', 0)
            ->where('upgrade', 1)
            ->find();
        if (!$option) {
            throw new \DomainException('商品购买配置尚未开放升级');
        }
        $sub = Db::name('module_idcsmart_common_product_configoption_sub')
            ->where('id', $subId)
            ->where('product_configoption_id', (int)$option['id'])
            ->where('hidden', 0)
            ->find();
        if (!$sub) {
            throw new \DomainException('所选购买配置不存在或已下架');
        }
        return [(int)$option['id'] => $subId];
    }

    /**
     * Match a purchase snapshot to the native base option or an available
     * compute preset without trusting browser-submitted IDs.
     */
    public static function selectionIdForPlan(array $plan)
    {
        $selected = $plan['_landcloud_compute_preset'] ?? null;
        if (!is_array($selected) || trim((string)($selected['id'] ?? '')) === '') {
            return self::BASE_PRESET_ID;
        }
        $selectedId = (string)$selected['id'];
        foreach (self::presets($plan) as $preset) {
            if ((string)$preset['id'] === $selectedId) {
                return $selectedId;
            }
        }
        return null;
    }

    /**
     * Resolve the native cart selection. Browser-submitted IDs are never trusted.
     */
    public static function resolveSelection($hostId, $productId, array $plan, $baseConfigOptions = null)
    {
        $hostId = (int)$hostId;
        $productId = (int)$productId;
        if ($hostId < 1 || $productId < 1) {
            throw new \DomainException('产品配置归属无效');
        }
        $option = Db::name('module_idcsmart_common_product_configoption')
            ->where('product_id', $productId)
            ->where('option_param', self::OPTION_PARAM)
            ->find();
        $hostRows = [];
        $subs = [];
        if ($option) {
            $hostRows = Db::name('module_idcsmart_common_host_configoption')
                ->where('host_id', $hostId)
                ->where('configoption_id', (int)$option['id'])
                ->select()
                ->toArray();
            $subs = Db::name('module_idcsmart_common_product_configoption_sub')
                ->where('product_configoption_id', (int)$option['id'])
                ->select()
                ->toArray();
        }
        if (!$hostRows && $option && $baseConfigOptions !== null) {
            return self::resolveBaseOptions($option, $baseConfigOptions, $subs, $plan);
        }
        return self::resolveRows($option, $hostRows, $subs, $plan);
    }

    /**
     * The native after_host_create hook runs before IDCsmart writes
     * host_configoption rows. At that point the just-created host already has
     * the complete native selection in base_config_options. Validate that
     * persisted selection against the product's own option and sub-option
     * records instead of trusting the outer checkout payload.
     */
    public static function resolveBaseOptions($option, $baseConfigOptions, array $subs, array $plan)
    {
        $payload = $baseConfigOptions;
        if (is_string($payload)) {
            $payload = json_decode($payload, true);
        }
        $configoption = is_array($payload) && isset($payload['configoption'])
            && is_array($payload['configoption'])
            ? $payload['configoption'] : [];
        $rows = [];
        if ($option) {
            $optionId = (int)$option['id'];
            if (array_key_exists($optionId, $configoption)) {
                $subId = $configoption[$optionId];
                if (!is_int($subId) && !(is_string($subId) && ctype_digit($subId))) {
                    throw new \DomainException('请选择一个有效的购买配置');
                }
                $rows[] = [
                    'configoption_id' => $optionId,
                    'configoption_sub_id' => (int)$subId,
                ];
            }
        }
        return self::resolveRows($option, $rows, $subs, $plan);
    }

    /**
     * Resolve the target selected by the native upgrade form.
     */
    public static function resolveUpgradeInput($productId, array $configoption, array $plan)
    {
        $productId = (int)$productId;
        $option = Db::name('module_idcsmart_common_product_configoption')
            ->where('product_id', $productId)
            ->where('option_param', self::OPTION_PARAM)
            ->find();
        if (!$option || (int)$option['hidden'] !== 0 || (int)($option['upgrade'] ?? 0) !== 1) {
            throw new \DomainException('商品购买配置尚未开放升级');
        }
        $optionId = (int)$option['id'];
        if (!array_key_exists($optionId, $configoption)) {
            throw new \DomainException('请选择要升级的配置');
        }
        $subId = (int)$configoption[$optionId];
        $sub = Db::name('module_idcsmart_common_product_configoption_sub')
            ->where('id', $subId)
            ->where('product_configoption_id', $optionId)
            ->where('hidden', 0)
            ->find();
        if (!$sub) {
            throw new \DomainException('所选购买配置不存在或已下架');
        }
        $presetId = (string)$sub['option_param'];
        if ($presetId === self::BASE_PRESET_ID) {
            throw new \DomainException('仅支持提升 CPU 或内存配置');
        }
        $preset = self::findPreset($plan, $presetId);
        if (!$preset) {
            throw new \DomainException('所选购买配置已下架，请重新选择');
        }
        return [
            'option_id' => $optionId,
            'sub_id' => $subId,
            'preset' => $preset,
        ];
    }

    public static function resolveRows($option, array $hostRows, array $subs, array $plan)
    {
        $presets = self::presets($plan);
        if (!$option) {
            if ($presets) {
                throw new \DomainException('商品购买配置尚未初始化');
            }
            return null;
        }
        if (!$presets && ((int)($option['hidden'] ?? 0) === 1 || !$hostRows)) {
            return null;
        }
        if (count($hostRows) !== 1) {
            throw new \DomainException('请选择一个有效的购买配置');
        }
        $hostRow = $hostRows[0];
        if ((int)($hostRow['configoption_id'] ?? 0) !== (int)$option['id']) {
            throw new \DomainException('购买配置归属异常');
        }
        $subId = (int)($hostRow['configoption_sub_id'] ?? 0);
        $selected = null;
        foreach ($subs as $sub) {
            if ((int)($sub['id'] ?? 0) === $subId
                && (int)($sub['product_configoption_id'] ?? 0) === (int)$option['id']) {
                $selected = $sub;
                break;
            }
        }
        if (!$selected) {
            throw new \DomainException('购买配置不存在或已变更');
        }
        $presetId = (string)($selected['option_param'] ?? '');
        if ($presetId === self::BASE_PRESET_ID) {
            return null;
        }
        $preset = self::findPreset($plan, $presetId);
        if (!$preset) {
            throw new \DomainException('所选购买配置已下架，请重新选择');
        }
        return $preset;
    }

    public static function withPricingMetadata(array $plan, $salePrice, array $pricing = [])
    {
        $plan['_landcloud_pricing'] = self::normalizePricing($plan, $salePrice, $pricing);
        return $plan;
    }

    public static function pricingFromPlan(array $plan)
    {
        $pricing = $plan['_landcloud_pricing'] ?? [];
        return is_array($pricing) ? $pricing : [];
    }

    public static function normalizePricing(array $plan, $salePrice, array $pricing = [])
    {
        $sale = self::money($salePrice, '本站售价');
        $baseCents = (int)($plan['initial_price_cents'] ?? -1);
        if ($baseCents < 0) {
            throw new \DomainException('套餐基础价格无效');
        }
        $base = $baseCents / 100;
        $mode = isset($pricing['mode']) && is_string($pricing['mode'])
            ? strtolower(trim($pricing['mode'])) : '';
        if ($mode !== '') {
            if (!in_array($mode, ['fixed', 'percent'], true)) {
                throw new \DomainException('计价模式无效');
            }
            $value = self::number($pricing['value'] ?? null, '加价数值');
            $expected = $mode === 'fixed'
                ? $base + $value
                : $base * (1 + $value / 100);
            if (self::compareAmount(number_format($expected, 2, '.', ''), $sale) !== 0) {
                throw new \DomainException('计价规则与本站售价不一致');
            }
            return [
                'mode' => $mode,
                'value' => number_format($value, 4, '.', ''),
            ];
        }

        if (self::compareAmount($sale, number_format($base, 2, '.', '')) >= 0) {
            return [
                'mode' => 'fixed',
                'value' => number_format(max(0, $sale - $base), 4, '.', ''),
            ];
        }
        if ($base <= 0) {
            throw new \DomainException('零元基础套餐无法推算百分比计价');
        }
        return [
            'mode' => 'percent',
            'value' => number_format(($sale / $base - 1) * 100, 4, '.', ''),
        ];
    }

    public static function priceAmount($periodCents, array $plan, $salePrice, array $pricing = [])
    {
        if (!is_int($periodCents) || $periodCents < 0) {
            throw new \DomainException('购买配置价格无效');
        }
        $pricing = $pricing ?: self::pricingFromPlan($plan);
        $pricing = self::normalizePricing($plan, $salePrice, $pricing);
        $upstream = $periodCents / 100;
        $value = (float)$pricing['value'];
        $amount = $pricing['mode'] === 'fixed'
            ? $upstream + $value
            : $upstream * (1 + $value / 100);
        if ($amount < -0.00001 || $amount > 999999.99) {
            throw new \DomainException('购买配置本站价格超出范围');
        }
        return number_format(max(0, $amount), 2, '.', '');
    }

    public static function upstreamAmountCents(array $plan, $preset = null)
    {
        $amount = (int)($plan['initial_price_cents'] ?? -1);
        if ($amount < 0) {
            throw new \DomainException('套餐基础价格无效');
        }
        if ($preset !== null) {
            if (!is_array($preset) || !isset($preset['id'], $preset['period_cents'])
                || (int)$preset['period_cents'] < 0) {
                throw new \DomainException('购买配置价格快照无效');
            }
            $amount += (int)$preset['period_cents'];
        }
        return $amount;
    }

    public static function findPreset(array $plan, $presetId)
    {
        $presetId = trim((string)$presetId);
        if ($presetId === '') {
            return null;
        }
        foreach (self::presets($plan) as $preset) {
            if ((string)$preset['id'] === $presetId) {
                return $preset;
            }
        }
        return null;
    }

    public static function validatePresetSnapshot(array $plan, $preset)
    {
        if ($preset === null) {
            return true;
        }
        if (!is_array($preset) || !isset($preset['id'], $preset['period_cents'])) {
            throw new \DomainException('购买配置价格快照无效');
        }
        $fresh = self::findPreset($plan, (string)$preset['id']);
        if (!$fresh
            || (int)$fresh['period_cents'] !== (int)$preset['period_cents']
            || (int)$fresh['cores'] !== (int)($preset['cores'] ?? -1)
            || (int)$fresh['memory_gb'] !== (int)($preset['memory_gb'] ?? -1)) {
            throw new \DomainException('购买配置已变化，请重新下单');
        }
        return true;
    }

    public static function presets(array $plan)
    {
        $presets = $plan['compute_presets'] ?? [];
        if (!is_array($presets)) {
            return [];
        }
        $result = [];
        foreach ($presets as $preset) {
            if (is_array($preset)
                && isset($preset['id'], $preset['cores'], $preset['memory_gb'], $preset['period_cents'])
                && is_string($preset['id'])
                && $preset['id'] !== self::BASE_PRESET_ID) {
                $result[] = $preset;
            }
        }
        return $result;
    }

    public static function presetLabel(array $preset)
    {
        return max(0, (int)$preset['cores']) . ' 核 / '
            . max(0, (int)$preset['memory_gb']) . ' GB';
    }

    public static function upgradePresetLabel(array $preset)
    {
        return max(0, (int)$preset['cores']) . '核'
            . max(0, (int)$preset['memory_gb']) . 'G';
    }

    public static function baseLabel(array $plan)
    {
        $cpu = PlanNamer::clientText($plan['cpu'] ?? '');
        $memory = PlanNamer::clientText($plan['memory'] ?? '');
        $spec = trim($cpu . ($cpu !== '' && $memory !== '' ? ' / ' : '') . $memory);
        return $spec === '' ? '基础配置' : '基础配置（' . $spec . '）';
    }

    /**
     * Add zero-priced CPU/memory display values for every selectable purchase
     * preset. Existing administrator pricing and labels are left untouched.
     */
    private static function ensureDisplaySpecValues($productId, array $plan, $cycleId)
    {
        $values = [
            'cpu' => [],
            'memory' => [],
        ];
        $baseCpu = self::displayCpu($plan['cpu'] ?? '');
        $baseMemory = self::displayMemory($plan['memory'] ?? '');
        if ($baseCpu !== '') {
            $values['cpu'][] = $baseCpu;
        }
        if ($baseMemory !== '') {
            $values['memory'][] = $baseMemory;
        }
        foreach (self::presets($plan) as $preset) {
            $values['cpu'][] = max(0, (int)$preset['cores']) . ' 核';
            $values['memory'][] = max(0, (int)$preset['memory_gb']) . ' GB';
        }

        $changed = false;
        foreach ($values as $key => $items) {
            $items = array_values(array_unique(array_filter($items, function ($value) {
                return $value !== '';
            })));
            if (!$items) {
                continue;
            }
            $option = Db::name('module_idcsmart_common_product_configoption')
                ->where('product_id', (int)$productId)
                ->where('option_name', ProductConfig::FIELDS[$key])
                ->find();
            if (!$option || (int)$option['hidden'] !== 0) {
                continue;
            }
            $optionId = (int)$option['id'];
            $existing = Db::name('module_idcsmart_common_product_configoption_sub')
                ->where('product_configoption_id', $optionId)
                ->column('id', 'option_name');
            foreach ($items as $value) {
                if (isset($existing[$value])) {
                    continue;
                }
                $result = (new IdcsmartCommonProductConfigoptionSubModel())->createConfigoptionSub([
                    'configoption_id' => $optionId,
                    'option_name' => $value,
                ]);
                self::success($result, '补充' . ProductConfig::FIELDS[$key] . '展示值失败');
                $subId = (int)Db::name('module_idcsmart_common_product_configoption_sub')
                    ->where('product_configoption_id', $optionId)
                    ->where('option_name', $value)
                    ->value('id');
                self::writeCyclePrice($subId, (int)$cycleId, '0.00');
                $existing[$value] = $subId;
                $changed = true;
            }
        }
        return $changed;
    }

    private static function displayCpu($value)
    {
        return PlanNamer::clientText($value);
    }

    private static function displayMemory($value)
    {
        return PlanNamer::clientText($value);
    }

    private static function writeCyclePrice($subId, $cycleId, $amount)
    {
        $subId = (int)$subId;
        if ($subId < 1) {
            throw new \DomainException('购买配置子项创建失败');
        }
        $row = Db::name('module_idcsmart_common_custom_cycle_pricing')
            ->where('custom_cycle_id', (int)$cycleId)
            ->where('rel_id', $subId)
            ->where('type', 'configoption')
            ->find();
        if ($row) {
            Db::name('module_idcsmart_common_custom_cycle_pricing')
                ->where('id', (int)$row['id'])
                ->update(['amount' => $amount]);
        } else {
            Db::name('module_idcsmart_common_custom_cycle_pricing')->insert([
                'custom_cycle_id' => (int)$cycleId,
                'rel_id' => $subId,
                'type' => 'configoption',
                'amount' => $amount,
            ]);
        }
    }

    private static function success($result, $fallback)
    {
        if ((int)($result['status'] ?? 0) !== 200) {
            throw new \DomainException($fallback . '：' . ($result['msg'] ?? '未知原因'));
        }
        return $result;
    }

    private static function money($value, $label)
    {
        $amount = self::number($value, $label);
        if ($amount < 0 || $amount > 999999.99) {
            throw new \DomainException($label . '超出范围');
        }
        return number_format($amount, 2, '.', '');
    }

    private static function number($value, $label)
    {
        if (!is_numeric($value)) {
            throw new \DomainException($label . '格式异常');
        }
        $number = (float)$value;
        if (!is_finite($number)) {
            throw new \DomainException($label . '格式异常');
        }
        return $number;
    }

    private static function compareAmount($left, $right)
    {
        $a = number_format((float)$left, 2, '.', '');
        $b = number_format((float)$right, 2, '.', '');
        return $a === $b ? 0 : ($a > $b ? 1 : -1);
    }
}
