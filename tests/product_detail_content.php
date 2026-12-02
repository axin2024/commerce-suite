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
$other = $app->authenticate('pond@example.test', 'CommerceDemo-2026');
$tag = bin2hex(random_bytes(4));
$buyer = $app->register("detail-$tag@example.test", 'CommerceDemo-2026');
$category = $app->createCategory($admin, "图文测试-$tag");
$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$reject = static function (callable $operation, string $message): void {
    try {
        $operation();
    } catch (RuleViolation $error) {
        if (str_contains($error->getMessage(), $message)) {
            return;
        }
        throw $error;
    }
    throw new RuntimeException('Expected a validation failure containing ' . $message);
};
$asset = static fn(int $actor, int $index, string $alt): int => $app->uploadStorefrontMedia($actor,
    file_get_contents(__DIR__ . "/../public/images/north-0$index-360.webp"), $alt);
$weave = $asset($merchant, 1, '材质原始说明');
$label = $asset($merchant, 2, '素材库洗标说明');
$fall = $asset($merchant, 3, '垂坠');
$private = $asset($merchant, 4, '未发布样例');
$foreign = $asset($other, 4, '其他店素材');
$fromMedia = static fn(int $id, string $alt, string $description = ''): array =>
    ['media_id' => $id, 'alt' => $alt, 'description' => $description];
$published = [
    $fromMedia($weave, '放大织纹', "细看棉麻织法\n纹理保留"),
    $fromMedia($label, '洗标正反面', '30 度轻柔洗涤'),
    ['description' => '阴凉处平铺晾干'],
    $fromMedia($fall, ''),
];
$save = static fn(int $product, int $base, ?array $blocks, bool $draft = false, string $sku = ''): int =>
    $app->submitSku($merchant, $product, $sku ?: "DETAIL-$tag", '图文商品', 5000, 10, $category, "图文系列-$tag",
        '', '', true, true, $base, draft: $draft, detailBlocks: $blocks);
$reject(fn() => $save(0, 0, [$fromMedia($foreign, '不能引用')], sku: "BAD-DETAIL-$tag"), '本店可用');
$reject(fn() => $save(0, 0, array_fill(0, Commerce::PRODUCT_DETAIL_BLOCKS + 1, ['description' => '超出数量'])), '最多');
$base = $save(0, 0, $published, true);
$product = (int) $app->rows('SELECT product_id FROM product_releases WHERE id=?', [$base])[0]['product_id'];
$check($app->storefrontMedia($label) === null && $app->storefrontMedia($label, $other) === null
    && $app->storefrontMedia($label, $admin) === null && $app->storefrontMedia($label, $merchant) !== null,
    'Only the owning merchant can access draft-only media');
$app->submitSkuDraft($merchant, $product, $base);
$check($app->storefrontMedia($label, $admin) !== null && $app->storefrontMedia($label) === null,
    'Pending media is visible to reviewers before the public');
$app->reviewSku($admin, $base, true);
$currentBlocks = $app->releaseDetailBlocks($base);
$check(array_column($currentBlocks, 'media_id') === [$weave, $label, null, $fall]
    && array_column($currentBlocks, 'position') === [1, 2, 3, 4], 'The immutable version keeps image and text ordering');
$check(array_column($currentBlocks, 'alt') === ['放大织纹', '洗标正反面', '', '垂坠'],
    'Custom alternative labels and library fallback are frozen');
$quote = $app->quote($buyer, [$product => 1], 'web', '图文快照测试地址');
$order = $app->place($buyer, $quote['token']);
$candidate = $save($product, $base, [$fromMedia($private, '禁止公开', '另一段说明'), ...$published]);
$app->reviewSku($admin, $candidate, false, '', ['body.1' => '需要清晰画面']);
$check($app->catalogProduct($product)['release_id'] === $base && $app->storefrontMedia($private) === null
    && $app->storefrontMedia($private, $admin) === null && $app->storefrontMedia($label) !== null,
    'Returned copy cannot expose its unique content or replace the public version');
$reject(fn() => $app->withdrawStorefrontMedia($other, $label), '不属于本店');
$app->withdrawStorefrontMedia($merchant, $label);
$app->withdrawStorefrontMedia($merchant, $label);
$check($app->storefrontMedia($label) === null && $app->storefrontMedia($label, $merchant) === null
    && $app->storefrontMedia($weave) !== null && $app->storefrontMedia($fall) !== null, 'Only the withdrawn binary is blocked');
$check(count($app->rows("SELECT id FROM audit_log WHERE action='storefront.media_withdrawn' AND entity_id=?", [$label])) === 1,
    'Withdrawal is audited once on retry');
$oldDetail = $app->releaseDetailBlocks($base)[1];
$check($oldDetail['alt'] === '洗标正反面' && $oldDetail['description'] === '30 度轻柔洗涤'
    && $oldDetail['withdrawn_at'] !== null, 'Withdrawal keeps the description and photo reference intact');
$reject(fn() => $save(0, 0, [$fromMedia($label, '已撤回素材')], sku: "WITHDRAWN-$tag"), '本店可用');
$check($app->quote($buyer, [$product => 1], 'web', '图片撤回后仍可报价')['subtotal'] === 5000,
    'Image withdrawal does not affect checkout');
$copied = $save($product, $candidate, null, true);
$check(array_column($app->releaseDetailBlocks($copied), 'description') === array_column($app->releaseDetailBlocks($candidate), 'description'),
    'Older clients omitting the body keep existing versioned blocks');
$empty = $save($product, $copied, []);
$app->reviewSku($admin, $empty, true);
$orderVersion = $app->rows('SELECT i.product_release_id FROM merchant_orders m JOIN order_items i ON i.merchant_order_id=m.id
    WHERE m.order_id=?', [$order])[0]['product_release_id'];
$check($orderVersion === $base && $app->releaseDetailBlocks($orderVersion)[1]['description'] === '30 度轻柔洗涤'
    && $app->releaseDetailBlocks($empty) === [], 'An approved empty body preserves the order snapshot of the old body');
echo "Product detail blocks, media access and withdrawal, rejection, purchase, and order snapshots passed.\n";
