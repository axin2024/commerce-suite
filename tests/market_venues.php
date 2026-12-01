<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
$db = database();
if (!demoEnabled() || !str_ends_with($db->query('SELECT DATABASE()')->fetchColumn(), '_test')) {
    throw new RuntimeException('Run against a seeded disposable demo database ending in _test.');
}
$app = new Commerce($db);
$check = static function (bool $ok, string $why): void {
    if (!$ok) { throw new RuntimeException($why); }
};
$admin = $app->authenticate('admin@example.test', 'CommerceDemo-2026');
$buyer = $app->authenticate('buyer@example.test', 'CommerceDemo-2026');
$sku = (int)$app->catalog('NORTH-01')[0]['id'];
$shelves = [['name'=>'周末出行', 'products'=>[$sku]]];
$clock = static function (string $when) use ($db): void {
    $db->exec('SET timestamp=' . (new DateTimeImmutable($when, new DateTimeZone('Asia/Shanghai')))->getTimestamp());
};
$clock('2026-12-05 09:58');
$prior = $app->createVenue($admin, '早场', '', 'Asia/Shanghai', '2026-12-05T09:00', '2026-12-05T11:00', $sku, $shelves);
$next = $app->createVenue($admin, '周末新品节', '', 'Asia/Shanghai', '2026-12-05T10:00', '2026-12-05T12:00', $sku, $shelves);
$app->publishVenue($admin, $prior);
$app->publishVenue($admin, $next);
$clock('2026-12-05 09:59');
$check((int)$app->currentVenue()['id'] === $prior, 'Before boundary');
$clock('2026-12-05 10:00');
$check((int)$app->currentVenue()['id'] === $next, 'Inclusive boundary');
$check(count($app->catalog(filters: ['purpose'=>'周末出行','size'=>'M'])) === 1, 'Purpose and size intersect');
$check(!$app->catalog(filters: ['purpose'=>'周末出行','size'=>'L']), 'Wrong size excluded');
try {
    $app->previewVenue($buyer, $next);
    throw new RuntimeException('Buyer accessed admin preview');
} catch (RuleViolation) {}
$db->beginTransaction();
try {
    $db->prepare("UPDATE products SET status='archived' WHERE id=?")->execute([$sku]);
    $check(!$app->catalogProduct($sku) && !$app->catalog(filters: ['purpose'=>'周末出行']), 'Unlisted item hidden');
} finally {
    $db->rollBack();
}
$clock('2026-12-05 12:00');
$check($app->currentVenue() === null, 'Exclusive end');
echo "Scheduled public venue, draft permissions, catalog visibility and purpose/size intersection passed.\n";
$merchant = $app->authenticate('north@example.test', 'CommerceDemo-2026');
$location = $app->merchantPickupLocations($merchant)[0];
$warehouse = (int)$location['warehouse_id'];
$setStock = static function (int $stock) use ($app,$merchant,$sku,$warehouse): void {
    $app->adjustStock($merchant, $sku, $stock, (int)$app->catalogProduct($sku)['version'], $warehouse);
};
$setStock(0);
$app->saveWish($buyer, $sku, (int)$location['id'], true);
$setStock(7);
$setStock(7);
$wish = $app->buyerWishes($buyer)[0];
$check((int)$wish['notice_count'] === 1, 'Restock emitted one notification');
$app->removeWish($buyer, (int)$wish['id'], true);
$setStock(0);
$setStock(3);
$check((int)$app->buyerWishes($buyer)[0]['notice_count'] === 1, 'Removed consent');
echo "Restock, repeated inventory update and unsubscribed restock passed.\n";
$otherWarehouse = $app->createWarehouse($merchant, 'V5-EAST', '东仓', '东路 8 号');
$otherLocation = $app->savePickupLocation($merchant, 0, $otherWarehouse, 'EAST', '东门店', '东路 8 号', true);
$category = (int)$app->categories()[0]['id'];
foreach (['M','L'] as $size) {
    $release = $app->submitSku($merchant, 0, "COAT-$size", '周末外套', 12000, $size === 'M' ? 3 : 0,
        $category, '周末外套', '蓝', $size, true, true);
    $app->reviewSku($admin, $release, true);
}
$large = $app->catalog('COAT-L')[0];
$app->adjustStock($merchant, (int)$large['id'], 4, (int)$large['version'], $otherWarehouse);
$result = $app->catalog('周末外套', channel:'store', filters:['size'=>'L','pickup_location'=>$otherLocation]);
$check(array_column($result, 'sku') === ['COAT-L'], 'Exact size and pickup');
$check(!$app->catalog('周末外套', channel:'store', filters:['size'=>'M','pickup_location'=>$otherLocation]), 'Wrong warehouse');
$clock('2026-12-05 10:05');
$app->applyVenueOffer($merchant,$next,$sku,10000,1);
$offer = (int)$app->rows('SELECT id FROM venue_offers WHERE venue_id=? AND product_id=?', [$next,$sku])[0]['id'];
$app->reviewVenueOffer($admin,$offer,true);
$otherBuyer = $app->register('v5-second@example.test','Another-Demo-2026');
$first = $app->quote($buyer,[$sku=>1],'web','东路 8 号');
$second = $app->quote($otherBuyer,[$sku=>1],'web','东路 9 号');
$check($first['items'][$sku]['unit_price'] === 10000 && $second['venue_savings'] === 2000,'Two quotes on one slot');
$order = $app->place($buyer,$first['token']);
try {
    $app->place($otherBuyer,$second['token']);
    throw new RuntimeException('Oversold venue slot');
} catch (RuleViolation) {}
$ordinary = $app->quote($otherBuyer,[$sku=>1],'web','东路 9 号');
$check($ordinary['items'][$sku]['unit_price'] === 12000, 'Requote without exhausted allocation');
$allocation = $app->rows('SELECT a.*,m.order_id FROM venue_order_allocations a JOIN order_items i ON i.id=a.item_id
    JOIN merchant_orders m ON m.id=i.merchant_order_id WHERE a.offer_id=?', [$offer]);
$check(count($allocation) === 1 && (int)$allocation[0]['order_id'] === $order && (int)$allocation[0]['saving'] === 2000,'Auditable suborder');
$app->cancel($order,$buyer);
$app->cancel($order,$buyer);
$check((int)$app->rows('SELECT used FROM venue_offers WHERE id=?', [$offer])[0]['used'] === 0,'Cancelled quota returned once');
echo "Two outstanding quotes on the last slot, repricing, order allocation and cancellation replay passed.\n";
