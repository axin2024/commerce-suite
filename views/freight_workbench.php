<?php
$freightHistory = $app->merchantFreightHistory($id);
$currentFreight = $freightHistory[0] ?? null;
$freightLabels = $app->freightStrategyLabels();
$freightSettings = isset($currentFreight['delivery_settings'])
    ? json_decode($currentFreight['delivery_settings'], true, flags: JSON_THROW_ON_ERROR) : [];
$freightRegions = $app->deliveryRegions();
$freightWarehouses = $app->merchantWarehouses($id);
$freightRules = $freightSettings['regions'] ?? [];
$freightService = $freightSettings['service'] ?? [];
$freightCurrencyValue = static fn(?int $cents): string => $cents === null ? '' : number_format($cents / 100, 2, '.', '');
?>
<section class="panel" id="freight">
    <h2>运费与服务承诺</h2>
    <?php if ($currentFreight === null): ?><p>当前按发货仓计费，每仓 ¥8.00。</p><?php endif; ?>
    <?php form('freight_publish'); echo field('revision', $currentFreight['id'] ?? 0), field('delivery_settings', 1); ?>
    <div class="inputs">
        <label>计费方式<select name="strategy">
            <?php foreach ($freightLabels as $strategy => $label): ?>
                <option value="<?= e($strategy) ?>"<?= ($currentFreight['strategy'] ?? FreightStrategies::DEFAULT) === $strategy ? ' selected' : '' ?>>
                    <?= e($label) ?></option>
            <?php endforeach; ?>
        </select></label>
        <label>基础运费（元）<input type="number" name="base_fee" min="0" max="10000" step="0.01"
            value="<?= e(number_format(($currentFreight['base_fee'] ?? FreightStrategies::DEFAULT_FEE) / 100, 2, '.', '')) ?>" required></label>
        <label>本店包邮门槛（元）<input type="number" name="free_threshold" min="0.01" step="0.01" placeholder="留空则不设门槛"
            value="<?= isset($currentFreight['free_threshold']) ? e(number_format($currentFreight['free_threshold'] / 100, 2, '.', '')) : '' ?>"></label>
    </div>
    <p class="muted">按本店商品券后、积分抵扣前金额计算包邮。门店自提免运费。</p>
    <h3>区域运费</h3>
    <p class="muted">命中禁送时不可配送。其余规则按优先级从高到低匹配，同级优先使用指定仓的规则。未命中时使用本店运费。</p>
    <p class="muted">同一规则覆盖的仓合在一起计费。多条计费规则分别计算后加总，均使用本店配送商品的券后金额判断是否包邮。</p>
    <div data-freight-rules data-max-rules="<?= Commerce::MAX_REGIONAL_FREIGHT_RULES ?>">
        <div data-rule-list>
            <?php foreach ($freightRules ?: [[]] as $slot => $rule) { require __DIR__ . '/freight_rule_fields.php'; } ?>
        </div>
        <template data-rule-template>
            <?php $slot = 'SLOT'; $rule = []; require __DIR__ . '/freight_rule_fields.php'; ?>
        </template>
        <button type="button" class="secondary" data-add-rule>添加区域规则</button>
    </div>
    <h3>服务承诺</h3>
    <div class="inputs">
        <label>付款后最早发货（天）<input name="dispatch_min" type="number" min="0" max="90" value="<?= e($freightService['dispatch_min_days'] ?? '') ?>"></label>
        <label>付款后最晚发货（天）<input name="dispatch_max" type="number" min="0" max="90" value="<?= e($freightService['dispatch_max_days'] ?? '') ?>"></label>
        <label>退换条件<input name="returns" maxlength="300" value="<?= e($freightService['returns'] ?? '') ?>"></label>
    </div>
    <p class="muted">现货按付款后的自然天数预计发货，预售时段按批次展示。三项均留空可清除服务承诺。</p>
    <button>发布运费规则</button></form>
    <script src="/freight-rules.js" defer></script>
    <?php if ($freightHistory): ?>
        <h3>最近发布</h3>
        <div class="table-wrap"><table>
            <thead><tr><th>版本</th><th>计费方式</th><th>基础运费</th><th>包邮门槛</th><th>发布时间（UTC）</th></tr></thead>
            <tbody><?php foreach ($freightHistory as $entry): ?>
                <tr><th scope="row">#<?= e($entry['id']) ?></th><td><?= e($freightLabels[$entry['strategy']] ?? $entry['strategy']) ?></td>
                    <td><?= cash($entry['base_fee']) ?></td><td><?= $entry['free_threshold'] === null ? '—' : cash($entry['free_threshold']) ?></td>
                    <td><?= e($entry['published_at']) ?></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
    <?php endif; ?>
</section>
