<?php if (count($fulfillments) > 1): ?>
    <div class="catalog-variants" role="group" aria-label="选择履约与门店">
        <?php foreach ($fulfillments as $method => $label): ?>
            <a href="<?= e(catalogProductUrl((int) $p['id'], $method, $productRegion)) ?>"<?= $method === $productFulfillment ? ' aria-current="true"' : '' ?>>
                <?= e($label) ?>
            </a>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php if (count($variants) > 1): ?>
    <div class="catalog-variants" role="group" aria-label="选择规格">
        <?php foreach ($variants as $variant):
            $label = implode(' · ', array_filter([$variant['color'], $variant['size'], $variant['sku']], static fn(string $value): bool => $value !== ''));
            $stock = Commerce::catalogPurchaseStock($variant, $pickupStock[$variant['id']] ?? [], $productFulfillment);
            $current = $variant['id'] === $p['id'] ? ' aria-current="true"' : '';
            ?>
            <?php if ($stock > 0): ?>
                <a href="<?= e(catalogProductUrl((int) $variant['id'], $productFulfillment, $productRegion)) ?>"<?= $current ?>><?= e($label) ?></a>
            <?php else: ?>
                <span aria-disabled="true"<?= $current ?>><?= e($label) ?> · <?= $productFulfillment === 'auto' ? '暂无可售现货' : '当前履约方式不可购' ?></span>
            <?php endif; ?>
        <?php endforeach; ?>
    </div>
    <p class="muted">以上为本系列已发布的颜色与尺寸组合。</p>
<?php endif; ?>
<?php if ($available === 0): ?>
    <p id="sku-unavailable" class="muted">当前选择没有可售现货。可以更换规格或履约方式，也可以<?= $role === 'buyer' ? '订阅到货提醒' : '登录后订阅到货提醒' ?>。</p>
<?php endif; ?>
