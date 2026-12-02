<fieldset data-rule>
    <legend>区域规则</legend>
    <?= field('region_rules[]', $slot) ?>
    <div class="inputs">
        <label>配送地区<select name="region_<?= e($slot) ?>">
            <option value="">请选择</option>
            <?php foreach ($freightRegions as $region): ?>
                <option value="<?= e($region['code']) ?>"<?= ($rule['region_code'] ?? '') === $region['code'] ? ' selected' : '' ?>><?= e($region['name']) ?></option>
            <?php endforeach; ?>
        </select></label>
        <label>发货仓<select name="warehouse_<?= e($slot) ?>">
            <option value="">所有仓</option>
            <?php foreach ($freightWarehouses as $warehouse): ?>
                <option value="<?= e($warehouse['id']) ?>"<?= ($rule['warehouse_id'] ?? null) === (int) $warehouse['id'] ? ' selected' : '' ?>><?= e($warehouse['name']) ?></option>
            <?php endforeach; ?>
        </select></label>
        <label>优先级<input name="priority_<?= e($slot) ?>" type="number" min="0" max="1000" value="<?= e($rule['priority'] ?? 0) ?>"></label>
        <label>配送规则<select name="kind_<?= e($slot) ?>" data-rule-kind>
            <option value="rate">指定运费</option>
            <option value="blocked"<?= ($rule['kind'] ?? '') === 'blocked' ? ' selected' : '' ?>>禁送</option>
        </select></label>
        <label>运费（元）<input name="fee_<?= e($slot) ?>" type="number" min="0" max="10000" step="0.01"
            value="<?= e($freightCurrencyValue($rule['base_fee'] ?? null)) ?>" data-rate></label>
        <label>包邮门槛（元）<input name="threshold_<?= e($slot) ?>" type="number" min="0.01" step="0.01"
            value="<?= e($freightCurrencyValue($rule['free_threshold'] ?? null)) ?>" placeholder="留空则不设门槛" data-rate></label>
    </div>
    <button type="button" class="secondary" data-remove-rule>移除区域规则</button>
</fieldset>
