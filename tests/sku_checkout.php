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
$tag = bin2hex(random_bytes(4));
$category = $app->createCategory($admin, '规格测试 ' . $tag);
$main = $app->merchantPickupLocations($merchant)[0];
$warehouse = $app->createWarehouse($merchant, "SKU-$tag", '备用库存仓 ' . $tag, '第二库测试地址');
$secondary = $app->savePickupLocation($merchant, 0, $warehouse, "SKU-$tag", '另一家自提店 ' . $tag, '第二店测试地址', true);
$create = static function (string $color, string $size, int $stock, int $price, int $image) use ($app, $admin, $merchant, $category, $tag): array {
    $sku = "SKU-$image-$tag";
    $alt = "$color $size 样图 $tag";
    $media = $app->uploadStorefrontMedia($merchant, file_get_contents(__DIR__ . "/../public/images/north-0$image-360.webp"), $alt);
    $release = $app->submitSku($merchant, 0, $sku, "盖毯 $color $size", $price, $stock, $category,
        "规格盖毯 $tag", $color, $size, true, true, media: [$media]);
    $app->reviewSku($admin, $release, true);
    return ['id' => $app->rows('SELECT product_id FROM product_releases WHERE id=?', [$release])[0]['product_id'],
        'sku' => $sku, 'release' => $release, 'alt' => $alt, 'media' => $media];
};
$white = $create('白色', '150×200', 1, 6990, 1);
$gray = $create('灰色', '180×220', 0, 8290, 2);
$app->adjustStock($merchant, $gray['id'], 4, $app->catalogProduct($gray['id'])['version'], $warehouse);
$empty = $create('白色', '120×180', 0, 5390, 3);
if (($argv[1] ?? '') === '--browser-fixture') {
    echo json_encode(['main' => $main, 'secondary' => $secondary, 'secondary_name' => '另一家自提店 ' . $tag,
        'tag' => $tag, 'white' => $white, 'gray' => $gray, 'empty' => $empty], JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}

$check = static function (bool $condition, string $description): void {
    if (!$condition) {
        throw new RuntimeException($description);
    }
};
$buyer = $app->register("sku-winner-$tag@example.test", 'CommerceDemo-2026');
$other = $app->register("sku-other-$tag@example.test", 'CommerceDemo-2026');
$choice = 'store:' . $main['id'];
$direct = $app->startDirectCheckout($buyer, $white['id'], 1, $choice);
$otherDirect = $app->startDirectCheckout($other, $white['id'], 1, $choice);
$record = $app->directCheckout($buyer, $direct);
$check($record['selected_release_id'] === $white['release'] && $record['preferred_channel'] === 'store'
    && $record['pickup_location_id'] === $main['id'] && $record['quantity'] === 1, 'Draft must retain the actual selected SKU and pickup');
$check($app->directCheckoutRelease($white['id'], $white['release'])['price'] === 6990
    && $app->releaseMedia($white['release'])[0]['id'] === $white['media'], 'Draft references the precise image and price release');
$check($app->directCheckout($other, $direct) === null, 'Draft owner scope');
try {
    $app->startDirectCheckout($other, $gray['id'], 1, $choice);
    throw new RuntimeException('Gray SKU incorrectly available in the first store');
} catch (InventoryUnavailable) {
}
$quote = $app->quoteDirectCheckout($buyer, $direct, 'store', '', $main['id']);
$otherQuote = $app->quoteDirectCheckout($other, $otherDirect, 'store', '', $main['id']);
$order = $app->confirmDirectQuote($buyer, $direct, $quote['token']);
try {
    $app->confirmDirectQuote($other, $otherDirect, $otherQuote['token']);
    throw new RuntimeException('Both buyers obtained the last unit');
} catch (InventoryUnavailable) {
}
$retained = $app->directCheckout($other, $otherDirect);
$check($retained['quote_token'] === null && $retained['product_id'] === $white['id'] && $retained['quantity'] === 1
    && $retained['pickup_location_id'] === $main['id'], 'Stock loss expires the quote and retains SKU, quantity and store');
$expired = $app->rows('SELECT order_id,expires_at<=UTC_TIMESTAMP() AS expired FROM quotes WHERE token=?', [$otherQuote['token']])[0];
$check($expired['order_id'] === null && (int) $expired['expired'] === 1, 'Loser quote must be expired without an order');
$won = $app->rows('SELECT i.product_release_id,i.unit_price,a.warehouse_id,a.quantity
    FROM merchant_orders m JOIN order_items i ON i.merchant_order_id=m.id
    JOIN order_inventory_allocations a ON a.order_item_id=i.id WHERE m.order_id=?', [$order]);
$check(count($won) === 1 && $won[0]['product_release_id'] === $white['release'] && $won[0]['unit_price'] === 6990
    && $won[0]['warehouse_id'] === $main['warehouse_id'] && $won[0]['quantity'] === 1, 'Only the requested unit from the correct warehouse was reserved');
$check($app->directCheckout($buyer, $direct)['order_id'] === $order, 'Winner can read back the order');
$check($app->catalogPurchaseStock($app->catalogProduct($gray['id']), $app->catalogPickupStock((int) $main['shop_id'], [$gray['id']])[$gray['id']],
    "store:$secondary") === 4, 'Other SKU keeps its own warehouse balance');

$legacy = bin2hex(random_bytes(16));
$db->prepare('INSERT INTO direct_checkout_drafts (id,buyer_id,product_id,quantity,expires_at)
    VALUES (?,?,?,?,UTC_TIMESTAMP() + INTERVAL 30 MINUTE)')->execute([$legacy, $other, $gray['id'], 1]);
$legacyQuote = $app->quoteDirectCheckout($other, $legacy, 'store', '', $secondary);
$check($legacyQuote['total'] === 8290 && $app->directCheckout($other, $legacy)['pickup_location_id'] === $secondary,
    'Drafts created before the migration can still be quoted');
echo "SKU, release image, selected store, warehouse allocation, competing buyers and legacy drafts passed.\n";
