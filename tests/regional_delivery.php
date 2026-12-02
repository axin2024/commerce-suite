<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
$db = database();
if (!demoEnabled() || !str_ends_with($db->query('SELECT DATABASE()')->fetchColumn(), '_test')) {
    throw new RuntimeException('Run against an isolated demo database ending in _test.');
}
$app = new Commerce($db);
$admin = $app->authenticate('admin@example.test', 'CommerceDemo-2026');
$north = $app->authenticate('north@example.test', 'CommerceDemo-2026');
$pond = $app->authenticate('pond@example.test', 'CommerceDemo-2026');
$tag = bin2hex(random_bytes(4));
$category = $app->createCategory($admin, '配送试算 ' . $tag);
$main = $app->merchantPickupLocations($north)[0];
$shop = (int) $main['shop_id'];
$mainWarehouse = (int) $main['warehouse_id'];
$extra = $app->createWarehouse($north, "FRT-$tag", '区域试算备用仓', '验收地址');
$makeProduct = static function (int $merchant, int $price, int $stock) use ($app, $admin, $tag, $category): int {
    $sku = "FRT-$price-$tag";
    $release = $app->submitSku($merchant, 0, $sku, "运费测试商品 $price", $price, $stock, $category, $sku, '', '', true, true);
    $app->reviewSku($admin, $release, true);
    return (int) $app->rows('SELECT product_id FROM product_releases WHERE id=?', [$release])[0]['product_id'];
};
$lower = $makeProduct($north, 15999, 5);
if (($argv[1] ?? '') === '--browser-fixture') {
    echo json_encode(['product' => $lower, 'tag' => $tag, 'warehouse' => $mainWarehouse, 'pickup' => $main['name']],
        JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}
$exact = $makeProduct($north, 16000, 5);
$differentWarehouse = $makeProduct($north, 18000, 0);
$app->adjustStock($north, $differentWarehouse, 5, $app->catalogProduct($differentWarehouse)['version'], $extra);
$otherStore = $makeProduct($pond, 15998, 5);
$check = static function (bool $passed, string $message): void {
    if (!$passed) {
        throw new RuntimeException($message);
    }
};
$reject = static function (callable $action, string $phrase): void {
    try {
        $action();
    } catch (RuleViolation $error) {
        if (str_contains($error->getMessage(), $phrase)) {
            return;
        }
        throw $error;
    }
    throw new RuntimeException("Expected refusal containing $phrase");
};
$rate = static fn(string $region, ?int $warehouse, int $priority, int $fee, ?int $threshold): array
    => ['region_code' => $region, 'warehouse_id' => $warehouse, 'priority' => $priority, 'kind' => 'rate',
        'base_fee' => $fee, 'free_threshold' => $threshold];
$rules = [
    $rate('31', null, 8, 2100, null),
    $rate('31', $mainWarehouse, 8, 1100, 15000),
    $rate('31', $extra, 3, 3100, null),
    $rate('11', null, 100, 0, 1),
    ['region_code' => '11', 'warehouse_id' => $mainWarehouse, 'priority' => 0, 'kind' => 'blocked'],
];
$settings = ['regions' => $rules, 'service' => ['dispatch_min_days' => 2, 'dispatch_max_days' => 5, 'returns' => '验收原退换约定']];
$revision = (int) ($app->merchantFreightHistory($north)[0]['id'] ?? 0);
$otherWarehouse = (int) $app->merchantPickupLocations($pond)[0]['warehouse_id'];
$reject(fn() => $app->publishFreightPolicy($north, $revision, 'per_order_v1', 800, null,
    ['regions' => [$rate('31', $otherWarehouse, 9, 2000, null)]]), '请检查地区');
$reject(fn() => $app->publishFreightPolicy($north, $revision, 'per_order_v1', 800, null,
    ['regions' => [$rules[0], $rules[0]]]), '只能配置一条');
$v1 = $app->publishFreightPolicy($north, $revision, 'per_order_v1', 800, null, $settings);
$reject(fn() => $app->publishFreightPolicy($north, $revision, 'per_order_v1', 0, null, []), '已更新');

$estimate = $app->estimateProductDelivery($exact, '31');
$commitment = $estimate['delivery_commitment'];
$check($estimate['shipping'] === 0 && $commitment['rate_groups'][0]['rule_warehouse_id'] === $mainWarehouse
    && $commitment['region_code'] === '31' && $commitment['freight_version'] === $v1
    && $commitment['service']['service_version'] === $v1, 'Public quote and warehouse-specific tie-break');
$check($app->estimateProductDelivery($differentWarehouse, '31')['shipping'] === 2100, 'Higher priority beats a lower-priority scoped rate');
$check($app->estimateProductDelivery($differentWarehouse, '11')['shipping'] === 0, 'Warehouse prohibition must stay scoped to its warehouse');
$check($app->estimateProductDelivery($exact, '44')['shipping'] === 800, 'Unmatched region uses the fallback rate');
$reject(fn() => $app->estimateProductDelivery($exact, '11'), '暂不配送');
$reject(fn() => $app->estimateProductDelivery($exact, '99'), '配送地区不可用');

$buyer = $app->register("regional-$tag@example.test", 'CommerceDemo-2026');
$address = static fn(string $region): array => [
    'id' => 0, 'recipient' => '配送验收', 'phone' => '13800138000', 'region_code' => $region, 'detail' => '配送试算路 18 号',
];
$couponRevision = $app->publishPromotion($admin, "frt-$tag", '跨店满 300 减 20', 30000, 2000, true, false, $category);
$coupon = (int) $app->rows('SELECT promotion_id FROM promotion_revisions WHERE id=?', [$couponRevision])[0]['promotion_id'];
$app->claimCoupon($buyer, $coupon);
$app->setCartLine($buyer, $otherStore, 1, true);
$app->setCartLine($buyer, $lower, 1, true);
$quote = $app->quoteCart($buyer, 'web', '', $coupon, delivery: $address('31'));
$check($quote['shops'][$shop]['shipping'] === 1100 && $quote['shops'][$shop]['delivery_commitment']['goods_basis'] === 14999,
    'I02-1 net 149.99 attracts freight');
$app->setCartLine($buyer, $lower, 1, false);
$app->setCartLine($buyer, $exact, 1, true);
$quote = $app->quoteCart($buyer, 'web', '', $coupon, delivery: $address('31'));
$check($quote['shops'][$shop]['shipping'] === 0 && $quote['shops'][$shop]['delivery_commitment']['goods_basis'] === 15000,
    'I02-1 net 150.00 qualifies');
$app->setCartLine($buyer, $differentWarehouse, 1, true);
$multi = $app->quoteCart($buyer, 'web', '', delivery: $address('31'));
$check($multi['shops'][$shop]['shipping'] === 2100 && count($multi['shops'][$shop]['delivery_commitment']['rate_groups']) === 2,
    'Distinct matching scopes are charged once each');
$app->setCartLine($buyer, $differentWarehouse, 1, false);
$reject(fn() => $app->quoteCart($buyer, 'web', '上海市 任意文本', $coupon), '选择省级配送地区');
$reject(fn() => $app->quoteCart($buyer, 'web', '', $coupon, delivery: $address('11')), '分开结算');
$app->setCartLine($buyer, $exact, 1, false);
$separate = $app->quoteCart($buyer, 'web', '', delivery: $address('11'));
$check(array_keys($separate['cart']) === [$otherStore] && $app->confirmCartQuote($buyer, $separate['token']) > 0, 'I02-2 other shop can place an order');

$draft = $app->startDirectCheckout($buyer, $exact, 1, 'web');
$quoted = $app->quoteDirectCheckout($buyer, $draft, 'web', '', null, $address('31'));
$reject(fn() => $app->quoteDirectCheckout($buyer, $draft, 'web', '', null, $address('11')), '暂不配送');
$check($app->directCheckout($buyer, $draft)['quote_token'] === null, 'C05-1 a blocked address invalidates the earlier direct quote');
$reject(fn() => $app->confirmDirectQuote($buyer, $draft, $quoted['token']), '已有新的报价');
$quoted = $app->quoteDirectCheckout($buyer, $draft, 'web', '', null, $address('31'));
$order = $app->confirmDirectQuote($buyer, $draft, $quoted['token']);
$snapshot = static fn() => $app->rows('SELECT m.freight_policy_revision_id,m.delivery_commitment,a.region_code
    FROM merchant_orders m JOIN order_shipping_addresses a ON a.order_id=m.order_id WHERE m.order_id=?', [$order])[0];
$before = $snapshot();
$frozen = json_decode($before['delivery_commitment'], true, flags: JSON_THROW_ON_ERROR);
$check($before['freight_policy_revision_id'] === $v1 && $before['region_code'] === '31'
    && $frozen == $quoted['shops'][$shop]['delivery_commitment'], 'Order persists exact allocation, rule, fee basis and service promise');

$channelApp = new Commerce($db, paymentChannels: new PaymentChannels(['test_pay' => [
    'checkout' => static fn(): string => 'https://payments.example.test',
    'verify' => static fn(): ?array => null,
]], 'test_pay'));
$channel = $app->createCatalogChannel($north, "freight-$tag", '地区测试渠道')['id'];
$channelSKU = $app->catalogProduct($exact)['sku'];
$app->setCatalogChannelListing($north, $channel, $channelSKU, true, 0);
$token = $app->changeChannelOrderAccess($north, $channel, 0, false);
$request = ['items' => [['sku' => $channelSKU, 'quantity' => 1]], 'destination' => '渠道测试收件地址', 'region_code' => '31'];
$channelQuote = $channelApp->quoteChannelOrder($token, $request);
$check($channelQuote['shipping_minor'] === 0, 'Channels use the same regional rate');
$channelReject = static function (callable $action, string $code): void {
    try {
        $action();
    } catch (ChannelOrderError $error) {
        if ($error->getMessage() === $code) {
            return;
        }
        throw $error;
    }
    throw new RuntimeException("Expected channel refusal $code");
};
$channelReject(fn() => $channelApp->quoteChannelOrder($token, array_replace($request, ['region_code' => '11'])), 'order_unavailable');
$channelReject(fn() => $channelApp->quoteChannelOrder($token, array_replace($request, ['region_code' => '99'])), 'invalid_region_code');
$channelReject(fn() => $channelApp->quoteChannelOrder($token, array_diff_key($request, ['region_code' => true])), 'order_unavailable');
$request += ['reference' => 'regional-order', 'quote_version' => $channelQuote['quote_version']];
[$created, $channelOrder] = $channelApp->placeChannelOrder($token, $request);
[$createdAgain, $sameOrder] = $channelApp->placeChannelOrder($token, $request);
$channelSnapshot = $app->rows('SELECT delivery_commitment FROM merchant_orders WHERE id=?', [$channelOrder['merchant_order_id']])[0];
$check($created && !$createdAgain && $channelOrder === $sameOrder
    && json_decode($channelSnapshot['delivery_commitment'], true, flags: JSON_THROW_ON_ERROR)['region_code'] === '31',
    'Channel order freezes region and replays only the same request');
$channelReject(fn() => $channelApp->placeChannelOrder($token, array_replace($request, ['region_code' => '44'])), 'reference_conflict');

$pending = $app->startDirectCheckout($buyer, $exact, 1, 'web');
$stale = $app->quoteDirectCheckout($buyer, $pending, 'web', '', null, $address('31'));
$settings['service'] = ['dispatch_min_days' => 0, 'dispatch_max_days' => 1, 'returns' => '验收新退换约定'];
$settings['regions'][] = ['region_code' => '31', 'priority' => 0, 'kind' => 'blocked'];
$v2 = $app->publishFreightPolicy($north, $v1, 'per_order_v1', 800, null, $settings);
$reject(fn() => $app->confirmDirectQuote($buyer, $pending, $stale['token']), '暂不配送');
$check($app->directCheckout($buyer, $pending)['quote_token'] === null, 'Changing allowed region invalidates stale direct quote at confirmation');
$newService = $app->estimateProductDelivery($exact, '44')['delivery_commitment']['service'];
$check($newService['dispatch_max_days'] === 1 && $newService['service_version'] === $v2 && $before === $snapshot()
    && $frozen['service']['dispatch_max_days'] === 5 && $frozen['service']['returns'] === '验收原退换约定', 'C05-2 old order retains old promise');
$app->publishFreightPolicy($north, $v2, 'per_order_v1', 900, null);
$reject(fn() => $app->estimateProductDelivery($exact, '31'), '暂不配送');
$check($app->estimateProductDelivery($exact, '44')['shipping'] === 900, 'Legacy publisher preserves current regional and service settings');
echo "Regional precedence, warehouse scope, ¥149.99/¥150.00 after coupon, blocked submission, separate checkout and frozen terms passed.\n";
