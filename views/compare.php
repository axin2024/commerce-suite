<?php
require_once __DIR__ . '/catalog_media.php';
$requested = $_GET['items'] ?? [];
$selected = [];
$error = '';
if (!is_array($requested) || count($requested) > 3) {
    $error = '一次最多对比三款，请返回商品目录重新选择。';
} else {
    foreach ($requested as $raw) {
        $productId = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $item = $productId ? $app->catalogProduct($productId) : null;
        if (!$item) {
            $error = '部分规格暂不可购买，请重新选择。';
            continue;
        }
        $selected[$productId] = $item;
    }
}
?>
<nav class="store-breadcrumb"><a href="/#catalog">返回商品目录</a></nav>
<h1>商品对比</h1>
<?php if ($error): ?><p role="alert"><?= e($error) ?></p><?php endif; ?>
<?php if (!$selected && !$error): ?><p>请在商品目录勾选一至三款商品。</p><?php endif; ?>
<div class="comparison-grid">
<?php foreach ($selected as $selectedId => $item):
    $locations = $app->availablePickupForProduct($selectedId);
    $variants = $item['family_id'] ? $app->catalogVariants((int)$item['shop_id'], (int)$item['family_id']) : [];
?>
    <article class="panel">
        <p><?= e($item['storefront_title'] ?? $item['shop_name']) ?></p>
        <h2><?= e($item['name']) ?></h2>
        <p><?= e(implode(' · ', array_filter([$item['size'], $item['color'], $item['sku']]))) ?></p>
        <strong><?= cash($item['price']) ?></strong>
        <?php if (count($variants) > 1): ?>
        <form method="get" action="/">
            <input type="hidden" name="page" value="compare">
            <?php foreach ($selected as $otherId => $other): ?>
                <?php if ($otherId === $selectedId): ?>
                <label>规格<select name="items[]">
                    <?php foreach ($variants as $variant): ?>
                    <option value="<?= e($variant['id']) ?>"<?= (int)$variant['id'] === $selectedId ? ' selected' : '' ?>><?= e(implode(' · ', array_filter([$variant['size'], $variant['color'], $variant['sku']]))) ?></option>
                    <?php endforeach; ?>
                </select></label>
                <?php else: ?><input type="hidden" name="items[]" value="<?= e($otherId) ?>"><?php endif; ?>
            <?php endforeach; ?>
            <button class="secondary">更新规格</button>
        </form>
        <?php endif; ?>
        <?php
            $attributeDetails = $app->catalogAttributeDetails((int) $item['release_id'], $item['category_id']);
            $attributeDetails['fields'] = array_filter($attributeDetails['fields'], static fn(array $field): bool => $field['compare']);
            $attributeDetails['pending'] = array_intersect_key($attributeDetails['pending'], $attributeDetails['fields']);
            require __DIR__ . '/catalog_attribute_details.php';
        ?>
        <h3>有货自提门店</h3>
        <?php if ($locations): ?><ul><?php foreach ($locations as $loc): ?><li><?= e($loc['name']) ?> · <?= e($loc['address']) ?></li><?php endforeach; ?></ul>
        <?php else: ?><p>暂无可自提门店</p><?php endif; ?>
        <a href="<?= e(catalogProductUrl($selectedId)) ?>">查看商品并选购</a>
    </article>
<?php endforeach; ?>
</div>
