<?php
$availableFacets = $catalogPage['facets'];
$filterDimensions = ['尺码' => 'size', '颜色' => 'color', '履约方式' => 'fulfillment', '有货自提点' => 'pickup_location',
    '仅看现货' => 'available', '最低价格' => 'min', '最高价格' => 'max', '店铺' => 'shop', '选购用途' => 'purpose'];
$activeFilters = [];
$nextFilterUrl = static fn(array $filters): string => storefrontUrlWithFilters($filterPath, $filters, $filterAnchor);
foreach ($filterDimensions as $label => $name) {
    $selection = (array) ($pageFilters[$name] ?? []);
    if ($name === 'fulfillment' && isset($pageFilters['channel'])) {
        $selection[] = $pageFilters['channel'];
    }
    $display = array_column($availableFacets[$name]['options'] ?? [], 'label', 'value');
    foreach (array_unique($selection) as $value) {
        $newFilters = $pageFilters;
        $newFilters[$name] = array_values(array_diff((array) ($newFilters[$name] ?? []), [$value]));
        if (!$newFilters[$name]) {
            unset($newFilters[$name]);
        }
        if ($name === 'fulfillment' && ($newFilters['channel'] ?? null) === $value) {
            unset($newFilters['channel']);
        }
        $displayValue = match ($name) {
            'available' => '',
            'min', 'max' => ' ¥' . $value,
            default => ' ' . ($display[$value] ?? $value),
        };
        $activeFilters[] = [$label . $displayValue, $nextFilterUrl($newFilters)];
    }
}
foreach ($pageFilters['attrs'] ?? [] as $key => $values) {
    $facet = $availableFacets['attrs'][$key] ?? [];
    $labels = $facet['selection_labels'] ?? [];
    foreach ($values as $value) {
        $newFilters = $pageFilters;
        $newFilters['attrs'][$key] = array_values(array_diff($values, [$value]));
        $activeFilters[] = [($facet['label'] ?? $key) . ' ' . ($labels[$value] ?? $value), $nextFilterUrl($newFilters)];
    }
}
?>
<?php if ($activeFilters): ?>
    <nav class="category-nav" aria-label="已选筛选条件">
        <?php foreach ($activeFilters as [$label, $url]): ?><a href="<?= e($url) ?>">移除 <?= e($label) ?></a><?php endforeach; ?>
    </nav>
<?php endif; ?>
