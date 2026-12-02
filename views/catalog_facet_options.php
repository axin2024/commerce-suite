<?php
$facetGroups = $catalogPage['facets'];
$categoryFacets = $facetGroups['attrs'] ?? [];
unset($facetGroups['attrs']);
foreach ($facetGroups as $key => $facet) {
    $facetGroups[$key]['category_attribute'] = false;
}
foreach ($categoryFacets as $key => $facet) {
    $facetGroups['attr-' . $key] = $facet + ['category_attribute' => true];
}
?>
<?php foreach ($pageFilters['attrs'] ?? [] as $key => $values): ?>
    <?php foreach ($values as $value): ?><?= field('attrs[' . $key . '][]', $value) ?><?php endforeach; ?>
<?php endforeach; ?>
<?php foreach ($pageFilters['fulfillment'] ?? [] as $value): ?><?= field('fulfillment[]', $value) ?><?php endforeach; ?>
<?php foreach ($categoryFacets as $key => $facet): ?>
    <?php if ($facet['type'] === 'length' || $facet['type'] === 'text'): ?>
        <label><?= e($facet['label']) ?><?= $facet['unit'] ? '（' . e($facet['unit']) . '）' : '' ?>精确筛选
            <input name="attribute_input[<?= e($key) ?>]" maxlength="<?= $facet['type'] === 'length' ? 11 : 600 ?>"
                <?= $facet['type'] === 'length' ? 'inputmode="decimal" pattern="[0-9]{1,6}(\.[0-9]{1,4})?"' : '' ?>>
        </label>
    <?php endif; ?>
<?php endforeach; ?>
<?php foreach ($facetGroups as $facetKey => $facet):
    if (!$facet['options']) {
        continue;
    }
    $custom = $facet['category_attribute'];
    $key = $custom ? substr($facetKey, 5) : $facetKey;
    $selected = (array) ($custom ? ($pageFilters['attrs'][$key] ?? []) : ($pageFilters[$key] ?? []));
    if ($key === 'fulfillment' && isset($pageFilters['channel'])) {
        $selected = array_values(array_unique([...$selected, $pageFilters['channel']]));
    }
    ?>
    <div class="category-nav" role="group" aria-label="<?= e($facet['label']) ?>">
        <strong><?= e($facet['label']) ?></strong>
        <?php foreach ($facet['options'] as $option):
            $value = (string) $option['value'];
            $isSelected = in_array($value, $selected, true);
            $changed = $isSelected ? array_values(array_diff($selected, [$value])) : [...$selected, $value];
            $target = $pageFilters;
            if ($custom) {
                $target['attrs'][$key] = $changed;
            } else {
                $target[$key] = $changed;
                if ($key === 'fulfillment') {
                    unset($target['channel']);
                }
            }
            ?>
            <a href="<?= e(storefrontUrlWithFilters($filterPath, $target, $filterAnchor)) ?>"<?= $isSelected ? ' aria-current="true"' : '' ?>>
                <?= e($option['label'] ?? $value) ?>（<?= e($option['count']) ?>）
            </a>
        <?php endforeach; ?>
    </div>
<?php endforeach; ?>
