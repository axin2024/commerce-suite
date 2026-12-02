<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
$db = database();
if (!demoEnabled() || !str_ends_with($db->query('SELECT DATABASE()')->fetchColumn(), '_test')) {
    throw new RuntimeException('Run against an isolated demo database ending in _test.');
}
$app = new Commerce($db);
$buyer = $app->register('allocations@example.test', 'CommerceDemo-2026', '');
$admin = $app->authenticate('admin@example.test', 'CommerceDemo-2026');
$north = $app->authenticate('north@example.test', 'CommerceDemo-2026');
$pond = $app->authenticate('pond@example.test', 'CommerceDemo-2026');
$check = static function (bool $condition, string $description): void {
    if (!$condition) {
        throw new RuntimeException($description);
    }
};

$locations = $products = [];
$category = $app->createCategory($admin, '分摊验收');
foreach ([$north => 10000, $pond => 5000] as $merchant => $amount) {
    $sku = 'ALLOC-' . $amount;
    $release = $app->submitSku($merchant, 0, $sku, '结算分摊样例 ' . $amount, $amount, 4, $category, $sku, '', '', true, true);
    $app->reviewSku($admin, $release, true);
    $product = $app->catalog($sku)[0];
    $pickup = $app->availablePickupForProduct($product['id'])[0];
    $locations[$product['shop_id']] = $pickup['id'];
    $products[$amount] = $product['id'];
    $app->setCartLine($buyer, $product['id'], 1, true);
}
$revision = $app->publishPromotion($admin, 'allocation-15', '跨店满 150 减 15', 15000, 1500, true, false);
$promotion = $app->rows('SELECT promotion_id FROM promotion_revisions WHERE id=?', [$revision])[0]['promotion_id'];
$app->claimCoupon($buyer, $promotion);
$app->setPromotionEnabled($admin, $promotion, false);
try {
    $app->quoteCart($buyer, 'store', '', $promotion, $locations);
    throw new RuntimeException('Inactive coupon remained usable.');
} catch (RuleViolation $error) {
    $check(str_contains($error->getMessage(), '活动已暂停') && str_contains($error->getMessage(), '重新选券'), 'Explain coupon failure.');
}
$unselected = $app->quoteCart($buyer, 'store', '', pickupLocations: $locations);
$check($unselected['total'] === 15000, 'Allow a new quote after reselecting.');
$app->setPromotionEnabled($admin, $promotion, true);
$quote = $app->quoteCart($buyer, 'store', '', $promotion, $locations);
$check($quote['promotion']['revision_id'] === $revision && $quote['total'] === 13500 && $quote['shipping'] === 0,
    'Expected exact order total and versioned coupon.');
$check($quote['items'][$products[10000]]['discount'] === 1000 && $quote['items'][$products[5000]]['discount'] === 500,
    '100 and 50 CNY must receive exactly 10 and 5 CNY of the coupon.');
$check(Commerce::allocate(1, [12 => 5000, 2 => 5000]) === [12 => 1, 2 => 0]
    && Commerce::allocate(1, [2 => 5000, 12 => 5000]) === [2 => 0, 12 => 1], 'Remainder must use stable SKU ordering.');

$order = $app->confirmCartQuote($buyer, $quote['token']);
$check(is_int($order), 'Confirm quote into immutable order items.');
$app->demoPay($buyer, $order, 'allocation-payment', 13500);
$item = $app->rows('SELECT i.id,i.discount,i.unit_price,m.id AS suborder,m.shop_id,p.pickup_location_id
    FROM order_items i JOIN merchant_orders m ON m.id=i.merchant_order_id JOIN order_pickups p ON p.merchant_order_id=m.id
    WHERE m.order_id=? AND i.product_id=?', [$order, $products[5000]])[0];
$check($item['discount'] === 500 && $item['unit_price'] === 5000, 'Persist per-item allocation.');
$app->preparePickup($pond, $item['suborder'], $item['pickup_location_id']);
$code = $app->issuePickupCode($buyer, $item['suborder']);
$app->redeemPickup($pond, $item['suborder'], $item['pickup_location_id'], $code);
$refund = $app->requestRefund($buyer, $item['id'], 1, '分摊退款验收', bin2hex(random_bytes(16)));
$warehouse = $app->merchantWarehouses($pond)[0]['id'];
$app->reviewReturn($pond, $refund, $warehouse, '验收退货仓', '');
$app->dispatchReturn($buyer, $refund, 'demo', 'allocation-return');
$app->inspectReturn($pond, $refund, 1, 1, '');
$record = $app->rows('SELECT refund_token,amount FROM refunds WHERE id=?', [$refund])[0];
$check($record['amount'] === 4500, 'Refund cash must use the original 50 minus 5 allocation.');
$confirm = static fn(): array => $app->recordReturnReceipt(
    $record['refund_token'], 'allocation-refund', 'allocation-payment', 'CNY', 4500,
);
$check($confirm() === ['refund_id' => $refund, 'status' => 'refunded'] && $confirm()['status'] === 'refunded',
    'Replay the same receipt.');
$check($app->rows("SELECT gross FROM ledger WHERE merchant_order_id=? AND kind='refund'", [$item['suborder']]) === [['gross' => -4500]]
    && $app->rows('SELECT refunded_quantity FROM order_items WHERE id=?', [$item['id']]) === [['refunded_quantity' => 1]],
    'Replay must leave one 45 CNY refund and one refunded unit.');
echo "Exact coupon allocation, stable rounding, coupon recovery and replay-safe refund verified.\n";
