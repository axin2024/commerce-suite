<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
$db = database();
if (!demoEnabled() || !str_ends_with($db->query('SELECT DATABASE()')->fetchColumn(), '_test')) {
    throw new RuntimeException('Run against an isolated demo database ending in _test.');
}
$app = new Commerce($db);
$admin = $app->authenticate('admin@example.test', 'CommerceDemo-2026');
$merchant = $app->authenticate('north@example.test', 'CommerceDemo-2026');
$buyer = $app->register('catalog-snapshot@example.test', 'CommerceDemo-2026');
$check = static function (bool $result, string $description): void {
    if (!$result) {
        throw new RuntimeException($description);
    }
};
$reject = static function (callable $work, string $fragment, ?string $field = null): void {
    try {
        $work();
    } catch (RuleViolation $exception) {
        if (str_contains($exception->getMessage(), $fragment) && ($field === null
            || ($exception instanceof CatalogAttributeViolation && $exception->field === $field))) {
            return;
        }
        throw new RuntimeException('Unexpected rejection: ' . $exception->getMessage(), previous: $exception);
    }
    throw new RuntimeException("Expected refusal: $fragment");
};
$category = $app->createCategory($admin, 'V6-ATTR 家纺');
$submit = static fn(string $code, string $color, string $size, ?array $attributes = null, int $product = 0, int $base = 0,
    string $family = 'V6-ATTR 盖毯'): int => $app->submitSku($merchant, $product, $code, $family . ' ' . $size, 12900, 4,
    $category, $family, $color, $size, true, false, $base, attributes: $attributes);
$legacyRelease = $submit('V6-ATTR-LEGACY', '金', 'XS', family: 'V6-ATTR 旧盖毯');
$legacy = $app->reviewSku($admin, $legacyRelease, true);
$fields = Commerce::categoryTemplateExample('家纺');
$fieldsWithoutCare = array_values(array_filter($fields, static fn(array $field): bool => $field['key'] !== 'care'));
$reject(fn() => $app->saveCategoryTemplateDraft($merchant, $category, 0, $fieldsWithoutCare), '无权');
$draft = $app->saveCategoryTemplateDraft($admin, $category, 0, $fieldsWithoutCare);
$check($app->categoryTemplatePreview($admin, $category, $draft)['affected'] === 1, 'Preview counts current listings');
$check($app->publishCategoryTemplate($admin, $category, $draft) === 1, 'Initial template version');
$check($app->catalogAttributeDetails($legacyRelease, $category)['fields']['length']['value'] === null, 'Missing old values stay blank');
$defaults = ['length' => '150', 'width' => '200', 'composition' => '棉:80, 麻:20', 'material' => '棉'];
$reject(fn() => $submit('V6-ATTR-S', '白', 'S', ['defaults' => array_replace($defaults, ['composition' => '棉:80, 麻:30'])]),
    '合计须为 100%', 'composition');
$check(!$app->rows("SELECT id FROM products WHERE sku='V6-ATTR-S'"), 'Invalid attributes leave no partial product');
$smallRelease = $submit('V6-ATTR-S', '白', 'S', ['defaults' => $defaults]);
$small = $app->reviewSku($admin, $smallRelease, true);
$largeRelease = $submit('V6-ATTR-L', '灰', 'L', ['overrides' => ['length' => '180', 'width' => '220', 'material' => '麻']]);
$large = $app->reviewSku($admin, $largeRelease, true);
$preciseRelease = $submit('V6-ATTR-PRECISE', '蓝', 'P', ['overrides' => ['length' => '150.0001']]);
$precise = $app->reviewSku($admin, $preciseRelease, true);
$smallDetails = $app->catalogAttributeDetails($smallRelease, $category);
$largeDetails = $app->catalogAttributeDetails($largeRelease, $category);
$check($smallDetails['fields']['length']['value'] === '150' && $smallDetails['fields']['width']['value'] === '200'
    && $largeDetails['fields']['length']['value'] === '180' && $largeDetails['fields']['width']['value'] === '220'
    && $largeDetails['fields']['composition']['value'] === '棉:80%, 麻:20%', 'Series defaults and individual override both enter a snapshot');
$quote = $app->quote($buyer, [$small => 1], 'web', '规格测试配送地址');
$order = $app->place($buyer, $quote['token']);
$orderRelease = $app->rows('SELECT i.product_release_id FROM merchant_orders m JOIN order_items i ON i.merchant_order_id=m.id
    WHERE m.order_id=?', [$order])[0]['product_release_id'];
$check($orderRelease === $smallRelease, 'Orders retain the immutable release reference');

$catalog = static fn(array $filters, string $cursor = ''): array =>
    $app->publicCatalogPage('V6-ATTR', $category, '', '', $filters, $cursor);
$wrong = $catalog(['color' => ['白'], 'size' => ['L']]);
$check($wrong['total'] === 0 && $wrong['products'] === [], 'White and large on different variants do not match');
$right = $catalog(['size' => 'L']);
$check($right['total'] === 1 && array_column($right['products'], 'id') === [$large], 'Clear just color and large is restored');
$attributes = $catalog(['attrs' => ['material' => ['棉', '麻'], 'length' => ['1800000000']], 'fulfillment' => ['web', 'store']]);
$check($attributes['total'] === 1 && array_column($attributes['products'], 'id') === [$large],
    'Union material, intersect length, union fulfillment and return the actual SKU');
$materials = array_column($catalog([])['facets']['attrs']['material']['options'], 'count', 'value');
$check($materials === ['棉' => 1, '麻' => 1] || $materials === ['麻' => 1, '棉' => 1], 'Buckets count a series once and exclude missing data');
$check($catalog(['color' => '白', 'attrs' => ['material' => '麻']])['total'] === 0, 'Published category attributes use the same SKU');

$temporarilyPending = $submit('V6-ATTR-PENDING', '紫', 'XL');
$fields[0]['unit'] = 'm';
$fields[3]['options'] = ['棉'];
$nextDraft = $app->saveCategoryTemplateDraft($admin, $category, 1, $fields);
$staleDraft = $app->saveCategoryTemplateDraft($admin, $category, 1, $fieldsWithoutCare);
$impact = $app->categoryTemplatePreview($admin, $category, $nextDraft);
$check($impact['affected'] === 4 && count($impact['needs_attention']) === 4, 'Preview includes legacy and current active rows, excluding pending SKU');
$problems = array_column($impact['needs_attention'], 'problems', 'id');
$check(isset($problems[$large]['material'], $problems[$precise]['length'], $problems[$legacy]['care'])
    && !isset($problems[$small]['length']), 'Incompatible enum and non-representable conversion are identified per SKU');
$check($app->publishCategoryTemplate($admin, $category, $nextDraft) === 2, 'Replacement template increments version');
$check($app->publishCategoryTemplate($admin, $category, $nextDraft) === 2, 'Replaying publication does not advance version');
$reject(fn() => $app->publishCategoryTemplate($admin, $category, $staleDraft), '当前版本重新预览');
$reject(fn() => $app->reviewSku($admin, $temporarilyPending, true), '商家按当前模板重新提交');
$reject(fn() => $submit('V6-ATTR-S', '白', 'S', ['template' => $draft], $small, $smallRelease), '模板已更新');
$reject(fn() => $submit('V6-ATTR-S', '白', 'S', [], $small, $smallRelease), '洗护说明待补', 'care');
$check($app->catalogProduct($small)['release_id'] === $smallRelease
    && $app->catalogAttributeDetails($smallRelease, $category)['fields']['length']['value'] === '150', 'Published SKU retains original snapshot');
$edit = $app->catalogAttributeEditValues($smallRelease, $app->activeCategoryTemplates($category)[$category]);
$check($edit['defaults']['length'] === '1.5' && !isset($edit['defaults']['care']), 'Compatible default can be read in candidate unit');
$fix = $submit('V6-ATTR-S', '白', 'S', ['defaults' => ['care' => '低温轻柔洗涤']], $small, $smallRelease);
$app->reviewSku($admin, $fix, true);
$after = $app->catalogAttributeDetails($fix, $category);
$check($after['fields']['length']['value'] === '1.5' && $after['fields']['length']['unit'] === 'm'
    && $after['fields']['care']['value'] === '低温轻柔洗涤', 'Compatible size remains the same after actual republish');
$check($app->catalogAttributeDetails($orderRelease, historical: true)['fields']['length']['unit'] === 'cm'
    && $app->catalogAttributeDetails($orderRelease, historical: true)['pending'] === [], 'Historical order preserves original parameters');
$check($catalog(['attrs' => ['length' => ['1500000000']]])['total'] === 1
    && $catalog(['attrs' => ['material' => ['麻']]])['total'] === 0, 'Units normalize and obsolete enum options no longer match');
$check($app->catalogProduct($legacy)['release_id'] === $legacyRelease && $app->catalogProduct($large)['release_id'] === $largeRelease,
    'Prior listings remain visible after publishing a replacement template');
echo "Category previews, immutable versions, SKU overrides, unit precision, facet totals and old order snapshots passed.\n";
