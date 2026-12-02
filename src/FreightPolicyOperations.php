<?php

declare(strict_types=1);

final class FreightUnavailable extends RuleViolation {}

trait FreightPolicyOperations
{
    public const MAX_REGIONAL_FREIGHT_RULES = 100;

    public function freightStrategyLabels(): array
    {
        return $this->freightStrategies->labels();
    }

    public function merchantFreightHistory(int $merchant): array
    {
        $actor = $this->shopActor($merchant, 'owner');
        return $this->rows('SELECT id,strategy,base_fee,free_threshold,delivery_settings,published_at FROM freight_policy_revisions
            WHERE shop_id=? ORDER BY id DESC LIMIT 10', [$actor['shop_id']]);
    }

    public function publishFreightPolicy(
        int $merchant, int $expectedRevision, string $strategy, int $baseFee, ?int $freeThreshold,
        ?array $settings = null,
    ): int {
        if (!$this->freightStrategies->supports($strategy) || !self::validFreightAmounts($baseFee, $freeThreshold)) {
            throw new RuleViolation('请选择可用的计费方式并检查运费和包邮门槛。');
        }
        return $this->transaction(function () use ($merchant, $expectedRevision, $strategy, $baseFee, $freeThreshold, $settings): int {
            $actor = $this->shopActor($merchant, 'owner');
            $shop = $this->one('SELECT id,status,freight_policy_revision_id FROM shops WHERE id=? FOR UPDATE', [$actor['shop_id']]);
            if (!in_array($shop['status'] ?? null, ['active', 'suspended'], true)) {
                throw new RuleViolation('店铺通过审核后可发布运费规则。');
            }
            if ($expectedRevision !== (int) $shop['freight_policy_revision_id']) {
                throw new RuleViolation('运费规则已更新，请刷新后再发布。');
            }
            $deliverySettings = $this->normalizeDeliverySettings((int) $shop['id'], $settings, $expectedRevision);
            $id = $this->insert('INSERT INTO freight_policy_revisions
                (shop_id,strategy,base_fee,free_threshold,published_by,delivery_settings)
                VALUES (?,?,?,?,?,?)', [$shop['id'], $strategy, $baseFee, $freeThreshold, $merchant, $deliverySettings]);
            $this->query('UPDATE shops SET freight_policy_revision_id=? WHERE id=?', [$id, $shop['id']]);
            $this->audit($merchant, 'freight.policy_published', $id, ['shop_id' => (int) $shop['id']]);
            return $id;
        });
    }

    private static function validFreightAmounts(int $baseFee, ?int $threshold): bool
    {
        return $baseFee >= 0 && $baseFee <= FreightStrategies::MAX_BASE_FEE
            && ($threshold === null || ($threshold >= 1 && $threshold <= FreightStrategies::MAX_FREE_THRESHOLD));
    }

    private function normalizeDeliverySettings(int $shop, ?array $settings, int $previous): ?string
    {
        if ($settings === null) {
            return $previous === 0 ? null : $this->one('SELECT delivery_settings FROM freight_policy_revisions WHERE id=?',
                [$previous])['delivery_settings'];
        }
        $regions = $settings['regions'] ?? [];
        $service = $settings['service'] ?? null;
        if (!is_array($regions) || count($regions) > self::MAX_REGIONAL_FREIGHT_RULES) {
            throw new RuleViolation('区域运费规则最多可设置 100 条。');
        }
        if ($service !== null) {
            $min = $service['dispatch_min_days'] ?? null;
            $max = $service['dispatch_max_days'] ?? null;
            $returns = $service['returns'] ?? null;
            if (!is_int($min) || !is_int($max) || $min < 0 || $min > $max || $max > 90 || !is_string($returns)
                || !preg_match('/^[^\p{C}]{1,300}$/uD', trim($returns))) {
                throw new RuleViolation('请填写 0 到 90 天的发货区间及 300 字以内的退换条件。');
            }
            $service = ['dispatch_min_days' => $min, 'dispatch_max_days' => $max, 'returns' => trim($returns)];
        }
        $shopWarehouses = array_map('intval', array_column($this->rows('SELECT id FROM warehouses WHERE shop_id=?', [$shop]), 'id'));
        $regionNames = array_column($this->deliveryRegions(), 'name', 'code');
        $rules = [];
        foreach ($regions as $rule) {
            $region = $rule['region_code'] ?? null;
            $warehouse = $rule['warehouse_id'] ?? null;
            $priority = $rule['priority'] ?? null;
            $kind = $rule['kind'] ?? null;
            $fee = $rule['base_fee'] ?? null;
            $threshold = $rule['free_threshold'] ?? null;
            if (!is_string($region) || !isset($regionNames[$region])
                || ($warehouse !== null && (!is_int($warehouse) || !in_array($warehouse, $shopWarehouses, true)))
                || !is_int($priority) || $priority < 0 || $priority > 1000 || !in_array($kind, ['rate', 'blocked'], true)
                || ($kind === 'rate' && (!is_int($fee) || ($threshold !== null && !is_int($threshold))
                    || !self::validFreightAmounts($fee, $threshold)))) {
                throw new RuleViolation('请检查地区、发货仓、优先级、运费和包邮门槛。');
            }
            $scope = $region . ':' . ($warehouse ?? '*') . ':' . $priority;
            if (isset($rules[$scope])) {
                throw new RuleViolation('相同地区、发货仓和优先级只能配置一条规则。');
            }
            $rules[$scope] = ['region_code' => $region, 'warehouse_id' => $warehouse, 'priority' => $priority,
                'kind' => $kind, 'base_fee' => $kind === 'rate' ? $fee : null,
                'free_threshold' => $kind === 'rate' ? $threshold : null];
        }
        usort($rules, static fn(array $left, array $right): int => [
            $right['kind'] === 'blocked', $right['priority'], $right['warehouse_id'] !== null,
        ] <=> [
            $left['kind'] === 'blocked', $left['priority'], $left['warehouse_id'] !== null,
        ]);
        return $rules || $service !== null
            ? json_encode(['regions' => $rules, 'service' => $service], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null;
    }

    private function liveFreightPolicy(int $shop, bool $lock): ?array
    {
        $policy = $this->one('SELECT r.id,r.strategy,r.base_fee,r.free_threshold,r.delivery_settings,s.name AS shop_name FROM shops s
            JOIN freight_policy_revisions r ON r.id=s.freight_policy_revision_id WHERE s.id=?'
            . ($lock ? ' FOR SHARE OF r' : ''), [$shop]);
        if (isset($policy['delivery_settings'])) {
            $policy['delivery_settings'] = json_decode($policy['delivery_settings'], true, 16, JSON_THROW_ON_ERROR);
        }
        return $policy;
    }

    private function serviceCommitment(array $policy, bool $dispatch): ?array
    {
        $service = $policy['delivery_settings']['service'] ?? null;
        if ($service === null) {
            return null;
        }
        return ['service_version' => (int) $policy['id'],
            'dispatch_min_days' => $dispatch ? $service['dispatch_min_days'] : null,
            'dispatch_max_days' => $dispatch ? $service['dispatch_max_days'] : null, 'returns' => $service['returns']];
    }

    private function deliveryFreight(int $shop, int $goods, array $warehouses, bool $lock, ?string $region, bool $dispatch): array
    {
        $policy = $this->liveFreightPolicy($shop, $lock);
        if ($policy === null) {
            $policy = ['id' => 0, 'strategy' => FreightStrategies::DEFAULT, 'base_fee' => FreightStrategies::DEFAULT_FEE,
                'free_threshold' => null];
        }
        if (!$this->freightStrategies->supports($policy['strategy'])) {
            throw new RuleViolation('店铺运费规则暂不可用，请联系商家。');
        }
        $result = $policy['id'] ? ['freight_policy_revision_id' => (int) $policy['id']] : [];
        $settings = $policy['delivery_settings'] ?? null;
        if ($settings === null && $region === null) {
            return ['shipping' => $this->freightCharge($policy, $policy['strategy'], $goods, $warehouses)] + $result;
        }
        if ($region === null && !empty($settings['regions'])) {
            throw new FreightUnavailable('请在收件地址中选择省级配送地区。');
        }
        $matching = array_filter($settings['regions'] ?? [], static fn(array $rule): bool => $rule['region_code'] === $region);
        $groups = [];
        foreach ($warehouses as $warehouse => $units) {
            $scope = 'default';
            foreach ($matching as $index => $rule) {
                if ($rule['warehouse_id'] !== null && $rule['warehouse_id'] !== $warehouse) {
                    continue;
                }
                if ($rule['kind'] === 'blocked') {
                    throw new FreightUnavailable('「' . $policy['shop_name'] . '」的所选商品暂不配送至该地区，请更换地址或分开结算。');
                }
                $scope = $index;
                break;
            }
            $groups[$scope][$warehouse] = $units;
        }
        $result['shipping'] = 0;
        $basis = [];
        foreach ($groups as $scope => $allocation) {
            $rate = $scope === 'default' ? $policy : $matching[$scope];
            $charge = $this->freightCharge($rate, $policy['strategy'], $goods, $allocation);
            $result['shipping'] += $charge;
            $basis[] = ['warehouse_units' => $allocation, 'base_fee' => (int) $rate['base_fee'],
                'free_threshold' => isset($rate['free_threshold']) ? (int) $rate['free_threshold'] : null,
                'priority' => $rate['priority'] ?? null, 'rule_warehouse_id' => $rate['warehouse_id'] ?? null, 'shipping' => $charge];
        }
        if ($result['shipping'] > 3_000_000_000) {
            throw new FreightUnavailable('合计运费超出可报价范围，请分开结算。');
        }
        $result['delivery_commitment'] = [
            'region_code' => $region, 'freight_version' => (int) $policy['id'], 'strategy' => $policy['strategy'],
            'goods_basis' => $goods, 'rate_groups' => $basis, 'service' => $this->serviceCommitment($policy, $dispatch),
        ];
        return $result;
    }

    private function pickupCommitment(int $shop, bool $lock): ?array
    {
        $policy = $this->liveFreightPolicy($shop, $lock);
        $service = $policy === null ? null : $this->serviceCommitment($policy, false);
        return $service === null ? null : ['service' => $service];
    }

    public function estimateProductPickupService(int $shop): ?array
    {
        $policy = $this->liveFreightPolicy($shop, false);
        return $policy === null ? null : $this->serviceCommitment($policy, false);
    }

    private function freightCharge(array $rate, string $strategy, int $goods, array $warehouses): int
    {
        return $rate['free_threshold'] !== null && $goods >= (int) $rate['free_threshold']
            ? 0 : $this->freightStrategies->charge($strategy, (int) $rate['base_fee'], $warehouses);
    }

    public function estimateProductDelivery(int $sku, string $region, ?int $preorder = null): array
    {
        $product = $this->catalogProduct($sku);
        if (!$product || !$product['delivery']) {
            throw new FreightUnavailable('此规格暂不支持快递配送。');
        }
        $name = $this->deliveryRegionName($region);
        if ($preorder === null) {
            $allocation = $this->allocateWarehouses($sku, 1, null, false);
        } else {
            $batch = $this->selectPreorder($sku, $preorder, 1, false);
            $allocation = [$batch['warehouse_id'] => 1];
        }
        return ['region_name' => $name] + $this->deliveryFreight((int) $product['shop_id'], (int) $product['price'],
            $allocation, false, $region, $preorder === null);
    }
}
