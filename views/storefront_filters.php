<?php
$filterFields = storefrontCatalogFilters();
$shopPicker = empty($storefront) ? $app->catalogShops() : [];
$locationPicker = $app->catalogPickupLocations(isset($storefront) ? (int) $storefront['shop_id'] : null);
?>
<details class="storefront-filters"<?= $filterFields ? ' open' : '' ?>>
    <summary>更多筛选</summary>
    <?php require __DIR__ . '/catalog_facet_options.php'; ?>
    <div class="inputs">
        <?php $purposeVenue = $app->currentVenue(); if ($purposeVenue): ?>
        <label>选购用途<select name="purpose"><option value="">全部用途</option>
            <?php foreach (array_unique(array_column(json_decode($purposeVenue['sections'], true, flags: JSON_THROW_ON_ERROR), 'name')) as $purposeName): ?>
                <option value="<?= e($purposeName) ?>"<?= ($filterFields['purpose'] ?? '') === $purposeName ? ' selected' : '' ?>><?= e($purposeName) ?></option>
            <?php endforeach; ?>
        </select></label><?php endif; ?>
        <?php foreach (['size' => '尺码', 'color' => '颜色'] as $attribute => $label):
            $values = (array) ($filterFields[$attribute] ?? []);
            if (count($values) < 2) {
                $values = array_pad($values, 2, '');
            } ?>
            <?php foreach ($values as $index => $value): ?>
                <label><?= e($label . ($index ? ' ' . ($index + 1) : '')) ?><input name="<?= $attribute ?>[]" maxlength="40" value="<?= e($value) ?>"></label>
            <?php endforeach; ?>
        <?php endforeach; ?>
        <?php if ($shopPicker): ?><label>店铺<select name="shop"><option value="">全部店铺</option>
            <?php foreach ($shopPicker as $shopOption): ?>
                <option value="<?= e($shopOption['id']) ?>"<?= $shopOption['id'] === ($filterFields['shop'] ?? null) ? ' selected' : '' ?>><?= e($shopOption['name']) ?></option>
            <?php endforeach; ?>
        </select></label><?php endif; ?>
        <label>最低价格（元）<input name="min" inputmode="decimal" value="<?= isset($filterFields['min']) ? e(number_format($filterFields['min'] / 100, 2, '.', '')) : '' ?>"></label>
        <label>最高价格（元）<input name="max" inputmode="decimal" value="<?= isset($filterFields['max']) ? e(number_format($filterFields['max'] / 100, 2, '.', '')) : '' ?>"></label>
        <?php if ($locationPicker): ?><label>有货自提点<select name="pickup_location"><option value="">不限门店</option>
            <?php foreach ($locationPicker as $locationOption): ?>
                <option value="<?= e($locationOption['id']) ?>"<?= $locationOption['id'] === ($filterFields['pickup_location'] ?? null) ? ' selected' : '' ?>><?= e($locationOption['shop_name']) ?> · <?= e($locationOption['name']) ?></option>
            <?php endforeach; ?>
        </select></label><?php endif; ?>
        <label class="inline"><input type="checkbox" name="available" value="1"<?= !empty($filterFields['available']) ? ' checked' : '' ?>>仅看现货</label>
    </div>
</details>
