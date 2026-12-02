<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
$db = database();
if (!demoEnabled() || !str_ends_with($db->query('SELECT DATABASE()')->fetchColumn(), '_test')) {
    throw new RuntimeException('Run against a seeded, isolated demo database ending in _test.');
}
$app = new Commerce($db);
$check = static function (bool $condition, string $reason): void {
    if (!$condition) {
        throw new RuntimeException($reason);
    }
};
$reject = static function (callable $operation, string $message) use ($check): void {
    try {
        $operation();
    } catch (RuleViolation $error) {
        $check(str_contains($error->getMessage(), $message), $error->getMessage());
        return;
    }
    throw new RuntimeException('Expected a checkout rejection: ' . $message);
};

$password = 'CommerceDemo-2026';
$buyer = $app->register('persistent-cart@example.test', $password);
$merchant = $app->authenticate('north@example.test', $password);
$admin = $app->authenticate('admin@example.test', $password);
$location = array_column($app->merchantPickupLocations($merchant), null, 'code')['STORE'];
$alternate = $app->createWarehouse($merchant, 'D01-REMOTE', '购物车样例配送仓', '配送仓地址');
$category = $app->categories()[0]['id'];
$sharedRelease = $app->submitSku($merchant, 0, 'D01-SHARED', '测试两用款', 2000, 2,
    $category, '测试两用款系列', '黑', 'M', true, true);
$shared = $app->reviewSku($admin, $sharedRelease, true);
$app->adjustStock($merchant, $shared, 3, $app->catalogProduct($shared)['version'], $alternate);
$gone = $app->reviewSku($admin, $app->submitSku($merchant, 0, 'D01-UNLISTED', '测试下架款', 1000, 5,
    $category, '测试下架款系列', '', 'S', true, false), true);
$pickup = Commerce::cartLineKey($shared, 'store');
$delivery = Commerce::cartLineKey($shared, 'web');
$pickupLocation = [$location['shop_id'] => $location['id']];
$methods = [$pickup => 'store', $delivery => 'web'];

$app->setCartLine($buyer, $shared, 1, true, preference: 'web');
$app->setCartLine($buyer, $gone, 1, true);
$stale = $app->quoteCart($buyer, 'web', '样例配送地址');
$app->unlistSku($merchant, $gone);
$reject(fn() => $app->confirmCartQuote($buyer, $stale['token']), '购物车内容已变化');
$current = $app->quoteCart($buyer, 'web', '样例配送地址');
$check($current['cart'] === [$delivery => 1], 'Listed selected goods only enter the replacement draft.');

$token = str_repeat('a', 32);
$guest = [$delivery => 2, $pickup => 2];
$app->importSessionCart($buyer, $guest, $token, [$pickup => false]);
$app->importSessionCart($buyer, $guest, $token, [$pickup => false]);
$lines = array_column($app->cartLines($buyer), null, 'cart_key');
$check($lines[$delivery]['quantity'] === 3 && $lines[$pickup]['quantity'] === 2 && $lines[$pickup]['selected'] === 0,
    'Import adds matching preferences once and preserves a separate guest row and selection.');
$app->setCartLine($buyer, $shared, 2, true, $lines[$pickup]['revision'], preference: 'store');
$app->setCartLine($buyer, $shared, 4, true, $lines[$delivery]['revision'], preference: 'web');
$quote = static fn(): array => $app->quoteCart($buyer, 'mixed', '样例配送地址', pickupLocations: $pickupLocation, fulfillment: $methods);
$reject($quote, '仓库库存不足');
$check($app->rows('SELECT id FROM orders WHERE buyer_id=?', [$buyer]) === [], 'Overstock and stale submissions create no order.');

$app->setCartLine($buyer, $shared, 3, true, preference: 'web');
$priced = $quote();
$check($priced['items'][$pickup]['allocation'] === [$location['warehouse_id'] => 2]
    && $priced['items'][$delivery]['allocation'] === [$alternate => 3], 'Only the constrained pickup uses the store warehouse.');
$order = $app->confirmCartQuote($buyer, $priced['token']);
$check(is_int($order) && $app->confirmCartQuote($buyer, $priced['token']) === $order, 'Placement replay returns the same order.');
$stored = $app->rows('SELECT m.fulfillment_channel,i.product_id,i.quantity,a.warehouse_id FROM merchant_orders m
    JOIN order_items i ON i.merchant_order_id=m.id JOIN order_inventory_allocations a ON a.order_item_id=i.id
    WHERE m.order_id=? ORDER BY CAST(m.fulfillment_channel AS CHAR)', [$order]);
$check($stored === [
    ['fulfillment_channel' => 'store', 'product_id' => $shared, 'quantity' => 2, 'warehouse_id' => $location['warehouse_id']],
    ['fulfillment_channel' => 'web', 'product_id' => $shared, 'quantity' => 3, 'warehouse_id' => $alternate],
], 'Order and warehouse references independently match each checkout line.');
$lines = $app->cartLines($buyer);
$check(count($lines) === 1 && $lines[0]['product_id'] === $gone && $lines[0]['on_sale'] === 0, 'Checkout leaves the invalid cart line for separate removal.');
$app->setCartLine($buyer, $gone, 0, false, $lines[0]['revision']);
$check($app->cartLines($buyer) === [], 'Invalid line can be removed by its original revision.');
$app->cancel($order, $buyer);

$app->setCartLine($buyer, $shared, 99, true, preference: 'web');
$app->importSessionCart($buyer, [$delivery => 99], str_repeat('b', 32));
$check($app->cartLines($buyer)[0]['quantity'] === 198, 'Original demand survives a merge exceeding the per-order limit.');
$reject(fn() => $app->quoteCart($buyer, 'web', '样例配送地址'), '单次最多购买 99 件');

$app->setCartLine($buyer, $shared, 1, true, preference: 'web');
$app->setCartLine($buyer, $shared, 1, true, preference: 'store');
$deliveryOnly = $app->submitSku($merchant, $shared, 'D01-SHARED', '测试两用款', 2000, 0,
    $category, '测试两用款系列', '黑', 'M', true, false, $sharedRelease);
$app->reviewSku($admin, $deliveryOnly, true);
$check(array_column($app->cartLines($buyer), 'on_sale', 'cart_key') === [$delivery => 1, $pickup => 0],
    'A saved preference becomes invalid when the approved SKU drops that fulfillment mode.');
$check($app->guestCartLines([$pickup => 1])[0]['on_sale'] === 0, 'Guest carts also mark a dropped preference as invalid.');
$check($app->quoteCart($buyer, 'web', '样例配送地址')['cart'] === [$delivery => 1], 'An invalid preference cannot enter a new quote.');
$app->reviewSku($admin, $app->submitSku($merchant, $shared, 'D01-SHARED', '测试两用款', 2000, 0,
    $category, '测试两用款系列', '黑', 'M', true, true, $deliveryOnly), true);
echo "Cart import replay, differing preferences, selection, invalid rows, quantity preservation and shared warehouse allocation passed.\n";
